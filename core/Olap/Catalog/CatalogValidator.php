<?php
declare(strict_types=1);

namespace Olap\Catalog;

use PDO;

/**
 * Checks a catalog before anything uses it (docs/olap/catalog.md, section 9). A bad catalog is a programming
 * mistake, so problems are returned as a list and the host decides to stop.
 */
final class CatalogValidator
{
    private const NAME = '/^[a-z][a-z0-9_]{0,39}$/';
    private const ALIASES = ['t', 'tod', 'p', 'l', 'c', 'ch', 'pm', 's'];
    private const KINDS = ['additive', 'distinct', 'ratio', 'semi_additive'];
    private const AGGREGATES = ['SUM', 'COUNT', 'AVG', 'MIN', 'MAX'];

    /**
     * @param PDO|null $pdo when given, every table and column is checked against the database
     * @return list<string> problems, empty when the catalog is sound
     */
    public static function validate(Catalog $catalog, ?PDO $pdo = null): array
    {
        $p = [];
        $data = $catalog->toArray();
        $schema = $catalog->schema();
        $aliases = [];
        $extAliases = [];

        foreach ($data['dimensions'] as $dName => $d) {
            if (!preg_match(self::NAME, $dName)) {
                $p[] = "Dimension name '$dName' is not allowed.";
            }
            foreach (['alias', 'table', 'key_column', 'levels', 'hierarchies', 'default_hierarchy'] as $field) {
                if (!isset($d[$field])) {
                    $p[] = "Dimension '$dName' has no '$field'.";
                }
            }
            if (isset($d['alias'])) {
                if (!in_array($d['alias'], self::ALIASES, true)) {
                    $p[] = "Dimension '$dName' uses an alias that is not in the fixed set.";
                }
                if (isset($aliases[$d['alias']])) {
                    $p[] = "Dimensions '{$aliases[$d['alias']]}' and '$dName' share an alias.";
                }
                $aliases[$d['alias']] = $dName;
            }
            $joinAliases = [];
            foreach (($d['joins'] ?? []) as $j) {
                $alias = (string) ($j['alias'] ?? '');
                if (!preg_match('/^px_[a-z0-9_]{1,30}$/', $alias)) {
                    $p[] = "Dimension '$dName' has a join alias that is not allowed (it must start with px_).";
                }
                if (isset($extAliases[$alias])) {
                    $p[] = "The join alias '$alias' is used twice.";
                }
                $extAliases[$alias] = true;
                $joinAliases[$alias] = true;
                if (!preg_match(self::NAME, (string) ($j['table'] ?? ''))) {
                    $p[] = "Join '$alias' of '$dName' has a table name that is not allowed.";
                }
                if (!preg_match('/^' . preg_quote($alias, '/') . '\.[a-z_]+ = d\.[a-z_]+$/', (string) ($j['on'] ?? ''))) {
                    $p[] = "Join '$alias' of '$dName' must compare a column of the joined table with a column of the dimension (d.column).";
                }
            }
            foreach (($d['levels'] ?? []) as $lName => $l) {
                if (!preg_match(self::NAME, $lName)) {
                    $p[] = "Level name '$dName.$lName' is not allowed.";
                }
                foreach (['label', 'key', 'label_column', 'sort', 'conformed'] as $field) {
                    if (!array_key_exists($field, $l)) {
                        $p[] = "Level '$dName.$lName' has no '$field'.";
                    }
                }
                foreach (['key', 'label_column', 'sort'] as $field) {
                    $v = (string) ($l[$field] ?? '');
                    if (str_contains($v, '.')) {
                        [$alias] = explode('.', $v, 2);
                        if (!preg_match('/^px_[a-z0-9_]+\.[a-z_]+$/', $v) || !isset($joinAliases[$alias])) {
                            $p[] = "Level '$dName.$lName' uses '$v', which is not a column of one of the dimension's extension joins.";
                        }
                        if (!empty($l['conformed'])) {
                            $p[] = "Level '$dName.$lName' comes from an extension and cannot be conformed.";
                        }
                    }
                }
            }
            foreach (($d['hierarchies'] ?? []) as $hName => $levels) {
                foreach ($levels as $lName) {
                    if (!isset($d['levels'][$lName])) {
                        $p[] = "Hierarchy '$dName.$hName' lists the unknown level '$lName'.";
                    }
                }
            }
            if (isset($d['default_hierarchy'], $d['hierarchies']) && !isset($d['hierarchies'][$d['default_hierarchy']])) {
                $p[] = "Dimension '$dName' has an unknown default hierarchy.";
            }
            foreach (['org_mode_start_level', 'group_mode_start_level'] as $field) {
                if (isset($d[$field]) && !isset($d['levels'][$d[$field]])) {
                    $p[] = "Dimension '$dName' has an unknown $field.";
                }
            }
        }

        foreach ($data['cubes'] as $cName => $c) {
            if (!preg_match(self::NAME, $cName)) {
                $p[] = "Cube name '$cName' is not allowed.";
            }
            foreach (['table', 'date_dimension', 'dimensions', 'measures', 'default_measures', 'drill_through'] as $field) {
                if (!array_key_exists($field, $c)) {
                    $p[] = "Cube '$cName' has no '$field'.";
                }
            }
            if (isset($c['group']) && !is_bool($c['group'])) {
                $p[] = "Cube '$cName' has a 'group' flag that is not true or false.";
            }
            foreach (($c['dimensions'] ?? []) as $dName => $b) {
                if (!isset($data['dimensions'][$dName])) {
                    $p[] = "Cube '$cName' uses the unknown dimension '$dName'.";
                }
                if (!isset($b['fact_key'])) {
                    $p[] = "Cube '$cName' binds '$dName' without a fact_key.";
                }
            }
            if (isset($c['date_dimension']) && !isset($c['dimensions'][$c['date_dimension']])) {
                $p[] = "Cube '$cName' has a date dimension it is not bound to.";
            }
            foreach (($c['measures'] ?? []) as $mName => $m) {
                if (!preg_match(self::NAME, $mName)) {
                    $p[] = "Measure name '$cName.$mName' is not allowed.";
                }
                $kind = $m['kind'] ?? '';
                if (!in_array($kind, self::KINDS, true)) {
                    $p[] = "Measure '$cName.$mName' has an unknown kind.";
                    continue;
                }
                if ($kind === 'ratio') {
                    foreach (['numerator', 'denominator'] as $part) {
                        $ref = $m[$part] ?? null;
                        if ($ref === null || !isset($c['measures'][$ref])) {
                            $p[] = "Ratio '$cName.$mName' has a $part that is not a measure of the cube.";
                        } elseif (($c['measures'][$ref]['kind'] ?? '') === 'ratio') {
                            $p[] = "Ratio '$cName.$mName' has a $part that is itself a ratio.";
                        }
                    }
                } else {
                    $expr = (string) ($m['expr'] ?? '');
                    if (!self::expressionIsSafe($expr)) {
                        $p[] = "Measure '$cName.$mName' has an expression that is not an allowed aggregate.";
                    }
                }
                if ($kind === 'semi_additive') {
                    $td = $m['time_dimension'] ?? null;
                    if ($td === null || !isset($c['dimensions'][$td])) {
                        $p[] = "Semi-additive measure '$cName.$mName' names a time dimension the cube does not have.";
                    }
                }
            }
            foreach (($c['default_measures'] ?? []) as $dm) {
                if (!isset($c['measures'][$dm])) {
                    $p[] = "Cube '$cName' has an unknown default measure '$dm'.";
                }
            }
            if (!empty($c['cost_completeness'])) {
                foreach (['numerator', 'denominator'] as $part) {
                    if (!isset($c['measures'][$c['cost_completeness'][$part] ?? ''])) {
                        $p[] = "Cube '$cName' has a cost completeness $part that is not a measure.";
                    }
                }
            }
            foreach (($c['drill_through']['columns'] ?? []) as $col) {
                if (!isset($col['key'], $col['expr']) || !preg_match(self::NAME, (string) $col['key'])) {
                    $p[] = "Cube '$cName' has a drill-through column without a proper key and expression.";
                } elseif (!preg_match('/^[a-z]{1,3}\.[a-z_]+$/', (string) $col['expr'])) {
                    $p[] = "Drill-through column '{$col['key']}' of '$cName' is not a plain alias.column reference.";
                }
            }
        }

        foreach (($data['derived_measures'] ?? []) as $name => $dm) {
            foreach (['numerator', 'denominator'] as $part) {
                $ref = $dm[$part] ?? [];
                if (!isset($data['cubes'][$ref['cube'] ?? '']['measures'][$ref['measure'] ?? ''])) {
                    $p[] = "Derived measure '$name' has a $part that is not a measure.";
                }
            }
        }

        if ($pdo !== null) {
            $p = array_merge($p, self::checkDatabase($data, $schema, $pdo));
        }
        return $p;
    }

    private static function expressionIsSafe(string $expr): bool
    {
        if ($expr === '' || preg_match('/(;|--|\/\*|\*\/)/', $expr)) {
            return false;
        }
        // An aggregate, optionally wrapped in COALESCE( ... , 0).
        $inner = preg_match('/^COALESCE\s*\((.*)\)$/is', $expr, $m) ? $m[1] : $expr;
        if (!preg_match('/^(' . implode('|', self::AGGREGATES) . ')\s*\(/i', $inner)) {
            return false;
        }
        // No schema-qualified names, so an expression cannot reach another schema.
        return !preg_match('/\b[a-z_][a-z0-9_]*\.[a-z_][a-z0-9_]*\.[a-z_]/i', $expr);
    }

    /**
     * @param array<string,mixed> $data
     * @return list<string>
     */
    private static function checkDatabase(array $data, string $schema, PDO $pdo): array
    {
        // pg_catalog, not information_schema: the facts are materialized views, which information_schema leaves out.
        $stmt = $pdo->prepare(
            "SELECT c.relname, a.attname FROM pg_attribute a
             JOIN pg_class c ON c.oid = a.attrelid JOIN pg_namespace n ON n.oid = c.relnamespace
             WHERE n.nspname = ? AND a.attnum > 0 AND NOT a.attisdropped AND c.relkind IN ('r', 'v', 'm')"
        );
        $stmt->execute([$schema]);
        $columns = [];
        foreach ($stmt->fetchAll(PDO::FETCH_NUM) as [$table, $column]) {
            $columns[$table][$column] = true;
        }
        $p = [];
        foreach ($data['dimensions'] as $dName => $d) {
            $t = $d['table'] ?? '';
            if (!isset($columns[$t])) {
                $p[] = "Dimension '$dName' table '$t' does not exist.";
                continue;
            }
            $need = [$d['key_column'] ?? ''];
            $joined = [];
            foreach (($d['joins'] ?? []) as $j) {
                $joined[$j['alias']] = $j['table'];
                if (!isset($columns[$j['table']])) {
                    $p[] = "Extension join '{$j['alias']}' of '$dName' reads '{$j['table']}', which does not exist.";
                }
            }
            foreach (($d['levels'] ?? []) as $l) {
                foreach (['key', 'label_column', 'sort'] as $f) {
                    $v = (string) ($l[$f] ?? '');
                    if (str_contains($v, '.')) {
                        [$alias, $col] = explode('.', $v, 2);
                        if (isset($joined[$alias]) && isset($columns[$joined[$alias]]) && !isset($columns[$joined[$alias]][$col])) {
                            $p[] = "Dimension '$dName' needs the column '$col' in '{$joined[$alias]}'.";
                        }
                        continue;
                    }
                    $need[] = $v;
                }
            }
            foreach ($need as $col) {
                if (!isset($columns[$t][$col])) {
                    $p[] = "Dimension '$dName' needs the column '$col' in '$t'.";
                }
            }
        }
        foreach ($data['cubes'] as $cName => $c) {
            $t = $c['table'] ?? '';
            if (!isset($columns[$t])) {
                $p[] = "Cube '$cName' table '$t' does not exist.";
                continue;
            }
            foreach (($c['dimensions'] ?? []) as $dName => $b) {
                if (!isset($columns[$t][$b['fact_key'] ?? ''])) {
                    $p[] = "Cube '$cName' needs the key column '{$b['fact_key']}' in '$t'.";
                }
            }
        }
        return $p;
    }
}
