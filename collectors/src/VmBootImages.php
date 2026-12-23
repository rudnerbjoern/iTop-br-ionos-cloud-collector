<?php

/**
 * Resolve the original boot image of each server using the current compute snapshot.
 *
 * @copyright   Copyright (C) 2026 Björn Rudner
 * @license     https://www.gnu.org/licenses/gpl-3.0.en.html
 */

declare(strict_types=1);

namespace BR\IonosCloud\Collector;

require_once __DIR__.'/VmInventory.php';

/**
 * Boot image discovery for the VM operating system catalogs.
 *
 * Responsibilities:
 * - Match each server's original boot volume to its image within the collected VDC inventory.
 *
 * Notes:
 * - A missing image mapping leaves OS classification unknown.
 *
 * @since 0.3.0
 */
final class VmBootImages
{
    /** Compute collection of visible images. */
    public const IMAGES = '/images';

    /** Volumes are scoped to their VDC, including those attached to a server. */
    public const VOLUMES = '/datacenters/{datacenterId}/volumes';

    /**
     * A failed list cannot establish first use of a shared OS catalog. An unmapped image is optional data.
     *
     * @param array<array-key, mixed> $aReport Shared compute inventory with the server, image and volume scope results.
     * @return array{complete:bool,noServers:bool} Whether all required inputs were available and all server lists were
     *     empty.
     */
    public static function CatalogCoverage(array $aReport): array
    {
        $required = ['/datacenters' => [], VmInventory::TEMPLATE => [], self::VOLUMES => [], self::IMAGES => []];
        $emptyServers = true;
        foreach ($aReport['scopes'] as $scope) {
            $template = $scope['template'];
            if ($scope['product'] !== 'compute' || !isset($required[$template])) {
                continue;
            }
            $required[$template][] = $scope['complete'];
            if ($template === VmInventory::TEMPLATE && $scope['items'] !== []) {
                $emptyServers = false;
            }
        }
        $complete = array_map(
            /**
             * Check that a prerequisite route supplied at least one scope and every scope completed.
             *
             * @param list<bool> $coverage Per-scope completeness flags for one required route.
             * @return bool True if the route has complete coverage.
             */
            static fn (array $coverage): bool => $coverage !== [] && !in_array(false, $coverage, true),
            $required
        );
        $noServers = $complete['/datacenters'] && $complete[VmInventory::TEMPLATE] && $emptyServers;
        return ['complete' => $noServers || !in_array(false, $complete, true), 'noServers' => $noServers];
    }

    /**
     * Resolve boot-image provenance per VM, falling back to the boot-volume licence when applicable.
     *
     * @param array<string,mixed> $aReport Inventory from a single compute API base.
     * @return array<string,array<string,array{
     *     name?:string,
     *     imageAliases?:list<string>,
     *     licenceType?:string,
     *     bootVolumeLicenceType?:string
     * }>> OS evidence by VDC and VM UUID.
     */
    public static function ByServer(array $aReport): array
    {
        $scopes = [];
        $bases = [];
        foreach ($aReport['scopes'] as $scope) {
            $template = $scope['template'];
            if (
                $scope['product'] !== 'compute' || !in_array(
                    $template,
                    [self::IMAGES, self::VOLUMES, VmInventory::TEMPLATE],
                    true
                )
            ) {
                continue;
            }
            $bases[$scope['base'] ?? ''] = true;
            $scopes[$template][$scope['path']][] = $scope;
        }
        if (count($bases) !== 1) {
            return [];
        }

        $images = self::Items($scopes[self::IMAGES][self::IMAGES] ?? []);
        if ($images === null) {
            return [];
        }
        $result = [];
        foreach ($scopes[VmInventory::TEMPLATE] ?? [] as $path => $serverScopes) {
            if (!preg_match('~^/datacenters/([^/]+)/servers$~D', $path, $parts)) {
                continue;
            }
            $vdc = VmInventory::Uuid($parts[1]);
            if ($vdc === null) {
                continue;
            }
            $volumes = self::Items($scopes[self::VOLUMES][dirname($path).'/volumes'] ?? []);
            foreach (self::Items($serverScopes) ?? [] as $server => $attributes) {
                $volumeId = VmInventory::Uuid($attributes['bootVolumeId'] ?? null);
                $volume = $volumes[$volumeId] ?? null;
                if ($volume === null) {
                    continue;
                }
                $imageId = VmInventory::Uuid($volume['image'] ?? null);
                if ($imageId === null && isset($volume['image'])) {
                    continue;
                }
                if ($imageId === null || !array_key_exists($imageId, $images)) {
                    $licence = $volume['licenceType'] ?? '';
                    if (
                        in_array(
                            $licence,
                            ['WINDOWS', 'WINDOWS2016', 'WINDOWS2019', 'WINDOWS2022', 'WINDOWS2025', 'RHEL'],
                            true
                        )
                    ) {
                        $result[$vdc][$server] = ['bootVolumeLicenceType' => $licence];
                    }
                    continue;
                }
                $image = $images[$imageId];
                if ($image === null || (isset($image['imageType']) && $image['imageType'] !== 'HDD')) {
                    continue;
                }
                $result[$vdc][$server] = [
                    'name' => $image['name'] ?? '',
                    'imageAliases' => $image['imageAliases'] ?? [],
                    'licenceType' => $image['licenceType'] ?? '',
                ];
            }
        }
        return $result;
    }

    /**
     * Index a single complete listing. Ambiguous IDs supply no provenance.
     *
     * @param list<array<array-key, mixed>> $aScopes Listings for the same concrete collection path.
     * @return array<string,array<array-key, mixed>|null>|null Attributes by UUID, with null entries for duplicate IDs.
     *     A missing, repeated or incomplete listing returns null.
     */
    private static function Items(array $aScopes): ?array
    {
        if (count($aScopes) !== 1 || !$aScopes[0]['complete']) {
            return null;
        }
        $items = [];
        foreach ($aScopes[0]['items'] as $row) {
            $id = VmInventory::Uuid($row['id']);
            if ($id !== null) {
                $items[$id] = array_key_exists($id, $items) ? null : $row['attributes'];
            }
        }
        return $items;
    }
}
