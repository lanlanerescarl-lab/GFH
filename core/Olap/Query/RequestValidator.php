<?php
declare(strict_types=1);

namespace Olap\Query;

use Olap\Catalog\Catalog;

/**
 * Checks requests against the catalog and returns them in one normalized shape (defaults filled in).
 * Users only send names from the catalog and member keys as values. Anything else is refused with a field-level
 * message that never mentions SQL, tables or columns.
 */
final class RequestValidator
{
    private const QUERY_KEYS = ['action', 'cube', 'rows', 'columns', 'measures', 'filters', 'order_by', 'limit', 'totals', 'compare', 'options', 'scope'];
    private const OPERATORS = ['in', 'eq', 'between'];
    private const ORIGINS = ['user', 'slice', 'drill'];

    private bool $groupMode = false;

    public function __construct(private Catalog $catalog, private Settings $settings)
    {
    }

    /**
     * A validator for multi-organization requests: levels matched by label across organizations (Department, Branch)
     * take labels as filter values, which the service translates to each organization's own keys.
     */
    public function inGroupMode(): self
    {
        $copy = clone $this;
        $copy->groupMode = true;
        return $copy;
    }

    // ------------------------------------------------------------------ query

    /**
     * @param array<string,mixed> $req
     * @return array<string,mixed> the normalized request
     */
    public function query(array $req, bool $allowEmptyAxes = false): array
    {
        $p = new Problems();
        $this->rejectUnknownKeys($req, self::QUERY_KEYS, $p);

        $cube = $this->cubeName($req['cube'] ?? null, 'cube', $p);
        $rows = $this->axis($req['rows'] ?? null, $cube, 'rows', $p, !$allowEmptyAxes);
        $cols = $this->axis($req['columns'] ?? [], $cube, 'columns', $p, false);

        $rowDims = array_column($rows, 'dimension');
        foreach ($cols as $i => $c) {
            if (in_array($c['dimension'], $rowDims, true)) {
                $p->add("columns[$i].dimension", 'A dimension can be on rows or on columns, not both.');
            }
        }

        $measures = $this->measures($req['measures'] ?? null, $cube, $p);
        $filters = $this->filters($req['filters'] ?? [], $cube, 'filters', $p);

        $orderBy = [];
        foreach ($this->list($req['order_by'] ?? [], 'order_by', $p) as $i => $o) {
            if (!is_array($o) || !in_array($o['by'] ?? null, ['label', 'measure'], true)) {
                $p->add("order_by[$i].by", "Order by 'label' or 'measure'.");
                continue;
            }
            $dir = $o['direction'] ?? 'asc';
            if (!in_array($dir, ['asc', 'desc'], true)) {
                $p->add("order_by[$i].direction", "Direction is 'asc' or 'desc'.");
                continue;
            }
            $key = null;
            if ($o['by'] === 'measure') {
                $key = $o['key'] ?? null;
                if (!is_string($key) || !in_array($key, $measures, true)) {
                    $p->add("order_by[$i].key", 'Order by one of the measures you asked for.');
                    continue;
                }
                if (count($rows) !== 1) {
                    $p->add("order_by[$i].by", 'Ordering by a measure needs exactly one row level.');
                    continue;
                }
            }
            $orderBy[] = ['by' => $o['by'], 'key' => $key, 'direction' => $dir];
        }

        $limit = null;
        if (array_key_exists('limit', $req) && $req['limit'] !== null) {
            if (!is_int($req['limit']) || $req['limit'] < 1 || $req['limit'] > 1000) {
                $p->add('limit', 'Top-N is a whole number from 1 to 1000.');
            } elseif (count($rows) !== 1) {
                $p->add('limit', 'Top-N needs exactly one row level.');
            } else {
                $limit = $req['limit'];
            }
        }

        $totalsIn = $req['totals'] ?? [];
        if (!is_array($totalsIn)) {
            $p->add('totals', 'Totals must be an object.');
            $totalsIn = [];
        }
        $totals = ['grand' => true, 'subtotals' => false];
        foreach (['grand', 'subtotals'] as $k) {
            if (array_key_exists($k, $totalsIn)) {
                if (!is_bool($totalsIn[$k])) {
                    $p->add("totals.$k", 'This must be true or false.');
                } else {
                    $totals[$k] = $totalsIn[$k];
                }
            }
        }

        $options = ['time_aggregation' => 'end_of_period'];
        $optIn = $req['options'] ?? [];
        if (!is_array($optIn)) {
            $p->add('options', 'Options must be an object.');
        } elseif (isset($optIn['time_aggregation'])) {
            if (!in_array($optIn['time_aggregation'], ['end_of_period', 'average_daily'], true)) {
                $p->add('options.time_aggregation', "Use 'end_of_period' or 'average_daily'.");
            } else {
                $options['time_aggregation'] = $optIn['time_aggregation'];
            }
        }

        $compare = null;
        if (isset($req['compare'])) {
            $mode = is_array($req['compare']) ? ($req['compare']['mode'] ?? null) : null;
            if (!in_array($mode, ['previous_period', 'previous_year'], true)) {
                $p->add('compare.mode', "Use 'previous_period' or 'previous_year'.");
            } elseif ($cube !== null) {
                $dateDim = $this->catalog->dateDimension($cube);
                $hasTime = false;
                $timeLevels = 0;
                foreach (array_merge($rows, $cols) as $a) {
                    if ($a['dimension'] === $dateDim) {
                        $hasTime = true;
                        if (++$timeLevels > 1) {
                            $p->add('compare', 'A comparison works with one Time level on the axes.');
                        }
                        if ($a['level'] === 'weekday') {
                            $p->add('compare', 'A comparison needs a calendar level (year, quarter, month, week or day), not weekday.');
                        }
                    }
                }
                foreach ($filters as $f) {
                    if ($f['dimension'] === $dateDim) {
                        $hasTime = true;
                        if ($f['level'] === 'weekday') {
                            $p->add('compare', 'A comparison needs a calendar level, not weekday.');
                        }
                    }
                }
                if (!$hasTime) {
                    $p->add('compare', 'A comparison needs Time on rows or columns, or a time filter.');
                }
                if ($mode === 'previous_period') {
                    $levels = [];
                    foreach (array_merge($rows, $cols) as $a) {
                        if ($a['dimension'] === $dateDim) {
                            $levels[$a['level']] = true;
                        }
                    }
                    foreach ($filters as $f) {
                        if ($f['dimension'] === $dateDim) {
                            $levels[$f['level']] = true;
                        }
                    }
                    if (count($levels) > 1) {
                        $p->add('compare', 'A previous-period comparison needs the same Time level in the filter and on the axis. Use the same level, or compare with the previous year.');
                    }
                }
                $compare = ['mode' => $mode];
            }
        }

        $scope = null;
        if (isset($req['scope'])) {
            $orgs = is_array($req['scope']) ? ($req['scope']['organizations'] ?? null) : null;
            if (!is_array($orgs) || $orgs === [] || array_filter($orgs, static fn($o) => !is_string($o) || !preg_match('/^[a-z][a-z0-9_-]{0,39}$/', $o)) !== []) {
                $p->add('scope.organizations', 'Give the organizations as a list of organization keys.');
            } else {
                $scope = ['organizations' => array_values(array_unique($orgs))];
            }
        }

        $p->throwIfAny();
        return [
            'action' => 'query', 'cube' => $cube, 'rows' => $rows, 'columns' => $cols, 'measures' => $measures,
            'filters' => $filters, 'order_by' => $orderBy, 'limit' => $limit, 'totals' => $totals,
            'compare' => $compare, 'options' => $options, 'scope' => $scope,
        ];
    }

    // ------------------------------------------------------------------ drill-through

    /**
     * @param array<string,mixed> $req
     * @return array<string,mixed>
     */
    public function drillThrough(array $req): array
    {
        $p = new Problems();
        $this->rejectUnknownKeys($req, ['action', 'cube', 'cell', 'filters', 'measure', 'order_by', 'page', 'page_size', 'options', 'scope'], $p);
        $cube = $this->cubeName($req['cube'] ?? null, 'cube', $p);
        if (!empty($req['scope'])) {
            throw new OlapException('not_available_in_group', 'Drill-through is only available for one organization, because the rows hold customer names.', ['scope' => 'Not available across organizations.']);
        }

        $cell = ['rows' => [], 'columns' => []];
        $cellIn = $req['cell'] ?? ['rows' => [], 'columns' => []];
        if (!is_array($cellIn)) {
            $p->add('cell', 'The cell must be an object with rows and columns.');
            $cellIn = [];
        }
        foreach (['rows', 'columns'] as $axis) {
            foreach ($this->list($cellIn[$axis] ?? [], "cell.$axis", $p) as $i => $c) {
                $path = "cell.$axis[$i]";
                if (!is_array($c) || !isset($c['key']) || !is_scalar($c['key']) || strlen((string) $c['key']) > 200) {
                    $p->add($path, 'Each cell coordinate needs a dimension, a level and a key.');
                    continue;
                }
                $one = $this->dimensionLevel($c, $cube, $path, $p);
                if ($one !== null && !$this->keyFormatOk($one['dimension'], $one['level'], (string) $c['key'])) {
                    $p->add("$path.key", 'This is not a valid member key for the level.');
                    continue;
                }
                if ($one !== null) {
                    $cell[$axis][] = $one + ['key' => (string) $c['key']];
                }
            }
        }

        $filters = $this->filters($req['filters'] ?? [], $cube, 'filters', $p);

        $measure = null;
        if (!isset($req['measure']) || !is_string($req['measure'])) {
            $p->add('measure', 'Say which measure the cell shows.');
        } elseif ($cube !== null) {
            $m = $this->catalog->measure($cube, $req['measure']);
            if ($m === null || !empty($m['hidden'])) {
                $p->add('measure', "Unknown measure '" . $this->clip($req['measure']) . "'.", 'unknown_measure');
            } else {
                $measure = $req['measure'];
            }
        }

        $order = null;
        if (!empty($req['order_by'])) {
            $o = is_array($req['order_by']) ? ($req['order_by'][0] ?? $req['order_by']) : null;
            $columns = $cube !== null ? array_column($this->catalog->cube($cube)['drill_through']['columns'], 'key') : [];
            if (!is_array($o) || ($o['by'] ?? null) !== 'column' || !in_array($o['key'] ?? null, $columns, true)) {
                $p->add('order_by', "Order by one of the listed columns: {'by': 'column', 'key': ...}.");
            } else {
                $dir = $o['direction'] ?? 'asc';
                if (!in_array($dir, ['asc', 'desc'], true)) {
                    $p->add('order_by.direction', "Direction is 'asc' or 'desc'.");
                } else {
                    $order = ['key' => $o['key'], 'direction' => $dir];
                }
            }
        }

        $page = $req['page'] ?? 1;
        if (!is_int($page) || $page < 1 || $page > 1000000) {
            $p->add('page', 'The page is a whole number from 1.');
            $page = 1;
        }
        $pageSize = $req['page_size'] ?? $this->settings->get('drill_page_size_default');
        if (!is_int($pageSize) || $pageSize < 1) {
            $p->add('page_size', 'The page size is a whole number from 1.');
            $pageSize = $this->settings->get('drill_page_size_default');
        }
        $pageSize = min($pageSize, $this->settings->get('drill_page_size_max'));

        $mode = $req['options']['time_aggregation'] ?? 'end_of_period';
        if (!in_array($mode, ['end_of_period', 'average_daily'], true)) {
            $p->add('options.time_aggregation', "Use 'end_of_period' or 'average_daily'.");
            $mode = 'end_of_period';
        }

        $p->throwIfAny();
        return [
            'action' => 'drill_through', 'cube' => $cube, 'cell' => $cell, 'filters' => $filters, 'measure' => $measure,
            'order_by' => $order, 'page' => $page, 'page_size' => $pageSize, 'options' => ['time_aggregation' => $mode],
        ];
    }

    // ------------------------------------------------------------------ drill-across

    /**
     * @param array<string,mixed> $req
     * @return array<string,mixed>
     */
    public function drillAcross(array $req): array
    {
        $p = new Problems();
        $this->rejectUnknownKeys($req, ['action', 'rows', 'columns', 'measures', 'filters', 'totals', 'options', 'derived', 'scope'], $p);

        $measuresIn = $req['measures'] ?? null;
        $perCube = [];
        if (!is_array($measuresIn) || $measuresIn === [] || array_is_list($measuresIn)) {
            $p->add('measures', 'Give the measures per cube, for example {"sales": ["net_sales"], "inventory": ["stock_value"]}.');
            $measuresIn = [];
        }
        foreach ($measuresIn as $cube => $list) {
            if (!is_string($cube) || $this->catalog->cube($cube) === null) {
                $p->add("measures.$cube", 'Unknown cube.', 'unknown_cube');
                continue;
            }
            $perCube[$cube] = $this->measures($list, $cube, $p, "measures.$cube");
        }
        $cubes = array_keys($perCube);
        if (count($cubes) < 2) {
            $p->add('measures', 'Drill-across needs measures from at least two cubes.');
        }

        $rows = $this->sharedAxis($req['rows'] ?? null, $cubes, 'rows', $p, true);
        $cols = $this->sharedAxis($req['columns'] ?? [], $cubes, 'columns', $p, false);
        $rowDims = array_column($rows, 'dimension');
        foreach ($cols as $i => $c) {
            if (in_array($c['dimension'], $rowDims, true)) {
                $p->add("columns[$i].dimension", 'A dimension can be on rows or on columns, not both.');
            }
        }

        // Filters must use dimensions every cube has.
        $filters = [];
        $first = $cubes[0] ?? null;
        if ($first !== null) {
            $filters = $this->filters($req['filters'] ?? [], $first, 'filters', $p);
            foreach ($filters as $i => $f) {
                foreach ($cubes as $cube) {
                    if (!$this->catalog->cubeHasDimension($cube, $f['dimension'])) {
                        $p->add("filters[$i].dimension", "The $cube cube has no " . $f['dimension'] . ' dimension, so it cannot be used to line the cubes up.');
                    }
                }
            }
        }

        $totalsIn = is_array($req['totals'] ?? null) ? $req['totals'] : [];
        $totals = ['grand' => (bool) ($totalsIn['grand'] ?? false), 'subtotals' => (bool) ($totalsIn['subtotals'] ?? false)];
        $mode = $req['options']['time_aggregation'] ?? 'end_of_period';
        if (!in_array($mode, ['end_of_period', 'average_daily'], true)) {
            $p->add('options.time_aggregation', "Use 'end_of_period' or 'average_daily'.");
            $mode = 'end_of_period';
        }

        $derived = [];
        foreach ($this->list($req['derived'] ?? [], 'derived', $p) as $i => $name) {
            $d = is_string($name) ? $this->catalog->derivedMeasure($name) : null;
            if ($d === null) {
                $p->add("derived[$i]", 'Unknown derived measure.', 'unknown_measure');
                continue;
            }
            foreach ($d['cubes'] as $cube) {
                if (!in_array($cube, $cubes, true)) {
                    $p->add("derived[$i]", "$name needs the $cube cube among the measures.");
                }
            }
            $derived[] = $name;
        }

        $p->throwIfAny();
        return [
            'action' => 'drill_across', 'rows' => $rows, 'columns' => $cols, 'measures' => $perCube, 'filters' => $filters,
            'totals' => $totals, 'options' => ['time_aggregation' => $mode], 'derived' => $derived,
        ];
    }

    // ------------------------------------------------------------------ members

    /**
     * @param array<string,mixed> $req
     * @return array<string,mixed>
     */
    public function members(array $req): array
    {
        $p = new Problems();
        $this->rejectUnknownKeys($req, ['action', 'cube', 'dimension', 'level', 'search', 'limit', 'offset', 'scope'], $p);
        $cube = $this->cubeName($req['cube'] ?? null, 'cube', $p);
        $one = $this->dimensionLevel(['dimension' => $req['dimension'] ?? null, 'level' => $req['level'] ?? null], $cube, '', $p);
        $search = $req['search'] ?? '';
        if (!is_string($search) || strlen($search) > 100) {
            $p->add('search', 'The search text is up to 100 characters.');
            $search = '';
        }
        $max = $this->settings->get('member_search_limit');
        $limit = $req['limit'] ?? $max;
        if (!is_int($limit) || $limit < 1) {
            $p->add('limit', 'The limit is a whole number from 1.');
            $limit = $max;
        }
        $offset = $req['offset'] ?? 0;
        if (!is_int($offset) || $offset < 0) {
            $p->add('offset', 'The offset is a whole number from 0.');
            $offset = 0;
        }
        $p->throwIfAny();
        return ['action' => 'members', 'cube' => $cube, 'dimension' => $one['dimension'], 'level' => $one['level'], 'search' => $search, 'limit' => min($limit, $max), 'offset' => $offset];
    }

    // ------------------------------------------------------------------ pieces

    /** @param array<string,mixed> $req @param list<string> $allowed */
    private function rejectUnknownKeys(array $req, array $allowed, Problems $p): void
    {
        foreach (array_keys($req) as $key) {
            if (!in_array($key, $allowed, true)) {
                $p->add((string) $key, 'This field is not part of the request.');
            }
        }
    }

    private function cubeName(mixed $value, string $path, Problems $p): ?string
    {
        if (!is_string($value) || $value === '') {
            $p->add($path, 'Choose a cube.');
            return null;
        }
        if ($this->catalog->cube($value) === null) {
            $p->add($path, "Unknown cube '" . $this->clip($value) . "'.", 'unknown_cube');
            return null;
        }
        return $value;
    }

    /** @return list<mixed> */
    private function list(mixed $value, string $path, Problems $p): array
    {
        if (!is_array($value) || !array_is_list($value)) {
            if ($value !== null && $value !== []) {
                $p->add($path, 'This must be a list.');
            }
            return [];
        }
        return $value;
    }

    /**
     * @param array<string,mixed> $item
     * @return array{dimension:string, level:string}|null
     */
    private function dimensionLevel(array $item, ?string $cube, string $path, Problems $p): ?array
    {
        $prefix = $path === '' ? '' : $path . '.';
        $dim = $item['dimension'] ?? null;
        $level = $item['level'] ?? null;
        if (!is_string($dim) || $this->catalog->dimension($dim) === null) {
            $p->add($prefix . 'dimension', "Unknown dimension '" . $this->clip(is_scalar($dim) ? (string) $dim : '') . "'.", 'unknown_dimension');
            return null;
        }
        if ($cube !== null && !$this->catalog->cubeHasDimension($cube, $dim)) {
            $p->add($prefix . 'dimension', "The $cube cube does not use the $dim dimension.", 'unknown_dimension');
            return null;
        }
        if (!is_string($level) || $this->catalog->level($dim, $level) === null) {
            $p->add($prefix . 'level', "The $dim dimension has no level '" . $this->clip(is_scalar($level) ? (string) $level : '') . "'.", 'unknown_level');
            return null;
        }
        return ['dimension' => $dim, 'level' => $level];
    }

    /**
     * @return list<array{dimension:string, level:string}>
     */
    private function axis(mixed $value, ?string $cube, string $path, Problems $p, bool $required): array
    {
        $list = $this->list($value, $path, $p);
        if ($list === [] && $required && $value !== null && !is_array($value)) {
            return [];
        }
        if ($list === [] && $required) {
            $p->add($path, 'Choose at least one dimension level for the rows.');
        }
        if (count($list) > $this->settings->get('max_axis_levels')) {
            $p->add($path, 'Too many levels on one axis (the limit is ' . $this->settings->get('max_axis_levels') . ').');
            return [];
        }
        $out = [];
        foreach ($list as $i => $item) {
            if (!is_array($item)) {
                $p->add("{$path}[$i]", 'Each entry needs a dimension and a level.');
                continue;
            }
            $one = $this->dimensionLevel($item, $cube, "{$path}[$i]", $p);
            if ($one === null) {
                continue;
            }
            foreach ($out as $prev) {
                if ($prev['dimension'] === $one['dimension']) {
                    $hierarchy = $this->catalog->hierarchyFor($one['dimension'], $one['level'], [$prev['level']]);
                    $dPrev = $hierarchy === null ? null : $this->catalog->depthIn($one['dimension'], $hierarchy, $prev['level']);
                    $dThis = $hierarchy === null ? null : $this->catalog->depthIn($one['dimension'], $hierarchy, $one['level']);
                    if ($dPrev === null || $dThis === null || $dPrev >= $dThis) {
                        $p->add("{$path}[$i].level", 'Two levels of one dimension must follow its hierarchy, top to bottom.');
                    }
                }
            }
            $out[] = $one;
        }
        return $out;
    }

    /**
     * An axis that every cube of a drill-across must support.
     *
     * @param list<string> $cubes
     * @return list<array{dimension:string, level:string}>
     */
    private function sharedAxis(mixed $value, array $cubes, string $path, Problems $p, bool $required): array
    {
        $axis = $this->axis($value, $cubes[0] ?? null, $path, $p, $required);
        foreach ($axis as $i => $a) {
            foreach ($cubes as $cube) {
                if (!$this->catalog->cubeHasDimension($cube, $a['dimension'])) {
                    $p->add("{$path}[$i].dimension", "The $cube cube does not use the " . $a['dimension'] . ' dimension, so the cubes cannot be lined up on it.');
                }
            }
        }
        return $axis;
    }

    /**
     * @return list<string>
     */
    private function measures(mixed $value, ?string $cube, Problems $p, string $path = 'measures'): array
    {
        if ($cube === null) {
            return []; // the cube is already reported; its measures cannot be checked
        }
        $list = $this->list($value, $path, $p);
        if ($list === []) {
            $p->add($path, 'Choose at least one measure.');
            return [];
        }
        if (count($list) > $this->settings->get('max_measures')) {
            $p->add($path, 'Too many measures (the limit is ' . $this->settings->get('max_measures') . ').');
            return [];
        }
        $out = [];
        foreach ($list as $i => $name) {
            if (!is_string($name) || $cube === null) {
                $p->add("{$path}[$i]", 'Each measure is a name from the catalog.');
                continue;
            }
            $m = $this->catalog->measure($cube, $name);
            if ($m === null || !empty($m['hidden'])) {
                $p->add("{$path}[$i]", "Unknown measure '" . $this->clip($name) . "'. Use one of the measures listed for the $cube cube.", 'unknown_measure');
                continue;
            }
            if (!in_array($name, $out, true)) {
                $out[] = $name;
            }
        }
        return $out;
    }

    /**
     * @return list<array{dimension:string, level:string, operator:string, values:list<string>, origin:string}>
     */
    public function filters(mixed $value, ?string $cube, string $path, Problems $p): array
    {
        $out = [];
        $seen = [];
        foreach ($this->list($value, $path, $p) as $i => $f) {
            $at = "{$path}[$i]";
            if (!is_array($f)) {
                $p->add($at, 'Each filter needs a dimension, a level, an operator and values.');
                continue;
            }
            $one = $this->dimensionLevel($f, $cube, $at, $p);
            if ($one === null) {
                continue;
            }
            $op = $f['operator'] ?? null;
            if (!in_array($op, self::OPERATORS, true)) {
                $p->add("$at.operator", "The operator is 'in', 'eq' or 'between'.");
                continue;
            }
            $values = $f['values'] ?? null;
            if (!is_array($values) || !array_is_list($values) || $values === []) {
                $p->add("$at.values", 'Give the member keys to filter on.');
                continue;
            }
            if (count($values) > $this->settings->get('max_filter_values')) {
                $p->add("$at.values", 'Too many values in one filter (the limit is ' . $this->settings->get('max_filter_values') . ').');
                continue;
            }
            $clean = [];
            foreach ($values as $v) {
                if (!is_string($v) && !is_int($v)) {
                    $p->add("$at.values", 'Values are member keys (text or whole numbers).');
                    continue 2;
                }
                if (strlen((string) $v) > 200) {
                    $p->add("$at.values", 'A value is too long.');
                    continue 2;
                }
                if (!$this->keyFormatOk($one['dimension'], $one['level'], (string) $v)) {
                    $p->add("$at.values", 'A value is not a valid member key for this level.');
                    continue 2;
                }
                $clean[] = (string) $v;
            }
            $clean = array_values(array_unique($clean));
            if ($op === 'eq' && count($clean) !== 1) {
                $p->add("$at.values", "'eq' takes exactly one value.");
                continue;
            }
            if ($op === 'between') {
                if (count($clean) !== 2) {
                    $p->add("$at.values", "'between' takes exactly two values.");
                    continue;
                }
                if (empty($this->catalog->level($one['dimension'], $one['level'])['ordered'])) {
                    $p->add("$at.operator", "'between' is only for ordered levels such as dates and hours.");
                    continue;
                }
            }
            $origin = $f['origin'] ?? 'user';
            if (!in_array($origin, self::ORIGINS, true)) {
                $p->add("$at.origin", "The origin is 'user', 'slice' or 'drill'.");
                continue;
            }
            $dupKey = $one['dimension'] . '.' . $one['level'];
            if (isset($seen[$dupKey])) {
                $p->add($at, 'This dimension level is already filtered; use one filter per level.');
                continue;
            }
            $seen[$dupKey] = true;
            $out[] = $one + ['operator' => $op, 'values' => $clean, 'origin' => $origin];
        }
        return $out;
    }

    /** Levels whose keys are numbers or uuids only accept that form, so a bad value is refused instead of reaching the database. */
    private function keyFormatOk(string $dimension, string $level, string $value): bool
    {
        if ($this->groupMode && ($this->catalog->level($dimension, $level)['group_key'] ?? '') === 'label') {
            return true;
        }
        return match ($this->catalog->level($dimension, $level)['key_type'] ?? 'text') {
            'int' => (bool) preg_match('/^-?\d{1,18}$/', $value),
            'uuid' => (bool) preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $value),
            default => true,
        };
    }

    /** Echoes a name back only when it looks like a name, so a message can never carry injected text. */
    private function clip(string $text): string
    {
        return preg_match('/^[A-Za-z0-9_ .\-]{1,40}$/', $text) ? $text : '(not a valid name)';
    }
}
