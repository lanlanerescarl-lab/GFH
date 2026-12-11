<?php
declare(strict_types=1);

namespace Olap\Api;

use Olap\Catalog\Catalog;
use Olap\Query\Settings;

/**
 * What the interface may know about the catalog: names, labels, kinds and formats. Never SQL expressions, table or
 * column names.
 */
final class CatalogPresenter
{
    /**
     * @param callable(string):bool $cubeAllowed
     * @param list<array{slug:string,name:string}>|null $organizations
     * @return array<string,mixed>
     */
    public static function present(Catalog $catalog, string $mode, Settings $settings, callable $cubeAllowed, ?array $organizations): array
    {
        $cubes = [];
        $allowedCubes = [];
        foreach ($catalog->cubeNames() as $name) {
            if (!$cubeAllowed($name)) {
                continue;
            }
            $allowedCubes[] = $name;
            $cube = $catalog->cube($name);
            $dimensions = [];
            foreach (array_keys($cube['dimensions']) as $dName) {
                $d = $catalog->dimension($dName);
                if ($d === null) {
                    continue;
                }
                $levels = [];
                foreach ($d['levels'] as $lName => $l) {
                    $levels[] = [
                        'name' => $lName, 'label' => $l['label'], 'conformed' => (bool) $l['conformed'],
                        'ordered' => (bool) ($l['ordered'] ?? false), 'key_type' => $l['key_type'] ?? 'text',
                        'labelled_keys' => ($l['group_key'] ?? '') === 'label',
                    ];
                }
                $dimensions[] = [
                    'name' => $dName, 'label' => $d['label'], 'levels' => $levels, 'hierarchies' => $d['hierarchies'],
                    'default_hierarchy' => $d['default_hierarchy'],
                    'start_level' => $d[$mode === 'group' ? 'group_mode_start_level' : 'org_mode_start_level'] ?? array_key_first($d['levels']),
                ];
            }
            $measures = [];
            foreach ($cube['measures'] as $mName => $m) {
                if (!empty($m['hidden'])) {
                    continue;
                }
                $measures[] = [
                    'key' => $mName, 'label' => $m['label'], 'kind' => $m['kind'], 'format' => $m['format'], 'decimals' => (int) $m['decimals'],
                    'unit' => match ($m['format']) { 'currency' => 'PHP', 'percent' => '%', default => '' },
                    'note' => $m['note'] ?? null,
                    'modes' => $m['kind'] === 'semi_additive' ? $m['modes'] : null,
                ];
            }
            $cubes[] = [
                'name' => $name, 'label' => $cube['label'], 'grain' => $cube['grain'], 'date_dimension' => $cube['date_dimension'],
                'dimensions' => $dimensions, 'measures' => $measures, 'default_measures' => $cube['default_measures'],
                'has_cost_completeness' => !empty($cube['cost_completeness']),
                'drill_through' => $mode === 'group' ? null : array_map(
                    static fn(array $c): array => ['key' => $c['key'], 'label' => $c['label'], 'type' => $c['type']],
                    $cube['drill_through']['columns']
                ),
            ];
        }
        $presets = [];
        foreach ($catalog->presets() as $p) {
            if (!in_array($mode, $p['modes'] ?? [], true)) {
                continue;
            }
            $cubesUsed = ($p['request']['action'] ?? '') === 'drill_across' ? array_keys($p['request']['measures']) : [$p['request']['cube']];
            if (array_diff($cubesUsed, $allowedCubes) !== []) {
                continue;
            }
            $presets[] = ['key' => $p['key'], 'title' => $p['title'], 'modes' => $p['modes'], 'view' => $p['view'], 'request' => $p['request']];
        }
        $derived = [];
        foreach ($catalog->toArray()['derived_measures'] ?? [] as $name => $d) {
            if (array_diff($d['cubes'], $allowedCubes) === []) {
                $derived[] = ['key' => $name, 'label' => $d['label'], 'cubes' => $d['cubes'], 'format' => $d['format'], 'decimals' => (int) $d['decimals']];
            }
        }
        return [
            'mode' => $mode,
            'settings' => ['max_cells' => $settings->get('max_cells'), 'drill_page_size_default' => $settings->get('drill_page_size_default'), 'drill_page_size_max' => $settings->get('drill_page_size_max')],
            'organizations' => $organizations,
            'cubes' => $cubes,
            'derived_measures' => $derived,
            'presets' => $presets,
        ];
    }
}
