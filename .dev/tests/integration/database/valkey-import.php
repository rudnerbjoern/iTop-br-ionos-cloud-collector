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

/**
 * Run the native Valkey service, software and server sources against a paginated regional API.
 *
 * @throws \OQLException If iTop cannot parse the fixture query.
 * @throws \JsonException If JSON processing fails.
 * @throws \RuntimeException If a fixture check fails.
 */
function VerifyValkeyImport(string $sDir, string $sVdc, int $iOrg, int $iProvider, bool $bBridge): void
{
    $configPath = "$sDir/conf/params.local.xml";
    $settings = file_get_contents($configPath);
    $pages = file_get_contents("$sDir/pages.json");
    $endpoint = 'in-memory-db.de-fra.localhost:8443/v2/clusters';
    $hosts = [
        '655c2a94-d523-4023-939f-819fe96c86c7' => [$sVdc, '192.0.2.74', 3],
        '72973735-de3e-469e-aba1-5b13aaeeabc2' => [SECOND_VDC, '198.51.100.74', 1],
    ];
    $ipOrg = $bBridge ? CreateFixtureObject('Organization', ['name' => 'Valkey IPAM fixture']) : $iOrg;
    $clusters = [];
    foreach ($hosts as $id => [$dc, $ip, $count]) {
        $clusters[] = [
            'id' => $id,
            'type' => 'cluster',
            'metadata' => ['dnsName' => "$id.in-memory-db.de-fra.example.org"],
            'properties' => ['name' => 'Example session cache', 'version' => '8.1', 'instances' => ['count' => $count],
                'connection' => ['datacenterId' => $dc, 'lanId' => '1', 'primaryInstanceAddress' => "$ip/24"]]
        ];
    }
    try {
        $config = FixtureXml($settings);
        $config->ionos_products = 'compute,dbaas/inmemorydb';
        $config->ionos_api_bases = 'https://127.0.0.1:8443,https://in-memory-db.de-fra.localhost:8443/v2';
        $config->ionos_page_size = '1';
        $config->ionos_ip_org_id = (string) $ipOrg;
        EnableFixtureSources($config, $sDir, ['BRIonosDatabaseSoftwareCollector', 'BRIonosVdcCollector',
            'BRIonosLanCollector', 'BRIonosNatIpv4Collector', 'BRIonosNatIpv6Collector',
            'BRIonosValkeyServiceCollector', 'BRIonosValkeyServerCollector']);
        $config->asXML($configPath);
        SetEndpoint($sDir, $endpoint, $clusters);
        $ids = [];
        for ($run = 1; $run <= 2; ++$run) {
            RunCollector($sDir, true);
            $software = DatabaseSoftwareId('Valkey', '8.1', 'Valkey');
            foreach ($hosts as $id => [$dc, $ip, $count]) {
                $service = One(
                    "SELECT CloudDatabaseService WHERE org_id = :org"
                        ." AND provider_id = :provider AND engine = 'Valkey'"
                        ." AND provider_resource_id = :id",
                    ['org' => $iOrg, 'provider' => $iProvider, 'id' => $id]
                );
                $serviceId = (int) $service->GetKey();
                $engine = One('SELECT DBServer WHERE system_id = :serviceId', ['serviceId' => $serviceId]);
                $serverId = (int) $engine->GetKey();
                $cloud = One(
                    'SELECT Cloud WHERE org_id = :org AND provider_id = :provider AND provider_resource_id = :dc',
                    ['org' => $iOrg, 'provider' => $iProvider, 'dc' => $dc]
                );
                $lan = One(
                    "SELECT CloudLan WHERE cloud_id = :cloud AND provider_resource_id = '1'",
                    ['cloud' => $cloud->GetKey()]
                );
                Verify(
                    $service->Get('status') === 'production'
                    && (int) $service->Get('cloud_lan_id') === (int) $lan->GetKey()
                        && $service->Get('dns_name') === "$id.in-memory-db.de-fra.example.org" && $service->Get(
                            'ionos_database_version'
                        ) === '8.1'
                        && (int) $service->Get('ionos_instance_count') === $count,
                    'Incorrect Valkey cluster topology or LAN.'
                );
                Verify(
                    $engine->Get('name') === 'Valkey'
                    && $engine->Get('status') === 'active'
                    && (int) $engine->Get('software_id') === $software,
                    'Unexpected engine or catalog assignment.'
                );
                $schemas = new DBObjectSet(
                    DBObjectSearch::FromOQL('SELECT DatabaseSchema WHERE dbserver_id = :serverId'),
                    [],
                    ['serverId' => $serverId]
                );
                Verify($schemas->Count() === 0, 'Valkey does not report a provisioned schema.');
                if ($bBridge) {
                    $host = One(
                        'SELECT IPv4Address WHERE org_id = :ipOrg AND ip = :ip',
                        ['ipOrg' => $ipOrg, 'ip' => $ip]
                    );
                    Verify(
                        (int) $service->Get('ipaddress_id') === (int) $host->GetKey(),
                        'Expected the scoped primary IP.'
                    );
                } else {
                    Verify($service->Get('address') === $ip, 'Expected the primary address without its network mask.');
                }
                $current = [$serviceId, $serverId];
                Verify($run === 1 || ($ids[$id] ?? null) === $current, 'Replay changed a Valkey CI identity.');
                $ids[$id] = $current;
            }
        }
        $missingId = $ids[$clusters[1]['id']][0] ?? throw new \RuntimeException('Missing cluster ID.');
        $status = static fn () => MetaModel::GetObject('CloudDatabaseService', $missingId)->Get('status');
        ExpireFixtureReplica('CloudDatabaseService', $missingId, 604800);
        SetEndpoint($sDir, $endpoint, $clusters, 200, 403);
        Verify(
            str_contains(RunCollector($sDir, false), 'de/fra') && $status() === 'production',
            'Incomplete pagination must retain Valkey services.'
        );
        SetEndpoint($sDir, $endpoint, [$clusters[0]]);
        RunCollector($sDir, true);
        Verify($status() === 'obsolete', 'Complete inventory did not retire an expired Valkey service.');
        SetEndpoint($sDir, $endpoint, $clusters);
        RunCollector($sDir, true);
        Verify($status() === 'production', 'The returning cluster must reactivate the original CI.');
        echo "Valkey service, engine, catalog, endpoint and lifecycle acceptance passed.\n";
    } finally {
        file_put_contents($configPath, $settings);
        file_put_contents("$sDir/pages.json", $pages);
    }
}
