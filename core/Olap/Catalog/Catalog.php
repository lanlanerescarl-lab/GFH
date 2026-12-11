<?php
declare(strict_types=1);

namespace Olap\Catalog;

use InvalidArgumentException;
use JsonException;

/**
 * The metadata catalog: the only place that knows table names, column names and SQL expressions.
 * Users send names from it. See docs/olap/catalog.md.
 */
final class Catalog
{
    /** @param array<string,mixed> $data */
    public function __construct(private array $data)
    {
        foreach (['dimensions', 'cubes'] as $section) {
            if (!isset($data[$section]) || !is_array($data[$section])) {
                throw new InvalidArgumentException("The catalog has no '$section' section.");
            }
        }
    }

    public static function load(string $path): self
    {
        if (!is_file($path)) {
            throw new InvalidArgumentException("Catalog file not found: $path");
        }
        try {
            $data = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new InvalidArgumentException('The catalog is not valid JSON: ' . $e->getMessage(), 0, $e);
        }
        return new self($data);
    }

    /** @return array<string,mixed> */
    public function toArray(): array
    {
        return $this->data;
    }

    public function schema(): string
    {
        return (string) ($this->data['schema'] ?? 'olap');
    }

    /** @return list<string> */
    public function cubeNames(): array
    {
        return array_keys($this->data['cubes']);
    }

    /** @return array<string,mixed>|null */
    public function cube(string $name): ?array
    {
        return $this->data['cubes'][$name] ?? null;
    }

    /** @return list<string> */
    public function dimensionNames(): array
    {
        return array_keys($this->data['dimensions']);
    }

    /** @return array<string,mixed>|null */
    public function dimension(string $name): ?array
    {
        return $this->data['dimensions'][$name] ?? null;
    }

    /** @return array<string,mixed>|null */
    public function level(string $dimension, string $level): ?array
    {
        return $this->data['dimensions'][$dimension]['levels'][$level] ?? null;
    }

    /** Cubes marked "group": false exist in some organizations only and are not offered across organizations. */
    public function isGroupCube(string $cube): bool
    {
        return ($this->data['cubes'][$cube]['group'] ?? true) !== false;
    }

    /**
     * The catalog as a Super Admin sees it: only conformed levels, only cubes that exist everywhere, only the presets
     * meant for group mode. A dimension with no conformed level disappears (Supplier).
     */
    public function groupView(): self
    {
        $d = $this->data;
        foreach ($d['dimensions'] as $dName => $dim) {
            $levels = array_filter($dim['levels'], static fn(array $l): bool => !empty($l['conformed']));
            if ($levels === []) {
                unset($d['dimensions'][$dName]);
                continue;
            }
            $hierarchies = [];
            foreach ($dim['hierarchies'] as $hName => $list) {
                $kept = array_values(array_filter($list, static fn(string $l): bool => isset($levels[$l])));
                if ($kept !== []) {
                    $hierarchies[$hName] = $kept;
                }
            }
            $d['dimensions'][$dName]['levels'] = $levels;
            $d['dimensions'][$dName]['hierarchies'] = $hierarchies;
            if (!isset($hierarchies[$dim['default_hierarchy'] ?? ''])) {
                $d['dimensions'][$dName]['default_hierarchy'] = array_key_first($hierarchies);
            }
            foreach (['org_mode_start_level', 'group_mode_start_level'] as $f) {
                if (isset($dim[$f]) && !isset($levels[$dim[$f]])) {
                    $d['dimensions'][$dName][$f] = array_key_first($levels);
                }
            }
        }
        foreach ($d['cubes'] as $cName => $cube) {
            if (($cube['group'] ?? true) === false) {
                unset($d['cubes'][$cName]);
                continue;
            }
            foreach (array_keys($cube['dimensions']) as $dName) {
                if (!isset($d['dimensions'][$dName])) {
                    unset($d['cubes'][$cName]['dimensions'][$dName]);
                }
            }
        }
        $d['presets'] = array_values(array_filter($d['presets'] ?? [], static fn(array $p): bool => in_array('group', $p['modes'] ?? [], true)));
        return new self($d);
    }

    public function cubeHasDimension(string $cube, string $dimension): bool
    {
        return isset($this->data['cubes'][$cube]['dimensions'][$dimension]);
    }

    /** @return array<string,mixed>|null */
    public function measure(string $cube, string $measure): ?array
    {
        return $this->data['cubes'][$cube]['measures'][$measure] ?? null;
    }

    /** @return array<string,mixed>|null */
    public function derivedMeasure(string $name): ?array
    {
        return $this->data['derived_measures'][$name] ?? null;
    }

    /** @return list<array<string,mixed>> */
    public function presets(): array
    {
        return $this->data['presets'] ?? [];
    }

    public function isConformed(string $dimension, string $level): bool
    {
        return (bool) ($this->data['dimensions'][$dimension]['levels'][$level]['conformed'] ?? false);
    }

    /** The date dimension of a cube (for example "time"). */
    public function dateDimension(string $cube): string
    {
        return (string) $this->data['cubes'][$cube]['date_dimension'];
    }

    /**
     * The hierarchy to use for a level. A level that sits in several hierarchies (Day) follows the hierarchy of a
     * level in $preferLevels (the drill path already taken), then the default hierarchy.
     *
     * @param list<string> $preferLevels
     */
    public function hierarchyFor(string $dimension, string $level, array $preferLevels = []): ?string
    {
        $hierarchies = $this->data['dimensions'][$dimension]['hierarchies'] ?? [];
        $holding = [];
        foreach ($hierarchies as $name => $levels) {
            if (in_array($level, $levels, true)) {
                $holding[] = $name;
            }
        }
        if ($holding === []) {
            return null;
        }
        if (count($holding) === 1) {
            return $holding[0];
        }
        foreach ($holding as $name) {
            foreach ($preferLevels as $prefer) {
                if ($prefer !== $level && in_array($prefer, $hierarchies[$name], true)) {
                    return $name;
                }
            }
        }
        $default = $this->data['dimensions'][$dimension]['default_hierarchy'] ?? null;
        return in_array($default, $holding, true) ? $default : $holding[0];
    }

    /** @param list<string> $preferLevels */
    public function levelBelow(string $dimension, string $level, array $preferLevels = []): ?string
    {
        $h = $this->hierarchyFor($dimension, $level, $preferLevels);
        if ($h === null) {
            return null;
        }
        $levels = $this->data['dimensions'][$dimension]['hierarchies'][$h];
        $i = array_search($level, $levels, true);
        return $levels[$i + 1] ?? null;
    }

    /** @param list<string> $preferLevels */
    public function levelAbove(string $dimension, string $level, array $preferLevels = []): ?string
    {
        $h = $this->hierarchyFor($dimension, $level, $preferLevels);
        if ($h === null) {
            return null;
        }
        $levels = $this->data['dimensions'][$dimension]['hierarchies'][$h];
        $i = array_search($level, $levels, true);
        return $i > 0 ? $levels[$i - 1] : null;
    }

    /** Depth of a level inside a hierarchy (0 = top), or null. */
    public function depthIn(string $dimension, string $hierarchy, string $level): ?int
    {
        $levels = $this->data['dimensions'][$dimension]['hierarchies'][$hierarchy] ?? [];
        $i = array_search($level, $levels, true);
        return $i === false ? null : (int) $i;
    }

    /**
     * The non-ratio measures a measure is made of: itself, or its numerator and denominator.
     *
     * @return list<string>
     */
    public function componentsOf(string $cube, string $measure): array
    {
        $m = $this->measure($cube, $measure);
        if ($m === null) {
            return [];
        }
        if (($m['kind'] ?? '') === 'ratio') {
            return array_values(array_unique(array_merge(
                $this->componentsOf($cube, (string) $m['numerator']),
                $this->componentsOf($cube, (string) $m['denominator'])
            )));
        }
        return [$measure];
    }
}
