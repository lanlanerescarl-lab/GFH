<?php
declare(strict_types=1);

namespace Olap\Query;

use Olap\Catalog\Catalog;

/**
 * Shapes a ComponentGrid into the response of docs/olap/contract.md. This is where measure rules are applied:
 * additive and distinct components are used as they are, and ratios are calculated HERE, from the components of the
 * cell being shown (including totals and merged results), and never averaged.
 */
final class ResultBuilder
{
    public function __construct(private Catalog $catalog, private Settings $settings)
    {
    }

    /**
     * @param array<string,mixed> $req normalized query request
     * @param bool $internal when true, members also carry their sort values (used to line cubes up in drill-across)
     * @return array<string,mixed>
     */
    public function build(array $req, ComponentGrid $grid, ?ComponentGrid $prev = null, bool $internal = false): array
    {
        $cube = $req['cube'];
        $nr = count($req['rows']);
        $nc = count($req['columns']);
        $measures = $req['measures'];
        $totals = $req['totals'];

        $rowMembers = $this->visible($grid->rowMembers, $this->visiblePrefixes($nr, $totals));
        $colMembers = $this->visible($grid->colMembers, $this->visiblePrefixes($nc, $totals));
        uasort($rowMembers, fn(array $a, array $b): int => $this->compareMembers($a, $b));
        uasort($colMembers, fn(array $a, array $b): int => $this->compareMembers($a, $b));

        // The column that holds each row's total across columns (also the only column when there are none).
        $rowTotalCid = $this->totalId($grid->colMembers);

        // Order the detail rows by a measure, or reverse the label order, then keep the top N.
        $order = $req['order_by'][0] ?? null;
        if ($order !== null && $nr === 1) {
            $detail = array_filter($rowMembers, static fn(array $m): bool => $m['prefix'] === 1);
            $others = array_diff_key($rowMembers, $detail);
            if ($order['by'] === 'measure') {
                $values = [];
                foreach ($detail as $rid => $_) {
                    $values[$rid] = $rowTotalCid === null ? null : $this->value($cube, $grid->cells[$rid][$rowTotalCid] ?? [], $order['key']);
                }
                uksort($detail, static function (string $a, string $b) use ($values, $order): int {
                    $x = $values[$a];
                    $y = $values[$b];
                    if ($x === null || $y === null) {
                        return $x === null && $y === null ? 0 : ($x === null ? 1 : -1);
                    }
                    return $order['direction'] === 'desc' ? $y <=> $x : $x <=> $y;
                });
            } elseif ($order['direction'] === 'desc') {
                $detail = array_reverse($detail, true);
            }
            $rowMembers = $detail + $others;
        }
        if ($req['limit'] !== null && $nr === 1) {
            $keep = 0;
            foreach ($rowMembers as $rid => $m) {
                if ($m['prefix'] === 1 && ++$keep > $req['limit']) {
                    unset($rowMembers[$rid]);
                }
            }
        }

        // Cell limit: drop detail rows from the end until the populated cells fit.
        $truncated = $grid->cutByDatabaseLimit;
        $max = $this->settings->get('max_cells');
        $perRow = [];
        $count = 0;
        foreach ($rowMembers as $rid => $_) {
            $n = 0;
            foreach ($colMembers as $cid => $__) {
                if (isset($grid->cells[$rid][$cid])) {
                    $n++;
                }
            }
            $perRow[$rid] = $n;
            $count += $n;
        }
        if ($count > $max) {
            $truncated = true;
            foreach (array_reverse(array_keys($rowMembers)) as $rid) {
                if ($count <= $max) {
                    break;
                }
                if ($rowMembers[$rid]['prefix'] === $nr && $nr > 0) {
                    $count -= $perRow[$rid];
                    unset($rowMembers[$rid]);
                }
            }
        }

        // Indexes and axes.
        $rowIndex = array_flip(array_keys($rowMembers));
        $colIndex = array_flip(array_keys($colMembers));

        $outMeasures = [];
        foreach ($measures as $name) {
            $outMeasures[] = $this->measureInfo($cube, $name, $name, $this->catalog->measure($cube, $name)['label']);
        }
        $compare = $req['compare'];
        if ($compare !== null) {
            $suffix = $compare['mode'] === 'previous_year' ? 'previous year' : 'previous period';
            foreach ($measures as $name) {
                $label = $this->catalog->measure($cube, $name)['label'];
                $outMeasures[] = $this->measureInfo($cube, $name, $name . '@prev', "$label ($suffix)");
                $outMeasures[] = ['key' => $name . '@delta_pct', 'label' => "$label change %", 'format' => 'percent', 'unit' => '%', 'decimals' => 2, 'kind' => 'ratio'];
            }
        }

        $cells = [];
        foreach ($rowMembers as $rid => $_) {
            foreach ($colMembers as $cid => $__) {
                if (!isset($grid->cells[$rid][$cid])) {
                    continue;
                }
                $comps = $grid->cells[$rid][$cid];
                $prevComps = $prev?->cells[$rid][$cid] ?? [];
                $v = [];
                $raw = [];
                foreach ($measures as $name) {
                    $raw[] = $this->value($cube, $comps, $name);
                    $v[] = $this->rounded($cube, $name, end($raw));
                }
                if ($compare !== null) {
                    foreach ($measures as $name) {
                        $cur = $this->value($cube, $comps, $name);
                        $old = $prev === null ? null : $this->value($cube, $prevComps, $name);
                        $v[] = $this->rounded($cube, $name, $old);
                        $v[] = ($cur === null || $old === null || $old == 0.0) ? null : round(($cur - $old) / abs($old) * 100, 2);
                    }
                }
                $cell = ['r' => $rowIndex[$rid], 'c' => $colIndex[$cid], 'v' => $v];
                if ($internal) {
                    $cell['raw'] = $raw;
                }
                $cells[] = $cell;
            }
        }

        $costPct = $this->costComplete($cube, $grid);
        return [
            'cube' => $cube,
            'axes' => [
                'rows' => ['levels' => $this->levelInfo($req['rows']), 'members' => $this->members($rowMembers, $nr, $internal)],
                'columns' => ['levels' => $this->levelInfo($req['columns']), 'members' => $this->members($colMembers, $nc, $internal)],
            ],
            'measures' => $outMeasures,
            'cells' => $cells,
            'meta' => [
                'as_of' => $grid->asOf,
                'row_count' => $grid->dbRows,
                'cell_count' => count($cells),
                'truncated' => $truncated,
                'cost_complete_pct' => $costPct,
                'warnings' => $this->warnings($grid, $truncated, $max, $costPct),
                'elapsed_ms' => $grid->elapsedMs,
                'sources' => null,
            ],
        ];
    }

    /** The value of one measure for one cell, from its components. Ratios are never averaged. */
    public function value(string $cube, array $components, string $measure): ?float
    {
        $m = $this->catalog->measure($cube, $measure);
        if (($m['kind'] ?? '') === 'ratio') {
            $num = $components[$m['numerator']] ?? null;
            $den = $components[$m['denominator']] ?? null;
            if ($num === null || $den === null || (float) $den == 0.0) {
                return null;
            }
            return $num / $den * (float) $m['scale'];
        }
        return $components[$measure] ?? null;
    }

    private function rounded(string $cube, string $measure, ?float $v): int|float|null
    {
        if ($v === null) {
            return null;
        }
        $decimals = (int) $this->catalog->measure($cube, $measure)['decimals'];
        $r = round($v, $decimals);
        return $decimals === 0 ? (int) $r : $r;
    }

    /** @return array<string,mixed> */
    private function measureInfo(string $cube, string $measure, string $key, string $label): array
    {
        $m = $this->catalog->measure($cube, $measure);
        return [
            'key' => $key, 'label' => $label, 'format' => $m['format'],
            'unit' => match ($m['format']) { 'currency' => 'PHP', 'percent' => '%', default => '' },
            'decimals' => (int) $m['decimals'], 'kind' => $m['kind'],
        ];
    }

    /**
     * @param list<array{dimension:string, level:string}> $axis
     * @return list<array<string,string>>
     */
    private function levelInfo(array $axis): array
    {
        $out = [];
        foreach ($axis as $a) {
            $out[] = ['dimension' => $a['dimension'], 'level' => $a['level'], 'label' => $this->catalog->level($a['dimension'], $a['level'])['label']];
        }
        return $out;
    }

    /**
     * @param array<string,array<string,mixed>> $members
     * @return list<array<string,mixed>>
     */
    private function members(array $members, int $n, bool $internal): array
    {
        $out = [];
        foreach ($members as $m) {
            $prefix = $m['prefix'];
            if ($n === 0) {
                $row = ['kind' => 'all', 'keys' => [], 'labels' => ['All']];
            } elseif ($prefix === $n) {
                $row = ['kind' => 'member', 'keys' => $m['keys'], 'labels' => $m['labels']];
            } else {
                $keys = array_pad($m['keys'], $n, null);
                $labels = $m['labels'];
                for ($i = $prefix; $i < $n; $i++) {
                    $labels[] = $i === $prefix ? ($prefix === 0 ? 'Total' : 'Subtotal') : '';
                }
                $row = ['kind' => $prefix === 0 ? 'total' : 'subtotal', 'keys' => $keys, 'labels' => $labels];
            }
            if ($internal) {
                $row['sorts'] = $m['sorts'];
                $row['prefix'] = $prefix;
            }
            $out[] = $row;
        }
        return $out;
    }

    /** @return list<int> */
    private function visiblePrefixes(int $n, array $totals): array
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

    /**
     * @param array<string,array<string,mixed>> $members
     * @param list<int> $prefixes
     * @return array<string,array<string,mixed>>
     */
    private function visible(array $members, array $prefixes): array
    {
        return array_filter($members, static fn(array $m): bool => in_array($m['prefix'], $prefixes, true));
    }

    /** @param array<string,array<string,mixed>> $members */
    private function totalId(array $members): ?string
    {
        foreach ($members as $id => $m) {
            if ($m['prefix'] === 0) {
                return (string) $id;
            }
        }
        return null;
    }

    /** Children before their subtotal, the total last, members in the order of their sort values. */
    public function compareMembers(array $a, array $b): int
    {
        $n = min(count($a['sorts']), count($b['sorts']));
        for ($i = 0; $i < $n; $i++) {
            $c = self::compareValues($a['sorts'][$i], $b['sorts'][$i]);
            if ($c !== 0) {
                return $c;
            }
        }
        return count($b['sorts']) <=> count($a['sorts']);
    }

    public static function compareValues(mixed $x, mixed $y): int
    {
        if ($x === null || $y === null) {
            return $x === null && $y === null ? 0 : ($x === null ? 1 : -1);
        }
        if (is_numeric($x) && is_numeric($y)) {
            return (float) $x <=> (float) $y;
        }
        return strcmp((string) $x, (string) $y);
    }

    private function costComplete(string $cube, ComponentGrid $grid): ?float
    {
        $cc = $this->catalog->cube($cube)['cost_completeness'] ?? null;
        if (empty($cc)) {
            return null;
        }
        $rid = $this->totalId($grid->rowMembers);
        $cid = $this->totalId($grid->colMembers);
        if ($rid === null || $cid === null) {
            return null;
        }
        $comps = $grid->cells[$rid][$cid] ?? [];
        $num = $comps[$cc['numerator']] ?? null;
        $den = $comps[$cc['denominator']] ?? null;
        if ($den === null || (float) $den == 0.0) {
            return null;
        }
        return round(($num ?? 0.0) / $den * 100, 2);
    }

    /**
     * @return list<array{code:string, message:string}>
     */
    private function warnings(ComponentGrid $grid, bool $truncated, int $max, ?float $costPct): array
    {
        $out = $grid->warnings;
        $threshold = $this->settings->get('cost_warning_below_pct');
        if ($costPct !== null && $costPct < $threshold) {
            $out[] = ['code' => 'cost_incomplete', 'message' => 'Only ' . number_format($costPct, 2) . '% of net sales have a cost. Gross profit and margin cover those sales only.'];
        }
        if ($truncated) {
            $out[] = ['code' => 'truncated', 'message' => 'Showing the first ' . number_format($max) . ' cells. Add a filter or use fewer levels.'];
        }
        return $out;
    }
}
