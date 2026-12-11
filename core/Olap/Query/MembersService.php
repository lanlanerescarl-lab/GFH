<?php
declare(strict_types=1);

namespace Olap\Query;

/** Members of one dimension level that occur in a cube, with search, for the slicer panel and breadcrumbs. */
final class MembersService
{
    public function __construct(private QueryEngine $engine)
    {
    }

    /**
     * @param array<string,mixed> $request
     * @return array{dimension:string, level:string, members:list<array{key:string,label:string}>, total:int}
     */
    public function members(array $request): array
    {
        $r = $this->engine->validator()->members($request);
        $sql = $this->engine->sqlBuilder();
        $key = $sql->keyExpr($r['dimension'], $r['level']);
        $label = $sql->labelExpr($r['dimension'], $r['level']);
        $sort = $sql->sortExpr($r['dimension'], $r['level']);
        $from = ' FROM ' . $sql->table($r['cube']) . ' f ' . $sql->joins($r['cube'], [$r['dimension']]);

        $where = '';
        $params = [];
        if ($r['search'] !== '') {
            // "!" is the escape character: a backslash inside a quoted string confuses PDO's parameter parser.
            $escaped = str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $r['search']);
            $where = " WHERE (CAST($label AS text) ILIKE :s1 ESCAPE '!' OR CAST($label AS text) ILIKE :s2 ESCAPE '!')";
            $params = [':s1' => $escaped . '%', ':s2' => '% ' . $escaped . '%'];
        }
        return $this->engine->readOnly(function () use ($sql, $key, $label, $sort, $from, $where, $params, $r): array {
            $rows = $this->engine->fetch(
                "SELECT $key AS k, MIN($label) AS l, MIN($sort) AS s$from$where GROUP BY $key ORDER BY s, k LIMIT " . (int) $r['limit'] . ' OFFSET ' . (int) $r['offset'],
                $params
            );
            $total = $this->engine->fetch("SELECT count(DISTINCT $key) AS n$from$where", $params);
            $members = [];
            foreach ($rows as $row) {
                $members[] = ['key' => (string) $row['k'], 'label' => (string) $row['l']];
            }
            return ['dimension' => $r['dimension'], 'level' => $r['level'], 'members' => $members, 'total' => (int) ($total[0]['n'] ?? 0)];
        });
    }

    /** The label of one member, or null. */
    public function label(string $cube, string $dimension, string $level, string $key): ?string
    {
        $sql = $this->engine->sqlBuilder();
        $keyCol = $sql->keyExpr($dimension, $level);
        $rows = $this->engine->readOnly(fn(): array => $this->engine->fetch(
            'SELECT MIN(' . $sql->labelExpr($dimension, $level) . ') AS l FROM ' . $sql->dimensionFrom($dimension) . " WHERE $keyCol = :k",
            [':k' => $key]
        ));
        return isset($rows[0]['l']) ? (string) $rows[0]['l'] : null;
    }
}
