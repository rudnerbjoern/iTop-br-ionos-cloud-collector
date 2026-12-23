<?php

/**
 * Project regional MongoDB v2 clusters into the shared managed-service inventory.
 *
 * @copyright   Copyright (C) 2026 Björn Rudner
 * @license     https://www.gnu.org/licenses/gpl-3.0.en.html
 */

declare(strict_types=1);

namespace BR\IonosCloud\Collector;

require_once __DIR__.'/DatabaseClusterInventory.php';

/**
 * Project regional MongoDB v2 clusters into the shared managed-service inventory.
 *
 * Responsibilities:
 * - Project MongoDB service endpoints and derive instance counts from the reported topology.
 *
 * Notes:
 * - Sharded Enterprise clusters report replicas per shard.
 *
 * @since 0.3.0
 */
final class MongoDbInventory extends DatabaseClusterInventory
{
    public const PRODUCTS = ['dbaas/mongo' => 2];
    protected const V2_BACKUP_PROPERTY = 'snapshot';
    protected const ENGINE = 'MongoDB';
    protected const V2_MAX_INSTANCES = 45;
    protected const V2_ADDRESS = 'serviceAddress';

    /**
     * Keep the initial database name, instance topology and unambiguous endpoints.
     *
     * @param string $sId Provider resource identifier from the current observation.
     * @param array<string,mixed> $aProperties Observed provider resource properties.
     * @param array<string,mixed> $aMetadata Observed provider resource metadata.
     * @param int $iGeneration API generation used to project the cluster.
     * @return array{id:string,attributes:array<array-key, mixed>,ipFacts:list<array<array-key, mixed>>} Cluster ID,
     *     allowed attributes and observed instance address facts.
     */
    public static function Project(string $sId, array $aProperties, array $aMetadata, int $iGeneration): array
    {
        $count = self::TotalInstances($aProperties);
        $connection = $aProperties['connection'] ?? null;
        $addresses = is_array($connection) ? ($connection['instanceAddresses'] ?? []) : [];
        $facts = [];
        if (is_array($addresses) && array_is_list($addresses)) {
            foreach ($addresses as $address) {
                $ip = IpFacts::Parse($address);
                if ($ip !== null) {
                    $facts[] = ['field' => 'connection.instanceAddresses'] + $ip;
                }
            }
        }
        if (is_array($connection)) {
            $hosts = array_unique(array_column($facts, 'address'));
            $aProperties['connection'] = array_intersect_key($connection, array_flip(['datacenterId', 'lanId']));
            if (
                is_array($addresses) && count($facts) === count($addresses) && count($hosts) === 1
                && ($count === null || $count === 1 || count($addresses) === $count)
            ) {
                $aProperties['connection'][self::V2_ADDRESS] = reset($hosts);
            }
        }

        $aProperties['instances'] = is_array($aProperties['instances'] ?? null) ? $aProperties['instances'] : [];
        $aProperties['instances']['count'] = $count;
        // A seed list identifies several servers. Only a single DNS host can identify the service.
        $uri = $aMetadata['connectionUri'] ?? null;
        unset($aMetadata['dnsName']);
        if (is_string($uri) && preg_match('~^mongodb(?:\+srv)?://~i', $uri)) {
            $host = parse_url($uri, PHP_URL_HOST);
            if (
                is_string($host) && filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)
                && !filter_var($host, FILTER_VALIDATE_IP)
            ) {
                $aMetadata['dnsName'] = $host;
            }
        }
        $row = parent::Project($sId, $aProperties, $aMetadata, $iGeneration);
        $row['ipFacts'] = $facts;
        return $row;
    }

    /**
     * Business reports a total; sharded Enterprise reports replicas per shard.
     *
     * @param array<string,mixed> $aProperties Observed provider resource properties.
     * @return int|false|null Total count, false for an invalid replica count, or null if the topology does not
     *     establish a total.
     */
    private static function TotalInstances(array $aProperties): int|false|null
    {
        $edition = $aProperties['edition'] ?? null;
        if (!in_array($edition, ['BUSINESS', 'ENTERPRISE'], true)) {
            return null;
        }
        $enterprise = $edition === 'ENTERPRISE';
        $count = $enterprise ? ($aProperties['instances']['count'] ?? null) : ($aProperties['instanceCount'] ?? null);
        if ($count === null) {
            return null;
        }
        if (!is_int($count) || $count < 1 || $count > 9) {
            return false;
        }
        if ($enterprise && ($aProperties['sharding']['enabled'] ?? false) === true) {
            $shards = $aProperties['sharding']['shards'] ?? null;
            return is_int($shards) && $shards >= 2 && $shards <= 5 ? $count * $shards : null;
        }
        return $count;
    }
}
