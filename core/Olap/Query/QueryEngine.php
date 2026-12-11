<?php
declare(strict_types=1);

namespace Olap\Query;

use DateTimeImmutable;
use Olap\Catalog\Catalog;
use PDO;
use PDOException;

/**
 * Runs queries for ONE organization database. Everything is read-only, runs under a statement timeout, and is built
 * from the catalog. The measure rules live here and in ResultBuilder:
 *   additive and distinct components are summed or counted at every level, totals included;
 *   ratios are calculated afterwards from the components of the level shown, never averaged;
 *   semi-additive (inventory) components use the last day of each period, or the daily average, and are never summed
 *   over days.
 */
final class QueryEngine
{
    private SqlBuilder $sql;
    private RequestValidator $validator;
    private ResultBuilder $builder;

    public function __construct(private PDO $pdo, private Catalog $catalog, private Settings $settings)
    {
        $this->sql = new SqlBuilder($catalog);
        $this->validator = new RequestValidator($catalog, $settings);
        $this->builder = new ResultBuilder($catalog, $settings);
    }

    public function catalog(): Catalog
    {
        return $this->catalog;
    }

    public function settings(): Settings
    {
        return $this->settings;
    }

    public function validator(): RequestValidator
    {
        return $this->validator;
    }

    public function builder(): ResultBuilder
    {
        return $this->builder;
    }

    public function sqlBuilder(): SqlBuilder
    {
        return $this->sql;
    }

    public function pdo(): PDO
    {
        return $this->pdo;
    }

    /**
     * @param array<string,mixed> $request
     * @return array<string,mixed> the data part of the response
     */
    public function query(array $request): array
    {
        $req = $this->validator->query($request);
        if ($req['scope'] !== null) {
            throw new OlapException('validation_failed', 'This engine reads one organization. A request with a scope goes to the multi-organization service.', ['scope' => 'Not available here.']);
        }
        return $this->run($req);
    }

    /**
     * @param array<string,mixed> $req a request already normalized by the validator
     * @return array<string,mixed>
     */
    public function run(array $req, bool $internal = false): array
    {
        [$grid, $prev] = $this->componentsWithPrevious($req);
        return $this->builder->build($req, $grid, $prev, $internal);
    }

    /**
     * The components of a request and, when it asks for a comparison, those of the previous period or year with their
     * Time members moved forward to line up with the current ones.
     *
     * @param array<string,mixed> $req
     * @return array{0:ComponentGrid, 1:?ComponentGrid}
     */
    public function componentsWithPrevious(array $req): array
    {
        $grid = $this->components($req);
        return [$grid, $req['compare'] !== null ? $this->previous($req, $grid) : null];
    }

    /**
     * Runs the aggregate queries of a normalized request and returns the raw components.
     *
     * @param array<string,mixed> $req
     */
    public function components(array $req): ComponentGrid
    {
        $started = hrtime(true);
        $plan = $this->plan($req);
        $grid = $this->readOnly(function () use ($req, $plan): ComponentGrid {
            $this->guardTime($req);
            $grid = new ComponentGrid(count($req['rows']), count($req['columns']));
            $limit = $this->settings->hardRowLimit();

            if ($plan['main'] !== []) {
                $built = $this->sql->aggregate([
                    'cube' => $req['cube'], 'rows' => $req['rows'], 'cols' => $req['columns'], 'filters' => $req['filters'],
                    'components' => $plan['main'], 'sets' => $plan['sets'], 'snapshot' => null, 'limit' => $limit,
                ]);
                $rows = $this->fetch($built['sql'], $built['params']);
                $grid->cutByDatabaseLimit = $grid->cutByDatabaseLimit || count($rows) >= $limit;
                foreach ($rows as $row) {
                    $grid->addRow($row, array_keys($plan['main']));
                }
            }
            foreach ($plan['snapshots'] as $group) {
                $built = $this->sql->aggregate([
                    'cube' => $req['cube'], 'rows' => $req['rows'], 'cols' => $req['columns'], 'filters' => $req['filters'],
                    'components' => $plan['semi_end'], 'sets' => $group['sets'],
                    'snapshot' => ['period_dimension' => $group['period_dimension'], 'period_key' => $group['period_key']], 'limit' => $limit,
                ]);
                $rows = $this->fetch($built['sql'], $built['params']);
                $grid->cutByDatabaseLimit = $grid->cutByDatabaseLimit || count($rows) >= $limit;
                foreach ($rows as $row) {
                    $grid->addRow($row, array_keys($plan['semi_end']));
                }
            }
            $this->addWarnings($req, $grid);
            $grid->asOf = $this->asOf();
            return $grid;
        });
        $grid->elapsedMs = (int) round((hrtime(true) - $started) / 1e6);
        return $grid;
    }

    // ------------------------------------------------------------------ planning

    /**
     * @param array<string,mixed> $req
     * @return array{sets:list<array{0:int,1:int}>, main:array<string,string>, semi_end:array<string,string>, snapshots:list<array<string,mixed>>}
     */
    private function plan(array $req): array
    {
        $cube = $req['cube'];
        $cdef = $this->catalog->cube($cube);
        $nr = count($req['rows']);
        $nc = count($req['columns']);
        $items = array_merge($req['rows'], $req['columns']);

        // Grouping sets: the visible ones, plus the grand total (cost completeness, comparisons) and, when rows are
        // ordered by a measure across columns, the row totals.
        $sets = [];
        foreach ($this->prefixes($nr, $req['totals']) as $pr) {
            foreach ($this->prefixes($nc, $req['totals']) as $pc) {
                $sets["$pr,$pc"] = [$pr, $pc];
            }
        }
        $sets['0,0'] = [0, 0];
        $orders = $req['order_by'][0] ?? null;
        if ($nc > 0 && $orders !== null && $orders['by'] === 'measure') {
            $sets["$nr,0"] = [$nr, 0];
        }
        $sets = array_values($sets);

        // Components.
        $need = [];
        foreach ($req['measures'] as $m) {
            foreach ($this->catalog->componentsOf($cube, $m) as $c) {
                $need[$c] = true;
            }
        }
        $cc = $cdef['cost_completeness'] ?? null;
        if (!empty($cc)) {
            $need[$cc['numerator']] = true;
            $need[$cc['denominator']] = true;
        }
        $mode = $req['options']['time_aggregation'];
        $dateKey = $this->sql->dateFactKey($cube);
        $main = [];
        $semiEnd = [];
        foreach (array_keys($need) as $c) {
            $def = $cdef['measures'][$c];
            if ($def['kind'] === 'semi_additive') {
                if ($mode === 'end_of_period') {
                    $semiEnd[$c] = $def['expr'];
                } else {
                    $main[$c] = '(' . $def['expr'] . ") / NULLIF(COUNT(DISTINCT f.$dateKey), 0)";
                }
            } else {
                $main[$c] = $def['expr'];
            }
        }

        // Semi-additive end-of-period components: one query per number of Time levels present in the set, because
        // the last day is taken per period of the finest Time level that is still present.
        $dateDim = $this->catalog->dateDimension($cube);
        $timeIdx = [];
        foreach ($items as $j => $it) {
            if ($it['dimension'] === $dateDim) {
                $timeIdx[] = $j;
            }
        }
        $groups = [];
        if ($semiEnd !== []) {
            foreach ($sets as [$pr, $pc]) {
                $t = 0;
                foreach ($timeIdx as $j) {
                    if ($j < $nr ? $j < $pr : ($j - $nr) < $pc) {
                        $t++;
                    }
                }
                $groups[$t]['sets'][] = [$pr, $pc];
                $groups[$t]['period_dimension'] = $t === 0 ? null : $dateDim;
                $groups[$t]['period_key'] = $t === 0 ? null : $this->sql->keyExpr($dateDim, $items[$timeIdx[$t - 1]]['level']);
            }
        }
        return ['sets' => $sets, 'main' => $main, 'semi_end' => $semiEnd, 'snapshots' => array_values($groups)];
    }

    /** @return list<int> */
    private function prefixes(int $n, array $totals): array
    {
        if ($n === 0) {
            return [0];
        }
        $out = [$n];
        if ($totals['subtotals']) {
            for ($k = 1; $k < $n; $k++) {
                $out[] = $k;
            }
        }
        if ($totals['grand']) {
            $out[] = 0;
        }
        return $out;
    }

    // ------------------------------------------------------------------ guards

    /**
     * A day-level axis needs a time filter, and no time filter may span more than the date-range cap.
     *
     * @param array<string,mixed> $req
     */
    private function guardTime(array $req): void
    {
        $cube = $req['cube'];
        $dateDim = $this->catalog->dateDimension($cube);
        $timeFilters = [];
        foreach ($req['filters'] as $i => $f) {
            if ($f['dimension'] === $dateDim) {
                $timeFilters[$i] = $f;
            }
        }
        foreach (array_merge($req['rows'], $req['columns']) as $i => $a) {
            if ($a['dimension'] === $dateDim && $a['level'] === 'day' && $timeFilters === []) {
                $field = $i < count($req['rows']) ? "rows[$i]" : 'columns[' . ($i - count($req['rows'])) . ']';
                throw new OlapException('date_range_required', 'Showing every day needs a date range. Add a time filter, for example one month.', [$field . '.level' => 'Add a time filter to show days.']);
            }
        }
        $dim = $this->catalog->dimension($dateDim);
        $dateColumn = $dim['date_column'] ?? null;
        if ($dateColumn === null) {
            return;
        }
        $cap = $this->settings->get('max_date_range_days');
        foreach ($timeFilters as $i => $f) {
            if (!empty($this->catalog->level($dateDim, $f['level'])['cycle'])) {
                continue; // a weekday does not narrow the date range
            }
            [$conditions, $params] = $this->sql->filterConditions([$f], 'g');
            $alias = $dim['alias'];
            $rows = $this->fetch(
                "SELECT min($alias.$dateColumn) AS first_day, max($alias.$dateColumn) AS last_day FROM " . $this->catalog->schema() . ".{$dim['table']} $alias WHERE " . implode(' AND ', $conditions),
                $params
            );
            $first = $rows[0]['first_day'] ?? null;
            $last = $rows[0]['last_day'] ?? null;
            if ($first === null || $last === null) {
                continue;
            }
            $days = (new DateTimeImmutable((string) $first))->diff(new DateTimeImmutable((string) $last))->days + 1;
            if ($days > $cap) {
                throw new OlapException('date_range_too_large', "The time filter covers $days days. The most that can be shown at once is $cap days.", ["filters[$i]" => "Choose a range of at most $cap days."]);
            }
        }
    }

    // ------------------------------------------------------------------ comparison

    /**
     * The same query for the previous period or year, with its Time members moved forward so they line up with the
     * current ones.
     *
     * @param array<string,mixed> $req
     */
    private function previous(array $req, ComponentGrid $grid): ComponentGrid
    {
        $mode = $req['compare']['mode'];
        $dateDim = $this->catalog->dateDimension($req['cube']);
        $nr = count($req['rows']);
        $items = array_merge($req['rows'], $req['columns']);
        $timeIdx = null;
        foreach ($items as $j => $it) {
            if ($it['dimension'] === $dateDim) {
                $timeIdx = $j;
            }
        }

        $hasTimeFilter = false;
        foreach ($req['filters'] as $f) {
            $hasTimeFilter = $hasTimeFilter || $f['dimension'] === $dateDim;
        }
        $source = $grid;
        if ($hasTimeFilter) {
            $shifted = $req;
            $shifted['compare'] = null;
            foreach ($shifted['filters'] as $i => $f) {
                if ($f['dimension'] !== $dateDim) {
                    continue;
                }
                $values = [];
                foreach ($f['values'] as $v) {
                    $s = TimeShift::shift($f['level'], $v, $mode, -1);
                    if ($s === null) {
                        throw new OlapException('validation_failed', 'The comparison period is outside the supported range.', ['compare' => 'No earlier period exists for one of the filtered members.']);
                    }
                    $values[] = $s;
                }
                $shifted['filters'][$i]['values'] = $values;
            }
            $source = $this->components($shifted);
        }
        if ($timeIdx === null) {
            return $source;
        }
        $level = $items[$timeIdx]['level'];
        return $source->rekeyed(function (string $axis, int $i, string $key) use ($nr, $timeIdx, $level, $mode): ?string {
            $index = $axis === 'rows' ? $i : $nr + $i;
            return $index === $timeIdx ? TimeShift::shift($level, $key, $mode, 1) : $key;
        });
    }

    // ------------------------------------------------------------------ warnings and as-of

    /** @param array<string,mixed> $req */
    private function addWarnings(array $req, ComponentGrid $grid): void
    {
        $cube = $req['cube'];
        foreach ($this->catalog->cube($cube)['warnings'] ?? [] as $w) {
            if (!isset($w['when'])) {
                continue;
            }
            [$conditions, $params] = $this->sql->filterConditions($req['filters']);
            $sql = 'SELECT (' . $w['when'] . ') AS w FROM ' . $this->sql->table($cube) . ' f '
                . $this->sql->joins($cube, array_column($req['filters'], 'dimension'))
                . ($conditions === [] ? '' : ' WHERE ' . implode(' AND ', $conditions));
            $rows = $this->fetch($sql, $params);
            if (!empty($rows[0]['w'])) {
                $grid->warnings[] = ['code' => $w['code'], 'message' => $w['message'] ?? $w['code']];
            }
        }
        $items = array_merge($req['rows'], $req['columns']);
        foreach ($items as $j => $it) {
            if ($it['dimension'] !== 'location') {
                continue;
            }
            $members = $j < count($req['rows']) ? $grid->rowMembers : $grid->colMembers;
            $at = $j < count($req['rows']) ? $j : $j - count($req['rows']);
            foreach ($members as $m) {
                if (isset($m['labels'][$at]) && $m['labels'][$at] === 'Unassigned') {
                    $grid->warnings[] = ['code' => 'geo_unassigned', 'message' => 'Some branches have no region or city yet and are shown as Unassigned.'];
                    return;
                }
            }
        }
    }

    public function asOf(): ?string
    {
        $rows = $this->fetch("SELECT to_char(as_of AT TIME ZONE 'Asia/Manila', 'YYYY-MM-DD\"T\"HH24:MI:SS') AS t FROM " . $this->catalog->schema() . '.v_as_of', []);
        $t = $rows[0]['t'] ?? null;
        return $t === null ? null : $t . '+08:00';
    }

    // ------------------------------------------------------------------ database

    /**
     * Runs $fn in a read-only transaction with the statement timeout. A timeout becomes the error "timeout"; any other
     * database error becomes a generic internal_error that never shows SQL. The original is kept as the previous
     * exception for the host's log.
     *
     * @template T
     * @param callable():T $fn
     * @return T
     */
    public function readOnly(callable $fn): mixed
    {
        $owns = !$this->pdo->inTransaction();
        try {
            if ($owns) {
                $this->pdo->beginTransaction();
                $this->pdo->exec('SET TRANSACTION READ ONLY');
            }
            $this->pdo->exec('SET LOCAL statement_timeout = ' . (int) $this->settings->get('statement_timeout_ms'));
            // COUNT(DISTINCT ...) with subtotals sorts the joined rows; with the default 4 MB it spilled to disk (EXPLAIN, docs/olap/performance.md).
            $this->pdo->exec('SET LOCAL work_mem = ' . "'" . (int) $this->settings->get('work_mem_mb') . "MB'");
            $result = $fn();
            if ($owns) {
                $this->pdo->commit();
            }
            return $result;
        } catch (OlapException $e) {
            if ($owns && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        } catch (PDOException $e) {
            if ($owns && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            if ((string) $e->getCode() === '57014') {
                throw new OlapException('timeout', 'The query took too long. Add a filter or use fewer levels.', [], $e);
            }
            throw new OlapException('internal_error', 'Something went wrong while reading the data.', [], $e);
        }
    }

    /**
     * @param array<string,string> $params
     * @return list<array<string,mixed>>
     */
    public function fetch(string $sql, array $params): array
    {
        $stmt = $this->pdo->prepare($sql);
        foreach ($params as $name => $value) {
            $stmt->bindValue($name, $value, PDO::PARAM_STR);
        }
        $stmt->execute();
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }
}
