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

require_once __DIR__.'/SourceInventory.php';
require_once __DIR__.'/VmInventory.php';
require_once __DIR__.'/VmBootImages.php';

/**
 * Project a single compute snapshot into authoritative volume and attachment sources.
 *
 * Responsibilities:
 * - Project every disk reported by the VDC, including detached volumes.
 * - Validate server-reported attachments before emitting volume and VM UUID pairs.
 *
 * Notes:
 * - An attachment full load requires complete server lists with consistent disk ownership.
 *
 * @since 0.3.0
 */
final class VolumeInventory
{
    /** IONOS server-volume membership endpoint, independent of the VDC's list of disks. */
    public const ATTACHMENTS = '/datacenters/{datacenterId}/servers/{serverId}/volumes';

    /**
     * Prepare the complete contract inventory for the native backup unit lifecycle.
     *
     * @param array<array-key, mixed> $aReport Shared compute snapshot containing the contract unit list.
     * @param int $iOrg Customer organization assigned to the units.
     * @return array<string,array<array-key, mixed>> Native rows indexed by canonical unit UUID for volume
     *     reconciliation.
     * @throws RuntimeException If coverage, identities or reported attributes cannot be verified.
     */
    public static function BackupUnits(array $aReport, int $iOrg): array
    {
        $path = '/backupunits';
        $items = SourceInventory::Collections($aReport, $path, [$path => true], 'backup unit')[$path];
        $units = [];
        foreach ($items as $item) {
            $id = VmInventory::Uuid($item['id'] ?? null);
            if ($id === null || isset($units[$id])) {
                throw new RuntimeException("Invalid or repeated IONOS backup unit UUID at $path.");
            }
            $attrs = $item['attributes'];
            $name = self::Text($attrs['name'] ?? null, $id);
            if ($name === null) {
                throw new RuntimeException("Missing name for IONOS backup unit $id.");
            }
            $email = self::Text($attrs['email'] ?? null, $id);
            $units[$id] = ['primary_key' => $id, 'provider_resource_id' => $id, 'org_id' => $iOrg,
                'name' => $name, 'email' => $email, 'status' => 'production'];
        }
        return $units;
    }

    /**
     * Return the attached and detached volumes of every observed virtual datacenter.
     *
     * @param array<array-key, mixed> $aReport Compute inventory with the VDC volume lists.
     * @param list<array<array-key, mixed>> $aVdcs Owning Cloud rows with provider UUID and organization ID.
     * @param array<string,array<array-key, mixed>>|null $backupUnits Verified units indexed by UUID, or null if
     *     unavailable or disabled.
     * @param callable(string):void|null $warn Reports an invalid or unknown provisioning assignment.
     * @return list<array<array-key, mixed>> One native CI row per volume, including detached volumes.
     * @throws RuntimeException If coverage is incomplete or a disk identity or reported property is invalid.
     */
    public static function Volumes(
        array $aReport,
        array $aVdcs,
        ?array $backupUnits = null,
        ?callable $warn = null
    ): array {
        $paths = [];
        foreach ($aVdcs as $vdc) {
            $paths['/datacenters/'.strtolower($vdc['provider_resource_id']).'/volumes'] = $vdc;
        }
        $rows = [];
        foreach (SourceInventory::Collections($aReport, VmBootImages::VOLUMES, $paths, 'volume') as $path => $items) {
            $cloud = $paths[$path];
            foreach ($items as $item) {
                $id = VmInventory::Uuid($item['id']);
                if ($id === null || isset($rows[$id])) {
                    throw new RuntimeException("Invalid or repeated IONOS volume UUID at $path.");
                }
                $properties = $item['attributes'];
                $name = self::Text($properties['name'] ?? null, $id) ?? "Volume $id";
                $size = $properties['size'] ?? null;
                if (
                    $size !== null && ((!is_int($size) && !is_float($size)) || !is_finite((float) $size) || $size <= 0)
                ) {
                    throw new RuntimeException("Invalid capacity for IONOS volume $id at $path.");
                }
                $assignment = null;
                $reported = $properties['backupunitId'] ?? null;
                if ($backupUnits !== null && $reported !== null && $reported !== '') {
                    $unitId = VmInventory::Uuid($reported);
                    if ($unitId !== null && isset($backupUnits[$unitId])) {
                        $assignment = $unitId;
                    } elseif ($warn !== null) {
                        $warn($unitId === null ? "Invalid backup unit UUID for IONOS volume $id."
                            : "Unknown backup unit $unitId for IONOS volume $id.");
                    }
                }
                $rows[$id] = ['primary_key' => $id, 'provider_resource_id' => $id, 'backup_unit_id' => $assignment,
                    'cloud_id' => strtolower($cloud['provider_resource_id']), 'org_id' => $cloud['org_id'],
                    'name' => $name, 'capacity_gb' => $size === null ? null : (string) $size,
                    'storage_class' => self::Text($properties['type'] ?? null, $id), 'status' => 'production'];
            }
        }
        return array_values($rows);
    }

    /**
     * Return one UUID pair per attachment, only after all parent servers and lists agree.
     *
     * @param array<array-key, mixed> $aReport Compute inventory with server-specific attachment lists.
     * @param list<array<array-key, mixed>> $aServers Observed VM rows identifying each server and its VDC.
     * @param list<array<array-key, mixed>> $aVolumes Observed disk rows identifying each volume and its VDC.
     * @return list<array<array-key, mixed>> Validated native attachment rows identified by volume and server UUIDs.
     * @throws RuntimeException If coverage is incomplete or a disk or its assignment cannot be identified uniquely.
     */
    public static function Attachments(array $aReport, array $aServers, array $aVolumes): array
    {
        $cloudByVolume = array_column($aVolumes, 'cloud_id', 'provider_resource_id');
        $paths = [];
        $serverCounts = array_count_values(array_column($aServers, 'provider_resource_id'));
        foreach ($aServers as $server) {
            $id = $server['provider_resource_id'];
            $paths['/datacenters/'.$server['virtualhost_id']."/servers/$id/volumes"] = $server;
        }
        $rows = [];
        foreach (SourceInventory::Collections($aReport, self::ATTACHMENTS, $paths, 'volume') as $path => $items) {
            $server = $paths[$path];
            $serverId = $server['provider_resource_id'];
            if ($items !== [] && $serverCounts[$serverId] > 1) {
                throw new RuntimeException("Ambiguous IONOS server UUID $serverId for volume attachments at $path.");
            }
            foreach ($items as $item) {
                $id = VmInventory::Uuid($item['id']);
                if ($id === null || ($cloudByVolume[$id] ?? null) !== $server['virtualhost_id']) {
                    throw new RuntimeException("Unknown IONOS volume {$item['id']} at $path.");
                }
                if (isset($rows[$id])) {
                    throw new RuntimeException(
                        "Conflicting attachment for IONOS volume $id on servers"
                            ." {$rows[$id]['virtualmachine_id']} and $serverId at $path."
                    );
                }
                $rows[$id] = ['primary_key' => "$id/$serverId", 'volume_id' => $id, 'virtualmachine_id' => $serverId];
            }
        }
        return array_values($rows);
    }

    /**
     * Treat absent provider text as unknown and reject invalid native attribute values.
     *
     * @param mixed $Value Observed unit name, email, volume name or storage class.
     * @param string $sId Storage resource UUID to include in a validation error.
     * @return string|null Original valid text, or null for an omitted or empty value.
     * @throws RuntimeException If a reported value cannot be represented in a native text field.
     */
    private static function Text(mixed $Value, string $sId): ?string
    {
        if ($Value === null || $Value === '') {
            return null;
        }
        if (
            !is_string($Value) || trim($Value) !== $Value || $Value === '<NULL>' || mb_strlen($Value) > 255
            || preg_match('/[\x00-\x1f\x7f]/', $Value)
        ) {
            throw new RuntimeException("Invalid text property for IONOS storage resource $sId.");
        }
        return $Value;
    }
}
