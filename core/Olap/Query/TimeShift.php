<?php
declare(strict_types=1);

namespace Olap\Query;

use DateTimeImmutable;

/**
 * Moves a Time member key back or forward by one period or one year, for the previous-period and previous-year
 * comparisons. Returns null when the member has no counterpart (for example ISO week 53 in a year with 52 weeks).
 */
final class TimeShift
{
    /** @param int $dir -1 for the earlier member, +1 to bring an earlier member forward */
    public static function shift(string $level, string $key, string $mode, int $dir): ?string
    {
        $year = $mode === 'previous_year';
        switch ($level) {
            case 'year':
            case 'iso_year':
                return ctype_digit($key) ? (string) ((int) $key + $dir) : null;
            case 'quarter':
                if (!preg_match('/^(\d{4})-Q([1-4])$/', $key, $m)) {
                    return null;
                }
                $i = (int) $m[1] * 4 + ((int) $m[2] - 1) + $dir * ($year ? 4 : 1);
                return intdiv($i, 4) . '-Q' . (($i % 4) + 1);
            case 'month':
                if (!preg_match('/^(\d{4})-(\d{2})$/', $key, $m)) {
                    return null;
                }
                $i = (int) $m[1] * 12 + ((int) $m[2] - 1) + $dir * ($year ? 12 : 1);
                return sprintf('%04d-%02d', intdiv($i, 12), ($i % 12) + 1);
            case 'day':
                return self::shiftDay($key, $year, $dir);
            case 'week':
                return self::shiftWeek($key, $year, $dir);
            default:
                return null;
        }
    }

    private static function shiftDay(string $key, bool $year, int $dir): ?string
    {
        if (!preg_match('/^(\d{4})(\d{2})(\d{2})$/', $key, $m)) {
            return null;
        }
        [$y, $mo, $d] = [(int) $m[1], (int) $m[2], (int) $m[3]];
        if (!checkdate($mo, $d, $y)) {
            return null;
        }
        if ($year) {
            $y += $dir;
            $d = min($d, (int) (new DateTimeImmutable(sprintf('%04d-%02d-01', $y, $mo)))->format('t'));
            return sprintf('%04d%02d%02d', $y, $mo, $d);
        }
        return (new DateTimeImmutable(sprintf('%04d-%02d-%02d', $y, $mo, $d)))->modify(($dir < 0 ? '-1' : '+1') . ' day')->format('Ymd');
    }

    private static function shiftWeek(string $key, bool $year, int $dir): ?string
    {
        if (!preg_match('/^(\d{4})-W(\d{2})$/', $key, $m)) {
            return null;
        }
        [$y, $w] = [(int) $m[1], (int) $m[2]];
        $base = (new DateTimeImmutable('2000-01-01'))->setISODate($y, $w);
        if ((int) $base->format('o') !== $y || (int) $base->format('W') !== $w) {
            return null;
        }
        if ($year) {
            $target = (new DateTimeImmutable('2000-01-01'))->setISODate($y + $dir, $w);
            if ((int) $target->format('o') !== $y + $dir || (int) $target->format('W') !== $w) {
                return null;
            }
            return sprintf('%04d-W%02d', $y + $dir, $w);
        }
        $moved = $base->modify(($dir < 0 ? '-7' : '+7') . ' days');
        return sprintf('%04d-W%02d', (int) $moved->format('o'), (int) $moved->format('W'));
    }
}
