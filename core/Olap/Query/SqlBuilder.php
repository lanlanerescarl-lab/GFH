<?php
declare(strict_types=1);

namespace Olap\Query;

use Olap\Catalog\Catalog;

/**
 * Writes SQL from catalog entries only. Every identifier comes from the catalog; every user value is a bound
 * parameter. Subtotals and totals use GROUPING SETS, ROLLUP and CUBE, and GROUPING() tells the shaper which levels of
 * a result row were summed away.
 */
final class SqlBuilder
{
    public function __construct(private Catalog $catalog)
    {
    }

    public function table(string $cube): string
    {
        return $this->catalog->schema() . '.' . $this->catalog->cube($cube)['table'];
    }

    public function dimAlias(string $dimension): string
    {
        return (string) $this->catalog->dimension($dimension)['alias'];
    }

    /** A level column: "column" of the dimension table, or "alias.column" of an extension join (px_...). */
    private function column(string $dimension, string $column): string
    {
        return str_contains($column, '.') ? $column : $this->dimAlias($dimension) . '.' . $column;
    }

    public function keyExpr(string $dimension, string $level): string
    {
        return $this->column($dimension, $this->catalog->level($dimension, $level)['key']);
    }

    public function labelExpr(string $dimension, string $level): string
    {
        return $this->column($dimension, $this->catalog->level($dimension, $level)['label_column']);
    }

    public function sortExpr(string $dimension, string $level): string
    {
        return $this->column($dimension, $this->catalog->level($dimension, $level)['sort']);
    }

    /**
     * A dimension table with the joins its extensions added (the Storage zone of F&B, for example), for queries
     * that read a dimension on its own.
     */
    public function dimensionFrom(string $dimension): string
    {
        $d = $this->catalog->dimension($dimension);
        return $this->catalog->schema() . ".{$d['table']} {$d['alias']}" . $this->extensionJoins($dimension);
    }

    private function extensionJoins(string $dimension): string
    {
        $d = $this->catalog->dimension($dimension);
        $out = '';
        foreach ($d['joins'] ?? [] as $j) {
            $on = preg_replace('/\bd\./', $d['alias'] . '.', (string) $j['on']);
            $out .= sprintf(' LEFT JOIN %s.%s %s ON %s', $this->catalog->schema(), $j['table'], $j['alias'], $on);
        }
        return $out;
    }

    public function dateFactKey(string $cube): string
    {
        $dim = $this->catalog->dateDimension($cube);
        return (string) $this->catalog->cube($cube)['dimensions'][$dim]['fact_key'];
    }

    /**
     * JOIN clauses for the given dimensions of a cube.
     *
     * @param list<string> $dimensions
     */
    public function joins(string $cube, array $dimensions, string $factAlias = 'f'): string
    {
        $out = [];
        foreach (array_values(array_unique($dimensions)) as $dim) {
            $d = $this->catalog->dimension($dim);
            $factKey = $this->catalog->cube($cube)['dimensions'][$dim]['fact_key'];
            $out[] = sprintf('JOIN %s.%s %s ON %s.%s = %s.%s', $this->catalog->schema(), $d['table'], $d['alias'], $d['alias'], $d['key_column'], $factAlias, $factKey)
                . $this->extensionJoins($dim);
        }
        return implode(' ', $out);
    }

    /**
     * WHERE conditions for filters, with bound parameters.
     *
     * @param list<array<string,mixed>> $filters
     * @return array{0:list<string>, 1:array<string,string>}
     */
    public function filterConditions(array $filters, string $prefix = 'f'): array
    {
        $conditions = [];
        $params = [];
        foreach ($filters as $i => $f) {
            $col = $this->keyExpr($f['dimension'], $f['level']);
            $names = [];
            foreach ($f['values'] as $n => $value) {
                $name = ":{$prefix}{$i}_{$n}";
                $params[$name] = $value;
                $names[] = $name;
            }
            $conditions[] = match ($f['operator']) {
                'eq' => "$col = {$names[0]}",
                'between' => "$col BETWEEN {$names[0]} AND {$names[1]}",
                default => "$col IN (" . implode(', ', $names) . ')',
            };
        }
        return [$conditions, $params];
    }

    /**
     * One aggregate query over a cube: key, label and sort columns per axis level, the GROUPING() mask, and the
     * requested components, for the given grouping sets.
     *
     * @param array{
     *   cube:string, rows:list<array{dimension:string,level:string}>, cols:list<array{dimension:string,level:string}>,
     *   filters:list<array<string,mixed>>, components:array<string,string>, sets:list<array{0:int,1:int}>,
     *   snapshot:array{period_dimension:?string, period_key:?string}|null, limit:int
     * } $a
     * @return array{sql:string, params:array<string,string>}
     */
    public function aggregate(array $a): array
    {
        $cube = $a['cube'];
        $items = array_merge($a['rows'], $a['cols']);
        $nr = count($a['rows']);
        $nc = count($a['cols']);
        $table = $this->table($cube);

        // Levels that appear in at least one grouping set. A level in none of them is always summed away in this query,
        // so it cannot be an argument of GROUPING() and is returned as NULL.
        $used = [];
        foreach ($a['sets'] as [$pr, $pc]) {
            for ($j = 0; $j < $pr; $j++) {
                $used[$j] = true;
            }
            for ($j = 0; $j < $pc; $j++) {
                $used[$nr + $j] = true;
            }
        }
        $keyExprs = [];
        $select = [];
        $gTerms = [];
        $total = count($items);
        foreach ($items as $j => $it) {
            $k = $this->keyExpr($it['dimension'], $it['level']);
            $keyExprs[] = $k;
            $bit = 1 << ($total - 1 - $j);
            if (!isset($used[$j])) {
                $select[] = "NULL AS k$j";
                $select[] = "NULL AS l$j";
                $select[] = "NULL AS s$j";
                $gTerms[] = (string) $bit;
                continue;
            }
            $select[] = "$k AS k$j";
            $select[] = "CASE WHEN GROUPING($k) = 1 THEN NULL ELSE MIN(" . $this->labelExpr($it['dimension'], $it['level']) . ") END AS l$j";
            $select[] = "CASE WHEN GROUPING($k) = 1 THEN NULL ELSE MIN(" . $this->sortExpr($it['dimension'], $it['level']) . ") END AS s$j";
            $gTerms[] = "GROUPING($k) * $bit";
        }
        $select[] = ($gTerms === [] ? '0' : implode(' + ', $gTerms)) . ' AS g';
        foreach ($a['components'] as $name => $expr) {
            $select[] = "$expr AS m_$name";
        }

        $axisDims = array_column($items, 'dimension');
        [$conditions, $params] = $this->filterConditions($a['filters']);

        if ($a['snapshot'] === null) {
            $dims = array_merge($axisDims, array_column($a['filters'], 'dimension'));
            $sql = 'SELECT ' . implode(', ', $select) . " FROM $table f " . $this->joins($cube, $dims);
            if ($conditions !== []) {
                $sql .= ' WHERE ' . implode(' AND ', $conditions);
            }
        } else {
            // The last day of each period, found inside the filtered rows. Only that day's rows are then summed.
            $date = $this->dateFactKey($cube);
            $periodDim = $a['snapshot']['period_dimension'];
            $cteDims = array_column($a['filters'], 'dimension');
            if ($periodDim !== null) {
                $cteDims[] = $periodDim;
            }
            $partition = $a['snapshot']['period_key'] === null ? '' : 'PARTITION BY ' . $a['snapshot']['period_key'];
            $cte = "SELECT f.*, max(f.$date) OVER ($partition) AS _maxd FROM $table f " . $this->joins($cube, $cteDims);
            if ($conditions !== []) {
                $cte .= ' WHERE ' . implode(' AND ', $conditions);
            }
            $sql = "WITH src AS ($cte) SELECT " . implode(', ', $select) . ' FROM src f ' . $this->joins($cube, $axisDims)
                . " WHERE f.$date = f._maxd";
        }

        $sql .= $this->groupBy($a['sets'], $nr, $nc, $keyExprs);
        if ($used !== []) {
            $orders = [];
            foreach ($items as $j => $_) {
                if (isset($used[$j])) {
                    $orders[] = "s$j NULLS LAST";
                }
            }
            $sql .= ' ORDER BY ' . implode(', ', $orders);
        }
        $sql .= ' LIMIT ' . (int) $a['limit'];
        return ['sql' => $sql, 'params' => $params];
    }

    /**
     * GROUP BY with ROLLUP or CUBE when the sets are exactly what those produce, otherwise explicit GROUPING SETS.
     *
     * @param list<array{0:int,1:int}> $sets row prefix length and column prefix length of each set
     * @param list<string> $keyExprs
     */
    public function groupBy(array $sets, int $nr, int $nc, array $keyExprs): string
    {
        if ($keyExprs === []) {
            return '';
        }
        $canon = [];
        foreach ($sets as [$pr, $pc]) {
            $canon["$pr,$pc"] = [$pr, $pc];
        }
        ksort($canon);
        $rowExprs = array_slice($keyExprs, 0, $nr);
        $colExprs = array_slice($keyExprs, $nr);

        $wanted = static function (array $rowLens, array $colLens): array {
            $w = [];
            foreach ($rowLens as $r) {
                foreach ($colLens as $c) {
                    $w["$r,$c"] = [$r, $c];
                }
            }
            ksort($w);
            return $w;
        };

        if (array_keys($canon) === [$nr . ',' . $nc]) {
            return ' GROUP BY ' . implode(', ', $keyExprs);
        }
        $allRows = $nr > 0 ? range(0, $nr) : [0];
        $allCols = $nc > 0 ? range(0, $nc) : [0];
        if ($nr > 0 && $nc > 0 && $nr === 1 && $nc === 1 && array_keys($canon) === array_keys($wanted($allRows, $allCols))) {
            return ' GROUP BY CUBE (' . implode(', ', $keyExprs) . ')';
        }
        if (array_keys($canon) === array_keys($wanted($allRows, $allCols))) {
            $parts = [];
            if ($nr > 0) {
                $parts[] = 'ROLLUP (' . implode(', ', $rowExprs) . ')';
            }
            if ($nc > 0) {
                $parts[] = 'ROLLUP (' . implode(', ', $colExprs) . ')';
            }
            return ' GROUP BY ' . implode(', ', $parts);
        }
        $groups = [];
        foreach ($canon as [$pr, $pc]) {
            $cols = array_merge(array_slice($rowExprs, 0, $pr), array_slice($colExprs, 0, $pc));
            $groups[] = '(' . implode(', ', $cols) . ')';
        }
        return ' GROUP BY GROUPING SETS (' . implode(', ', $groups) . ')';
    }
}
