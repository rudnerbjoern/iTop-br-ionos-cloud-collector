<?php

/**
 * Map regional NFS observations to clusters and each observed cluster's native file systems.
 *
 * @copyright   Copyright (C) 2026 Björn Rudner
 * @license     https://www.gnu.org/licenses/gpl-3.0.en.html
 */

declare(strict_types=1);

namespace BR\IonosCloud\Collector;

use RuntimeException;

require_once __DIR__.'/IpFacts.php';
require_once __DIR__.'/VmInventory.php';

/**
 * Regional inventory of file storage clusters and their shares.
 *
 * Responsibilities:
 * - Validate the regional cluster lists and project their storage and endpoint properties.
 * - Build a separate share list for each observed cluster.
 *
 * Notes:
 * - Cluster lists and per-cluster share lists have separate completeness checks.
 *
 * @since 0.3.0
 */
final class NfsInventory
{
    public const CLUSTERS = '/clusters';
    public const SHARES = '/clusters/{clusterId}/shares';

    /**
     * Project only the provider fields used for storage inventory and service address reconciliation.
     *
     * @param string $sId Provider resource identifier from the current observation.
     * @param array<string,mixed> $aProperties Observed provider resource properties.
     * @param array<string,mixed> $aMetadata Observed provider resource metadata.
     * @param string $sTemplate Provider collection path template identifying a cluster or share.
     * @return array{id:string,attributes:array<array-key, mixed>,ipFacts:list<array<array-key, mixed>>} Resource UUID,
     *     selected cluster or share attributes and any host address facts.
     */
    public static function Project(string $sId, array $aProperties, array $aMetadata, string $sTemplate): array
    {
        $facts = [];
        if ($sTemplate === self::SHARES) {
            $attrs = self::Scalars($aProperties, ['name', 'quota']) + self::Scalars($aMetadata, ['nfsPath']);
        } else {
            $attrs = self::Scalars($aProperties, ['name', 'size', 'sizeUnit']);
            $attrs += self::Scalars($aProperties['nfs'] ?? null, ['minVersion']);
            $attrs['connections'] = [];
            $connections = $aProperties['connections'] ?? null;
            if (is_array($connections) && array_is_list($connections)) {
                foreach ($connections as $entry) {
                    $connection = self::Scalars($entry, ['datacenterId', 'lan', 'ipAddress']);
                    $attrs['connections'][] = $connection;
                    $host = IpFacts::Parse($connection['ipAddress'] ?? null);
                    if ($host !== null) {
                        $facts[] = ['field' => 'connections.ipAddress'] + $host;
                    }
                }
            }
        }
        return ['id' => $sId, 'attributes' => $attrs, 'ipFacts' => $facts];
    }

    /**
     * Preserve invalid field types as markers without persisting an unexpected nested payload.
     *
     * @param mixed $Properties Untrusted provider object from which to select scalar fields.
     * @param list<string> $aKeys Provider field names to retain.
     * @return array<string,scalar|null> Present scalar or null fields indexed by name. Non-scalar values are marked
     *     false.
     */
    private static function Scalars(mixed $Properties, array $aKeys): array
    {
        if (!is_array($Properties)) {
            return [];
        }
        return array_map(
            /**
             * Retain an allowed scalar field while marking unexpected compound values.
             *
             * @param mixed $value Selected field from the provider response.
             * @return scalar|null Original scalar or null, or false for an unexpected type.
             */
            static fn ($value) => $value === null || is_scalar($value) ? $value : false,
            array_intersect_key($Properties, array_flip($aKeys))
        );
    }

    /**
     * Require complete regional cluster lists before the cluster source may expire a replica.
     *
     * @param array<string,mixed> $aReport Shared provider inventory with per-collection coverage and resources.
     * @param list<array<array-key, mixed>> $aLans Validated LAN rows with their VDC and public network flag.
     * @return list<array<string,mixed>> Validated native cluster rows with their regional API bases for share
     *     collection.
     * @throws \RuntimeException If a required region is incomplete or a cluster cannot be mapped consistently.
     */
    public static function Clusters(array $aReport, array $aLans): array
    {
        $knownLans = [];
        foreach ($aLans as $lan) {
            $knownLans[strtolower($lan['cloud_id']).'/'.$lan['provider_resource_id']] = true;
        }
        $rows = [];
        $bases = [];
        foreach ($aReport['scopes'] as $scope) {
            if ($scope['product'] !== 'nfs' || $scope['template'] !== self::CLUSTERS) {
                continue;
            }
            $base = $scope['base'];
            if (isset($bases[$base]) || $scope['path'] !== self::CLUSTERS) {
                throw new RuntimeException("Unexpected NFS cluster scope at $base.");
            }
            $bases[$base] = true;
            foreach (self::CompleteItems($scope) as $item) {
                $id = VmInventory::Uuid($item['id'] ?? null);
                if ($id === null || isset($rows[$id])) {
                    throw new RuntimeException("Missing or repeated NFS cluster UUID at $base.");
                }
                $attrs = $item['attributes'];
                $connections = $attrs['connections'] ?? [];
                if (count($connections) !== 1) {
                    throw new RuntimeException("NFS cluster $id requires exactly one network connection.");
                }
                $connection = $connections[0];
                $cloud = VmInventory::Uuid($connection['datacenterId'] ?? null);
                $lan = $connection['lan'] ?? null;
                if (
                    $cloud === null || (!is_string($lan) && !is_int($lan)) || !preg_match(
                        '/^[1-9][0-9]*$/D',
                        (string) $lan
                    )
                    || !isset($knownLans["$cloud/$lan"])
                ) {
                    throw new RuntimeException("Unresolved LAN or virtual datacenter for NFS cluster $id.");
                }
                $raw = $connection['ipAddress'] ?? null;
                $address = IpFacts::Parse($raw)['address'] ?? null;
                if ($raw !== null && $address === null) {
                    throw new RuntimeException("Invalid service address for NFS cluster $id.");
                }
                $rows[$id] = [
                    'primary_key' => $id, 'provider_resource_id' => $id, 'base' => $base,
                    'name' => self::Text($attrs['name'] ?? null, $id, true),
                    'cloud_id' => $cloud, 'cloud_lan_id' => (string) $lan, 'address' => $address,
                    'capacity_gib' => self::Capacity($attrs, $id),
                    'nfs_min_version' => self::Text($attrs['minVersion'] ?? null, $id), 'status' => 'production',
                ];
            }
        }
        if ($bases === []) {
            throw new RuntimeException('Missing regional NFS cluster inventory.');
        }
        return array_values($rows);
    }

    /**
     * Native expiry applies only to exports on a present cluster with its own complete share listing.
     *
     * @param array<string,mixed> $aReport Shared provider inventory with per-collection coverage and resources.
     * @param array<string,mixed> $aCluster Validated NFS cluster whose regional share collection is required.
     * @return list<array<string,mixed>> Validated share rows for this cluster, including an empty list if no exports
     *     exist.
     * @throws \RuntimeException If the required share list or an export's identity, quota or fields are invalid.
     */
    public static function Shares(array $aReport, array $aCluster): array
    {
        $id = $aCluster['provider_resource_id'];
        $path = "/clusters/$id/shares";
        $matching = array_filter(
            $aReport['scopes'],
            /**
             * Match the cluster's share collection in its observed NFS region.
             *
             * @param array<string,mixed> $scope One resource collection from the shared inventory.
             * @return bool True for this cluster's regional share path.
             */
            static fn ($scope) => $scope['product'] === 'nfs'
                && $scope['base'] === $aCluster['base'] && $scope['template'] === self::SHARES
                && strtolower($scope['path']) === $path
        );
        if (count($matching) !== 1) {
            throw new RuntimeException("Missing or repeated NFS share inventory for cluster $id.");
        }
        $rows = [];
        foreach (self::CompleteItems(reset($matching)) as $item) {
            $share = VmInventory::Uuid($item['id'] ?? null);
            if ($share === null || isset($rows[$share])) {
                throw new RuntimeException("Missing or repeated NFS share UUID on cluster $id.");
            }
            $attrs = $item['attributes'];
            $quota = $attrs['quota'] ?? null;
            if ($quota !== null && (!is_int($quota) || $quota < 0 || $quota > 2147483647)) {
                throw new RuntimeException("Invalid quota on NFS share $share.");
            }
            $rows[$share] = ['primary_key' => $share, 'provider_resource_id' => $share, 'nas_id' => $id,
                'name' => self::Text($attrs['name'] ?? null, $share, true),
                'export_path' => self::Text($attrs['nfsPath'] ?? null, $share), 'quota_mib' => $quota];
        }
        return array_values($rows);
    }

    /**
     * Accept only an explicitly complete resource list, including a complete empty list.
     *
     * @param array<array-key, mixed> $aScope Resource scope with regional coverage status and observed items.
     * @return list<array<array-key, mixed>> All items in the verified scope, possibly an empty list.
     * @throws \RuntimeException If the scope does not contain a complete item list.
     */
    private static function CompleteItems(array $aScope): array
    {
        if (
            !$aScope['complete'] || !is_array($aScope['items']) || !array_is_list($aScope['items'])
            || $aScope['status'] !== ($aScope['items'] === [] ? 'empty' : 'present')
        ) {
            throw new RuntimeException(
                "Incomplete NFS inventory at {$aScope['base']}{$aScope['path']} ({$aScope['status']})."
            );
        }
        return $aScope['items'];
    }

    /**
     * Normalize known capacity units to the range of the native iTop integer.
     *
     * @param array<string,mixed> $aAttrs Projected provider attributes for the resource.
     * @param string $sId Provider cluster UUID included in capacity diagnostics.
     * @return int|null Capacity in GiB, or null for an omitted size or unrecognized unit.
     * @throws \RuntimeException If a size in a recognized unit is invalid or exceeds the supported integer range.
     */
    private static function Capacity(array $aAttrs, string $sId): ?int
    {
        $size = $aAttrs['size'] ?? null;
        $factor = match ($aAttrs['sizeUnit'] ?? null) {
            'GiB' => 1, 'TiB' => 1024, default => null
        };
        if ($size === null || $factor === null) {
            return null;
        }
        if (!is_int($size) || $size < 1 || $size > intdiv(2147483647, $factor)) {
            throw new RuntimeException("Invalid capacity on NFS cluster $sId.");
        }
        return $size * $factor;
    }

    /**
     * Validate optional CMDB strings, including the native synchronization null sentinel.
     *
     * @param mixed $Value Raw provider value to validate.
     * @param string $sId Provider resource UUID included in validation errors.
     * @param bool $bRequired Whether absence is invalid instead of an unknown optional value.
     * @return string|null Validated text, or null for an absent optional field.
     * @throws \RuntimeException If required text is missing or a supplied value violates the native field constraints.
     */
    private static function Text(mixed $Value, string $sId, bool $bRequired = false): ?string
    {
        if (!$bRequired && ($Value === null || $Value === '')) {
            return null;
        }
        if (
            !is_string($Value) || trim($Value) !== $Value || $Value === '' || $Value === '<NULL>'
            || mb_strlen($Value) > 255 || preg_match('/[\x00-\x1f\x7f]/', $Value)
        ) {
            throw new RuntimeException("Invalid text on NFS resource $sId.");
        }
        return $Value;
    }
}
