<?php

declare(strict_types=1);

namespace BR\IonosCloud\Collector;

/** Prepare VM rows and the two native OS catalogs from the same boot-image observations. */
final class VmOperatingSystems
{
    /**
     * @param list<array> $servers Validated provider VM rows, with their original VDC and VM UUIDs.
     * @param array $images Boot-image or boot-volume licence evidence indexed by VDC and VM UUID.
     * @param callable(string):?string $mapFamily Configured Base OS family mapping.
     * @param callable(string):?string $mapVersion Configured Base OS version mapping.
     * @return array{servers:list<array>,families:list<array>,versions:list<array>}
     */
    public static function prepare(array $servers, array $images, callable $mapFamily, callable $mapVersion): array
    {
        $families = [];
        $versions = [];
        foreach ($servers as $index => $server) {
            $image = $images[$server['virtualhost_id']][$server['provider_resource_id']] ?? [];
            $names = isset($image['bootVolumeLicenceType'])
                ? [$image['bootVolumeLicenceType']]
                : [$image['name'] ?? '', ...($image['imageAliases'] ?? [])];
            $family = self::uniqueMapping([...$names, $image['licenceType'] ?? ''], $mapFamily,
                ['Ubuntu' => 'Ubuntu server', 'Windows' => 'Windows server']);
            $version = $family === null ? null : self::uniqueMapping($names, $mapVersion);
            $servers[$index]['osfamily_id'] = $family;
            $servers[$index]['osversion_id'] = $version;
            if ($family !== null) {
                $families[$family] = ['primary_key' => $family, 'name' => $family];
            }
            if ($version !== null) {
                $versions[$family][$version] = [
                    'primary_key' => $family . '_' . $version,
                    'name' => $version,
                    'osfamily_id' => $family,
                ];
            }
        }
        $versionRows = [];
        foreach ($versions as $familyVersions) {
            array_push($versionRows, ...array_values($familyVersions));
        }
        return ['servers' => $servers, 'families' => array_values($families), 'versions' => $versionRows];
    }

    /**
     * Return a single classification. A general alias may accompany an explicit server image.
     * @param array<string,string> $specificFamilies Native catalog pairs with a distinct server family.
     */
    private static function uniqueMapping(array $values, callable $map, array $specificFamilies = []): ?string
    {
        $matches = [];
        foreach (array_unique($values) as $value) {
            if ($value !== '') {
                $mapped = $map($value);
                if ($mapped !== null && $mapped !== '') {
                    $matches[$mapped] = $mapped;
                }
            }
        }
        foreach ($specificFamilies as $general => $server) {
            if (isset($matches[$server])) {
                unset($matches[$general]);
            }
        }
        return count($matches) === 1 ? reset($matches) : null;
    }
}
