<?php

/**
 * Project a single compute snapshot into authoritative volume and attachment sources.
 *
 * @copyright   Copyright (C) 2026 Björn Rudner
 * @license     https://www.gnu.org/licenses/gpl-3.0.en.html
 */

declare(strict_types=1);

namespace BR\IonosCloud\Collector;

use RuntimeException;

require_once __DIR__ . '/SourceInventory.php';
require_once __DIR__ . '/VmInventory.php';
require_once __DIR__ . '/VmBootImages.php';

/**
 * Project a single compute snapshot into authoritative volume and attachment sources.
 *
 * Responsibilities:
 *  - Project every disk reported by the VDC, including detached volumes.
 *  - Validate server-reported attachments before emitting volume and VM UUID pairs.
 *
 * Notes:
 *  - An attachment full load requires complete server lists with consistent disk ownership.
 */
final class VolumeInventory
{
    /** IONOS server-volume membership endpoint, independent of the VDC's list of disks. */
    public const ATTACHMENTS = '/datacenters/{datacenterId}/servers/{serverId}/volumes';

    /**
     * Return the attached and detached volumes of every observed virtual datacenter.
     *
     * @param array $report Compute inventory with the VDC volume lists.
     * @param list<array> $vdcs Owning Cloud rows with provider UUID and organization ID.
     * @return list<array> One native CI row per volume, including detached volumes.
     * @throws RuntimeException If coverage is incomplete or a disk identity or reported property is invalid.
     */
    public static function volumes(array $report, array $vdcs): array
    {
        $paths = [];
        foreach ($vdcs as $vdc) {
            $paths['/datacenters/' . strtolower($vdc['provider_resource_id']) . '/volumes'] = $vdc;
        }
        $rows = [];
        foreach (SourceInventory::collections($report, VmBootImages::VOLUMES, $paths, 'volume') as $path => $items) {
            $cloud = $paths[$path];
            foreach ($items as $item) {
                $id = VmInventory::uuid($item['id']);
                if ($id === null || isset($rows[$id])) {
                    throw new RuntimeException("Invalid or repeated IONOS volume UUID at $path.");
                }
                $properties = $item['attributes'];
                $name = self::text($properties['name'] ?? null, $id) ?? "Volume $id";
                $size = $properties['size'] ?? null;
                if ($size !== null && ((!is_int($size) && !is_float($size)) || !is_finite((float) $size) || $size <= 0)) {
                    throw new RuntimeException("Invalid capacity for IONOS volume $id at $path.");
                }
                $rows[$id] = ['primary_key' => $id, 'provider_resource_id' => $id,
                    'cloud_id' => strtolower($cloud['provider_resource_id']), 'org_id' => $cloud['org_id'],
                    'name' => $name, 'capacity_gb' => $size === null ? null : (string) $size,
                    'storage_class' => self::text($properties['type'] ?? null, $id), 'status' => 'production'];
            }
        }
        return array_values($rows);
    }

    /**
     * Return one UUID pair per attachment, only after all parent servers and lists agree.
     *
     * @param array $report Compute inventory with server-specific attachment lists.
     * @param list<array> $servers Observed VM rows identifying each server and its VDC.
     * @param list<array> $volumes Observed disk rows identifying each volume and its VDC.
     * @return list<array> Validated native attachment rows identified by volume and server UUIDs.
     * @throws RuntimeException If coverage is incomplete or a disk or its assignment cannot be identified uniquely.
     */
    public static function attachments(array $report, array $servers, array $volumes): array
    {
        $cloudByVolume = array_column($volumes, 'cloud_id', 'provider_resource_id');
        $paths = [];
        $serverCounts = array_count_values(array_column($servers, 'provider_resource_id'));
        foreach ($servers as $server) {
            $id = $server['provider_resource_id'];
            $paths['/datacenters/' . $server['virtualhost_id'] . "/servers/$id/volumes"] = $server;
        }
        $rows = [];
        foreach (SourceInventory::collections($report, self::ATTACHMENTS, $paths, 'volume') as $path => $items) {
            $server = $paths[$path];
            $serverId = $server['provider_resource_id'];
            if ($items !== [] && $serverCounts[$serverId] > 1) {
                throw new RuntimeException("Ambiguous IONOS server UUID $serverId for volume attachments at $path.");
            }
            foreach ($items as $item) {
                $id = VmInventory::uuid($item['id']);
                if ($id === null || ($cloudByVolume[$id] ?? null) !== $server['virtualhost_id']) {
                    throw new RuntimeException("Unknown IONOS volume {$item['id']} at $path.");
                }
                if (isset($rows[$id])) {
                    throw new RuntimeException("Conflicting attachment for IONOS volume $id on servers {$rows[$id]['virtualmachine_id']} and $serverId at $path.");
                }
                $rows[$id] = ['primary_key' => "$id/$serverId", 'volume_id' => $id, 'virtualmachine_id' => $serverId];
            }
        }
        return array_values($rows);
    }

    /**
     * Treat absent provider text as unknown and reject invalid native attribute values.
     *
     * @param mixed $value Observed volume name or storage class.
     * @param string $id Volume UUID to include in a validation error.
     * @return string|null Original valid text, or null for an omitted or empty value.
     * @throws RuntimeException If a reported value cannot be represented in a native text field.
     */
    private static function text(mixed $value, string $id): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (!is_string($value) || trim($value) !== $value || $value === '<NULL>' || mb_strlen($value) > 255
            || preg_match('/[\x00-\x1f\x7f]/', $value)) {
            throw new RuntimeException("Invalid text property for IONOS volume $id.");
        }
        return $value;
    }
}
