<?php

declare(strict_types=1);

namespace BR\IonosCloud\Collector;

require_once __DIR__ . '/VmInventory.php';

/** Resolve the original boot image of each server using the current compute snapshot. */
final class VmBootImages
{
    /** Compute collection of visible images. */
    public const IMAGES = '/images';

    /** Volumes are scoped to their VDC, including those attached to a server. */
    public const VOLUMES = '/datacenters/{datacenterId}/volumes';

    /**
     * @param array<string,mixed> $report Inventory from a single compute API base.
     * @return array<string,array<string,array{name?:string,imageAliases?:list<string>,licenceType?:string,bootVolumeLicenceType?:string}>> OS evidence by VDC and VM UUID.
     */
    public static function byServer(array $report): array
    {
        $scopes = [];
        $bases = [];
        foreach ($report['scopes'] as $scope) {
            $template = $scope['template'];
            if ($scope['product'] !== 'compute' || !in_array($template, [self::IMAGES, self::VOLUMES, VmInventory::TEMPLATE], true)) {
                continue;
            }
            $bases[$scope['base'] ?? ''] = true;
            $scopes[$template][$scope['path']][] = $scope;
        }
        if (count($bases) !== 1) {
            return [];
        }

        $images = self::items($scopes[self::IMAGES][self::IMAGES] ?? []);
        if ($images === null) {
            return [];
        }
        $result = [];
        foreach ($scopes[VmInventory::TEMPLATE] ?? [] as $path => $serverScopes) {
            if (!preg_match('~^/datacenters/([^/]+)/servers$~D', $path, $parts)) {
                continue;
            }
            $vdc = VmInventory::uuid($parts[1]);
            if ($vdc === null) {
                continue;
            }
            $volumes = self::items($scopes[self::VOLUMES][dirname($path) . '/volumes'] ?? []);
            foreach (self::items($serverScopes) ?? [] as $server => $attributes) {
                $volumeId = VmInventory::uuid($attributes['bootVolumeId'] ?? null);
                $volume = $volumes[$volumeId] ?? null;
                if ($volume === null) {
                    continue;
                }
                $imageId = VmInventory::uuid($volume['image'] ?? null);
                if ($imageId === null && isset($volume['image'])) {
                    continue;
                }
                if ($imageId === null || !array_key_exists($imageId, $images)) {
                    $licence = $volume['licenceType'] ?? '';
                    if (in_array($licence, ['WINDOWS', 'WINDOWS2016', 'WINDOWS2019', 'WINDOWS2022', 'WINDOWS2025', 'RHEL'], true)) {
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
     * @param list<array> $scopes Listings for the same concrete collection path.
     * @return array<string,array|null>|null Attributes by UUID, with null for a duplicate UUID or an incomplete listing.
     */
    private static function items(array $scopes): ?array
    {
        if (count($scopes) !== 1 || !$scopes[0]['complete']) {
            return null;
        }
        $items = [];
        foreach ($scopes[0]['items'] as $row) {
            $id = VmInventory::uuid($row['id']);
            if ($id !== null) {
                $items[$id] = array_key_exists($id, $items) ? null : $row['attributes'];
            }
        }
        return $items;
    }
}
