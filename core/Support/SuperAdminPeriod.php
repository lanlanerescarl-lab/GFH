<?php

declare(strict_types=1);

namespace Gfh\Core\Support;

use Gfh\Core\Config\Config;

/**
 * Asia/Manila calendar period resolver for Super Admin Overview and Consolidated Reports (SA.3b-1).
 *
 * Supports Overview presets (today, month_to_date, last_30_days) and Report period types
 * (day, month, year, range), computing the immediately preceding period of the exact same
 * calendar-day length for comparison. Invalid input produces field errors, never exceptions.
 */
final class SuperAdminPeriod
{
    public const PRESET_TODAY = 'today';
    public const PRESET_MONTH_TO_DATE = 'month_to_date';
    public const PRESET_LAST_30_DAYS = 'last_30_days';

    public const TYPE_DAY = 'day';
    public const TYPE_MONTH = 'month';
    public const TYPE_YEAR = 'year';
    public const TYPE_RANGE = 'range';

    private const MIN_YEAR = 1970;
    private const MAX_YEAR = 2100;

    /**
     * @param array<string, string> $errors
     */
    private function __construct(
        public readonly bool $valid,
        public readonly array $errors,
        public readonly string $key,
        public readonly string $label,
        public readonly string $from,
        public readonly string $to,
        public readonly int $days,
        public readonly string $priorFrom,
        public readonly string $priorTo,
    ) {
    }

    public function isValid(): bool
    {
        return $this->valid;
    }

    /**
     * Converts any timestamp string or DateTimeInterface to its Asia/Manila calendar date (YYYY-MM-DD),
     * or returns null if the timestamp cannot be parsed.
     */
    public static function manilaDate(string|\DateTimeInterface $timestamp): ?string
    {
        $zone = self::manilaZone();
        if ($timestamp instanceof \DateTimeInterface) {
            return \DateTimeImmutable::createFromInterface($timestamp)->setTimezone($zone)->format('Y-m-d');
        }

        $trimmed = trim($timestamp);
        if ($trimmed === '') {
            return null;
        }

        try {
            return (new \DateTimeImmutable($trimmed))->setTimezone($zone)->format('Y-m-d');
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Resolves an Overview preset: today, month_to_date, or last_30_days in Asia/Manila.
     */
    public static function preset(string $preset, ?\DateTimeImmutable $now = null): self
    {
        $today = self::manilaToday($now);
        $normalized = strtolower(trim($preset));

        return match ($normalized) {
            self::PRESET_TODAY => self::fromBounds(
                self::PRESET_TODAY,
                'Today (' . $today->format('d M Y') . ')',
                $today,
                $today,
            ),
            self::PRESET_MONTH_TO_DATE => self::fromBounds(
                self::PRESET_MONTH_TO_DATE,
                'Month to date (' . $today->format('M Y') . ')',
                $today->setDate((int) $today->format('Y'), (int) $today->format('n'), 1),
                $today,
            ),
            self::PRESET_LAST_30_DAYS => self::fromBounds(
                self::PRESET_LAST_30_DAYS,
                'Last 30 days',
                $today->modify('-29 days'),
                $today,
            ),
            default => self::invalid(['period' => 'Choose Today, Month to date, or Last 30 days.']),
        };
    }

    /**
     * Resolves a single Asia/Manila calendar day (YYYY-MM-DD); null/empty defaults to today in Manila.
     */
    public static function day(?string $date = null, ?\DateTimeImmutable $now = null): self
    {
        $today = self::manilaToday($now);
        $raw = $date === null ? '' : trim($date);
        if ($raw === '') {
            return self::fromBounds(
                self::TYPE_DAY,
                $today->format('d M Y'),
                $today,
                $today,
            );
        }

        $parsed = self::parseCalendarDate($raw);
        if ($parsed === null) {
            return self::invalid([
                'date' => 'Enter a valid calendar date (YYYY-MM-DD), for example ' . $today->format('Y-m-d') . '.',
            ]);
        }

        return self::fromBounds(
            self::TYPE_DAY,
            $parsed->format('d M Y'),
            $parsed,
            $parsed,
        );
    }

    /**
     * Resolves a full Asia/Manila calendar month (YYYY-MM); null/empty defaults to the current Manila month.
     */
    public static function month(?string $month = null, ?\DateTimeImmutable $now = null): self
    {
        $today = self::manilaToday($now);
        $raw = $month === null ? '' : trim($month);
        if ($raw === '') {
            $raw = $today->format('Y-m');
        }

        if (preg_match('/^(\d{4})-(0[1-9]|1[0-2])$/', $raw, $matches) !== 1) {
            return self::invalid([
                'month' => 'Enter a valid month (YYYY-MM), for example ' . $today->format('Y-m') . '.',
            ]);
        }

        $year = (int) $matches[1];
        $monthNum = (int) $matches[2];
        if ($year < self::MIN_YEAR || $year > self::MAX_YEAR) {
            return self::invalid([
                'month' => 'Enter a month between ' . self::MIN_YEAR . ' and ' . self::MAX_YEAR . '.',
            ]);
        }

        $zone = self::manilaZone();
        $from = (new \DateTimeImmutable('today', $zone))->setDate($year, $monthNum, 1);
        $to = $from->modify('last day of this month');

        return self::fromBounds(
            self::TYPE_MONTH,
            $from->format('F Y'),
            $from,
            $to,
        );
    }

    /**
     * Resolves a full Asia/Manila calendar year (YYYY); null/empty defaults to the current Manila year.
     */
    public static function year(?string $year = null, ?\DateTimeImmutable $now = null): self
    {
        $today = self::manilaToday($now);
        $raw = $year === null ? '' : trim($year);
        if ($raw === '') {
            $raw = $today->format('Y');
        }

        if (preg_match('/^\d{4}$/', $raw) !== 1) {
            return self::invalid([
                'year' => 'Enter a four-digit year (YYYY), for example ' . $today->format('Y') . '.',
            ]);
        }

        $yearNum = (int) $raw;
        if ($yearNum < self::MIN_YEAR || $yearNum > self::MAX_YEAR) {
            return self::invalid([
                'year' => 'Enter a year between ' . self::MIN_YEAR . ' and ' . self::MAX_YEAR . '.',
            ]);
        }

        $zone = self::manilaZone();
        $from = (new \DateTimeImmutable('today', $zone))->setDate($yearNum, 1, 1);
        $to = (new \DateTimeImmutable('today', $zone))->setDate($yearNum, 12, 31);

        return self::fromBounds(
            self::TYPE_YEAR,
            (string) $yearNum,
            $from,
            $to,
        );
    }

    /**
     * Resolves an explicit inclusive Asia/Manila date range (YYYY-MM-DD to YYYY-MM-DD).
     */
    public static function range(?string $from, ?string $to, ?\DateTimeImmutable $now = null): self
    {
        $today = self::manilaToday($now);
        $example = $today->format('Y-m-d');
        $errors = [];

        $fromRaw = $from === null ? '' : trim($from);
        $toRaw = $to === null ? '' : trim($to);

        $fromDate = $fromRaw !== '' ? self::parseCalendarDate($fromRaw) : null;
        if ($fromDate === null) {
            $errors['from'] = 'Enter a valid start date (YYYY-MM-DD), for example ' . $example . '.';
        }

        $toDate = $toRaw !== '' ? self::parseCalendarDate($toRaw) : null;
        if ($toDate === null) {
            $errors['to'] = 'Enter a valid end date (YYYY-MM-DD), for example ' . $example . '.';
        }

        if ($errors !== []) {
            return self::invalid($errors);
        }

        /** @var \DateTimeImmutable $fromDate */
        /** @var \DateTimeImmutable $toDate */
        if ($fromDate > $toDate) {
            return self::invalid([
                'to' => 'End date must be on or after the start date.',
            ]);
        }

        $label = $fromDate->format('d M Y') === $toDate->format('d M Y')
            ? $fromDate->format('d M Y')
            : $fromDate->format('d M Y') . ' – ' . $toDate->format('d M Y');

        return self::fromBounds(self::TYPE_RANGE, $label, $fromDate, $toDate);
    }

    /**
     * Unified dispatcher for presets (today, month_to_date, last_30_days) and report period types (day, month, year, range).
     *
     * @param array<string, mixed> $input
     */
    public static function resolve(string $type, array $input = [], ?\DateTimeImmutable $now = null): self
    {
        $normalized = strtolower(trim($type));

        return match ($normalized) {
            self::PRESET_TODAY, self::PRESET_MONTH_TO_DATE, self::PRESET_LAST_30_DAYS => self::preset($normalized, $now),
            self::TYPE_DAY => self::day(is_string($input['date'] ?? null) ? $input['date'] : null, $now),
            self::TYPE_MONTH => self::month(is_string($input['month'] ?? null) ? $input['month'] : null, $now),
            self::TYPE_YEAR => self::year(is_string($input['year'] ?? null) ? $input['year'] : null, $now),
            self::TYPE_RANGE => self::range(
                is_string($input['from'] ?? null) ? $input['from'] : null,
                is_string($input['to'] ?? null) ? $input['to'] : null,
                $now,
            ),
            default => self::invalid(['period' => 'Choose a valid period type.']),
        };
    }

    /**
     * Every Asia/Manila calendar date (YYYY-MM-DD) in the current period, inclusive.
     *
     * @return list<string>
     */
    public function dates(): array
    {
        if (!$this->valid) {
            return [];
        }

        return self::enumerateDates($this->from, $this->to);
    }

    /**
     * Every Asia/Manila calendar date (YYYY-MM-DD) in the prior comparison period, inclusive.
     *
     * @return list<string>
     */
    public function priorDates(): array
    {
        if (!$this->valid) {
            return [];
        }

        return self::enumerateDates($this->priorFrom, $this->priorTo);
    }

    /** @return list<string> */
    private static function enumerateDates(string $from, string $to): array
    {
        $zone = self::manilaZone();
        $cursor = \DateTimeImmutable::createFromFormat('!Y-m-d', $from, $zone);
        $end = \DateTimeImmutable::createFromFormat('!Y-m-d', $to, $zone);
        if ($cursor === false || $end === false) {
            return [];
        }

        $dates = [];
        while ($cursor <= $end) {
            $dates[] = $cursor->format('Y-m-d');
            $cursor = $cursor->modify('+1 day');
        }

        return $dates;
    }

    private static function fromBounds(
        string $key,
        string $label,
        \DateTimeImmutable $from,
        \DateTimeImmutable $to,
    ): self {
        $days = (int) $from->diff($to)->days + 1;
        $priorTo = $from->modify('-1 day');
        $priorFrom = $priorTo->modify('-' . ($days - 1) . ' days');

        return new self(
            true,
            [],
            $key,
            $label,
            $from->format('Y-m-d'),
            $to->format('Y-m-d'),
            $days,
            $priorFrom->format('Y-m-d'),
            $priorTo->format('Y-m-d'),
        );
    }

    /** @param array<string, string> $errors */
    private static function invalid(array $errors): self
    {
        return new self(false, $errors, '', '', '', '', 0, '', '');
    }

    private static function manilaZone(): \DateTimeZone
    {
        return new \DateTimeZone(Config::TIMEZONE);
    }

    private static function manilaToday(?\DateTimeImmutable $now): \DateTimeImmutable
    {
        $zone = self::manilaZone();
        $instant = $now !== null ? $now->setTimezone($zone) : new \DateTimeImmutable('now', $zone);

        return \DateTimeImmutable::createFromFormat('!Y-m-d', $instant->format('Y-m-d'), $zone)
            ?: new \DateTimeImmutable('today', $zone);
    }

    private static function parseCalendarDate(string $value): ?\DateTimeImmutable
    {
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) !== 1) {
            return null;
        }

        $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d', $value, self::manilaZone());
        if ($parsed === false || $parsed->format('Y-m-d') !== $value) {
            return null;
        }

        return $parsed;
    }
}
