<?php
declare(strict_types=1);

namespace Olap\Query;

/**
 * Turns a click into the next request: drill down, roll up, slice, pivot. It reads the database only to put a label
 * on each breadcrumb. The hierarchy rules live here, in one place:
 *   drill down  moves to the next level of the same hierarchy and filters by the clicked member (origin "drill");
 *   roll up     moves to the level above and removes the drill filters it passes, keeping the user's own filters;
 *   slice       adds a filter (origin "slice");
 *   pivot       swaps or moves dimensions between rows and columns.
 */
final class Navigator
{
    /** @param bool $groupMode true in a multi-organization app: level keys of label-matched levels are labels */
    public function __construct(private QueryEngine $engine, private bool $groupMode = false)
    {
    }

    private function validator(): RequestValidator
    {
        $v = $this->engine->validator();
        return $this->groupMode ? $v->inGroupMode() : $v;
    }

    /**
     * @param array<string,mixed> $nav
     * @return array{request:array<string,mixed>, breadcrumb:list<array<string,string>>, available:array{drill_down:?string, roll_up:?string}}
     */
    public function navigate(array $nav): array
    {
        $catalog = $this->engine->catalog();
        $op = $nav['op'] ?? null;
        if (!in_array($op, ['drill_down', 'roll_up', 'slice', 'pivot'], true)) {
            throw new OlapException('validation_failed', 'Choose an operation: drill_down, roll_up, slice or pivot.', ['op' => 'Unknown operation.']);
        }
        $base = $nav['request'] ?? null;
        if (!is_array($base)) {
            throw new OlapException('validation_failed', 'Send the current request.', ['request' => 'The current request is required.']);
        }
        $req = $this->validator()->query($base);
        $target = is_array($nav['target'] ?? null) ? $nav['target'] : [];

        $focus = ['axis' => 'rows', 'index' => 0];
        switch ($op) {
            case 'drill_down':
                $focus = $this->axisTarget($req, $target);
                $this->drillDown($req, $focus, $target);
                break;
            case 'roll_up':
                $focus = $this->axisTarget($req, $target);
                $this->rollUp($req, $focus, $target);
                break;
            case 'slice':
                $this->slice($req, $target);
                break;
            case 'pivot':
                $this->pivot($req, $target);
                break;
        }

        // The result must be a valid request again.
        $next = $this->validator()->query($this->toInput($req));

        $item = $next[$focus['axis']][$focus['index']] ?? ($next['rows'][0] ?? null);
        $prefer = $item === null ? [] : $this->drillLevels($next, $item['dimension']);
        return [
            'request' => $this->toInput($next),
            'breadcrumb' => $item === null ? [] : $this->breadcrumb($next, $item['dimension'], $prefer),
            'available' => $item === null
                ? ['drill_down' => null, 'roll_up' => null]
                : [
                    'drill_down' => $catalog->levelBelow($item['dimension'], $item['level'], $prefer),
                    'roll_up' => $catalog->levelAbove($item['dimension'], $item['level'], $prefer),
                ],
        ];
    }

    // ------------------------------------------------------------------ operations

    /**
     * @param array<string,mixed> $req
     * @param array<string,mixed> $focus
     * @param array<string,mixed> $target
     */
    private function drillDown(array &$req, array $focus, array $target): void
    {
        $key = $target['key'] ?? null;
        if (!is_string($key) && !is_int($key)) {
            throw new OlapException('validation_failed', 'Say which member was clicked.', ['target.key' => 'The member key is required.']);
        }
        $item = $req[$focus['axis']][$focus['index']];
        $prefer = $this->drillLevels($req, $item['dimension']);
        $next = $this->engine->catalog()->levelBelow($item['dimension'], $item['level'], $prefer);
        if ($next === null) {
            throw new OlapException('cannot_drill_down', 'This is already the lowest level, so there is nothing to drill into.', ['target' => 'No lower level.']);
        }
        $req['filters'] = array_values(array_filter(
            $req['filters'],
            static fn(array $f): bool => !($f['dimension'] === $item['dimension'] && $f['level'] === $item['level'])
        ));
        $req['filters'][] = ['dimension' => $item['dimension'], 'level' => $item['level'], 'operator' => 'in', 'values' => [(string) $key], 'origin' => 'drill'];
        $req[$focus['axis']][$focus['index']]['level'] = $next;
    }

    /**
     * @param array<string,mixed> $req
     * @param array<string,mixed> $focus
     * @param array<string,mixed> $target
     */
    private function rollUp(array &$req, array $focus, array $target): void
    {
        $catalog = $this->engine->catalog();
        $item = $req[$focus['axis']][$focus['index']];
        $dim = $item['dimension'];
        $prefer = $this->drillLevels($req, $dim);
        $hierarchy = $catalog->hierarchyFor($dim, $item['level'], $prefer);
        $above = $catalog->levelAbove($dim, $item['level'], $prefer);
        if ($hierarchy === null || $above === null) {
            throw new OlapException('cannot_roll_up', 'This is already the top level, so there is nothing to roll up to.', ['target' => 'No higher level.']);
        }
        $new = $above;
        if (isset($target['to_level'])) {
            $depthNew = is_string($target['to_level']) ? $catalog->depthIn($dim, $hierarchy, $target['to_level']) : null;
            $depthOld = $catalog->depthIn($dim, $hierarchy, $item['level']);
            if ($depthNew === null || $depthNew >= $depthOld) {
                throw new OlapException('validation_failed', 'Roll up to a level above the current one in the same hierarchy.', ['target.to_level' => 'Not a higher level.']);
            }
            $new = $target['to_level'];
        }
        $depthNew = (int) $catalog->depthIn($dim, $hierarchy, $new);
        $depthOld = (int) $catalog->depthIn($dim, $hierarchy, $item['level']);
        $req['filters'] = array_values(array_filter($req['filters'], static function (array $f) use ($dim, $catalog, $hierarchy, $depthNew, $depthOld): bool {
            if ($f['dimension'] !== $dim || $f['origin'] !== 'drill') {
                return true;
            }
            $d = $catalog->depthIn($dim, $hierarchy, $f['level']);
            return !($d !== null && $d >= $depthNew && $d < $depthOld);
        }));
        $req[$focus['axis']][$focus['index']]['level'] = $new;
    }

    /**
     * @param array<string,mixed> $req
     * @param array<string,mixed> $target
     */
    private function slice(array &$req, array $target): void
    {
        $p = new Problems();
        $filters = $this->validator()->filters(
            [['dimension' => $target['dimension'] ?? null, 'level' => $target['level'] ?? null, 'operator' => 'in', 'values' => $target['values'] ?? null, 'origin' => 'slice']],
            $req['cube'],
            'target',
            $p
        );
        $p->throwIfAny();
        $new = $filters[0];
        $req['filters'] = array_values(array_filter(
            $req['filters'],
            static fn(array $f): bool => !($f['dimension'] === $new['dimension'] && $f['level'] === $new['level'])
        ));
        $req['filters'][] = $new;
    }

    /**
     * @param array<string,mixed> $req
     * @param array<string,mixed> $target
     */
    private function pivot(array &$req, array $target): void
    {
        if (!empty($target['swap'])) {
            [$req['rows'], $req['columns']] = [$req['columns'], $req['rows']];
        } elseif (isset($target['move']['from'], $target['move']['to'])) {
            $from = $target['move']['from'];
            $to = $target['move']['to'];
            foreach ([$from, $to] as $end) {
                if (!is_array($end) || !in_array($end['axis'] ?? null, ['rows', 'columns'], true) || !is_int($end['index'] ?? null)) {
                    throw new OlapException('validation_failed', 'A move needs an axis and an index at both ends.', ['target.move' => 'Use {"from": {"axis", "index"}, "to": {"axis", "index"}}.']);
                }
            }
            $item = $req[$from['axis']][$from['index']] ?? null;
            if ($item === null) {
                throw new OlapException('validation_failed', 'There is no level at that position.', ['target.move.from' => 'No level at this position.']);
            }
            array_splice($req[$from['axis']], $from['index'], 1);
            array_splice($req[$to['axis']], max(0, min($to['index'], count($req[$to['axis']]))), 0, [$item]);
        } else {
            throw new OlapException('validation_failed', 'Say how to pivot: swap, or move a level.', ['target' => 'Use {"swap": true} or {"move": {...}}.']);
        }
        if ($req['rows'] === []) {
            throw new OlapException('validation_failed', 'Rows cannot be empty. Keep at least one level on the rows.', ['target' => 'This move would leave the rows empty.']);
        }
    }

    // ------------------------------------------------------------------ helpers

    /**
     * @param array<string,mixed> $req
     * @param array<string,mixed> $target
     * @return array{axis:string, index:int}
     */
    private function axisTarget(array $req, array $target): array
    {
        $axis = $target['axis'] ?? 'rows';
        $index = $target['index'] ?? 0;
        if (!in_array($axis, ['rows', 'columns'], true) || !is_int($index) || !isset($req[$axis][$index])) {
            throw new OlapException('validation_failed', 'There is no level at that position.', ['target' => 'Use {"axis": "rows" or "columns", "index": a position on that axis}.']);
        }
        return ['axis' => $axis, 'index' => $index];
    }

    /**
     * Levels of the drill filters of a dimension, used to tell which hierarchy a shared level (Day) belongs to.
     *
     * @param array<string,mixed> $req
     * @return list<string>
     */
    private function drillLevels(array $req, string $dimension): array
    {
        $out = [];
        foreach ($req['filters'] as $f) {
            if ($f['dimension'] === $dimension && $f['origin'] === 'drill') {
                $out[] = $f['level'];
            }
        }
        return $out;
    }

    /**
     * @param array<string,mixed> $req
     * @param list<string> $prefer
     * @return list<array<string,string>>
     */
    private function breadcrumb(array $req, string $dimension, array $prefer): array
    {
        $catalog = $this->engine->catalog();
        $members = new MembersService($this->engine);
        $crumbs = [];
        foreach ($req['filters'] as $f) {
            if ($f['dimension'] !== $dimension || $f['origin'] !== 'drill') {
                continue;
            }
            $h = $catalog->hierarchyFor($dimension, $f['level'], $prefer);
            $depth = $h === null ? 0 : (int) $catalog->depthIn($dimension, $h, $f['level']);
            $key = $f['values'][0];
            $crumbs[$depth] = ['dimension' => $dimension, 'level' => $f['level'], 'key' => $key, 'label' => $members->label($req['cube'], $dimension, $f['level'], $key) ?? $key];
        }
        ksort($crumbs);
        return array_values($crumbs);
    }

    /**
     * The normalized request as the compact input form the API accepts (defaults left out).
     *
     * @param array<string,mixed> $req
     * @return array<string,mixed>
     */
    public function toInput(array $req): array
    {
        $out = [
            'action' => 'query', 'cube' => $req['cube'], 'rows' => $req['rows'], 'columns' => $req['columns'],
            'measures' => $req['measures'], 'filters' => $req['filters'], 'totals' => $req['totals'],
        ];
        if ($req['order_by'] !== []) {
            $out['order_by'] = $req['order_by'];
        }
        if ($req['limit'] !== null) {
            $out['limit'] = $req['limit'];
        }
        if ($req['compare'] !== null) {
            $out['compare'] = $req['compare'];
        }
        if ($req['options']['time_aggregation'] !== 'end_of_period') {
            $out['options'] = $req['options'];
        }
        if ($req['scope'] !== null) {
            $out['scope'] = $req['scope'];
        }
        return $out;
    }
}
