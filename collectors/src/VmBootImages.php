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
     * @return array<string,array<string,array{name:string,imageAliases:list<string>,licenceType:string}>> Image evidence by VDC and VM UUID.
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
            foreach (self::items($serverScopes) as $server => $attributes) {
                $volume = VmInventory::uuid($attributes['bootVolumeId'] ?? null);
                $imageId = VmInventory::uuid($volumes[$volume]['image'] ?? null);
                $image = $images[$imageId] ?? null;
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
     * @return array<string,array> Projected attributes of uniquely identified resources.
     */
    private static function items(array $scopes): array
    {
        if (count($scopes) !== 1 || !$scopes[0]['complete']) {
            return [];
        }
        $items = [];
        foreach ($scopes[0]['items'] as $row) {
            $id = VmInventory::uuid($row['id']);
            if ($id !== null) {
                $items[$id] = array_key_exists($id, $items) ? null : $row['attributes'];
            }
        }
        return array_filter($items, static fn (?array $attributes): bool => $attributes !== null);
    }
}
