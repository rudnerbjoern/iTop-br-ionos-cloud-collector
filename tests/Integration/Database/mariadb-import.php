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

/** Verify identity, manually maintained schemas, distinct location/LAN scopes and retained partial inventory. */
function verifyMariaDbImport(string $dir, string $vdc, int $cloud, int $otherCloud, int $org, int $provider, bool $bridge): void
{
    $configPath = "$dir/conf/params.local.xml";
    $settings = file_get_contents($configPath);
    $pages = file_get_contents("$dir/pages.json");
    $berlin = '93e8d81b-94ca-4b79-97db-4a05f26f4c51';
    $frankfurt = '389fbbde-6c8b-4ef0-a719-262b79851959';
    $ipOrg = $bridge ? createFixtureObject('Organization', ['name' => 'MariaDB IPAM fixture']) : $org;
    $name = 'Order database';
    $fetchService = static fn (string $uuid) => one(
        'SELECT CloudDatabaseService WHERE org_id = :org AND provider_id = :provider AND provider_resource_id = :uuid AND engine = :engine',
        ['org' => $org, 'provider' => $provider, 'uuid' => $uuid, 'engine' => 'MariaDB']
    );
    $engineOf = static fn (int $id) => one('SELECT DBServer WHERE system_id = :id', compact('id'));
    $addressField = $bridge ? 'ipaddress_id' : 'address';
    try {
        $config = simplexml_load_string($settings);
        $config->ionos_products = 'compute,mariadb-v1,dbaas/mariadb';
        $config->ionos_api_bases = 'https://127.0.0.1:8443,https://mariadb.de-txl.localhost:8443,'
            .'https://mariadb.de-fra.localhost:8443,https://mariadb.de-txl.localhost:8443/v2,https://mariadb.de-fra.localhost:8443/v2';
        $config->ionos_page_size = '1';
        $config->ionos_ip_org_id = (string) $ipOrg;
        $vendor = 'Example MariaDB Publisher';
        $mapping = $config->addChild('db_software_vendor_mapping');
        $mapping->addAttribute('type', 'array');
        $mapping->addChild('pattern', '/^MariaDB$/'.$vendor);
        $needed = ['BRIonosDatabaseSoftwareCollector', 'BRIonosVdcCollector', 'BRIonosLanCollector', 'BRIonosNatIpv4Collector', 'BRIonosNatIpv6Collector',
            'BRIonosMariaDbServiceCollector', 'BRIonosMariaDbServerCollector', 'BRIonosMariaDbSchemaCollector'];
        enableFixtureSources($config, $dir, $needed);
        $config->asXML($configPath);
        $catalogFields = ['name' => 'MariaDB', 'version' => '10.11', 'vendor' => $vendor];
        $supportEnd = '2031-02-14';
        $originalSoftware = createFixtureObject('Software', $catalogFields + ['type' => 'DBServer', 'end_of_support' => $supportEnd]);
        $otherType = createFixtureObject('Software', $catalogFields + ['type' => 'OtherSoftware']);
        $berlinDns = 'mariadb-berlin.example.org';
        $frankfurtDns = 'mariadb-frankfurt.example.org';
        publishMariaDbCluster($dir, 'de-txl', $berlin, $vdc, $name, '192.0.2.41', dns: $berlinDns, database: 'erp');
        publishMariaDbCluster($dir, 'de-fra', $frankfurt, SECOND_VDC, $name, '198.51.100.41', dns: $frankfurtDns);
        setEndpoint($dir, 'mariadb.de-fra.localhost:8443/v2/clusters', []);
        runCollector($dir, true);
        $identity = [];
        foreach ([[$berlin, $cloud, 'de/txl', '192.0.2.41'], [$frankfurt, $otherCloud, 'de/fra', '198.51.100.41']] as [$uuid, $parent, $region, $ip]) {
            $service = $fetchService($uuid);
            $id = (int) $service->GetKey();
            $location = one('SELECT Location WHERE org_id = :provider AND name = :region', compact('provider', 'region'));
            $lan = one("SELECT CloudLan WHERE cloud_id = :parent AND provider_resource_id = '1'", compact('parent'));
            $engine = $engineOf($id);
            verify((int) $engine->Get('software_id') === $originalSoftware && $engine->Get('status') === 'active'
                && $engine->Get('software_end_of_support') === $supportEnd,
                'Both active MariaDB engines must adopt the same existing software of type DBServer.');
            verify($service->Get('status') === 'production' && $service->Get('name') === $name && (int) $service->Get('location_id') === (int) $location->GetKey()
                && (int) $service->Get('cloud_lan_id') === (int) $lan->GetKey(),
                'Equal cluster names and equal LAN numbers must reconcile within their own scopes.');
            verify($service->Get('ionos_database_version') === '10.11' && (int) $service->Get('ionos_instance_count') === 3,
                'Both generations must expose the database version and replica count on the service.');
            $reasons = [];
            verify($service->Get('dns_name') === ($uuid === $berlin ? $berlinDns : $frankfurtDns)
                && ($service->GetSynchroReplicaFlags('dns_name', $reasons) & OPT_ATT_SLAVE) !== 0,
                'The reported DNS name must be visible and locked on its managed service.');
            verify($engine->Get('dbschema_list')->Count() === ($uuid === $berlin ? 1 : 0),
                'Only a reported initial database should create a schema on its own DBServer.');
            if ($bridge) {
                $host = one('SELECT IPv4Address WHERE org_id = :org AND ip = :ip', ['org' => $ipOrg, 'ip' => $ip]);
                verify((int) $service->Get('ipaddress_id') === (int) $host->GetKey() && !(int) $host->Get('subnet_id'),
                    'Expected the subnet-free TeemIP host in the configured IPAM organization.');
            } else {
                verify($service->Get('address') === $ip, 'The service must contain the host without its CIDR suffix.');
            }
            $identity[$uuid] = [$id, (int) $engine->GetKey(), (int) $lan->GetKey(), $service->Get($addressField)];
        }
        verify($identity[$berlin][0] !== $identity[$frankfurt][0], 'Same-name clusters must have separate CIs.');
        verify(databaseSoftwareId('MariaDB', '10.11', $vendor) === $originalSoftware
            && MetaModel::GetObject('Software', $originalSoftware)->Get('end_of_support') === $supportEnd
            && MetaModel::GetObject('Software', $otherType)->Get('type') === 'OtherSoftware',
            'Adoption must match the configured publisher, version and native software type.');
        $softwareReplica = one("SELECT SynchroReplica WHERE dest_class = 'Software' AND dest_id = :id", ['id' => $originalSoftware]);
        verify($softwareReplica->Get('status') === 'synchronized' && !(bool) $softwareReplica->Get('status_dest_creator'),
            'The native catalog source must adopt the existing software.');
        $engine = $engineOf($identity[$berlin][0]);
        $engine->Set('status', 'inactive');
        $engine->DBUpdate();
        $schemaOf = static fn (int $parent, string $name) => one(
            'SELECT DatabaseSchema WHERE dbserver_id = :parent AND name = :name', compact('parent', 'name')
        );
        $berlinSchema = (int) $schemaOf($identity[$berlin][1], 'erp')->GetKey();
        verifyNativeReplica('DatabaseSchema', $berlinSchema, $berlin.'/'.hash('sha256', 'erp'));
        $frankfurtSchema = createFixtureObject('DatabaseSchema', [
            'name' => 'erp', 'org_id' => $org, 'dbserver_id' => $identity[$frankfurt][1],
        ]);
        $schema = createFixtureObject('DatabaseSchema', [
            'name' => 'order_archive', 'org_id' => $org, 'dbserver_id' => $identity[$frankfurt][1],
        ]);

        // Frankfurt reappears in both generations while Berlin's v1 name still lags behind v2.
        publishMariaDbCluster($dir, 'de-fra', $frankfurt, SECOND_VDC, $name, '198.51.100.41', dns: $frankfurtDns, database: 'erp');
        publishMariaDbCluster($dir, 'de-txl', $berlin, $vdc, 'Berlin orders', '192.0.2.41', '11.4', 2, 'new-berlin.example.org', 'erp');
        $berlinV1 = 'mariadb.de-txl.localhost:8443/clusters';
        $allPages = json_decode(file_get_contents("$dir/pages.json"), true, flags: JSON_THROW_ON_ERROR);
        $older = $allPages[$berlinV1]['items'];
        $older[0]['properties']['displayName'] = $name;
        $older[0]['properties']['mariadbVersion'] = '10.11';
        $older[0]['properties']['instances'] = 3;
        $older[0]['properties']['dnsName'] = $berlinDns;
        setEndpoint($dir, $berlinV1, $older);
        runCollector($dir, true);
        foreach ([$berlin, $frankfurt] as $uuid) {
            $service = $fetchService($uuid);
            $id = (int) $service->GetKey();
            verify([$id, (int) $engineOf($id)->GetKey(), (int) $service->Get('cloud_lan_id'), $service->Get($addressField)] === $identity[$uuid],
                'Replaying both API generations or renaming a cluster changed an inventory ID.');
        }
        $newSoftware = databaseSoftwareId('MariaDB', '11.4', $vendor);
        $berlinEngine = $engineOf($identity[$berlin][0]);
        verify($newSoftware !== $originalSoftware && (int) $berlinEngine->Get('software_id') === $newSoftware
            && $berlinEngine->Get('status') === 'inactive' && (int) $engineOf($identity[$frankfurt][0])->Get('software_id') === $originalSoftware,
            'Upgrading one MariaDB engine must retain its manually assigned status and the other engine\'s software.');
        $updated = $fetchService($berlin);
        verify($updated->Get('name') === 'Berlin orders' && $updated->Get('ionos_database_version') === '11.4'
            && (int) $updated->Get('ionos_instance_count') === 2, 'The v2 rename, upgrade and scale must apply to the existing service.');

        verify($updated->Get('dns_name') === 'new-berlin.example.org', 'The preferred v2 DNS name must update on the same CI.');
        $adopted = $schemaOf($identity[$frankfurt][1], 'erp');
        verify((int) $adopted->GetKey() === $frankfurtSchema && $frankfurtSchema !== $berlinSchema
            && (int) $schemaOf($identity[$berlin][1], 'erp')->GetKey() === $berlinSchema,
            'Equal names on separate clusters must keep separate IDs and adopt the matching manual schema.');
        verifyNativeReplica('DatabaseSchema', $frankfurtSchema, $frankfurt.'/'.hash('sha256', 'erp'));
        $reasons = [];
        verify(($adopted->GetSynchroReplicaFlags('name', $reasons) & OPT_ATT_SLAVE) === 0, 'The schema name must remain editable.');
        $adopted->Set('name', 'orders_live');
        $adopted->DBUpdate();

        // A failed cluster listing stops collection before the native source executes.
        expireFixtureReplica('CloudDatabaseService', $identity[$berlin][0], 604800);
        setEndpoint($dir, $berlinV1, [], 403);
        setEndpoint($dir, 'mariadb.de-txl.localhost:8443/v2/clusters', [], 403);
        publishMariaDbCluster($dir, 'de-fra', $frankfurt, SECOND_VDC, 'Frankfurt orders', '198.51.100.41', null, null, database: 'erp');
        $failure = runCollector($dir, false);
        $partial = $fetchService($frankfurt);
        verify((int) $engineOf($identity[$frankfurt][0])->Get('software_id') === $originalSoftware,
            'An omitted MariaDB version must retain the previous software assignment.');
        verify($partial->Get('ionos_database_version') === '10.11' && (int) $partial->Get('ionos_instance_count') === 3,
            'A complete observation without version or instance count must preserve both values.');
        verify(str_contains($failure, 'de/txl') && $partial->Get('name') === $name
            && $fetchService($berlin)->Get('status') === 'production' && $fetchService($berlin)->Get('name') === 'Berlin orders' && (int) $fetchService($berlin)->Get('cloud_lan_id') === $identity[$berlin][2]
            && $fetchService($berlin)->Get($addressField) === $identity[$berlin][3],
            'An incomplete Berlin list must protect expired replicas and defer Frankfurt until the next complete load.');

        verify($partial->Get('dns_name') === $frankfurtDns
            && (int) $schemaOf($identity[$frankfurt][1], 'orders_live')->GetKey() === $frankfurtSchema
            && $engineOf($identity[$frankfurt][0])->Get('dbschema_list')->Count() === 2,
            'Missing DNS must keep the previous value. Replaying the initial database must preserve its manual rename.');

        $schemaSource = one('SELECT SynchroDataSource WHERE name = :name', [
            'name' => "IONOS MariaDB databases - org $org - provider $provider",
        ]);
        $lastSchemaLog = static fn () => max((new \DBObjectSet(
            \DBObjectSearch::FromOQL('SELECT SynchroLog WHERE sync_source_id = :source'), [], ['source' => $schemaSource->GetKey()]
        ))->GetColumnAsArray('id'));
        $lastObservedSchemaLog = $lastSchemaLog();

        // Recover Berlin's list, but give its cluster a LAN in a VDC outside the observed inventory.
        publishMariaDbCluster($dir, 'de-fra', $frankfurt, SECOND_VDC, 'Frankfurt orders', '198.51.100.41', null, null);
        publishMariaDbCluster($dir, 'de-txl', $berlin, '7afdef3c-c2b7-40d0-bdf6-17658128cc0e', 'Berlin remote LAN', '192.0.2.41');
        $failure = runCollector($dir, false);
        verify($fetchService($frankfurt)->Get('name') === 'Frankfurt orders' && $fetchService($berlin)->Get('name') === 'Berlin remote LAN'
            && (int) $fetchService($berlin)->Get('cloud_lan_id') === $identity[$berlin][2]
            && $fetchService($berlin)->Get($addressField) === $identity[$berlin][3],
            'An unresolved connection must retain the previous assignment and still update the service.');

        $ambiguous = ['id' => $berlin, 'type' => 'cluster', 'properties' => [
            'displayName' => 'Berlin ambiguous LAN', 'connections' => [
                ['datacenterId' => $vdc, 'lanId' => '1', 'cidr' => '192.0.2.77/24'],
                ['datacenterId' => SECOND_VDC, 'lanId' => '1', 'cidr' => '198.51.100.77/24'],
            ],
        ]];
        setEndpoint($dir, $berlinV1, [$ambiguous]);
        setEndpoint($dir, 'mariadb.de-txl.localhost:8443/v2/clusters', []);
        runCollector($dir, false);
        $service = $fetchService($berlin);
        verify($service->Get('name') === 'Berlin ambiguous LAN' && (int) $service->Get('cloud_lan_id') === $identity[$berlin][2]
            && $service->Get($addressField) === $identity[$berlin][3],
            'Two different VDCs reporting LAN 1 must preserve both confirmed network fields on the service.');

        verify((int) $schemaOf($identity[$frankfurt][1], 'orders_live')->GetKey() === $frankfurtSchema
            && (int) $schemaOf($identity[$berlin][1], 'erp')->GetKey() === $berlinSchema,
            'Omitting the initial database must preserve both existing schemas.');
        verify($lastSchemaLog() === $lastObservedSchemaLog,
            'When all clusters omit their database names, the existing schema source must stay idle.');
        setEndpoint($dir, $berlinV1, []);
        setEndpoint($dir, 'mariadb.de-txl.localhost:8443/v2/clusters', []);
        runCollector($dir, true);
        verify($fetchService($berlin)->Get('status') === 'production',
            'A missing service within its full-load interval must stay in production.');
        expireFixtureReplica('CloudDatabaseService', $identity[$berlin][0], 604800);
        runCollector($dir, true);
        verify($fetchService($berlin)->Get('status') === 'obsolete' && $fetchService($frankfurt)->Get('status') === 'production',
            'After expiry only the missing MariaDB service must be obsolete.');
        publishMariaDbCluster($dir, 'de-txl', $berlin, $vdc, 'Returning MariaDB cluster', '192.0.2.41');
        runCollector($dir, true);
        verify((int) $fetchService($berlin)->GetKey() === $identity[$berlin][0] && $fetchService($berlin)->Get('status') === 'production',
            'The same MariaDB UUID must reactivate the original CI.');
        if ($bridge) {
            $ip = '10.70.0.8';
            publishMariaDbCluster($dir, 'de-txl', $berlin, $vdc, 'Berlin unique endpoint', $ip);
            runCollector($dir, true);
            $serviceId = $identity[$berlin][0];
            $host = one('SELECT IPv4Address WHERE org_id = :org AND ip = :ip', ['org' => $ipOrg, 'ip' => $ip]);
            $hostId = (int) $host->GetKey();
            $service = $fetchService($berlin);
            verify((int) $service->GetKey() === $serviceId && (int) $service->Get('ipaddress_id') === $hostId,
                'The first import must link the existing service to the unique host of the IPAM organization.');

            $otherOrg = createFixtureObject('Organization', ['name' => 'Independent MariaDB address space']);
            $duplicateId = createFixtureObject('IPv4Address', ['org_id' => $otherOrg, 'ip' => $ip, 'status' => 'allocated']);
            publishMariaDbCluster($dir, 'de-txl', $berlin, $vdc, 'Berlin overlapping endpoint', $ip);
            $failure = runCollector($dir, false);
            verify(str_contains($failure, $berlin.': Cannot uniquely resolve the observed TeemIP address.'),
                'The second import must report the ambiguous address for this cluster.');
            $service = $fetchService($berlin);
            $actualId = (int) $service->Get('ipaddress_id');
            verify((int) $service->GetKey() === $serviceId && $service->Get('name') === 'Berlin overlapping endpoint',
                'The second import must independently update the name of the same service.');
            verify($actualId === $hostId && $actualId !== $duplicateId,
                "Service $serviceId previously linked host $hostId, now links $actualId; the duplicate is $duplicateId.");
        }
        $config->ionos_products = 'compute';
        $config->ionos_api_bases = 'https://127.0.0.1:8443';
        $config->asXML($configPath);
        file_put_contents("$dir/mariadb-requests", '');
        runCollector($dir, true);
        verify(file_get_contents("$dir/mariadb-requests") === '', 'Disabling MariaDB must avoid both API generations.');
        verify((int) MetaModel::GetObject('DatabaseSchema', $schema)->Get('dbserver_id') === $identity[$frankfurt][1]
            && (int) $engineOf($identity[$frankfurt][0])->GetKey() === $identity[$frankfurt][1],
            'A manual database must survive the unavailable catalog and disabled MariaDB import.');
        echo "MariaDB service, engine, schema and LAN acceptance passed.\n";
    } finally {
        file_put_contents($configPath, $settings);
        file_put_contents("$dir/pages.json", $pages);
        if (is_file("$dir/mariadb-requests")) {
            unlink("$dir/mariadb-requests");
        }
    }
}
