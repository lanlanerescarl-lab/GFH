<?php
declare(strict_types=1);

namespace Olap\Catalog;

use InvalidArgumentException;
use JsonException;
use Olap\Query\OlapException;
use Olap\Query\RequestValidator;
use Olap\Query\Settings;
use PDO;
use RuntimeException;

/**
 * Loads the core catalog and the fragments in a catalog.d folder (docs/olap/catalog.md, section 8). A fragment adds a
 * cube, or levels and joins to an existing dimension, without any change to the engine.
 *
 * Merge rules: a fragment may ADD cubes, levels, hierarchies, joins, derived measures and presets. It may not change
 * or replace anything that exists, and a level it adds is never conformed. A fragment that breaks a rule is skipped
 * with a warning and the module keeps working with the rest. A broken CORE catalog stops everything.
 */
final class CatalogLoader
{
    private const FRAGMENT_KEYS = ['fragment', 'description', 'catalog_version', 'requires', 'dimension_extensions', 'cubes', 'derived_measures', 'presets'];

    /** @var list<string> */
    private array $warnings = [];
    /** @var list<string> */
    private array $loaded = [];
    /** @var list<string> */
    private array $skipped = [];

    /**
     * @param string|null $fragmentDir a catalog.d folder, or null for none
     * @param list<string> $enabledExtensions extension keys the host reports as enabled for this organization
     * @param PDO|null $pdo when given, tables and columns of each fragment are checked against the database too
     */
    public function load(string $corePath, ?string $fragmentDir = null, array $enabledExtensions = [], ?PDO $pdo = null): Catalog
    {
        $this->warnings = $this->loaded = $this->skipped = [];
        $core = Catalog::load($corePath);
        $problems = CatalogValidator::validate($core, $pdo);
        if ($problems !== []) {
            throw new InvalidArgumentException('The core catalog is not sound: ' . implode(' ', $problems));
        }
        $data = $core->toArray();

        if ($fragmentDir === null || !is_dir($fragmentDir)) {
            return $core;
        }
        $files = glob(rtrim($fragmentDir, '/') . '/*.json') ?: [];
        sort($files, SORT_STRING);
        foreach ($files as $file) {
            $name = basename($file);
            try {
                $fragment = $this->read($file);
                $required = $fragment['requires']['extension'] ?? null;
                if ($required !== null && !in_array($required, $enabledExtensions, true)) {
                    $this->skipped[] = "$name (needs the extension '$required')";
                    continue;
                }
                $merged = $this->merge($data, $fragment);
                $candidate = new Catalog($merged);
                $problems = CatalogValidator::validate($candidate, $pdo);
                if ($problems !== []) {
                    throw new RuntimeException(implode(' ', $problems));
                }
                $this->checkPresets($candidate, $fragment);
                $data = $merged;
                $this->loaded[] = $name;
            } catch (RuntimeException | InvalidArgumentException | JsonException | OlapException $e) {
                $this->warnings[] = "The fragment $name was not loaded: " . $e->getMessage();
            }
        }
        return new Catalog($data);
    }

    /** @return list<string> */
    public function warnings(): array
    {
        return $this->warnings;
    }

    /** @return list<string> */
    public function loaded(): array
    {
        return $this->loaded;
    }

    /** @return list<string> fragments left out because their extension is not enabled */
    public function skipped(): array
    {
        return $this->skipped;
    }

    /** @return array<string,mixed> */
    private function read(string $file): array
    {
        $f = json_decode((string) file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($f)) {
            throw new RuntimeException('It is not a JSON object.');
        }
        foreach (array_keys($f) as $key) {
            if (!in_array($key, self::FRAGMENT_KEYS, true)) {
                throw new RuntimeException("It has the unknown section '$key'.");
            }
        }
        if (!isset($f['fragment']) || !preg_match('/^[a-z][a-z0-9_]{0,39}$/', (string) $f['fragment'])) {
            throw new RuntimeException("It needs a 'fragment' name made of lower-case letters, digits and underscores.");
        }
        if (($f['catalog_version'] ?? 1) !== 1) {
            throw new RuntimeException('It is written for a newer catalog version than this module understands.');
        }
        return $f;
    }

    /**
     * @param array<string,mixed> $data
     * @param array<string,mixed> $fragment
     * @return array<string,mixed>
     */
    private function merge(array $data, array $fragment): array
    {
        foreach (($fragment['dimension_extensions'] ?? []) as $dim => $ext) {
            if (!isset($data['dimensions'][$dim])) {
                throw new RuntimeException("It extends the unknown dimension '$dim'.");
            }
            foreach (($ext['joins'] ?? []) as $join) {
                $data['dimensions'][$dim]['joins'][] = $join;
            }
            foreach (($ext['levels'] ?? []) as $lName => $level) {
                if (isset($data['dimensions'][$dim]['levels'][$lName])) {
                    throw new RuntimeException("The level '$dim.$lName' already exists, and a fragment cannot change an existing level.");
                }
                if (!empty($level['conformed'])) {
                    throw new RuntimeException("The level '$dim.$lName' cannot be conformed: it exists in some organizations only.");
                }
                $level['conformed'] = false;
                $data['dimensions'][$dim]['levels'][$lName] = $level;
            }
            foreach (($ext['hierarchies'] ?? []) as $hName => $levels) {
                if (isset($data['dimensions'][$dim]['hierarchies'][$hName])) {
                    throw new RuntimeException("The hierarchy '$dim.$hName' already exists.");
                }
                $data['dimensions'][$dim]['hierarchies'][$hName] = $levels;
            }
        }
        foreach (($fragment['cubes'] ?? []) as $cName => $cube) {
            if (isset($data['cubes'][$cName])) {
                throw new RuntimeException("The cube '$cName' already exists, and a fragment cannot change a core cube.");
            }
            $cube['group'] = false; // an extension cube is not offered across organizations
            $data['cubes'][$cName] = $cube;
        }
        foreach (($fragment['derived_measures'] ?? []) as $name => $d) {
            if (isset($data['derived_measures'][$name])) {
                throw new RuntimeException("The derived measure '$name' already exists.");
            }
            $data['derived_measures'][$name] = $d;
        }
        $keys = array_column($data['presets'] ?? [], 'key');
        foreach (($fragment['presets'] ?? []) as $preset) {
            if (in_array($preset['key'] ?? null, $keys, true)) {
                throw new RuntimeException("The preset '{$preset['key']}' already exists.");
            }
            $data['presets'][] = $preset;
        }
        return $data;
    }

    /** @param array<string,mixed> $fragment */
    private function checkPresets(Catalog $catalog, array $fragment): void
    {
        $validator = new RequestValidator($catalog, new Settings());
        foreach (($fragment['presets'] ?? []) as $preset) {
            if (($preset['request']['action'] ?? '') === 'query') {
                $validator->query($preset['request']);
            }
        }
    }
}
