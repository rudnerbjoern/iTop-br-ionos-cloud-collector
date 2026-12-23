<?php

/**
 * Verify the PostgreSQL service, engine, network and database inventory through native synchronization.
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
 * Synchronize two regional PostgreSQL clusters and their provider-reported databases alongside MariaDB.
 *
 * @throws \OQLException If iTop cannot parse the fixture query.
 * @throws \JsonException If JSON processing fails.
 * @throws \RuntimeException If a fixture check fails.
 */
function VerifyPostgreSqlImport(string $sDir, string $sVdc, int $iOrg, int $iProvider, bool $bBridge): void
{
    $configPath = "$sDir/conf/params.local.xml";
    $settings = file_get_contents($configPath);
    $pages = file_get_contents("$sDir/pages.json");
    $first = '67360db5-701b-46c8-a09b-cc6d7f326b86';
    $second = 'e4e6d3ad-2d12-4ca2-950a-25daf2f880a7';
    $endpoints = [
        $first => 'postgresql.de-txl.localhost:8443/v2/clusters',
        $second => 'postgresql.de-fra.localhost:8443/v2/clusters'
    ];
    $label = 'Shared fixture service';
    $hosts = [$first => [$sVdc, '192.0.2.52'], $second => [SECOND_VDC, '198.51.100.52']];
    $ipOrg = $bBridge ? CreateFixtureObject('Organization', ['name' => 'PostgreSQL IPAM fixture']) : $iOrg;
    $schema = static fn (int $server, string $name) => One(
        'SELECT DatabaseSchema WHERE dbserver_id = :server AND name = :name',
        ['server' => $server, 'name' => $name]
    );
    try {
        $config = FixtureXml($settings);
        $config->ionos_products = 'compute,mariadb-v1,dbaas/psql';
        $config->ionos_api_bases = 'https://127.0.0.1:8443,'
            .'https://postgresql.de-txl.localhost:8443/v2,'
            .'https://postgresql.de-fra.localhost:8443/v2,'
            .'https://mariadb.de-txl.localhost:8443,https://mariadb.de-fra.localhost:8443';
        $config->ionos_page_size = '1';
        $config->ionos_ip_org_id = (string) $ipOrg;
        $vendor = 'Example PostgreSQL Publisher';
        $mapping = $config->addChild('db_software_vendor_mapping');
        $mapping->addAttribute('type', 'array');
        $mapping->addChild('pattern', '/^MariaDB$/MariaDB');
        $mapping->addChild('pattern', '/^PostgreSQL$/'.$vendor);
        EnableFixtureSources(
            $config,
            $sDir,
            [
                'BRIonosDatabaseSoftwareCollector',
                'BRIonosVdcCollector',
                'BRIonosLanCollector',
                'BRIonosNatIpv4Collector',
                'BRIonosNatIpv6Collector',
                'BRIonosMariaDbServiceCollector',
                'BRIonosMariaDbServerCollector',
                'BRIonosPostgreSqlServiceCollector',
                'BRIonosPostgreSqlServerCollector',
                'BRIonosPostgreSqlSchemaCollector'
            ]
        );
        $config->asXML($configPath);
        PublishMariaDbCluster($sDir, 'de-txl', '4ae00988-ab5d-4cfd-995c-f84559032de6', $sVdc, $label, '192.0.2.54');
        PublishMariaDbCluster(
            $sDir,
            'de-fra',
            '1d2bff02-870c-4f66-9477-10af9ce07c7d',
            SECOND_VDC,
            $label,
            '198.51.100.54'
        );
        $clusters = [];
        foreach ($hosts as $id => [$dc, $ip]) {
            $clusters[$id] = ['id' => $id, 'type' => 'cluster',
                'metadata' => ['dnsName' => ($id === $first ? 'orders-berlin' : 'orders-frankfurt').'.example.org'],
                'properties' => [
                    'name' => $label, 'version' => '16', 'instances' => ['count' => $id === $first ? 3 : 2],
                    'connection' => ['datacenterId' => $dc, 'lanId' => '1', 'primaryInstanceAddress' => "$ip/24"],
                    'credentials' => ['database' => 'erp'],
                ],
            ];
            SetEndpoint($sDir, $endpoints[$id], [$clusters[$id]]);
        }
        $identity = [];
        for ($run = 1; $run <= 2; ++$run) {
            RunCollector($sDir, true);
            $set = new DBObjectSet(DBObjectSearch::FromOQL(
                'SELECT CloudDatabaseService WHERE org_id = :org AND provider_id = :provider AND name = :label'
            ), [], ['org' => $iOrg, 'provider' => $iProvider, 'label' => $label]);
            $engines = [];
            while ($service = $set->Fetch()) {
                $engines[] = $service->Get('engine');
            }
            sort($engines);
            Verify(
                $engines === ['MariaDB', 'MariaDB', 'PostgreSQL', 'PostgreSQL'],
                'Expected both engines in the shared service query.'
            );
            foreach ($hosts as $id => [$dc, $ip]) {
                $service = One(
                    "SELECT CloudDatabaseService WHERE org_id = :org"
                        ." AND provider_id = :provider AND engine = 'PostgreSQL'"
                        ." AND provider_resource_id = :id",
                    ['org' => $iOrg, 'provider' => $iProvider, 'id' => $id]
                );
                $serviceId = (int) $service->GetKey();
                $engine = One('SELECT DBServer WHERE system_id = :serviceId', ['serviceId' => $serviceId]);
                $serverId = (int) $engine->GetKey();
                $originalSoftware = DatabaseSoftwareId('PostgreSQL', '16', $vendor);
                Verify(
                    (int) $engine->Get('software_id') === $originalSoftware && $engine->Get('status') === 'active',
                    'Both PostgreSQL engines must share the catalog version created with the configured publisher.'
                );
                $cloud = One(
                    'SELECT Cloud WHERE org_id = :org AND provider_id = :provider AND provider_resource_id = :dc',
                    ['org' => $iOrg, 'provider' => $iProvider, 'dc' => $dc]
                );
                $lan = One(
                    "SELECT CloudLan WHERE cloud_id = :cloud AND provider_resource_id = '1'",
                    ['cloud' => $cloud->GetKey()]
                );
                Verify(
                    (int) $service->Get('cloud_lan_id') === (int) $lan->GetKey(),
                    'The LAN must belong to the observed PostgreSQL VDC.'
                );
                Verify(
                    $service->Get('ionos_database_version') === '16'
                        && (int) $service->Get('ionos_instance_count') === ($id === $first ? 3 : 2),
                    'Incorrect cluster version or scale.'
                );
                Verify(
                    isset($clusters[$id]) && $service->Get('dns_name') === $clusters[$id]['metadata']['dnsName'],
                    'Expected the reported PostgreSQL DNS name.'
                );
                if ($bBridge) {
                    $host = One(
                        'SELECT IPv4Address WHERE org_id = :ipOrg AND ip = :ip',
                        ['ipOrg' => $ipOrg, 'ip' => $ip]
                    );
                    Verify(
                        (int) $service->Get('ipaddress_id') === (int) $host->GetKey(),
                        'Unexpected managed PostgreSQL host.'
                    );
                } else {
                    Verify($service->Get('address') === $ip, 'Expected the bare host without a CIDR prefix.');
                }
                $ids = [
                    $serviceId,
                    $serverId,
                    (int) $lan->GetKey(),
                    (int) $schema($serverId, 'erp')->GetKey(),
                    $service->Get($bBridge ? 'ipaddress_id' : 'address')
                ];
                if ($run === 1) {
                    $identity[$id] = $ids;
                } else {
                    Verify($ids === $identity[$id], 'A replay changed a service, engine, LAN or database ID.');
                }
            }
        }
        $softwareReplica = One(
            "SELECT SynchroReplica WHERE dest_class = 'Software' AND dest_id = :id",
            ['id' => $originalSoftware]
        );
        Verify(
            $softwareReplica->Get('status') === 'synchronized' && (bool) $softwareReplica->Get('status_dest_creator'),
            'The native catalog source must create a PostgreSQL software entry for the configured publisher.'
        );
        Verify($identity[$first][3] !== $identity[$second][3], 'Both erp databases must have their own CI.');
        $engine = MetaModel::GetObject('DBServer', $identity[$second][1]);
        $engine->Set('status', 'inactive');
        $engine->DBUpdate();
        $manualId = CreateFixtureObject(
            'DatabaseSchema',
            ['name' => 'manual', 'org_id' => $iOrg, 'dbserver_id' => $identity[$first][1]]
        );

        unset(
            $clusters[$first]['properties']['version'],
            $clusters[$first]['properties']['credentials'],
            $clusters[$first]['properties']['connection'],
            $clusters[$first]['metadata']['dnsName']
        );
        $clusters[$second]['properties']['version'] = '17';
        $clusters[$second]['metadata']['dnsName'] = 'updated-frankfurt.example.org';
        $clusters[$second]['properties']['credentials']['database'] = 'warehouse';
        foreach ($clusters as $id => $cluster) {
            SetEndpoint($sDir, $endpoints[$id], [$cluster]);
        }
        RunCollector($sDir, true);
        $upgradedSoftware = DatabaseSoftwareId('PostgreSQL', '17', $vendor);
        foreach ([$first, $second] as $clusterId) {
            $engine = One('SELECT DBServer WHERE system_id = :service', ['service' => $identity[$clusterId][0]]);
            Verify(
                (int) $engine->GetKey() === $identity[$clusterId][1]
                && (int) $engine->Get('software_id') ===
                    ($clusterId === $second ? $upgradedSoftware : $originalSoftware)
                && $engine->Get('status') === ($clusterId === $second ? 'inactive' : 'active'),
                'Upgrade and missing version must keep each DBServer, its expected software and its'
                    .' operator-maintained status.'
            );
        }
        Verify(
            $upgradedSoftware !== $originalSoftware,
            'A distinct PostgreSQL version requires a distinct software entry.'
        );
        Verify(
            (int) $schema($identity[$first][1], 'erp')->GetKey() === $identity[$first][3]
            && (int) $schema($identity[$second][1], 'erp')->GetKey() === $identity[$second][3]
            && (int) $schema($identity[$second][1], 'warehouse')->GetKey() !== $identity[$second][3]
            && (int) MetaModel::GetObject('DatabaseSchema', $manualId)->Get('dbserver_id') === $identity[$first][1],
            'Missing names preserve schemas. A newly reported database gets its own CI under the same engine.'
        );
        $firstService = MetaModel::GetObject('CloudDatabaseService', $identity[$first][0]);
        Verify(
            (int) $firstService->Get('cloud_lan_id') === $identity[$first][2]
            && $firstService->Get($bBridge ? 'ipaddress_id' : 'address') === $identity[$first][4],
            'Omitting the connection must preserve both confirmed network fields on the service.'
        );
        Verify(
            $firstService->Get('dns_name') === 'orders-berlin.example.org'
            && MetaModel::GetObject(
                'CloudDatabaseService',
                $identity[$second][0]
            )->Get('dns_name') === 'updated-frankfurt.example.org',
            'An omitted DNS name must retain its value while a newly reported name updates its service.'
        );
        $mapping->pattern[1] = '/^UnobservedEngine$/Example Publisher';
        $config->asXML($configPath);
        RunCollector($sDir, true);
        Verify(
            (int) MetaModel::GetObject('DBServer', $identity[$second][1])->Get('software_id') === $upgradedSoftware,
            'An unmatched engine must keep its confirmed software even when its version is available.'
        );

        // Optional phases must run first whenever they are enabled.
        $prerequisites = [
            'BRIonosLanCollector',
            ...($bBridge ? ['BRIonosNatIpv4Collector', 'BRIonosNatIpv6Collector'] : [])
        ];
        foreach ($prerequisites as $prerequisite) {
            foreach ($config->collectors_launch_sequence->collector as $source) {
                $sourceName = (string) $source->name;
                $source->enable = in_array(
                    $sourceName,
                    ['BRIonosVdcCollector', 'BRIonosPostgreSqlServiceCollector', $prerequisite],
                    true
                ) ? 'yes' : 'no';
                if ($sourceName === $prerequisite) {
                    $source->rank = '90';
                }
            }
            $config->asXML($configPath);
            $failure = RunCollector($sDir, false, '--configure_only');
            Verify(
                str_contains($failure, 'prerequisites for BRIonosPostgreSqlServiceCollector'),
                "A service preceding its active $prerequisite must be rejected."
            );
        }

        // A service-only launch must also create a cluster that reports no connection.
        foreach ($config->collectors_launch_sequence->collector as $source) {
            $source->enable = (string) $source->name === 'BRIonosPostgreSqlServiceCollector' ? 'yes' : 'no';
        }
        $config->asXML($configPath);
        $standaloneId = 'c0121e50-bfa0-47b6-9fa3-607e90898e74';
        SetEndpoint($sDir, $endpoints[$first], [['id' => $standaloneId, 'type' => 'cluster',
            'properties' => ['name' => 'Standalone database service', 'version' => '17']]]);
        SetEndpoint($sDir, $endpoints[$second], []);
        RunCollector($sDir, true);
        $standalone = One('SELECT CloudDatabaseService WHERE provider_resource_id = :id', ['id' => $standaloneId]);
        Verify(
            !(int) $standalone->Get('cloud_lan_id') && !$standalone->Get($bBridge ? 'ipaddress_id' : 'address'),
            'A database service without a network must synchronize when LAN and address phases are disabled.'
        );
        ExpireFixtureReplica('CloudDatabaseService', (int) $standalone->GetKey(), 604800);
        SetEndpoint($sDir, $endpoints[$first], []);
        RunCollector($sDir, true);
        $serviceId = (int) $standalone->GetKey();
        Verify(
            MetaModel::GetObject('CloudDatabaseService', $serviceId)->Get('status') === 'obsolete',
            'A complete empty PostgreSQL inventory must retire the expired service through native synchronization.'
        );
        SetEndpoint($sDir, $endpoints[$first], [['id' => $standaloneId, 'type' => 'cluster',
            'properties' => ['name' => 'Standalone database service', 'version' => '17']]]);
        RunCollector($sDir, true);
        Verify(
            (int) One(
                'SELECT CloudDatabaseService WHERE provider_resource_id = :id',
                ['id' => $standaloneId]
            )->GetKey() === $serviceId
            && MetaModel::GetObject('CloudDatabaseService', $serviceId)->Get('status') === 'production',
            'A returning PostgreSQL cluster must reactivate its original service.'
        );
        echo "PostgreSQL service, native engine, LAN and reported database acceptance passed.\n";
    } finally {
        file_put_contents($configPath, $settings);
        file_put_contents("$sDir/pages.json", $pages);
    }
}
