<?php

/**
 * Provide shared database observations and native software catalog lookups.
 *
 * @copyright   Copyright (C) 2026 Björn Rudner
 * @license     https://www.gnu.org/licenses/gpl-3.0.en.html
 */

declare(strict_types=1);

namespace BR\IonosCloud\Collector\Tests;

/** Return the unique native software entry suitable for a DBServer of this version. */
function databaseSoftwareId(string $name, string $version, string $vendor): int
{
    return (int) one("SELECT Software WHERE name = :name AND version = :version AND vendor = :vendor AND type = 'DBServer'",
        compact('name', 'version', 'vendor'))->GetKey();
}

/** Publish one regional response in each API generation using their respective provider fields. */
function publishMariaDbCluster(string $dir, string $region, string $id, string $vdc, string $name, string $host,
    ?string $version = '10.11', ?int $instances = 3, ?string $dns = null, ?string $database = null): void
{
    $endpoint = "mariadb.$region.localhost:8443";
    $connection = ['datacenterId' => $vdc, 'lanId' => '1'];
    setEndpoint($dir, $endpoint.'/clusters', [['id' => $id, 'type' => 'cluster', 'properties' => array_filter([
        'displayName' => $name, 'mariadbVersion' => $version, 'instances' => $instances, 'dnsName' => $dns,
        'connections' => [$connection + ['cidr' => "$host/24"]],
    ], static fn ($value) => $value !== null)]]);
    setEndpoint($dir, $endpoint.'/v2/clusters', [[
        'id' => $id, 'type' => 'cluster', 'metadata' => (object) array_filter(['dnsName' => $dns]),
        'properties' => array_filter([
            'name' => $name, 'version' => $version, 'instances' => $instances === null ? null : ['count' => $instances],
            'connection' => $connection + ['primaryInstanceAddress' => "$host/24"],
            'credentials' => $database === null ? null : ['database' => $database],
        ], static fn ($value) => $value !== null),
    ]]);
}
