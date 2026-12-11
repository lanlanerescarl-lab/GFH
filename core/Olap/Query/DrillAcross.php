<?php
declare(strict_types=1);

namespace Olap\Query;

/**
 * Drill-across: each cube is aggregated on its own at the same grain of the dimensions they share, and the results
 * are joined on the member keys here. The facts are never joined to each other, so one fact can never multiply the
 * rows of another. A member present in one cube and absent from the other keeps its row with null (never 0) and is
 * listed in meta.missing.
 *
 * Stretch: derived measures across cubes (inventory turnover = cost of sales / average daily stock value).
 */
final class DrillAcross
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
        $r = $this->engine->validator()->drillAcross($request);
        $catalog = $this->engine->catalog();
        $started = hrtime(true);

        // What each cube must return, including the numerators of derived measures.
        $perCube = $r['measures'];
        foreach ($r['derived'] as $name) {
            $d = $catalog->derivedMeasure($name);
            $nc = $d['numerator']['cube'];
            if (!in_array($d['numerator']['measure'], $perCube[$nc], true)) {
                $perCube[$nc][] = $d['numerator']['measure'];
            }
        }

        $results = [];
        foreach ($perCube as $cube => $measures) {
            $results[$cube] = $this->engine->run($this->queryFor($r, $cube, $measures, $r['options']['time_aggregation']), true);
        }

        // Denominators that need their own aggregation mode (average daily stock) are separate runs.
        $extra = [];
        foreach ($r['derived'] as $name) {
            $d = $catalog->derivedMeasure($name);
            $cube = $d['denominator']['cube'];
            $mode = $d['denominator']['mode'] ?? $r['options']['time_aggregation'];
            $extra[$name] = $this->engine->run($this->queryFor($r, $cube, [$d['denominator']['measure']], $mode), true);
        }

        // Output measures: the requested ones of each cube in order, then the derived ones.
        $outMeasures = [];
        $sources = [];
        foreach ($r['measures'] as $cube => $measures) {
            foreach ($measures as $m) {
                $idx = array_search($m, $results[$cube]['measures'] ? array_column($results[$cube]['measures'], 'key') : [], true);
                $info = $results[$cube]['measures'][$idx];
                $info['key'] = "$cube.$m";
                $info['cube'] = $cube;
                $outMeasures[] = $info;
                $sources[] = ['cube' => $cube, 'index' => (int) $idx, 'derived' => null];
            }
        }
        foreach ($r['derived'] as $name) {
            $d = $catalog->derivedMeasure($name);
            $outMeasures[] = ['key' => $name, 'cube' => null, 'label' => $d['label'], 'format' => $d['format'], 'unit' => '', 'decimals' => (int) $d['decimals'], 'kind' => 'derived'];
            $sources[] = ['cube' => null, 'index' => -1, 'derived' => $name];
        }

        // Union of members of every cube, in sort order.
        $axes = [];
        foreach (['rows', 'columns'] as $axis) {
            $union = [];
            foreach (array_merge($results, $extra) as $res) {
                foreach ($res['axes'][$axis]['members'] as $m) {
                    $union[$this->memberId($m)] ??= $m;
                }
            }
            uasort($union, fn(array $a, array $b): int => $this->engine->builder()->compareMembers($a, $b));
            $axes[$axis] = $union;
        }
        $rowIndex = array_flip(array_keys($axes['rows']));
        $colIndex = array_flip(array_keys($axes['columns']));

        // Cell values per cube keyed by member ids.
        $cellMaps = [];
        foreach ($results as $cube => $res) {
            $cellMaps[$cube] = $this->cellMap($res);
        }
        $extraMaps = [];
        foreach ($extra as $name => $res) {
            $extraMaps[$name] = $this->cellMap($res);
        }

        $cells = [];
        $present = [];
        foreach ($axes['rows'] as $rid => $_) {
            foreach ($axes['columns'] as $cid => $__) {
                $v = [];
                $any = false;
                foreach ($sources as $s) {
                    if ($s['derived'] === null) {
                        $cell = $cellMaps[$s['cube']][$rid][$cid] ?? null;
                        $v[] = $cell === null ? null : $cell['v'][$s['index']];
                        $any = $any || $cell !== null;
                        if ($cell !== null) {
                            $present[$s['cube']][$rid . '#' . $cid] = true;
                        }
                    } else {
                        $v[] = $this->derivedValue($s['derived'], $cellMaps, $extraMaps[$s['derived']] ?? [], $rid, $cid, $results);
                    }
                }
                $derivedHas = false;
                foreach ($sources as $k => $s) {
                    $derivedHas = $derivedHas || ($s['derived'] !== null && $v[$k] !== null);
                }
                if ($any || $derivedHas) {
                    $cells[] = ['r' => $rowIndex[$rid], 'c' => $colIndex[$cid], 'v' => $v];
                }
            }
        }

        // What each cube lacks that another has.
        $missing = [];
        $union = [];
        foreach ($present as $set) {
            $union += $set;
        }
        foreach (array_keys($results) as $cube) {
            foreach (array_keys($union) as $pair) {
                if (!isset($present[$cube][$pair])) {
                    [$rid, $cid] = explode('#', $pair, 2);
                    $missing[] = ['cube' => $cube, 'keys' => array_merge($axes['rows'][$rid]['keys'], $axes['columns'][$cid]['keys'])];
                }
            }
        }

        $warnings = [];
        $truncated = false;
        $asOf = null;
        $costPct = null;
        $dbRows = 0;
        foreach (array_merge($results, $extra) as $res) {
            foreach ($res['meta']['warnings'] as $w) {
                $warnings[$w['code'] . '|' . $w['message']] = $w;
            }
            $truncated = $truncated || $res['meta']['truncated'];
            $dbRows += $res['meta']['row_count'];
            $costPct ??= $res['meta']['cost_complete_pct'];
            if ($res['meta']['as_of'] !== null && ($asOf === null || $res['meta']['as_of'] < $asOf)) {
                $asOf = $res['meta']['as_of'];
            }
        }

        $strip = static function (array $members): array {
            return array_values(array_map(static function (array $m): array {
                unset($m['sorts'], $m['prefix']);
                return $m;
            }, $members));
        };
        $alignment = [];
        foreach ($results as $cube => $res) {
            $alignment[] = ['cube' => $cube, 'members' => count($res['cells'])];
        }

        return [
            'cubes' => array_keys($r['measures']),
            'axes' => [
                'rows' => ['levels' => $results[array_key_first($results)]['axes']['rows']['levels'], 'members' => $strip($axes['rows'])],
                'columns' => ['levels' => $results[array_key_first($results)]['axes']['columns']['levels'], 'members' => $strip($axes['columns'])],
            ],
            'measures' => $outMeasures,
            'cells' => $cells,
            'meta' => [
                'as_of' => $asOf, 'row_count' => $dbRows, 'cell_count' => count($cells), 'truncated' => $truncated,
                'cost_complete_pct' => $costPct, 'warnings' => array_values($warnings),
                'elapsed_ms' => (int) round((hrtime(true) - $started) / 1e6), 'sources' => null,
                'alignment' => $alignment, 'missing' => $missing,
            ],
        ];
    }

    /**
     * @param array<string,mixed> $r
     * @param list<string> $measures
     * @return array<string,mixed> a normalized query request for one cube
     */
    private function queryFor(array $r, string $cube, array $measures, string $mode): array
    {
        return [
            'action' => 'query', 'cube' => $cube, 'rows' => $r['rows'], 'columns' => $r['columns'], 'measures' => $measures,
            'filters' => $r['filters'], 'order_by' => [], 'limit' => null, 'totals' => $r['totals'], 'compare' => null,
            'options' => ['time_aggregation' => $mode], 'scope' => null,
        ];
    }

    /** @param array<string,mixed> $member */
    private function memberId(array $member): string
    {
        return $member['kind'] . '|' . json_encode($member['keys'], JSON_UNESCAPED_UNICODE);
    }

    /**
     * Cells of one result keyed by row member id, then column member id.
     *
     * @param array<string,mixed> $res
     * @return array<string,array<string,array<string,mixed>>>
     */
    private function cellMap(array $res): array
    {
        $rows = array_map(fn(array $m): string => $this->memberId($m), $res['axes']['rows']['members']);
        $cols = array_map(fn(array $m): string => $this->memberId($m), $res['axes']['columns']['members']);
        $map = [];
        foreach ($res['cells'] as $cell) {
            $map[$rows[$cell['r']]][$cols[$cell['c']]] = $cell;
        }
        return $map;
    }

    /**
     * @param array<string,array<string,array<string,array<string,mixed>>>> $cellMaps
     * @param array<string,array<string,array<string,mixed>>> $extraMap
     * @param array<string,array<string,mixed>> $results
     */
    private function derivedValue(string $name, array $cellMaps, array $extraMap, string $rid, string $cid, array $results): ?float
    {
        $d = $this->engine->catalog()->derivedMeasure($name);
        $numCube = $d['numerator']['cube'];
        $numKeys = array_column($results[$numCube]['measures'], 'key');
        $idx = array_search($d['numerator']['measure'], $numKeys, true);
        $num = $cellMaps[$numCube][$rid][$cid]['raw'][$idx] ?? null;
        $den = $extraMap[$rid][$cid]['raw'][0] ?? null;
        if ($num === null || $den === null || (float) $den == 0.0) {
            return null;
        }
        return round($num / $den * (float) $d['scale'], (int) $d['decimals']);
    }
}
