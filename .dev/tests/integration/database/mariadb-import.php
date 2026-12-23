<?php

/**
 * Exercise MariaDB inventory through the normal Base CLI and native iTop synchronization.
 *
 * @copyright   Copyright (C) 2026 Björn Rudner
 * @license     https://www.gnu.org/licenses/gpl-3.0.en.html
 */

declare(strict_types=1);

namespace BR\IonosCloud\Collector\Tests;

use MetaModel;

/**
 * Verify identity, manually maintained schemas, distinct location/LAN scopes and retained partial inventory.
 *
 * @throws \JsonException If JSON processing fails.
 * @throws \OQLException If iTop cannot parse the fixture query.
 * @throws \RuntimeException If a fixture check fails.
 */
function VerifyMariaDbImport(
    string $sDir,
    string $sVdc,
    int $iCloud,
    int $iOtherCloud,
    int $iOrg,
    int $iProvider,
    bool $bBridge
): void {
    $configPath = "$sDir/conf/params.local.xml";
    $settings = file_get_contents($configPath);
    $pages = file_get_contents("$sDir/pages.json");
    $berlin = '93e8d81b-94ca-4b79-97db-4a05f26f4c51';
    $frankfurt = '389fbbde-6c8b-4ef0-a719-262b79851959';
    $ipOrg = $bBridge ? CreateFixtureObject('Organization', ['name' => 'MariaDB IPAM fixture']) : $iOrg;
    $name = 'Order database';
    $fetchService = static fn (string $uuid) => One(
        'SELECT CloudDatabaseService WHERE org_id = :org AND provider_id = :provider'
            .' AND provider_resource_id = :uuid AND engine = :engine',
        ['org' => $iOrg, 'provider' => $iProvider, 'uuid' => $uuid, 'engine' => 'MariaDB']
    );
    $engineOf = static fn (int $id) => One('SELECT DBServer WHERE system_id = :id', ['id' => $id]);
    $addressField = $bBridge ? 'ipaddress_id' : 'address';
    try {
        $config = FixtureXml($settings);
        $config->ionos_products = 'compute,mariadb-v1,dbaas/mariadb';
        $config->ionos_api_bases = 'https://127.0.0.1:8443,https://mariadb.de-txl.localhost:8443,'
            .'https://mariadb.de-fra.localhost:8443,'
            .'https://mariadb.de-txl.localhost:8443/v2,'
            .'https://mariadb.de-fra.localhost:8443/v2';
        $config->ionos_page_size = '1';
        $config->ionos_ip_org_id = (string) $ipOrg;
        $vendor = 'Example MariaDB Publisher';
        $mapping = $config->addChild('db_software_vendor_mapping');
        $mapping->addAttribute('type', 'array');
        $mapping->addChild('pattern', '/^MariaDB$/'.$vendor);
        $needed = [
            'BRIonosDatabaseSoftwareCollector',
            'BRIonosVdcCollector',
            'BRIonosLanCollector',
            'BRIonosNatIpv4Collector',
            'BRIonosNatIpv6Collector',
            'BRIonosMariaDbServiceCollector',
            'BRIonosMariaDbServerCollector',
            'BRIonosMariaDbSchemaCollector'
        ];
        EnableFixtureSources($config, $sDir, $needed);
        $config->asXML($configPath);
        $catalogFields = ['name' => 'MariaDB', 'version' => '10.11', 'vendor' => $vendor];
        $supportEnd = '2031-02-14';
        $originalSoftware = CreateFixtureObject(
            'Software',
            $catalogFields + ['type' => 'DBServer', 'end_of_support' => $supportEnd]
        );
        $otherType = CreateFixtureObject('Software', $catalogFields + ['type' => 'OtherSoftware']);
        $berlinDns = 'mariadb-berlin.example.org';
        $frankfurtDns = 'mariadb-frankfurt.example.org';
        PublishMariaDbCluster($sDir, 'de-txl', $berlin, $sVdc, $name, '192.0.2.41', dns: $berlinDns, database: 'erp');
        PublishMariaDbCluster($sDir, 'de-fra', $frankfurt, SECOND_VDC, $name, '198.51.100.41', dns: $frankfurtDns);
        SetEndpoint($sDir, 'mariadb.de-fra.localhost:8443/v2/clusters', []);
        RunCollector($sDir, true);
        $identity = [];
        foreach (
            [
            [$berlin, $iCloud, 'de/txl', '192.0.2.41'],
            [$frankfurt, $iOtherCloud, 'de/fra', '198.51.100.41']
            ] as [$uuid, $parent, $region, $ip]
        ) {
            $service = $fetchService($uuid);
            $id = (int) $service->GetKey();
            $location = One(
                'SELECT Location WHERE org_id = :provider AND name = :region',
                ['provider' => $iProvider, 'region' => $region]
            );
            $lan = One(
                "SELECT CloudLan WHERE cloud_id = :parent AND provider_resource_id = '1'",
                ['parent' => $parent]
            );
            $engine = $engineOf($id);
            Verify(
                (int) $engine->Get('software_id') === $originalSoftware && $engine->Get('status') === 'active'
                && $engine->Get('software_end_of_support') === $supportEnd,
                'Both active MariaDB engines must adopt the same existing software of type DBServer.'
            );
            Verify(
                $service->Get('status') === 'production'
                && $service->Get('name') === $name
                && (int) $service->Get('location_id') === (int) $location->GetKey()
                && (int) $service->Get('cloud_lan_id') === (int) $lan->GetKey(),
                'Equal cluster names and equal LAN numbers must reconcile within their own scopes.'
            );
            Verify(
                $service->Get('ionos_database_version') === '10.11' && (int) $service->Get(
                    'ionos_instance_count'
                ) === 3,
                'Both generations must expose the database version and replica count on the service.'
            );
            $reasons = [];
            Verify(
                $service->Get('dns_name') === ($uuid === $berlin ? $berlinDns : $frankfurtDns)
                && ($service->GetSynchroReplicaFlags('dns_name', $reasons) & OPT_ATT_SLAVE) !== 0,
                'The reported DNS name must be visible and locked on its managed service.'
            );
            Verify(
                $engine->Get('dbschema_list')->Count() === ($uuid === $berlin ? 1 : 0),
                'Only a reported initial database should create a schema on its own DBServer.'
            );
            if ($bBridge) {
                $host = One('SELECT IPv4Address WHERE org_id = :org AND ip = :ip', ['org' => $ipOrg, 'ip' => $ip]);
                Verify(
                    (int) $service->Get('ipaddress_id') === (int) $host->GetKey() && !(int) $host->Get('subnet_id'),
                    'Expected the subnet-free TeemIP host in the configured IPAM organization.'
                );
            } else {
                Verify($service->Get('address') === $ip, 'The service must contain the host without its CIDR suffix.');
            }
            $identity[$uuid] = [$id, (int) $engine->GetKey(), (int) $lan->GetKey(), $service->Get($addressField)];
        }
        if (!isset($identity[$berlin], $identity[$frankfurt])) {
            throw new \RuntimeException('Missing regional cluster identity.');
        }
        Verify($identity[$berlin][0] !== $identity[$frankfurt][0], 'Same-name clusters must have separate CIs.');
        Verify(
            DatabaseSoftwareId('MariaDB', '10.11', $vendor) === $originalSoftware
            && MetaModel::GetObject('Software', $originalSoftware)->Get('end_of_support') === $supportEnd
            && MetaModel::GetObject('Software', $otherType)->Get('type') === 'OtherSoftware',
            'Adoption must match the configured publisher, version and native software type.'
        );
        $softwareReplica = One(
            "SELECT SynchroReplica WHERE dest_class = 'Software' AND dest_id = :id",
            ['id' => $originalSoftware]
        );
        Verify(
            $softwareReplica->Get('status') === 'synchronized' && !(bool) $softwareReplica->Get('status_dest_creator'),
            'The native catalog source must adopt the existing software.'
        );
        $engine = $engineOf($identity[$berlin][0]);
        $engine->Set('status', 'inactive');
        $engine->DBUpdate();
        $schemaOf = static fn (int $parent, string $name) => One(
            'SELECT DatabaseSchema WHERE dbserver_id = :parent AND name = :name',
            ['parent' => $parent, 'name' => $name]
        );
        $berlinSchema = (int) $schemaOf($identity[$berlin][1], 'erp')->GetKey();
        VerifyNativeReplica('DatabaseSchema', $berlinSchema, $berlin.'/'.hash('sha256', 'erp'));
        $frankfurtSchema = CreateFixtureObject('DatabaseSchema', [
            'name' => 'erp', 'org_id' => $iOrg, 'dbserver_id' => $identity[$frankfurt][1],
        ]);
        $schema = CreateFixtureObject('DatabaseSchema', [
            'name' => 'order_archive', 'org_id' => $iOrg, 'dbserver_id' => $identity[$frankfurt][1],
        ]);

        // Frankfurt reappears in both generations while Berlin's v1 name still lags behind v2.
        PublishMariaDbCluster(
            $sDir,
            'de-fra',
            $frankfurt,
            SECOND_VDC,
            $name,
            '198.51.100.41',
            dns: $frankfurtDns,
            database: 'erp'
        );
        PublishMariaDbCluster(
            $sDir,
            'de-txl',
            $berlin,
            $sVdc,
            'Berlin orders',
            '192.0.2.41',
            '11.4',
            2,
            'new-berlin.example.org',
            'erp'
        );
        $berlinV1 = 'mariadb.de-txl.localhost:8443/clusters';
        $allPages = json_decode(
            file_get_contents("$sDir/pages.json") ?: throw new \RuntimeException('Missing JSON input.'),
            true,
            flags: JSON_THROW_ON_ERROR
        );
        $older = $allPages[$berlinV1]['items'];
        $older[0]['properties']['displayName'] = $name;
        $older[0]['properties']['mariadbVersion'] = '10.11';
        $older[0]['properties']['instances'] = 3;
        $older[0]['properties']['dnsName'] = $berlinDns;
        SetEndpoint($sDir, $berlinV1, $older);
        RunCollector($sDir, true);
        foreach ([$berlin, $frankfurt] as $uuid) {
            $service = $fetchService($uuid);
            $id = (int) $service->GetKey();
            Verify(
                [
                    $id,
                    (int) $engineOf($id)->GetKey(),
                    (int) $service->Get('cloud_lan_id'),
                    $service->Get($addressField)
                ] === $identity[$uuid],
                'Replaying both API generations or renaming a cluster changed an inventory ID.'
            );
        }
        $newSoftware = DatabaseSoftwareId('MariaDB', '11.4', $vendor);
        $berlinEngine = $engineOf($identity[$berlin][0]);
        Verify(
            $newSoftware !== $originalSoftware && (int) $berlinEngine->Get('software_id') === $newSoftware
            && $berlinEngine->Get('status') === 'inactive' && (int) $engineOf(
                $identity[$frankfurt][0]
            )->Get('software_id') === $originalSoftware,
            'Upgrading one MariaDB engine must retain its manually assigned status and the other engine\'s software.'
        );
        $updated = $fetchService($berlin);
        Verify(
            $updated->Get('name') === 'Berlin orders' && $updated->Get('ionos_database_version') === '11.4'
                && (int) $updated->Get('ionos_instance_count') === 2,
            'The v2 rename, upgrade and scale must apply to the existing service.'
        );

        Verify(
            $updated->Get('dns_name') === 'new-berlin.example.org',
            'The preferred v2 DNS name must update on the same CI.'
        );
        $adopted = $schemaOf($identity[$frankfurt][1], 'erp');
        Verify(
            (int) $adopted->GetKey() === $frankfurtSchema && $frankfurtSchema !== $berlinSchema
            && (int) $schemaOf($identity[$berlin][1], 'erp')->GetKey() === $berlinSchema,
            'Equal names on separate clusters must keep separate IDs and adopt the matching manual schema.'
        );
        VerifyNativeReplica('DatabaseSchema', $frankfurtSchema, $frankfurt.'/'.hash('sha256', 'erp'));
        $reasons = [];
        Verify(
            ($adopted->GetSynchroReplicaFlags('name', $reasons) & OPT_ATT_SLAVE) === 0,
            'The schema name must remain editable.'
        );
        $adopted->Set('name', 'orders_live');
        $adopted->DBUpdate();

        // A failed cluster listing stops collection before the native source executes.
        ExpireFixtureReplica('CloudDatabaseService', $identity[$berlin][0], 604800);
        SetEndpoint($sDir, $berlinV1, [], 403);
        SetEndpoint($sDir, 'mariadb.de-txl.localhost:8443/v2/clusters', [], 403);
        PublishMariaDbCluster(
            $sDir,
            'de-fra',
            $frankfurt,
            SECOND_VDC,
            'Frankfurt orders',
            '198.51.100.41',
            null,
            null,
            database: 'erp'
        );
        $failure = RunCollector($sDir, false);
        $partial = $fetchService($frankfurt);
        Verify(
            (int) $engineOf($identity[$frankfurt][0])->Get('software_id') === $originalSoftware,
            'An omitted MariaDB version must retain the previous software assignment.'
        );
        Verify(
            $partial->Get('ionos_database_version') === '10.11' && (int) $partial->Get('ionos_instance_count') === 3,
            'A complete observation without version or instance count must preserve both values.'
        );
        Verify(
            str_contains($failure, 'de/txl') && $partial->Get('name') === $name
            && $fetchService($berlin)->Get('status') === 'production'
            && $fetchService($berlin)->Get('name') === 'Berlin orders'
            && (int) $fetchService($berlin)->Get('cloud_lan_id') === $identity[$berlin][2]
            && $fetchService($berlin)->Get($addressField) === $identity[$berlin][3],
            'An incomplete Berlin list must protect expired replicas and defer Frankfurt until the next complete load.'
        );

        Verify(
            $partial->Get('dns_name') === $frankfurtDns
            && (int) $schemaOf($identity[$frankfurt][1], 'orders_live')->GetKey() === $frankfurtSchema
            && $engineOf($identity[$frankfurt][0])->Get('dbschema_list')->Count() === 2,
            'Missing DNS must keep the previous value. Replaying the initial database must preserve its manual rename.'
        );

        $schemaSource = One('SELECT SynchroDataSource WHERE name = :name', [
            'name' => "IONOS MariaDB databases - org $iOrg - provider $iProvider",
        ]);
        $lastSchemaLog = static fn () => max((new \DBObjectSet(
            \DBObjectSearch::FromOQL('SELECT SynchroLog WHERE sync_source_id = :source'),
            [],
            ['source' => $schemaSource->GetKey()]
        ))->GetColumnAsArray('id') ?: throw new \RuntimeException('Missing schema log.'));
        $lastObservedSchemaLog = $lastSchemaLog();

        // Recover Berlin's list, but give its cluster a LAN in a VDC outside the observed inventory.
        PublishMariaDbCluster($sDir, 'de-fra', $frankfurt, SECOND_VDC, 'Frankfurt orders', '198.51.100.41', null, null);
        PublishMariaDbCluster(
            $sDir,
            'de-txl',
            $berlin,
            '7afdef3c-c2b7-40d0-bdf6-17658128cc0e',
            'Berlin remote LAN',
            '192.0.2.41'
        );
        $failure = RunCollector($sDir, false);
        Verify(
            $fetchService($frankfurt)->Get('name') === 'Frankfurt orders'
            && $fetchService($berlin)->Get('name') === 'Berlin remote LAN'
            && (int) $fetchService($berlin)->Get('cloud_lan_id') === $identity[$berlin][2]
            && $fetchService($berlin)->Get($addressField) === $identity[$berlin][3],
            'An unresolved connection must retain the previous assignment and still update the service.'
        );

        $ambiguous = ['id' => $berlin, 'type' => 'cluster', 'properties' => [
            'displayName' => 'Berlin ambiguous LAN', 'connections' => [
                ['datacenterId' => $sVdc, 'lanId' => '1', 'cidr' => '192.0.2.77/24'],
                ['datacenterId' => SECOND_VDC, 'lanId' => '1', 'cidr' => '198.51.100.77/24'],
            ],
        ]];
        SetEndpoint($sDir, $berlinV1, [$ambiguous]);
        SetEndpoint($sDir, 'mariadb.de-txl.localhost:8443/v2/clusters', []);
        RunCollector($sDir, false);
        $service = $fetchService($berlin);
        Verify(
            $service->Get('name') === 'Berlin ambiguous LAN'
            && (int) $service->Get('cloud_lan_id') === $identity[$berlin][2]
            && $service->Get($addressField) === $identity[$berlin][3],
            'Two different VDCs reporting LAN 1 must preserve both confirmed network fields on the service.'
        );

        Verify(
            (int) $schemaOf($identity[$frankfurt][1], 'orders_live')->GetKey() === $frankfurtSchema
            && (int) $schemaOf($identity[$berlin][1], 'erp')->GetKey() === $berlinSchema,
            'Omitting the initial database must preserve both existing schemas.'
        );
        Verify(
            $lastSchemaLog() === $lastObservedSchemaLog,
            'When all clusters omit their database names, the existing schema source must stay idle.'
        );
        SetEndpoint($sDir, $berlinV1, []);
        SetEndpoint($sDir, 'mariadb.de-txl.localhost:8443/v2/clusters', []);
        RunCollector($sDir, true);
        Verify(
            $fetchService($berlin)->Get('status') === 'production',
            'A missing service within its full-load interval must stay in production.'
        );
        ExpireFixtureReplica('CloudDatabaseService', $identity[$berlin][0], 604800);
        RunCollector($sDir, true);
        Verify(
            $fetchService($berlin)->Get('status') === 'obsolete'
            && $fetchService($frankfurt)->Get('status') === 'production',
            'After expiry only the missing MariaDB service must be obsolete.'
        );
        PublishMariaDbCluster($sDir, 'de-txl', $berlin, $sVdc, 'Returning MariaDB cluster', '192.0.2.41');
        RunCollector($sDir, true);
        Verify(
            (int) $fetchService($berlin)->GetKey() === $identity[$berlin][0]
            && $fetchService($berlin)->Get('status') === 'production',
            'The same MariaDB UUID must reactivate the original CI.'
        );
        if ($bBridge) {
            $ip = '10.70.0.8';
            PublishMariaDbCluster($sDir, 'de-txl', $berlin, $sVdc, 'Berlin unique endpoint', $ip);
            RunCollector($sDir, true);
            $serviceId = $identity[$berlin][0];
            $host = One('SELECT IPv4Address WHERE org_id = :org AND ip = :ip', ['org' => $ipOrg, 'ip' => $ip]);
            $hostId = (int) $host->GetKey();
            $service = $fetchService($berlin);
            Verify(
                (int) $service->GetKey() === $serviceId && (int) $service->Get('ipaddress_id') === $hostId,
                'The first import must link the existing service to the unique host of the IPAM organization.'
            );

            $otherOrg = CreateFixtureObject('Organization', ['name' => 'Independent MariaDB address space']);
            $duplicateId = CreateFixtureObject(
                'IPv4Address',
                ['org_id' => $otherOrg, 'ip' => $ip, 'status' => 'allocated']
            );
            PublishMariaDbCluster($sDir, 'de-txl', $berlin, $sVdc, 'Berlin overlapping endpoint', $ip);
            $failure = RunCollector($sDir, false);
            Verify(
                str_contains($failure, $berlin.': Cannot uniquely resolve the observed TeemIP address.'),
                'The second import must report the ambiguous address for this cluster.'
            );
            $service = $fetchService($berlin);
            $actualId = (int) $service->Get('ipaddress_id');
            Verify(
                (int) $service->GetKey() === $serviceId && $service->Get('name') === 'Berlin overlapping endpoint',
                'The second import must independently update the name of the same service.'
            );
            Verify(
                $actualId === $hostId && $actualId !== $duplicateId,
                "Service $serviceId previously linked host $hostId, now links $actualId; the duplicate is $duplicateId."
            );
        }
        $config->ionos_products = 'compute';
        $config->ionos_api_bases = 'https://127.0.0.1:8443';
        $config->asXML($configPath);
        file_put_contents("$sDir/mariadb-requests", '');
        RunCollector($sDir, true);
        Verify(
            file_get_contents("$sDir/mariadb-requests") === '',
            'Disabling MariaDB must avoid both API generations.'
        );
        Verify(
            (int) MetaModel::GetObject('DatabaseSchema', $schema)->Get('dbserver_id') === $identity[$frankfurt][1]
            && (int) $engineOf($identity[$frankfurt][0])->GetKey() === $identity[$frankfurt][1],
            'A manual database must survive the unavailable catalog and disabled MariaDB import.'
        );
        echo "MariaDB service, engine, schema and LAN acceptance passed.\n";
    } finally {
        file_put_contents($configPath, $settings);
        file_put_contents("$sDir/pages.json", $pages);
        if (is_file("$sDir/mariadb-requests")) {
            unlink("$sDir/mariadb-requests");
        }
    }
}
