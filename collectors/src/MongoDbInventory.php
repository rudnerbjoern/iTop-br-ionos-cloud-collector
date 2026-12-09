<?php

/**
 * Project regional MongoDB v2 clusters into the shared managed-service inventory.
 *
 * @copyright   Copyright (C) 2026 Björn Rudner
 * @license     https://www.gnu.org/licenses/gpl-3.0.en.html
 */

declare(strict_types=1);

namespace BR\IonosCloud\Collector;

require_once __DIR__ . '/DatabaseClusterInventory.php';

/**
 * Project regional MongoDB v2 clusters into the shared managed-service inventory.
 *
 * Responsibilities:
 *  - Project MongoDB service endpoints and derive instance counts from the reported topology.
 *
 * Notes:
 *  - Sharded Enterprise clusters report replicas per shard.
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
     * @param string $id Provider resource identifier from the current observation.
     * @param array<string,mixed> $properties Observed provider resource properties.
     * @param array<string,mixed> $metadata Observed provider resource metadata.
     * @param int $generation API generation used to project the cluster.
     * @return array{id:string,attributes:array,ipFacts:list<array>} Cluster ID, allowed attributes and observed instance address facts.
     */
    public static function project(string $id, array $properties, array $metadata, int $generation): array
    {
        $count = self::totalInstances($properties);
        $connection = $properties['connection'] ?? null;
        $addresses = is_array($connection) ? ($connection['instanceAddresses'] ?? []) : [];
        $facts = [];
        if (is_array($addresses) && array_is_list($addresses)) {
            foreach ($addresses as $address) {
                $ip = IpFacts::parse($address);
                if ($ip !== null) {
                    $facts[] = ['field' => 'connection.instanceAddresses'] + $ip;
                }
            }
        }
        if (is_array($connection)) {
            $hosts = array_unique(array_column($facts, 'address'));
            $properties['connection'] = array_intersect_key($connection, array_flip(['datacenterId', 'lanId']));
            if (is_array($addresses) && count($facts) === count($addresses) && count($hosts) === 1
                && ($count === null || $count === 1 || count($addresses) === $count)) {
                $properties['connection'][self::V2_ADDRESS] = reset($hosts);
            }
        }

        $properties['instances'] = is_array($properties['instances'] ?? null) ? $properties['instances'] : [];
        $properties['instances']['count'] = $count;
        // A seed list identifies several servers. Only a single DNS host can identify the service.
        $uri = $metadata['connectionUri'] ?? null;
        unset($metadata['dnsName']);
        if (is_string($uri) && preg_match('~^mongodb(?:\+srv)?://~i', $uri)) {
            $host = parse_url($uri, PHP_URL_HOST);
            if (is_string($host) && filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)
                && !filter_var($host, FILTER_VALIDATE_IP)) {
                $metadata['dnsName'] = $host;
            }
        }
        $row = parent::project($id, $properties, $metadata, $generation);
        $row['ipFacts'] = $facts;
        return $row;
    }

    /**
     * Business reports a total; sharded Enterprise reports replicas per shard.
     *
     * @param array<string,mixed> $properties Observed provider resource properties.
     * @return int|false|null Total count, false for an invalid replica count, or null if the topology does not establish a total.
     */
    private static function totalInstances(array $properties): int|false|null
    {
        $edition = $properties['edition'] ?? null;
        if (!in_array($edition, ['BUSINESS', 'ENTERPRISE'], true)) {
            return null;
        }
        $enterprise = $edition === 'ENTERPRISE';
        $count = $enterprise ? ($properties['instances']['count'] ?? null) : ($properties['instanceCount'] ?? null);
        if ($count === null) {
            return null;
        }
        if (!is_int($count) || $count < 1 || $count > 9) {
            return false;
        }
        if ($enterprise && ($properties['sharding']['enabled'] ?? false) === true) {
            $shards = $properties['sharding']['shards'] ?? null;
            return is_int($shards) && $shards >= 2 && $shards <= 5 ? $count * $shards : null;
        }
        return $count;
    }
}
