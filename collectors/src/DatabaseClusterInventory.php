<?php

/** Project database cluster observations and select one service per provider resource. */

declare(strict_types=1);

namespace BR\IonosCloud\Collector;

require_once __DIR__ . '/IpFacts.php';
require_once __DIR__ . '/VmInventory.php';

/** Shared fields and reconciliation rules for the two generations of managed cluster APIs. */
abstract class DatabaseClusterInventory
{
    public const CLUSTERS = '/clusters';
    protected const V2_MAX_INSTANCES = 5;
    protected const V2_ADDRESS = 'primaryInstanceAddress';
    protected const API_HOST_PREFIX = null;
    protected const REPORTS_DATABASE_NAME = true;

    /**
     * Allowlist provider fields before persistence. In particular, never retain authentication data.
     * @return array{id:string,attributes:array,ipFacts:list<array>}
     */
    public static function project(string $id, array $properties, array $metadata, int $generation): array
    {
        $v2 = $generation === 2;
        $fields = $v2 ? ['name', 'version', 'description'] : ['displayName', static::V1_VERSION, 'dnsName', 'cores', 'ram', 'storageSize', 'instances'];
        $attrs = self::scalars($properties, $fields);
        if ($v2 && static::REPORTS_DATABASE_NAME) {
            // Keep only the provisioned database name reported in the cluster credentials.
            $database = $properties['credentials']['database'] ?? null;
            if (is_string($database) && preg_match('/^[A-Za-z0-9_]{2,63}$/D', $database)) {
                $attrs['provisionedDatabase'] = $database;
            }
        }
        if (is_string($metadata['state'] ?? null)) {
            $attrs['providerState'] = $metadata['state'];
        }
        if ($v2 && isset($properties['instances'])) {
            $attrs['instances'] = is_array($properties['instances'])
                ? self::scalars($properties['instances'], ['count', 'ram', 'cores', 'storageSize'])
                : false;
        }
        if ($v2 && is_string($metadata['dnsName'] ?? null)) {
            $attrs['dnsName'] = $metadata['dnsName'];
        }
        $key = $v2 ? 'connection' : 'connections';
        $observations = $properties[$key] ?? null;
        $facts = [];
        if (array_key_exists($key, $properties)) {
            $list = $v2 && is_array($observations) ? [$observations] : $observations;
            $entries = [];
            if (is_array($list) && array_is_list($list)) {
                $ipField = $v2 ? static::V2_ADDRESS : 'cidr';
                foreach ($list as $entry) {
                    $entries[] = is_array($entry) ? self::scalars($entry, ['datacenterId', 'lanId', $ipField]) : null;
                    $host = IpFacts::parse(is_array($entry) ? ($entry[$ipField] ?? null) : null);
                    if ($host !== null) {
                        $facts[] = ['field' => "$key.$ipField"] + $host;
                    }
                }
                $attrs[$key] = $v2 ? $entries[0] : $entries;
            } else {
                $attrs[$key] = null;
            }
        }
        return ['id' => $id, 'attributes' => $attrs, 'ipFacts' => $facts];
    }

    /** Include the provider HTTP status when an inventory request reached the endpoint. */
    protected static function failureReason(array $scope): string
    {
        return empty($scope['http']) ? $scope['status'] : "HTTP {$scope['http']}, {$scope['status']}";
    }

    /** Check whether the same MariaDB region supplied a complete v2 list. */
    private static function hasCompleteV2Coverage(array $scopes, string $v1Base): bool
    {
        $found = false;
        foreach ($scopes as $scope) {
            if ((static::PRODUCTS[$scope['product']] ?? null) !== 2 || $scope['template'] !== self::CLUSTERS
                || $scope['base'] !== $v1Base . '/v2') {
                continue;
            }
            if (!$scope['complete']) {
                return false;
            }
            $found = true;
        }
        return $found;
    }

    /** Retain malformed nested values as an invalid marker without exporting their contents. */
    private static function scalars(array $object, array $fields): array
    {
        return array_map(static fn ($value) => $value === null || is_scalar($value) ? $value : false,
            array_intersect_key($object, array_flip($fields)));
    }

    /**
     * Prefer v2 mutable data when a complete v1 and v2 observation share the regional cluster UUID.
     * @param callable(string):void $reportError Report incomplete or ambiguous evidence without losing other clusters.
     * @param callable(string):void $reportWarning Report unavailable legacy endpoints covered by v2.
     * @param callable(string):void|null $missingService Report gaps that invalidate the engine's full service inventory.
     * @param list<array>|null $lans Observed Compute LAN rows, when the LAN source is enabled.
     * @return list<array{provider_resource_id:string,name:string,engine:string,location:string,version:?string,instances:?int,dns_name:?string,connection:?array{cloud_id:?string,lan_id:?string,address:?string},databases:list<array{id:string,name:string}>}>
     */
    public static function snapshot(array $report, callable $reportError, callable $reportWarning, ?array $lans = null,
        ?callable $missingService = null): array
    {
        $engine = static::ENGINE;
        $missingService ??= $reportError;
        $knownLans = null;
        if ($lans !== null) {
            $knownLans = [];
            foreach ($lans as $lan) {
                $knownLans[strtolower($lan['cloud_id']) . '/' . $lan['provider_resource_id']] = true;
            }
        }
        $observations = [];
        $conflicts = [];
        foreach ($report['scopes'] as $scope) {
            $generation = static::PRODUCTS[$scope['product']] ?? null;
            if ($generation === null || $scope['template'] !== self::CLUSTERS) {
                continue;
            }
            $host = parse_url($scope['base'], PHP_URL_HOST);
            $productHost = static::API_HOST_PREFIX ?? strtolower($engine);
            if (!is_string($host) || !preg_match("/^$productHost\\.([a-z]{2})-([a-z]{3})\\.(?:ionos\\.com|localhost)$/D", $host, $region)) {
                $missingService("Unknown regional $engine API endpoint.");
                continue;
            }
            $location = "$region[1]/$region[2]";
            if (!$scope['complete']) {
                $message = "Incomplete $engine v$generation cluster inventory for $location (" . self::failureReason($scope) . ').';
                if ($generation === 1 && $scope['pages'] === 0 && in_array($scope['http'] ?? 0, [404, 410], true)
                    && self::hasCompleteV2Coverage($report['scopes'], $scope['base'])) {
                    $reportWarning($message . ' Using the complete v2 cluster inventory.');
                } else {
                    throw new \RuntimeException($message);
                }
                continue;
            }
            foreach ($scope['items'] as $item) {
                $id = VmInventory::uuid($item['id'] ?? null);
                if ($id === null) {
                    $missingService("Invalid $engine v$generation cluster UUID at $location.");
                    continue;
                }
                $prior = $observations[$id] ?? null;
                if ($prior !== null && ($prior['location'] !== $location || isset($prior['versions'][$generation]))) {
                    if (!isset($conflicts[$id])) {
                        $missingService("Conflicting $engine cluster observations for $id at $location.");
                    }
                    $conflicts[$id] = true;
                    continue;
                }
                $observations[$id]['location'] = $location;
                $observations[$id]['versions'][$generation] = $item['attributes'];
            }
        }
        $services = [];
        foreach (array_diff_key($observations, $conflicts) as $id => $observation) {
            $v2 = isset($observation['versions'][2]);
            $attributes = $observation['versions'][$v2 ? 2 : 1];
            $name = $attributes[$v2 ? 'name' : 'displayName'] ?? null;
            if (!is_string($name) || trim($name) === '' || $name === '<NULL>' || mb_strlen($name) > 255
                || preg_match('/[\x00-\x1f\x7f]/', $name)) {
                $missingService("Missing or invalid name for $engine cluster $id.");
                continue;
            }
            $version = $attributes[$v2 ? 'version' : static::V1_VERSION] ?? null;
            if ($version !== null && (!is_string($version) || trim($version) === '' || trim($version) !== $version
                || $version === '<NULL>' || mb_strlen($version) > 255 || preg_match('/[\x00-\x1f\x7f]/', $version))) {
                $reportError("Invalid reported database version for $engine cluster $id.");
                $version = null;
            }
            $instances = $attributes['instances'] ?? null;
            if ($v2 && is_array($instances)) {
                $instances = $instances['count'] ?? null;
            }
            if ($instances !== null && (!is_int($instances) || $instances < 1 || $instances > ($v2 ? static::V2_MAX_INSTANCES : static::V1_MAX_INSTANCES))) {
                $reportError("Invalid reported instance count for $engine cluster $id.");
                $instances = null;
            }
            $dns = $attributes['dnsName'] ?? null;
            if ($dns === '') {
                $dns = null;
            }
            if ($dns !== null && (!is_string($dns) || !filter_var($dns, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME))) {
                $reportError("Invalid reported DNS name for $engine cluster $id.");
                $dns = null;
            }
            $database = $attributes['provisionedDatabase'] ?? null;
            $services[] = ['provider_resource_id' => $id, 'name' => $name, 'engine' => $engine,
                'location' => $observation['location'], 'version' => $version, 'instances' => $instances, 'dns_name' => $dns,
                'databases' => $database === null ? [] : [['id' => $database, 'name' => $database]],
                'connection' => self::connection($id, $attributes, $v2, $reportError, $knownLans)];
        }
        return $services;
    }

    /**
     * A direct service endpoint requires an unambiguous observation for each property.
     * @return array{cloud_id:?string,lan_id:?string,address:?string}|null
     */
    private static function connection(string $id, array $attrs, bool $v2, callable $reportError, ?array $knownLans): ?array
    {
        $engine = static::ENGINE;
        $list = $v2 && is_array($attrs['connection'] ?? null) ? [$attrs['connection']] : ($attrs['connections'] ?? null);
        if ($list === null || $list === []) {
            return null;
        }
        if (!is_array($list) || !array_is_list($list)) {
            $reportError("Invalid network connection for $engine cluster $id.");
            return null;
        }
        $observations = [];
        foreach ($list as $entry) {
            $cloud = VmInventory::uuid($entry['datacenterId'] ?? null);
            $lan = $entry['lanId'] ?? null;
            if ($cloud === null || (!is_string($lan) && !is_int($lan)) || !preg_match('/^[1-9][0-9]*$/D', (string) $lan)) {
                $reportError("Unresolved LAN reference for $engine cluster $id.");
                $lan = null;
            } elseif ($knownLans !== null && !isset($knownLans["$cloud/$lan"])) {
                $reportError("Unobserved LAN $cloud/$lan for $engine cluster $id.");
                $lan = null;
            }
            $raw = $entry[$v2 ? static::V2_ADDRESS : 'cidr'] ?? null;
            $host = IpFacts::parse($raw)['address'] ?? null;
            if ($raw !== null && $host === null) {
                $reportError("Invalid address for $engine cluster $id.");
            }
            $observations[] = ['cloud_id' => $cloud, 'lan_id' => $lan === null ? null : (string) $lan, 'address' => $host];
        }
        $first = $observations[0];
        foreach ($observations as $entry) {
            if ($entry['cloud_id'] !== $first['cloud_id'] || $entry['lan_id'] !== $first['lan_id']) {
                $reportError("Ambiguous network connections for $engine cluster $id.");
                return null;
            }
            if ($entry['address'] !== $first['address']) {
                $reportError("Ambiguous network address for $engine cluster $id.");
                $first['address'] = null;
            }
        }
        return $first;
    }
}
