<?php

/**
 * Prepare VM rows and the two native OS catalogs from the same boot-image observations.
 *
 * @copyright   Copyright (C) 2026 Björn Rudner
 * @license     https://www.gnu.org/licenses/gpl-3.0.en.html
 */

declare(strict_types=1);

namespace BR\IonosCloud\Collector;

/**
 * Prepare VM rows and the two native OS catalogs from the same boot-image observations.
 *
 * Responsibilities:
 * - Build VM OS attributes and distinct family and version rows from boot-image observations.
 *
 * Notes:
 * - Ambiguous classifications are withheld from the OS catalogs.
 *
 * @since 0.3.0
 */
final class VmOperatingSystems
{
    /**
     * Map boot-image observations to VM attributes and deduplicated native OS family and version rows.
     *
     * @param list<array<array-key, mixed>> $aServers Validated provider VM rows, with their original VDC and VM UUIDs.
     * @param array<array-key, mixed> $aImages Boot-image or boot-volume licence evidence indexed by VDC and VM UUID.
     * @param callable(string):?string $mapFamily Configured Base OS family mapping.
     * @param callable(string):?string $mapVersion Configured Base OS version mapping.
     * @return array{servers:list<array<array-key, mixed>>,families:list<array<array-key,
     *     mixed>>,versions:list<array<array-key, mixed>>} Enriched VM rows and the two native OS catalogs.
     */
    public static function Prepare(array $aServers, array $aImages, callable $mapFamily, callable $mapVersion): array
    {
        $families = [];
        $versions = [];
        foreach ($aServers as $index => $server) {
            $image = $aImages[$server['virtualhost_id']][$server['provider_resource_id']] ?? [];
            $names = isset($image['bootVolumeLicenceType'])
                ? [$image['bootVolumeLicenceType']]
                : [$image['name'] ?? '', ...array_values($image['imageAliases'] ?? [])];
            $family = self::UniqueMapping(
                [...$names, $image['licenceType'] ?? ''],
                $mapFamily,
                ['Ubuntu' => 'Ubuntu server', 'Windows' => 'Windows server']
            );
            $version = $family === null ? null : self::UniqueMapping($names, $mapVersion);
            $aServers[$index]['osfamily_id'] = $family;
            $aServers[$index]['osversion_id'] = $version;
            if ($family !== null) {
                $families[$family] = ['primary_key' => $family, 'name' => $family];
            }
            if ($version !== null) {
                $versions[$family][$version] = [
                    'primary_key' => $family.'_'.$version,
                    'name' => $version,
                    'osfamily_id' => $family,
                ];
            }
        }
        $versionRows = [];
        foreach ($versions as $familyVersions) {
            array_push($versionRows, ...array_values($familyVersions));
        }
        return ['servers' => $aServers, 'families' => array_values($families), 'versions' => $versionRows];
    }

    /**
     * Return a single classification. A general alias may accompany an explicit server image.
     *
     * @param list<string> $aValues Observed boot-image names, licence types or aliases to classify.
     * @param callable(string):?string $map Configured mapping from a provider string to an iTop catalog name.
     * @param array<string,string> $aSpecificFamilies Native catalog pairs with a distinct server family.
     * @return string|null Single unambiguous catalog name, or null when no unique mapping remains.
     */
    private static function UniqueMapping(array $aValues, callable $map, array $aSpecificFamilies = []): ?string
    {
        $matches = [];
        foreach (array_unique($aValues) as $value) {
            if ($value !== '') {
                $mapped = $map($value);
                if ($mapped !== null && $mapped !== '') {
                    $matches[$mapped] = $mapped;
                }
            }
        }
        foreach ($aSpecificFamilies as $general => $server) {
            if (isset($matches[$server])) {
                unset($matches[$general]);
            }
        }
        return count($matches) === 1 ? reset($matches) : null;
    }
}
