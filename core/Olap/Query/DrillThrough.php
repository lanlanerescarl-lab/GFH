<?php
declare(strict_types=1);

namespace Olap\Query;

use DateTimeImmutable;

/**
 * Lists the fact rows behind one cell, a page at a time, and proves they add up: rows_total is the measure calculated
 * over ALL the rows of the cell (every page) and cell_value is what the pivot showed, from the normal query.
 */
final class DrillThrough
{
    public function __construct(private QueryEngine $engine)
    {
    }

    /**
     * @param array<string,mixed> $request
     * @return array<string,mixed> the data part of the response
     */
    public function run(array $request): array
    {
        $started = hrtime(true);
        $r = $this->engine->validator()->drillThrough($request);
        $catalog = $this->engine->catalog();
        $sql = $this->engine->sqlBuilder();
        $cube = $r['cube'];
        $cdef = $catalog->cube($cube);

        // The cell's coordinates are exact filters on top of the query's own filters.
        $filters = $r['filters'];
        foreach (array_merge($r['cell']['rows'], $r['cell']['columns']) as $c) {
            $filters[] = ['dimension' => $c['dimension'], 'level' => $c['level'], 'operator' => 'eq', 'values' => [$c['key']], 'origin' => 'user'];
        }

        $measure = $r['measure'];
        $mode = $r['options']['time_aggregation'];
        $components = $catalog->componentsOf($cube, $measure);
        $usesSnapshot = $mode === 'end_of_period' && $this->hasSemiAdditive($cube, $components);

        $dims = array_keys($cdef['dimensions']);
        $date = $sql->dateFactKey($cube);
        [$conditions, $params] = $sql->filterConditions($filters);
        $where = $conditions === [] ? '' : ' WHERE ' . implode(' AND ', $conditions);
        $table = $sql->table($cube);

        if ($usesSnapshot) {
            $cte = "WITH src AS (SELECT f.*, max(f.$date) OVER () AS _maxd FROM $table f " . $sql->joins($cube, array_column($filters, 'dimension')) . "$where) ";
            $from = ' FROM src f ' . $sql->joins($cube, $dims) . " WHERE f.$date = f._maxd";
        } else {
            $cte = '';
            $from = " FROM $table f " . $sql->joins($cube, $dims) . $where;
        }

        // Rows.
        $select = [];
        $columns = $cdef['drill_through']['columns'];
        foreach ($columns as $i => $col) {
            $select[] = $col['expr'] . ' AS c' . $i;
        }
        $order = [];
        if ($r['order_by'] !== null) {
            foreach ($columns as $col) {
                if ($col['key'] === $r['order_by']['key']) {
                    $order[] = $col['expr'] . ' ' . ($r['order_by']['direction'] === 'desc' ? 'DESC' : 'ASC') . ' NULLS LAST';
                }
            }
        }
        foreach ($cdef['drill_through']['order'] as [$expr, $dir]) {
            $order[] = $expr . ' ' . ($dir === 'desc' ? 'DESC' : 'ASC');
        }
        $offset = ($r['page'] - 1) * $r['page_size'];

        $result = $this->engine->readOnly(function () use ($cte, $select, $from, $order, $params, $r, $offset, $components, $cdef, $mode, $date): array {
            $total = (int) ($this->engine->fetch($cte . 'SELECT count(*) AS n' . $from, $params)[0]['n'] ?? 0);
            $rows = $this->engine->fetch(
                $cte . 'SELECT ' . implode(', ', $select) . $from . ' ORDER BY ' . implode(', ', $order)
                . ' LIMIT ' . (int) $r['page_size'] . ' OFFSET ' . (int) $offset,
                $params
            );
            $exprs = [];
            foreach ($components as $c) {
                $def = $cdef['measures'][$c];
                $exprs[] = ($def['kind'] === 'semi_additive' && $mode === 'average_daily')
                    ? '(' . $def['expr'] . ") / NULLIF(COUNT(DISTINCT f.$date), 0) AS m_$c"
                    : $def['expr'] . " AS m_$c";
            }
            $sums = $this->engine->fetch($cte . 'SELECT ' . implode(', ', $exprs) . $from, $params);
            return ['total' => $total, 'rows' => $rows, 'sums' => $sums[0] ?? []];
        });

        // The cell value from the normal pivot query, with the coordinates as filters.
        $cellReq = [
            'action' => 'query', 'cube' => $cube, 'rows' => [], 'columns' => [], 'measures' => [$measure], 'filters' => $filters,
            'order_by' => [], 'limit' => null, 'totals' => ['grand' => true, 'subtotals' => false], 'compare' => null,
            'options' => ['time_aggregation' => $mode], 'scope' => null,
        ];
        $grid = $this->engine->components($cellReq);
        $cellComps = [];
        foreach ($grid->cells as $byCol) {
            foreach ($byCol as $comps) {
                $cellComps = $comps;
            }
        }
        $builder = $this->engine->builder();
        $rowsComps = [];
        foreach ($components as $c) {
            $v = $result['sums']['m_' . $c] ?? null;
            $rowsComps[$c] = $v === null ? null : (float) $v;
        }

        $decimals = (int) $cdef['measures'][$measure]['decimals'];
        $reconciliation = $this->reconcile($measure, $decimals, $builder->value($cube, $cellComps, $measure), $builder->value($cube, $rowsComps, $measure));
        $reconciliation['components'] = [];
        if (($cdef['measures'][$measure]['kind'] ?? '') === 'ratio') {
            foreach ($components as $c) {
                $reconciliation['components'][] = $this->reconcile($c, (int) $cdef['measures'][$c]['decimals'], $cellComps[$c] ?? null, $rowsComps[$c] ?? null);
            }
        }

        return [
            'columns' => array_map(static fn(array $c): array => ['key' => $c['key'], 'label' => $c['label'], 'type' => $c['type']], $columns),
            'rows' => array_map(fn(array $row): array => $this->formatRow($row, $columns), $result['rows']),
            'pagination' => [
                'page' => $r['page'], 'page_size' => $r['page_size'], 'total_rows' => $result['total'],
                'total_pages' => max(1, (int) ceil($result['total'] / $r['page_size'])),
            ],
            'reconciliation' => $reconciliation,
            'meta' => ['as_of' => $grid->asOf, 'warnings' => [], 'elapsed_ms' => (int) round((hrtime(true) - $started) / 1e6)],
        ];
    }

    /** @param list<string> $components */
    private function hasSemiAdditive(string $cube, array $components): bool
    {
        foreach ($components as $c) {
            if (($this->engine->catalog()->measure($cube, $c)['kind'] ?? '') === 'semi_additive') {
                return true;
            }
        }
        return false;
    }

    /** @return array{measure:string, cell_value:int|float|null, rows_total:int|float|null, matches:bool} */
    private function reconcile(string $measure, int $decimals, ?float $cell, ?float $rows): array
    {
        $a = $cell === null ? null : round($cell, $decimals);
        $b = $rows === null ? null : round($rows, $decimals);
        $matches = ($a === null && $b === null)
            || ($a !== null && $b !== null && abs($a - $b) < 0.5 * 10 ** (-$decimals) + 1e-9);
        return [
            'measure' => $measure,
            'cell_value' => $decimals === 0 && $a !== null ? (int) $a : $a,
            'rows_total' => $decimals === 0 && $b !== null ? (int) $b : $b,
            'matches' => $matches,
        ];
    }

    /**
     * @param array<string,mixed> $row
     * @param list<array<string,mixed>> $columns
     * @return list<mixed>
     */
    private function formatRow(array $row, array $columns): array
    {
        $out = [];
        foreach ($columns as $i => $col) {
            $v = $row['c' . $i] ?? null;
            if ($v === null) {
                $out[] = null;
                continue;
            }
            $out[] = match ($col['type']) {
                'date' => (new DateTimeImmutable((string) $v))->format('d M Y'),
                'currency' => round((float) $v, 2),
                'number' => round((float) $v, 3) == (int) round((float) $v, 3) ? (int) round((float) $v, 3) : round((float) $v, 3),
                default => (string) $v,
            };
        }
        return $out;
    }
}
