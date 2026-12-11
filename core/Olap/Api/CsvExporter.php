<?php
declare(strict_types=1);

namespace Olap\Api;

/**
 * Turns a query result into CSV text. Numbers are written as plain numbers. Every TEXT cell that begins with = + - @
 * (or a tab or carriage return) gets a single quote put in front of it, so a spreadsheet cannot run it as a formula.
 * Lines end with CRLF and fields are quoted as RFC 4180 asks.
 */
final class CsvExporter
{
    /**
     * @param array<string,mixed> $data the data part of a query response
     */
    public static function fromResult(array $data): string
    {
        $rowLevels = $data['axes']['rows']['levels'];
        $colMembers = $data['axes']['columns']['members'];
        $hasColumns = $data['axes']['columns']['levels'] !== [];
        $measures = $data['measures'];

        $header = array_map(static fn(array $l): string => (string) $l['label'], $rowLevels);
        if ($header === []) {
            $header = ['Total'];
        }
        foreach ($colMembers as $cm) {
            $colLabel = $cm['kind'] === 'total' ? 'Total' : implode(' / ', array_filter($cm['labels'], static fn($x): bool => $x !== ''));
            foreach ($measures as $m) {
                $header[] = $hasColumns ? $colLabel . ' - ' . $m['label'] : (string) $m['label'];
            }
        }

        $byCell = [];
        foreach ($data['cells'] as $cell) {
            $byCell[$cell['r']][$cell['c']] = $cell['v'];
        }

        $lines = [self::line(array_map([self::class, 'text'], $header))];
        foreach ($data['axes']['rows']['members'] as $r => $rm) {
            $row = [];
            foreach (array_pad($rm['labels'], max(1, count($rowLevels)), '') as $label) {
                $row[] = self::text((string) $label);
            }
            foreach ($colMembers as $c => $_) {
                foreach ($measures as $mi => $m) {
                    $row[] = self::number($byCell[$r][$c][$mi] ?? null, (int) $m['decimals']);
                }
            }
            $lines[] = self::line($row);
        }
        return implode('', $lines);
    }

    /** A text cell, made safe against spreadsheet formulas. */
    public static function text(string $value): string
    {
        if ($value !== '' && str_contains("=+-@\t\r", $value[0])) {
            return "'" . $value;
        }
        return $value;
    }

    private static function number(int|float|null $value, int $decimals): string
    {
        return $value === null ? '' : number_format((float) $value, $decimals, '.', '');
    }

    /** @param list<string> $cells */
    private static function line(array $cells): string
    {
        $out = [];
        foreach ($cells as $cell) {
            $out[] = preg_match('/[",\r\n]/', $cell) ? '"' . str_replace('"', '""', $cell) . '"' : $cell;
        }
        return implode(',', $out) . "\r\n";
    }
}
