<?php
declare(strict_types=1);

namespace Olap\Query;

use InvalidArgumentException;

/** The module's limits. The host passes overrides; everything has a safe default. */
final class Settings
{
    public const DEFAULTS = [
        'max_cells' => 5000,
        'statement_timeout_ms' => 10000,
        'max_date_range_days' => 1100,
        'max_axis_levels' => 3,
        'max_measures' => 8,
        'max_filter_values' => 500,
        'drill_page_size_default' => 50,
        'drill_page_size_max' => 200,
        'member_search_limit' => 50,
        'csv_max_rows' => 50000,
        'stale_after_hours' => 24,
        'cost_warning_below_pct' => 95,
        'group_org_timeout_ms' => 8000,
        'work_mem_mb' => 32,
    ];

    /** @var array<string,int> */
    private array $values;

    /** @param array<string,int|float> $overrides */
    public function __construct(array $overrides = [])
    {
        $this->values = self::DEFAULTS;
        foreach ($overrides as $key => $value) {
            if (!array_key_exists($key, self::DEFAULTS)) {
                throw new InvalidArgumentException("Unknown setting '$key'.");
            }
            if (!is_numeric($value) || $value <= 0) {
                throw new InvalidArgumentException("Setting '$key' must be a positive number.");
            }
            $this->values[$key] = (int) $value;
        }
    }

    public function get(string $key): int
    {
        return $this->values[$key];
    }

    /** @param array<string,int|float> $overrides */
    public function with(array $overrides): self
    {
        return new self(array_merge($this->values, $overrides));
    }

    /** The most rows the database may return for one aggregate query (a safety net behind the cell limit). */
    public function hardRowLimit(): int
    {
        return $this->values['max_cells'] * 4 + 1000;
    }
}
