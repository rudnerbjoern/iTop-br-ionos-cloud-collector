<?php

/**
 * Provide shared database observations and native software catalog lookups.
 *
 * @copyright   Copyright (C) 2026 Björn Rudner
 * @license     https://www.gnu.org/licenses/gpl-3.0.en.html
 */

declare(strict_types=1);

namespace BR\IonosCloud\Collector\Tests;

/**
 * Return the unique native software entry suitable for a DBServer of this version.
 *
 * @throws \OQLException If iTop cannot parse the fixture query.
 * @throws \RuntimeException If a fixture check fails.
 */
function DatabaseSoftwareId(string $sName, string $sVersion, string $sVendor): int
{
    return (int) One(
        "SELECT Software WHERE name = :name AND version = :version AND vendor = :vendor AND type = 'DBServer'",
        ['name' => $sName, 'version' => $sVersion, 'vendor' => $sVendor]
    )->GetKey();
}

/**
 * Publish one regional response in each API generation using their respective provider fields.
 *
 * @throws \JsonException If JSON processing fails.
 * @throws \RuntimeException If a fixture check fails.
 */
function PublishMariaDbCluster(
    string $sDir,
    string $sRegion,
    string $sId,
    string $sVdc,
    string $sName,
    string $sHost,
    ?string $version = '10.11',
    ?int $instances = 3,
    ?string $dns = null,
    ?string $database = null
): void {
    $endpoint = "mariadb.$sRegion.localhost:8443";
    $connection = ['datacenterId' => $sVdc, 'lanId' => '1'];
    SetEndpoint($sDir, $endpoint.'/clusters', [['id' => $sId, 'type' => 'cluster', 'properties' => array_filter([
        'displayName' => $sName, 'mariadbVersion' => $version, 'instances' => $instances, 'dnsName' => $dns,
        'connections' => [$connection + ['cidr' => "$sHost/24"]],
    ], static fn ($value) => $value !== null)]]);
    SetEndpoint($sDir, $endpoint.'/v2/clusters', [[
        'id' => $sId, 'type' => 'cluster', 'metadata' => (object) array_filter(['dnsName' => $dns]),
        'properties' => array_filter([
            'name' => $sName,
            'version' => $version,
            'instances' => $instances === null ? null : ['count' => $instances],
            'connection' => $connection + ['primaryInstanceAddress' => "$sHost/24"],
            'credentials' => $database === null ? null : ['database' => $database],
        ], static fn ($value) => $value !== null),
    ]]);
}
