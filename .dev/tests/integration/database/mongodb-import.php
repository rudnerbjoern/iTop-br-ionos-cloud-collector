<?php

/**
 * Exercise the real MongoDB v2 sources with paginated cluster responses and native replica expiry.
 *
 * @copyright   Copyright (C) 2026 Björn Rudner
 * @license     https://www.gnu.org/licenses/gpl-3.0.en.html
 */

declare(strict_types=1);

namespace BR\IonosCloud\Collector\Tests;

use MetaModel;

/**
 * Exercise the real MongoDB v2 sources with paginated cluster responses and native replica expiry.
 *
 * @throws \JsonException If JSON processing fails.
 * @throws \OQLException If iTop cannot parse the fixture query.
 * @throws \RuntimeException If a fixture check fails.
 */
function VerifyMongoDbImport(string $sDir, string $sVdc, int $iOrg, int $iProvider, bool $bBridge): void
{
    $configPath = "$sDir/conf/params.local.xml";
    $settings = file_get_contents($configPath);
    $pages = file_get_contents("$sDir/pages.json");
    $endpoint = 'mongodb.de-fra.localhost:8443/v2/clusters';
    $business = '3b76135c-2aa4-49e1-9cce-821fc6ae6e7c';
    $enterprise = '9040588d-1156-49c3-92c7-e596e3df5df9';
    $ipOrg = $bBridge ? CreateFixtureObject('Organization', ['name' => 'MongoDB IPAM fixture']) : $iOrg;
    $ip = '192.0.2.58';
    $clusters = [];
    foreach ([$business, $enterprise] as $id) {
        $single = $id === $business;
        $properties = ['name' => 'Example MongoDB', 'version' => '8.0', 'credentials' => ['database' => 'orders'],
            'connection' => ['datacenterId' => $sVdc, 'lanId' => '1', 'instanceAddresses' => $single ? ["$ip/24"]
                : array_map(static fn (int $i): string => "192.0.2.$i/24", range(61, 66))]];
        $properties += $single ? ['edition' => 'BUSINESS', 'instanceCount' => 1]
            : [
                'edition' => 'ENTERPRISE',
                'instances' => ['count' => 3],
                'sharding' => ['enabled' => true, 'shards' => 2]
            ];
        $clusters[] = ['id' => $id, 'type' => 'cluster', 'properties' => $properties,
            'metadata' => ['connectionUri' => "mongodb+srv://$id.example.org/"]];
    }
    try {
        $config = FixtureXml($settings);
        $config->ionos_products = 'compute,dbaas/mongo';
        $config->ionos_api_bases = 'https://127.0.0.1:8443,https://mongodb.de-fra.localhost:8443/v2';
        $config->ionos_page_size = '1';
        $config->ionos_ip_org_id = (string) $ipOrg;
        EnableFixtureSources($config, $sDir, ['BRIonosDatabaseSoftwareCollector', 'BRIonosVdcCollector',
            'BRIonosLanCollector',
            'BRIonosNatIpv4Collector',
            'BRIonosNatIpv6Collector',
            'BRIonosMongoDbServiceCollector',
            'BRIonosMongoDbServerCollector', 'BRIonosMongoDbSchemaCollector']);
        $config->asXML($configPath);
        SetEndpoint($sDir, $endpoint, $clusters);
        $ids = [];
        for ($run = 1; $run <= 2; ++$run) {
            if ($run === 2) {
                // A partial replica address list still identifies the LAN, but cannot identify a service IP.
                $partial = $clusters;
                $partial[1]['properties']['connection']['instanceAddresses'] = ['192.0.2.61/24'];
                SetEndpoint($sDir, $endpoint, $partial);
            }
            RunCollector($sDir, true);
            $cloud = One(
                'SELECT Cloud WHERE org_id = :org AND provider_id = :provider AND provider_resource_id = :vdc',
                ['org' => $iOrg, 'provider' => $iProvider, 'vdc' => $sVdc]
            );
            $lan = One(
                "SELECT CloudLan WHERE cloud_id = :cloud AND provider_resource_id = '1'",
                ['cloud' => $cloud->GetKey()]
            );
            $software = DatabaseSoftwareId('MongoDB', '8.0', 'MongoDB, Inc.');
            foreach ([$business, $enterprise] as $id) {
                $service = One(
                    "SELECT CloudDatabaseService WHERE org_id = :org"
                        ." AND provider_id = :provider AND engine = 'MongoDB'"
                        ." AND provider_resource_id = :id",
                    ['org' => $iOrg, 'provider' => $iProvider, 'id' => $id]
                );
                $serviceId = (int) $service->GetKey();
                $engine = One('SELECT DBServer WHERE system_id = :serviceId', ['serviceId' => $serviceId]);
                $serverId = (int) $engine->GetKey();
                $schema = One(
                    "SELECT DatabaseSchema WHERE dbserver_id = :serverId AND name = 'orders'",
                    ['serverId' => $serverId]
                );
                Verify(
                    $service->Get('status') === 'production'
                    && (int) $service->Get('cloud_lan_id') === (int) $lan->GetKey()
                        && $service->Get('dns_name') === "$id.example.org" && $service->Get(
                            'ionos_database_version'
                        ) === '8.0'
                        && (int) $service->Get('ionos_instance_count') === ($id === $business ? 1 : 6),
                    'Incorrect MongoDB cluster mapping.'
                );
                Verify(
                    $engine->Get('status') === 'active' && (int) $engine->Get('software_id') === $software,
                    'Unexpected MongoDB catalog assignment.'
                );
                $address = $service->Get($bBridge ? 'ipaddress_id' : 'address');
                if ($id === $enterprise) {
                    Verify(!$address, 'A list of distinct replicas must not select a service IP.');
                } elseif ($bBridge) {
                    $host = One(
                        'SELECT IPv4Address WHERE org_id = :ipOrg AND ip = :ip',
                        ['ipOrg' => $ipOrg, 'ip' => $ip]
                    );
                    Verify((int) $address === (int) $host->GetKey(), 'Expected the scoped TeemIP address.');
                } else {
                    Verify($address === $ip, 'Expected the bare host without its CIDR prefix.');
                }
                $current = [$serviceId, $serverId, (int) $schema->GetKey()];
                Verify($run === 1 || ($ids[$id] ?? null) === $current, 'Replay changed a MongoDB CI identity.');
                $ids[$id] = $current;
            }
        }
        Verify(
            $ids[$enterprise][2] !== $ids[$business][2],
            'Equal names on different clusters must remain distinct schemas.'
        );
        ExpireFixtureReplica('CloudDatabaseService', $ids[$enterprise][0], 604800);
        SetEndpoint($sDir, $endpoint, $clusters, 200, 403);
        Verify(
            str_contains(RunCollector($sDir, false), 'de/fra'),
            'Incomplete MongoDB pagination must identify the failed region.'
        );
        $service = static fn () => MetaModel::GetObject('CloudDatabaseService', $ids[$enterprise][0]);
        Verify($service()->Get('status') === 'production', 'Incomplete pagination retired an existing service.');
        unset($clusters[0]['properties']['credentials']);
        SetEndpoint($sDir, $endpoint, [$clusters[0]]);
        RunCollector($sDir, true);
        Verify($service()->Get('status') === 'obsolete', 'Complete inventory did not retire an expired service.');
        Verify(
            MetaModel::GetObject('DatabaseSchema', $ids[$business][2])->Get('name') === 'orders',
            'An omitted database name must preserve its schema.'
        );
        SetEndpoint($sDir, $endpoint, $clusters);
        RunCollector($sDir, true);
        Verify($service()->Get('status') === 'production', 'Returning cluster must reactivate the original CI.');
        echo "MongoDB service, engine, catalog, endpoint, schema and lifecycle acceptance passed.\n";
    } finally {
        file_put_contents($configPath, $settings);
        file_put_contents("$sDir/pages.json", $pages);
    }
}
