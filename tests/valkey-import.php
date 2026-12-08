<?php

/**
 * Run the native Valkey service, software and server sources against a paginated regional API.
 *
 * @copyright   Copyright (C) 2026 Björn Rudner
 * @license     https://www.gnu.org/licenses/gpl-3.0.en.html
 */

declare(strict_types=1);

namespace BR\IonosCloud\Collector\Tests;

use DBObjectSearch;
use DBObjectSet;
use MetaModel;

/** Run the native Valkey service, software and server sources against a paginated regional API. */
function verifyValkeyImport(string $dir, string $vdc, int $org, int $provider, bool $bridge): void
{
    $configPath = "$dir/conf/params.local.xml";
    $settings = file_get_contents($configPath);
    $pages = file_get_contents("$dir/pages.json");
    $endpoint = 'in-memory-db.de-fra.localhost:8443/v2/clusters';
    $hosts = [
        '655c2a94-d523-4023-939f-819fe96c86c7' => [$vdc, '192.0.2.74', 3],
        '72973735-de3e-469e-aba1-5b13aaeeabc2' => [SECOND_VDC, '198.51.100.74', 1],
    ];
    $ipOrg = $bridge ? natFixtureObject('Organization', ['name' => 'Valkey IPAM fixture']) : $org;
    $clusters = [];
    foreach ($hosts as $id => [$dc, $ip, $count]) {
        $clusters[] = ['id' => $id, 'type' => 'cluster', 'metadata' => ['dnsName' => "$id.in-memory-db.de-fra.example.org"],
            'properties' => ['name' => 'Example session cache', 'version' => '8.1', 'instances' => ['count' => $count],
                'connection' => ['datacenterId' => $dc, 'lanId' => '1', 'primaryInstanceAddress' => "$ip/24"]]];
    }
    try {
        $config = simplexml_load_string($settings);
        $config->ionos_products = 'compute,dbaas/inmemorydb';
        $config->ionos_api_bases = 'https://127.0.0.1:8443,https://in-memory-db.de-fra.localhost:8443/v2';
        $config->ionos_page_size = '1';
        $config->ionos_ip_org_id = (string) $ipOrg;
        enableDatabaseFixtureSources($config, $dir, ['BRIonosDatabaseSoftwareCollector', 'BRIonosVdcCollector',
            'BRIonosLanCollector', 'BRIonosNatIpv4Collector', 'BRIonosNatIpv6Collector',
            'BRIonosValkeyServiceCollector', 'BRIonosValkeyServerCollector']);
        $config->asXML($configPath);
        setEndpoint($dir, $endpoint, $clusters);
        $ids = [];
        for ($run = 1; $run <= 2; ++$run) {
            runCollector($dir, true);
            $software = databaseSoftwareId('Valkey', '8.1', 'Valkey');
            foreach ($hosts as $id => [$dc, $ip, $count]) {
                $service = one("SELECT CloudDatabaseService WHERE org_id = :org AND provider_id = :provider AND engine = 'Valkey' AND provider_resource_id = :id", compact('org', 'provider', 'id'));
                $serviceId = (int) $service->GetKey();
                $engine = one('SELECT DBServer WHERE system_id = :serviceId', compact('serviceId'));
                $serverId = (int) $engine->GetKey();
                $cloud = one('SELECT Cloud WHERE org_id = :org AND provider_id = :provider AND provider_resource_id = :dc', compact('org', 'provider', 'dc'));
                $lan = one("SELECT CloudLan WHERE cloud_id = :cloud AND provider_resource_id = '1'", ['cloud' => $cloud->GetKey()]);
                verify($service->Get('status') === 'production' && (int) $service->Get('cloud_lan_id') === (int) $lan->GetKey()
                    && $service->Get('dns_name') === "$id.in-memory-db.de-fra.example.org" && $service->Get('ionos_database_version') === '8.1'
                    && (int) $service->Get('ionos_instance_count') === $count, 'Incorrect Valkey cluster topology or LAN.');
                verify($engine->Get('name') === 'Valkey' && $engine->Get('status') === 'active' && (int) $engine->Get('software_id') === $software,
                    'Unexpected engine or catalog assignment.');
                $schemas = new DBObjectSet(DBObjectSearch::FromOQL('SELECT DatabaseSchema WHERE dbserver_id = :serverId'), [], compact('serverId'));
                verify($schemas->Count() === 0, 'Valkey does not report a provisioned schema.');
                if ($bridge) {
                    $host = one('SELECT IPv4Address WHERE org_id = :ipOrg AND ip = :ip', compact('ipOrg', 'ip'));
                    verify((int) $service->Get('ipaddress_id') === (int) $host->GetKey(), 'Expected the scoped primary IP.');
                } else {
                    verify($service->Get('address') === $ip, 'Expected the primary address without its network mask.');
                }
                $current = [$serviceId, $serverId];
                verify($run === 1 || $ids[$id] === $current, 'Replay changed a Valkey CI identity.');
                $ids[$id] = $current;
            }
        }
        $missingId = $ids[$clusters[1]['id']][0];
        $status = static fn () => MetaModel::GetObject('CloudDatabaseService', $missingId)->Get('status');
        expireFixtureReplica('CloudDatabaseService', $missingId, 604800);
        setEndpoint($dir, $endpoint, $clusters, 200, 403);
        verify(str_contains(runCollector($dir, false), 'de/fra') && $status() === 'production', 'Incomplete pagination must retain Valkey services.');
        setEndpoint($dir, $endpoint, [$clusters[0]]);
        runCollector($dir, true);
        verify($status() === 'obsolete', 'Complete inventory did not retire an expired Valkey service.');
        setEndpoint($dir, $endpoint, $clusters);
        runCollector($dir, true);
        verify($status() === 'production', 'The returning cluster must reactivate the original CI.');
        echo "Valkey service, engine, catalog, endpoint and lifecycle acceptance passed.\n";
    } finally {
        file_put_contents($configPath, $settings);
        file_put_contents("$dir/pages.json", $pages);
    }
}
