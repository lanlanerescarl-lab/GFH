<?php
declare(strict_types=1);

namespace Olap\Multi;

use DateTimeImmutable;
use Olap\Catalog\Catalog;
use Olap\Query\ComponentGrid;
use Olap\Query\MembersService;
use Olap\Query\OlapException;
use Olap\Query\QueryEngine;
use Olap\Query\RequestValidator;
use Olap\Query\ResultBuilder;
use Olap\Query\Settings;
use Throwable;

/**
 * Super Admin's queries across organizations. The same request runs against each organization through the host's
 * ConnectionProvider (read-only), each organization returns additive COMPONENTS, and PHP merges them and calculates
 * the ratios afterwards. Averaging the organizations' own margins would be wrong, so it never happens.
 *
 *   - Only conformed levels may be used (Time, Time of day, Location, Channel, Payment method, Product down to
 *     Department, Customer segment). Anything else is refused with a message that says what to use instead.
 *   - An organization that cannot be reached, or takes too long, is reported as unavailable; the others still show.
 *   - An organization whose last refresh is older than the stale limit is shown, marked stale.
 *   - Levels whose keys differ between organizations (Department, Branch) are matched by their label: the member key
 *     in the result is the label, and a filter on such a level is translated to each organization's own keys.
 */
final class MultiOrgService
{
    public function __construct(
        private ConnectionProvider $provider,
        private Catalog $catalog,
        private Settings $settings = new Settings(),
    ) {
    }

    /**
     * @param array<string,mixed> $request a query request with scope.organizations
     * @return array<string,mixed> the data part of the response, with meta.sources
     */
    public function query(array $request): array
    {
        $req = (new RequestValidator($this->catalog, $this->settings))->inGroupMode()->query($request);
        if ($req['scope'] === null) {
            throw new OlapException('validation_failed', 'Choose the organizations to include.', ['scope.organizations' => 'The organizations are required for a group query.']);
        }
        $this->checkConformed($req);
        $orgs = $this->resolveOrganizations($req['scope']['organizations']);

        $req['scope'] = null;
        $nr = count($req['rows']);
        $nc = count($req['columns']);
        $builder = new ResultBuilder($this->catalog, $this->settings);

        $results = [];
        foreach ($orgs as $slug => $name) {
            $results[$slug] = $this->runOrganization($slug, $name, $req);
        }
        $available = array_filter($results, static fn(array $r): bool => $r['grid'] !== null);
        if ($available === []) {
            throw new OlapException('all_sources_unavailable', 'No organization could be reached. Try again in a moment.');
        }

        $rowFlags = $this->labelKeyFlags($req['rows']);
        $colFlags = $this->labelKeyFlags($req['columns']);
        $grid = $this->merge(array_column($available, 'grid'), $nr, $nc, $rowFlags, $colFlags);
        $prevGrids = array_filter(array_column($available, 'prev'));
        $prev = $req['compare'] !== null ? $this->merge($prevGrids, $nr, $nc, $rowFlags, $colFlags) : null;

        $asOf = null;
        foreach ($available as $r) {
            if ($r['as_of'] !== null && ($asOf === null || $r['as_of'] < $asOf)) {
                $asOf = $r['as_of'];
            }
        }
        $grid->asOf = $asOf;

        $data = $builder->build($req, $grid, $prev, false);
        $data['meta']['as_of'] = $asOf;
        $data['meta']['elapsed_ms'] = (int) array_sum(array_column($results, 'elapsed_ms'));
        $data['meta']['sources'] = array_values(array_map(static fn(array $r): array => [
            'org' => $r['org'], 'name' => $r['name'], 'status' => $r['status'], 'as_of' => $r['as_of'],
            'elapsed_ms' => $r['elapsed_ms'], 'message' => $r['message'],
        ], $results));
        foreach ($results as $r) {
            if ($r['status'] === 'unavailable') {
                $data['meta']['warnings'][] = ['code' => 'partial_result', 'message' => $r['name'] . ' is unavailable. Totals cover the other organizations only.'];
            } elseif ($r['status'] === 'stale') {
                $data['meta']['warnings'][] = ['code' => 'stale_source', 'message' => $r['as_of'] === null
                    ? $r['name'] . ' has never been refreshed.'
                    : $r['name'] . ' data is from ' . (new DateTimeImmutable($r['as_of']))->format('d M Y, h:i A') . '.'];
            }
        }
        return $data;
    }

    /**
     * Members of one conformed level across organizations, matched by label.
     *
     * @param array<string,mixed> $request a members request with scope.organizations
     * @return array<string,mixed>
     */
    public function members(array $request): array
    {
        $validator = new RequestValidator($this->catalog, $this->settings);
        $scope = $request['scope'] ?? null;
        unset($request['scope']);
        $r = $validator->members($request);
        if (!is_array($scope) || empty($scope['organizations']) || !is_array($scope['organizations'])) {
            throw new OlapException('validation_failed', 'Choose the organizations to include.', ['scope.organizations' => 'The organizations are required for a group query.']);
        }
        $this->checkConformed(['cube' => $r['cube'], 'rows' => [['dimension' => $r['dimension'], 'level' => $r['level']]], 'columns' => [], 'filters' => []]);
        $orgs = $this->resolveOrganizations(array_values($scope['organizations']));
        $labelKey = ($this->catalog->level($r['dimension'], $r['level'])['group_key'] ?? '') === 'label';

        $merged = [];
        $sources = [];
        foreach ($orgs as $slug => $name) {
            try {
                $engine = $this->engineFor($slug);
                $res = (new MembersService($engine))->members([
                    'cube' => $r['cube'], 'dimension' => $r['dimension'], 'level' => $r['level'], 'search' => $r['search'],
                    'limit' => max($this->settings->get('member_search_limit'), 1000), 'offset' => 0,
                ]);
                foreach ($res['members'] as $m) {
                    $key = $labelKey ? $m['label'] : $m['key'];
                    $merged[$key] ??= ['key' => $key, 'label' => $m['label']];
                }
                $sources[] = ['org' => $slug, 'name' => $name, 'status' => 'available'];
            } catch (Throwable) {
                $sources[] = ['org' => $slug, 'name' => $name, 'status' => 'unavailable'];
            }
        }
        if (array_filter($sources, static fn(array $s): bool => $s['status'] === 'available') === []) {
            throw new OlapException('all_sources_unavailable', 'No organization could be reached. Try again in a moment.');
        }
        $members = array_values($merged);
        usort($members, static fn(array $a, array $b): int => strnatcasecmp($a['label'], $b['label']));
        return [
            'dimension' => $r['dimension'], 'level' => $r['level'],
            'members' => array_slice($members, $r['offset'], $r['limit']),
            'total' => count($members), 'sources' => $sources,
        ];
    }

    /**
     * The as-of time and state of each organization, without running a query.
     *
     * @param list<string> $slugs
     * @return list<array{org:string, name:string, status:string, as_of:?string, message:?string}>
     */
    public function status(array $slugs): array
    {
        self::clearCache();
        $out = [];
        foreach ($this->resolveOrganizations($slugs) as $slug => $name) {
            try {
                $engine = $this->engineFor($slug);
                $asOf = $engine->readOnly(fn(): ?string => $engine->asOf());
                $status = $this->statusFor($asOf);
                $out[] = ['org' => $slug, 'name' => $name, 'status' => $status, 'as_of' => $asOf,
                    'message' => $status === 'stale' && $asOf === null ? 'The warehouse has not been refreshed yet.' : null];
            } catch (Throwable) {
                $out[] = ['org' => $slug, 'name' => $name, 'status' => 'unavailable', 'as_of' => null, 'message' => 'The database could not be reached.'];
            }
        }
        return $out;
    }

    /** The organizations the host's provider offers. @return list<array{slug:string, name:string}> */
    public function organizations(): array
    {
        return $this->provider->organizations();
    }

    // ------------------------------------------------------------------ conformed dimensions

    /**
     * Refuses a level that is not the same in every organization, with a message that says what to use instead.
     *
     * @param array<string,mixed> $req
     */
    private function checkConformed(array $req): void
    {
        if (!$this->catalog->isGroupCube($req['cube'])) {
            throw new OlapException(
                'not_conformed',
                'The ' . $this->catalog->cube($req['cube'])['label'] . ' cube exists in some organizations only, so it cannot be used across organizations. Open one organization to use it.',
                ['cube' => 'This cube is not available across organizations.']
            );
        }
        $fields = [];
        $first = null;
        $check = function (string $path, array $item) use (&$fields, &$first): void {
            if ($this->catalog->isConformed($item['dimension'], $item['level'])) {
                return;
            }
            $message = $this->notConformedMessage($item['dimension'], $item['level']);
            $fields[$path] = $message;
            $first ??= $message;
        };
        foreach ($req['rows'] as $i => $it) {
            $check("rows[$i].level", $it);
        }
        foreach ($req['columns'] as $i => $it) {
            $check("columns[$i].level", $it);
        }
        foreach ($req['filters'] as $i => $it) {
            $check("filters[$i].level", $it);
        }
        if ($fields !== []) {
            throw new OlapException('not_conformed', (string) $first, $fields);
        }
    }

    private function notConformedMessage(string $dimension, string $level): string
    {
        $dim = $this->catalog->dimension($dimension);
        $label = $dim['levels'][$level]['label'];
        $alternatives = [];
        foreach ($dim['hierarchies'] as $levels) {
            if (!in_array($level, $levels, true)) {
                continue;
            }
            $at = (int) array_search($level, $levels, true);
            foreach ($levels as $i => $l) {
                if (!empty($dim['levels'][$l]['conformed'])) {
                    $alternatives[abs($i - $at) * 10 + ($i < $at ? 0 : 1)] = $dim['levels'][$l]['label'];
                }
            }
        }
        ksort($alternatives);
        $alternatives = array_values(array_unique($alternatives));
        if ($alternatives === []) {
            foreach ($dim['levels'] as $l) {
                if (!empty($l['conformed'])) {
                    $alternatives[] = $l['label'];
                }
            }
        }
        if ($alternatives === []) {
            return $dim['label'] . ' is not the same in every organization, so it cannot be used across organizations. Open one organization to see it.';
        }
        $use = count($alternatives) === 1 ? $alternatives[0] : implode(', ', array_slice($alternatives, 0, -1)) . ' or ' . end($alternatives);
        return "$label is not the same in every organization, so it cannot be used across organizations. Use $use, or open one organization to see " . strtolower($label) . ' detail.';
    }

    // ------------------------------------------------------------------ organizations

    /**
     * @param list<string> $slugs
     * @return array<string,string> slug => name, in the order requested
     */
    private function resolveOrganizations(array $slugs): array
    {
        $known = [];
        foreach ($this->provider->organizations() as $o) {
            $known[$o['slug']] = $o['name'];
        }
        $out = [];
        foreach ($slugs as $i => $slug) {
            if (!is_string($slug) || !isset($known[$slug])) {
                $shown = is_string($slug) && preg_match('/^[a-z][a-z0-9_-]{0,39}$/', $slug) ? $slug : '(not a valid key)';
                throw new OlapException('validation_failed', "Unknown organization '$shown'.", ["scope.organizations[$i]" => 'This organization is not available to you.']);
            }
            $out[$slug] = $known[$slug];
        }
        return $out;
    }

    private function engineFor(string $slug): QueryEngine
    {
        $pdo = $this->provider->connect($slug);
        return new QueryEngine($pdo, $this->catalog, $this->settings->with(['statement_timeout_ms' => $this->settings->get('group_org_timeout_ms')]));
    }

    /**
     * Runs the request against one organization. Any failure makes that organization unavailable.
     *
     * @param array<string,mixed> $req
     * @return array{org:string, name:string, status:string, as_of:?string, elapsed_ms:?int, message:?string, grid:?ComponentGrid, prev:?ComponentGrid}
     */
    private function runOrganization(string $slug, string $name, array $req): array
    {
        $started = hrtime(true);
        $base = ['org' => $slug, 'name' => $name, 'as_of' => null, 'elapsed_ms' => null, 'grid' => null, 'prev' => null];
        $cacheKey = $slug . ':' . md5(json_encode($req) ?: '');
        if (PHP_SAPI !== 'cli') {
            $cached = self::readOrgCache($cacheKey);
            if ($cached !== null) {
                $cached['elapsed_ms'] = 1;
                return $cached;
            }
        }
        try {
            $engine = $this->engineFor($slug);
            $orgReq = $this->translateFilters($req, $engine);
            if ($orgReq === null) {
                $grid = new ComponentGrid(count($req['rows']), count($req['columns']));
                $grid->asOf = $engine->readOnly(fn(): ?string => $engine->asOf());
                $prev = null;
            } else {
                [$grid, $prev] = $engine->componentsWithPrevious($orgReq);
            }
            $elapsed = (int) round((hrtime(true) - $started) / 1e6);
            $status = $this->statusFor($grid->asOf);
            $result = [
                'status' => $status, 'as_of' => $grid->asOf, 'elapsed_ms' => $elapsed,
                'message' => $status === 'stale' && $grid->asOf === null ? 'The warehouse has not been refreshed yet.' : null,
                'grid' => $grid, 'prev' => $prev,
            ] + $base;
            if (PHP_SAPI !== 'cli') {
                self::writeOrgCache($cacheKey, $result);
            }
            return $result;
        } catch (OlapException $e) {
            $message = $e->errorCode === 'timeout' ? 'The query took too long.' : 'The database could not be reached.';
        } catch (Throwable) {
            $message = 'The database could not be reached.';
        }
        return ['status' => 'unavailable', 'message' => $message, 'elapsed_ms' => (int) round((hrtime(true) - $started) / 1e6)] + $base;
    }

    private function statusFor(?string $asOf): string
    {
        if ($asOf === null) {
            return 'stale';
        }
        $age = (new DateTimeImmutable('now'))->getTimestamp() - (new DateTimeImmutable($asOf))->getTimestamp();
        return $age > $this->settings->get('stale_after_hours') * 3600 ? 'stale' : 'available';
    }

    /**
     * Filters on a level matched by label (Department, Branch) carry labels; each organization has its own keys.
     * Returns null when a filter matches nothing in this organization (so it has no rows to add).
     *
     * @param array<string,mixed> $req
     * @return array<string,mixed>|null
     */
    private function translateFilters(array $req, QueryEngine $engine): ?array
    {
        $sql = $engine->sqlBuilder();
        foreach ($req['filters'] as $i => $f) {
            if (($this->catalog->level($f['dimension'], $f['level'])['group_key'] ?? '') !== 'label') {
                continue;
            }
            $params = [];
            $names = [];
            foreach ($f['values'] as $n => $label) {
                $params[":l$n"] = $label;
                $names[] = ":l$n";
            }
            $rows = $engine->readOnly(fn(): array => $engine->fetch(
                'SELECT DISTINCT ' . $sql->keyExpr($f['dimension'], $f['level']) . ' AS k FROM ' . $sql->dimensionFrom($f['dimension'])
                . ' WHERE CAST(' . $sql->labelExpr($f['dimension'], $f['level']) . ' AS text) IN (' . implode(', ', $names) . ')',
                $params
            ));
            if ($rows === []) {
                return null;
            }
            $req['filters'][$i]['operator'] = 'in';
            $req['filters'][$i]['values'] = array_map(static fn(array $r): string => (string) $r['k'], $rows);
        }
        return $req;
    }

    // ------------------------------------------------------------------ merging

    /**
     * @param list<array<string,mixed>> $items
     * @return list<bool>
     */
    private function labelKeyFlags(array $items): array
    {
        return array_map(fn(array $it): bool => ($this->catalog->level($it['dimension'], $it['level'])['group_key'] ?? '') === 'label', $items);
    }

    /**
     * Adds up the components of the organizations, cell by cell. Sums, counts of orders and end-of-period stock values
     * are all additive across organizations: each order and each stock row belongs to exactly one of them.
     *
     * @param list<ComponentGrid> $grids
     * @param list<bool> $rowFlags
     * @param list<bool> $colFlags
     */
    private function merge(array $grids, int $nr, int $nc, array $rowFlags, array $colFlags): ComponentGrid
    {
        $out = new ComponentGrid($nr, $nc);
        foreach ($grids as $g) {
            $rowMap = $this->mergeMembers($g->rowMembers, $out->rowMembers, $rowFlags);
            $colMap = $this->mergeMembers($g->colMembers, $out->colMembers, $colFlags);
            foreach ($g->cells as $rid => $byCol) {
                foreach ($byCol as $cid => $comps) {
                    foreach ($comps as $name => $value) {
                        $current = $out->cells[$rowMap[$rid]][$colMap[$cid]][$name] ?? null;
                        $out->cells[$rowMap[$rid]][$colMap[$cid]][$name] = ($current === null && $value === null) ? null : ($current ?? 0.0) + ($value ?? 0.0);
                    }
                }
            }
            $out->dbRows += $g->dbRows;
            $out->cutByDatabaseLimit = $out->cutByDatabaseLimit || $g->cutByDatabaseLimit;
            foreach ($g->warnings as $w) {
                $out->warnings[$w['code'] . '|' . $w['message']] = $w;
            }
        }
        $out->warnings = array_values($out->warnings);
        return $out;
    }

    /**
     * @param array<string,array<string,mixed>> $members
     * @param array<string,array<string,mixed>> $target
     * @param list<bool> $flags
     * @return array<string,string> member id in the source => member id in the merged grid
     */
    private function mergeMembers(array $members, array &$target, array $flags): array
    {
        $map = [];
        foreach ($members as $id => $m) {
            $keys = [];
            foreach ($m['keys'] as $i => $key) {
                $keys[] = ($flags[$i] ?? false) ? (string) ($m['labels'][$i] ?? $key) : (string) $key;
            }
            $mid = ComponentGrid::memberId($m['prefix'], $keys);
            if (!isset($target[$mid])) {
                $target[$mid] = ['keys' => $keys] + $m;
            }
            $map[$id] = $mid;
        }
        return $map;
    }

    public static function clearCache(): void
    {
        foreach ([sys_get_temp_dir() . '/gfh-olap-cache', sys_get_temp_dir() . '/gfh-contract-cache'] as $dir) {
            if (!is_dir($dir)) {
                continue;
            }
            foreach (glob($dir . '/*.cache') ?: [] as $file) {
                @unlink($file);
            }
        }
    }

    /** @return array{org:string, name:string, status:string, as_of:?string, elapsed_ms:?int, message:?string, grid:?ComponentGrid, prev:?ComponentGrid}|null */
    private static function readOrgCache(string $key): ?array
    {
        $file = sys_get_temp_dir() . '/gfh-olap-cache/' . md5($key) . '.cache';
        if (!is_file($file) || (time() - (int) @filemtime($file)) >= 60) {
            return null;
        }
        $raw = @file_get_contents($file);
        if (!is_string($raw) || $raw === '') {
            return null;
        }
        $val = @unserialize($raw, ['allowed_classes' => [ComponentGrid::class]]);
        return is_array($val) && ($val['grid'] ?? null) instanceof ComponentGrid ? $val : null;
    }

    /** @param array<string, mixed> $result */
    private static function writeOrgCache(string $key, array $result): void
    {
        $dir = sys_get_temp_dir() . '/gfh-olap-cache';
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        @file_put_contents($dir . '/' . md5($key) . '.cache', serialize($result), LOCK_EX);
    }
}
