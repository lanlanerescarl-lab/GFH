<?php
declare(strict_types=1);

namespace Olap\Query;

/**
 * The raw result of a query before ratios are calculated: axis members and, for each cell, the additive components
 * (sums, distinct counts, end-of-period values). Ratios are calculated from these AFTER any merge (for example across
 * organizations), never averaged.
 */
final class ComponentGrid
{
    /** @var array<string,array{prefix:int, keys:list<string>, labels:list<string>, sorts:list<mixed>}> */
    public array $rowMembers = [];
    /** @var array<string,array{prefix:int, keys:list<string>, labels:list<string>, sorts:list<mixed>}> */
    public array $colMembers = [];
    /** @var array<string,array<string,array<string,float|null>>> */
    public array $cells = [];
    public int $dbRows = 0;
    public bool $cutByDatabaseLimit = false;
    /** @var list<array{code:string, message:string}> */
    public array $warnings = [];
    public ?string $asOf = null;
    public int $elapsedMs = 0;

    public function __construct(public readonly int $nRows, public readonly int $nCols)
    {
    }

    /**
     * Adds one database row. $components are the component names present in the row as m_{name} columns.
     *
     * @param array<string,mixed> $row
     * @param list<string> $components
     */
    public function addRow(array $row, array $components): void
    {
        $this->dbRows++;
        $total = $this->nRows + $this->nCols;
        $g = (int) $row['g'];
        $rowPrefix = 0;
        $colPrefix = 0;
        for ($j = 0; $j < $total; $j++) {
            $summedAway = (($g >> ($total - 1 - $j)) & 1) === 1;
            if (!$summedAway) {
                if ($j < $this->nRows) {
                    $rowPrefix++;
                } else {
                    $colPrefix++;
                }
            }
        }
        $rid = $this->register($this->rowMembers, $row, 0, $rowPrefix);
        $cid = $this->register($this->colMembers, $row, $this->nRows, $colPrefix);
        foreach ($components as $name) {
            $v = $row['m_' . $name] ?? null;
            $this->cells[$rid][$cid][$name] = $v === null ? null : (float) $v;
        }
    }

    /**
     * @param array<string,array<string,mixed>> $members
     * @param array<string,mixed> $row
     */
    private function register(array &$members, array $row, int $offset, int $prefix): string
    {
        $keys = [];
        $labels = [];
        $sorts = [];
        for ($i = 0; $i < $prefix; $i++) {
            $keys[] = (string) $row['k' . ($offset + $i)];
            $labels[] = (string) $row['l' . ($offset + $i)];
            $sorts[] = $row['s' . ($offset + $i)];
        }
        $id = self::memberId($prefix, $keys);
        if (!isset($members[$id])) {
            $members[$id] = ['prefix' => $prefix, 'keys' => $keys, 'labels' => $labels, 'sorts' => $sorts];
        }
        return $id;
    }

    /** @param list<string> $keys */
    public static function memberId(int $prefix, array $keys): string
    {
        return $prefix . '|' . json_encode($keys, JSON_UNESCAPED_UNICODE);
    }

    /**
     * A copy whose members have been re-keyed by $f(axis, index, key): used to line up the previous period.
     * A member for which $f returns null is dropped.
     *
     * @param callable(string,int,string):?string $f axis is 'rows' or 'columns', index the level position
     */
    public function rekeyed(callable $f): self
    {
        $copy = new self($this->nRows, $this->nCols);
        $copy->asOf = $this->asOf;
        $rowMap = $this->rekeyMembers($this->rowMembers, 'rows', $f, $copy->rowMembers);
        $colMap = $this->rekeyMembers($this->colMembers, 'columns', $f, $copy->colMembers);
        foreach ($this->cells as $rid => $byCol) {
            if (!isset($rowMap[$rid])) {
                continue;
            }
            foreach ($byCol as $cid => $comps) {
                if (isset($colMap[$cid])) {
                    $copy->cells[$rowMap[$rid]][$colMap[$cid]] = $comps;
                }
            }
        }
        return $copy;
    }

    /**
     * @param array<string,array<string,mixed>> $members
     * @param array<string,array<string,mixed>> $target
     * @return array<string,string> old id => new id
     */
    private function rekeyMembers(array $members, string $axis, callable $f, array &$target): array
    {
        $map = [];
        foreach ($members as $id => $m) {
            $keys = [];
            $drop = false;
            foreach ($m['keys'] as $i => $key) {
                $new = $f($axis, $i, $key);
                if ($new === null) {
                    $drop = true;
                    break;
                }
                $keys[] = $new;
            }
            if ($drop) {
                continue;
            }
            $newId = self::memberId($m['prefix'], $keys);
            $target[$newId] = ['keys' => $keys] + $m;
            $map[$id] = $newId;
        }
        return $map;
    }
}
