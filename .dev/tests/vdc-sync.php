<?php

/**
 * Synchronize virtual datacenters and their LANs against an isolated iTop and a loopback IONOS fixture.
 *
 * @copyright   Copyright (C) 2026 Björn Rudner
 * @license     https://www.gnu.org/licenses/gpl-3.0.en.html
 */

declare(strict_types=1);

namespace BR\IonosCloud\Collector\Tests;

use Config;
use DBObjectSearch;
use DBObjectSet;
use MetaModel;
use SimpleXMLElement;

require_once __DIR__.'/integration/support/itop-fixture.php';
require_once __DIR__.'/integration/support/ionos-fixture.php';
require_once __DIR__.'/integration/support/base-cli.php';
require_once __DIR__.'/integration/compute/server-fixtures.php';
require_once __DIR__.'/integration/ipam/addresses.php';
require_once __DIR__.'/integration/ipam/allocation-import.php';
require_once __DIR__.'/integration/network/lan-import.php';
require_once __DIR__.'/integration/database/database-fixtures.php';

require_once __DIR__.'/integration/network/nat-import.php';
require_once __DIR__.'/integration/network/pcc-import.php';
require_once __DIR__.'/integration/ipam/subnet-import.php';

if (($argv[1] ?? '') === 'serve-ionos') {
    ServeIonos($argv[2]);
    exit;
}

Verify(getenv('ITOP_TEST_MODE') === '1' && getenv('ITOP_TEST_DB_HOST') === 'test-db'
    && getenv('ITOP_TEST_DB_NAME') === 'itop_test' && getenv('ITOP_TEST_DB_USER') === 'itop_test'
    && getenv('IONOS_TOKEN') === false, 'This fixture requires the isolated iTop runner with no live IONOS token.');
$root = realpath('/var/www/html');
if ($root === false) {
    throw new \RuntimeException('The disposable iTop runtime is missing.');
}
$root .= '/';
require $root.'approot.inc.php';
require_once $root.'core/config.class.inc.php';
$itop = new Config($root.'conf/production/config-itop.php');
Verify(
    $itop->Get('db_host') === 'test-db'
    && $itop->Get('db_name') === 'itop_test'
    && $itop->Get('db_user') === 'itop_test',
    'iTop is not connected to the disposable database.'
);
require_once $root.'application/startup.inc.php';
$admin = One("SELECT User WHERE login = 'admin'");
$rest = One("SELECT URP_Profiles WHERE name = 'REST Services User'");
$links = new DBObjectSet(
    DBObjectSearch::FromOQL('SELECT URP_UserProfile WHERE userid = :u AND profileid = :p'),
    [],
    ['u' => $admin->GetKey(), 'p' => $rest->GetKey()]
);
if ($links->Count() === 0) {
    $link = MetaModel::NewObject('URP_UserProfile');
    $link->Set('userid', $admin->GetKey());
    $link->Set('profileid', $rest->GetKey());
    $link->DBInsert();
}

$inputs = '/extension/.dev';
$directory = sys_get_temp_dir().'/ionos-base-'.bin2hex(random_bytes(7));
Verify(
    mkdir($directory, 0700) && mkdir("$directory/conf") && mkdir("$directory/collectors"),
    'Cannot create private test directory.'
);
copy("$inputs/base/exec.php", "$directory/exec.php");
symlink("$inputs/base/core", "$directory/core");
copy("$inputs/base/conf/params.distrib.xml", "$directory/conf/params.distrib.xml");
$copy = StartService(['cp', '-R', "$inputs/module/.", "$directory/collectors"]);
Verify(proc_close($copy) === 0, 'Could not copy the collector package into the fixture.');
InstallFixtureReadPlan($directory, $inputs);
$mode = trim(file_get_contents("$inputs/bridge-mode") ?: throw new \RuntimeException('Missing input.'));
$genericOnly = in_array($mode, ['Generic', 'GenericBridge'], true);
$modules = GetModulesInfo();
Verify(
    isset($modules['br-cloud-datamodel']) && isset($modules['br-ionos-cloud-datamodel']) === !$genericOnly,
    'The installed cloud modules differ from the selected variant.'
);
Verify(
    MetaModel::IsValidAttCode('Cloud', 'ionos_sec_auth_protection') === !$genericOnly,
    'The IONOS field must be installed exclusively by its add-on.'
);
$providers = new DBObjectSet(DBObjectSearch::FromOQL("SELECT Organization WHERE code = 'IONOS'"));
Verify($providers->Count() === ($genericOnly ? 0 : 1), 'Unexpected IONOS sample data selection.');
if ($genericOnly) {
    $provider = MetaModel::NewObject('Organization');
    $provider->Set('name', 'Generic test provider');
    $provider->DBInsert();
} else {
    $provider = FetchFixture($providers);
}
$customer = MetaModel::NewObject('Organization');
$customer->Set('name', 'VDC test customer '.basename($directory));
$customer->DBInsert();
$bridge = isset($modules['br-cloud-datamodel-bridge-for-teemip']);
$expectedBridge = in_array($mode, ['Bridge', 'GenericBridge'], true);
Verify($bridge === $expectedBridge, 'Installed bridge differs from requested test configuration.');
Verify(
    MetaModel::IsValidAttCode('Cloud', 'ip_objects_list') === $expectedBridge,
    'The neutral IP object list must follow TeemIP availability independently of the IONOS add-on.'
);
if ($bridge) {
    Verify(
        (new DBObjectSet(
            DBObjectSearch::FromOQL('SELECT IPv6Block WHERE org_id = :org'),
            [],
            ['org' => $customer->GetKey()]
        ))->Count() === 0,
        'The first import must start with an empty customer IPv6 address space.'
    );
}
$xml = new SimpleXMLElement('<parameters/>');
$xml->itop_url = 'http://127.0.0.1:8082';
$xml->itop_login = 'admin';
$xml->itop_password = getenv('ITOP_TEST_ADMIN_PASSWORD');
$xml->ionos_products = 'compute';
$xml->ionos_org_id = (string) $customer->GetKey();
$xml->ionos_provider_id = (string) $provider->GetKey();
$fixtureToken = bin2hex(random_bytes(24));
$xml->ionos_token = $fixtureToken;
$xml->asXML("$directory/conf/params.local.xml");
putenv('IONOS_FIXTURE_TOKEN='.$fixtureToken);
$cert = StartService(
    [
        'openssl',
        'req',
        '-x509',
        '-newkey',
        'rsa:2048',
        '-nodes',
        '-keyout',
        "$directory/key.pem",
        '-out',
        "$directory/cert.pem",
        '-subj',
        '/CN=127.0.0.1',
        '-addext',
        'subjectAltName=IP:127.0.0.1,DNS:vpn.de-txl.localhost,DNS:vpn.de-fra.localhost,'
            .'DNS:mariadb.de-txl.localhost,DNS:mariadb.de-fra.localhost,DNS:postgresql.de-txl.localhost,'
            .'DNS:postgresql.de-fra.localhost,DNS:mongodb.de-fra.localhost,'
            .'DNS:in-memory-db.de-fra.localhost,DNS:nfs.de-fra.localhost',
        '-days',
        '1'
    ]
);
Verify(proc_close($cert) === 0, 'Could not create ephemeral TLS identity.');
putenv("IONOS_NIC_FIXTURE_DIRECTORY=$directory");
$web = StartService(
    [PHP_BINARY, '-S', '127.0.0.1:8082', '-t', $root, __DIR__.'/integration/support/nic-target-router.php']
);
$ionos = StartService([PHP_BINARY, __FILE__, 'serve-ionos', $directory]);
try {
    foreach ([8082, 8443] as $port) {
        for ($attempt = 0; $attempt < 100; ++$attempt) {
            $socket = @stream_socket_client("tcp://127.0.0.1:$port", $errno, $error, 0.1);
            if ($socket) {
                fclose($socket);
                break;
            }
            usleep(30000);
        }
        Verify((bool) $socket, "Fixture service did not listen on $port.");
    }
    $uuid = bin2hex(random_bytes(4)).'-0000-4000-8000-123456789abc';
    $lookup = 'SELECT Cloud WHERE provider_id = :provider AND provider_resource_id = :uuid';
    $lanLookup = "SELECT CloudLan WHERE cloud_id = :cloud AND provider_resource_id = '1'";
    SetPage($directory, $uuid, 'VDC before rename', true);
    SetLan($directory, $uuid, 'Internal LAN', false);
    SetLan($directory, SECOND_VDC, null, true);
    SetEndpoint($directory, "/datacenters/$uuid/natgateways", []);
    SetEndpoint($directory, "/datacenters/".SECOND_VDC."/natgateways", []);
    SetEndpoint($directory, "/datacenters/$uuid/networkloadbalancers", []);
    SetEndpoint($directory, "/datacenters/".SECOND_VDC."/networkloadbalancers", []);
    SetEndpoint($directory, '/pccs', []);
    SetEndpoint($directory, '/backupunits', []);
    SetEndpoint($directory, '/targetgroups', []);
    SetEndpoint($directory, '/ipblocks', []);
    SetEndpoint($directory, '/images', []);
    SetEndpoint($directory, "/datacenters/$uuid/volumes", []);
    SetEndpoint($directory, "/datacenters/".SECOND_VDC."/volumes", []);
    SetEndpoint($directory, "/datacenters/$uuid/servers", []);
    SetEndpoint($directory, "/datacenters/".SECOND_VDC."/servers", []);
    if (is_file("$inputs/combined-acceptance")) {
        $suite = $root.'extensions/br-ionos-cloud-datamodel/.dev/tests/integration.php';
        $process = proc_open([PHP_BINARY, $suite], [STDIN, STDOUT, STDERR], $pipes);
        Verify(is_resource($process) && proc_close($process) === 0, "Installed model checks failed in $suite.");
        $xml->ionos_products = 'all';
        $profiles = $xml->addChild('ionos_s3_credentials');
        $profiles->addAttribute('type', 'array');
        foreach (['contract', 'user'] as $ownership) {
            $profile = $profiles->addChild('credential');
            $profile->addChild('owner_type', $ownership);
            $profile->addChild('access_key', 'fixture-'.$ownership);
            $profile->addChild('secret_key', bin2hex(random_bytes(24)));
        }
        $xml->asXML("$directory/conf/params.local.xml");
        foreach (
            [
            '/clusters',
            '/v2/clusters',
            '/ipsecgateways',
            '/wireguardgateways',
            '/v2/backups',
            '/v2/snapshots'
            ] as $path
        ) {
            SetEndpoint($directory, $path, []);
        }
        $servers = "/datacenters/$uuid/servers";
        SetEndpoint($directory, $servers, [VmServer(VM_A, 'Combined acceptance VM')]);
        SetEndpoint($directory, "$servers/".VM_A.'/nics', [NicObservation(NIC_A, [
            'name' => 'Application NIC', 'mac' => '02:00:5e:10:00:01', 'lan' => 1,
            'ips' => ['10.70.0.8'], 'ipv6Ips' => [],
        ])]);
        $gpuIds = ['693b46fc-e0f2-459b-b7ad-9a7b36061734', 'c5b0679a-a726-447b-9174-fe12c972eec5'];
        $gpuRows = [];
        foreach ($gpuIds as $gpuId) {
            $gpuRows[] = ['id' => $gpuId, 'type' => 'gpu', 'properties' => [
                'name' => 'Compute card', 'vendor' => 'NVIDIA', 'model' => 'A100', 'type' => 'passthrough',
            ]];
        }
        SetEndpoint($directory, "$servers/".VM_A.'/gpus', $gpuRows);
        $certificateProvider = 'aa100001-2ad0-46ed-940a-8426d3f97859';
        $automation = 'aa100002-2ad0-46ed-940a-8426d3f97859';
        $issued = 'aa100003-2ad0-46ed-940a-8426d3f97859';
        $renewed = 'aa100004-2ad0-46ed-940a-8426d3f97859';
        $uploaded = 'aa100005-2ad0-46ed-940a-8426d3f97859';
        $dnsNames = ['commonName' => 'portal.example.org', 'subjectAlternativeNames' => ['www.example.org']];
        SetEndpoint(
            $directory,
            '/providers',
            [['id' => $certificateProvider, 'properties' => ['name' => 'Example ACME']]]
        );
        SetEndpoint(
            $directory,
            '/auto-certificates',
            [
                [
                    'id' => $automation,
                    'properties' => $dnsNames + [
                        'provider' => $certificateProvider,
                        'name' => 'Portal renewal',
                        'keyAlgorithm' => 'rsa2048'
                    ]
                ]
            ]
        );
        $certificates = [];
        foreach ([$issued => '2025', $renewed => '2026', $uploaded => '2027'] as $id => $year) {
            $metadata = $dnsNames + [
                'serialNumber' => '00:AB:'.substr($year, 0, 2).':'.substr($year, 2),
                'notBefore' => "$year-01-01T00:00:00Z",
                'notAfter' => "$year-12-31T23:59:59Z"
            ];
            if ($id !== $uploaded) {
                $metadata['autoCertificate'] = $automation;
            }
            $certificates[] = ['id' => $id, 'properties' => ['name' => 'Portal certificate'], 'metadata' => $metadata];
        }
        SetEndpoint($directory, '/certificates', $certificates);
        RunCollector($directory, true);
        $cloud = One($lookup, ['uuid' => $uuid, 'provider' => $provider->GetKey()]);
        $lan = One($lanLookup, ['cloud' => $cloud->GetKey()]);
        $vm = VmByIdentity((int) $cloud->GetKey(), VM_A);
        $gpuCiIds = [];
        foreach ($gpuIds as $gpuId) {
            $card = One(
                'SELECT CloudGpu WHERE virtualmachine_id = :vm AND provider_resource_id = :card',
                ['vm' => $vm->GetKey(), 'card' => $gpuId]
            );
            Verify(
                $card->Get('name') === 'Compute card' && $card->Get('vendor') === 'NVIDIA'
                    && $card->Get('model') === 'A100' && $card->Get('attachment_mode') === 'passthrough'
                    && $card->Get('status') === 'production',
                'GPU inventory must preserve each card and its attachment mode.'
            );
            $gpuCiIds[] = (int) $card->GetKey();
        }
        // Exercise the native GPU lifecycle without another full collector run.
        $sourceId = (int) FetchFixture(FixtureReplicas('CloudGpu', $gpuCiIds[0]))->Get('sync_source_id');
        $source = MetaModel::GetObject('SynchroDataSource', $sourceId);
        \UserRights::Login('admin');
        ExpireFixtureReplica('CloudGpu', $gpuCiIds[1], (int) $source->Get('full_load_periodicity'));
        $log = (new \SynchroExecution($source))->Process();
        Verify(
            $log->GetErrorCount() === 0 && $log->Get('status') === 'completed'
            && One('SELECT CloudGpu WHERE id = :id', ['id' => $gpuCiIds[0]])->Get('status') === 'production'
            && One('SELECT CloudGpu WHERE id = :id', ['id' => $gpuCiIds[1]])->Get('status') === 'obsolete',
            'Only the expired missing card should become obsolete. '.$log->Get('last_error')
        );
        // Replay the original two-card snapshot through the same import endpoint as the Base.
        $sGpuCsv = file_get_contents("$directory/data/vm-gpus/".VM_A.'/BRIonosGpuCollector-1.csv');
        if ($sGpuCsv === false) {
            throw new \RuntimeException('Missing GPU snapshot.');
        }
        Verify(
            str_contains($sGpuCsv, $gpuIds[0]) && str_contains($sGpuCsv, $gpuIds[1]),
            'The original GPU snapshot must contain both cards.'
        );
        StageFixtureCsv($sourceId, $sGpuCsv);
        $log = (new \SynchroExecution($source))->Process();
        Verify(
            $log->GetErrorCount() === 0 && $log->Get('status') === 'completed'
            && One('SELECT CloudGpu WHERE id = :id', ['id' => $gpuCiIds[1]])->Get('status') === 'production',
            'A returning GPU must reactivate on the same CI. '.$log->Get('last_error')
        );
        sort($gpuCiIds, SORT_NUMERIC);
        Verify(
            LinkedFixtureIds('VirtualMachine', (int) $vm->GetKey(), 'cloud_gpus_list', 'id') === $gpuCiIds,
            'Both identical-model cards must appear on their VM.'
        );
        $nic = NicObject(NIC_A);
        Verify(
            (int) $nic->Get('virtualmachine_id') === (int) $vm->GetKey()
                && (int) $nic->Get('cloud_lan_id') === (int) $lan->GetKey(),
            'The imported NIC must link to its VM and Cloud LAN.'
        );
        Verify(
            $bridge ? isset(NicAddresses((int) $nic->GetKey())['10.70.0.8']) : $nic->Get('ipaddress') === '10.70.0.8',
            'The imported NIC must expose its IPv4 address in the installed model.'
        );
        foreach (['contract' => '10000001', 'user' => 'example-canonical-user'] as $type => $owner) {
            $bucket = One(
                'SELECT CloudObjectStorageBucket WHERE org_id = :org AND provider_id = :provider'
                .' AND name = :name AND owner_type = :type AND owner_identifier = :owner',
                ['org' => $customer->GetKey(), 'provider' => $provider->GetKey(), 'name' => "fixture-$type-bucket",
                'type' => $type,
                'owner' => $owner]
            );
            Verify(
                $bucket->Get('status') === 'production'
                && (string) $bucket->Get('region') === ($type === 'contract' ? 'eu-central-4' : ''),
                'Signed inventory must import both owners, even if an individual region lookup is denied.'
            );
        }
        $renewal = One('SELECT CloudCertificateAutomation WHERE provider_resource_id = :id', ['id' => $automation]);
        $issuer = One(
            'SELECT CloudCertificateProvider WHERE provider_resource_id = :id',
            ['id' => $certificateProvider]
        );
        Verify(
            (int) $renewal->Get('certificate_provider_id') === (int) $issuer->GetKey(),
            'The renewal configuration must resolve its ACME provider.'
        );
        foreach ($certificates as $observation) {
            $record = One('SELECT CloudCertificate WHERE provider_resource_id = :id', ['id' => $observation['id']]);
            Verify(
                $record->Get('status') === 'production'
                && $record->Get('serial_number') === $observation['metadata']['serialNumber'],
                'Every observed certificate must keep its own identity and serial, even if expired.'
            );
            Verify(
                (int) $record->Get('automation_id') ===
                    ($observation['id'] === $uploaded ? 0 : (int) $renewal->GetKey()),
                'Only automatically issued certificates should belong to the renewal.'
            );
        }
        echo "{$mode}: provider model and one native collector synchronization passed.\n";
        return;
    }
    if ($genericOnly) {
        $sourceSearch = DBObjectSearch::FromOQL('SELECT SynchroDataSource');
        $sourcesBefore = (new DBObjectSet($sourceSearch))->Count();
        foreach ([['--configure_only'], []] as $flags) {
            $output = RunCollector($directory, false, ...$flags);
            Verify(
                str_contains($output, 'br-ionos-cloud-datamodel'),
                'Expected the collector to identify the missing IONOS module.'
            );
            Verify(
                (new DBObjectSet($sourceSearch))->Count() === $sourcesBefore,
                'The collector modified the source list on a generic-only target.'
            );
        }
        $created = new DBObjectSet(
            DBObjectSearch::FromOQL($lookup),
            [],
            ['uuid' => $uuid, 'provider' => $provider->GetKey()]
        );
        Verify($created->Count() === 0, 'The collector imported a Cloud on a generic-only target.');
        echo "Generic-only target rejected before synchronization.\n";
        return;
    }
    require_once __DIR__.'/integration/database/database-backup-import.php';
    if (is_file("$inputs/database-backup-only")) {
        VerifyDatabaseBackupImport($directory, (int) $customer->GetKey(), (int) $provider->GetKey());
        return;
    }
    if (is_file("$inputs/source-lifecycle-only")) {
        require_once __DIR__.'/integration/base/source-lifecycle.php';
        VerifySourceLifecycle($directory, $uuid, (int) $customer->GetKey(), (int) $provider->GetKey(), $bridge);
        return;
    }
    if (is_file("$inputs/nfs-only")) {
        require_once __DIR__.'/integration/storage/nfs-import.php';
        VerifyNfsImport($directory, $uuid, $bridge);
        return;
    }
    if (is_file("$inputs/subnet-only")) {
        VerifySubnetImport($directory, $uuid, (int) $customer->GetKey(), $bridge);
        return;
    }
    if (is_file("$inputs/alb-only")) {
        require_once __DIR__.'/integration/loadbalancing/alb-import.php';
        VerifyAlbImport($directory, $uuid, (int) $customer->GetKey(), $bridge);
        return;
    }
    if (is_file("$inputs/security-groups-only")) {
        require_once __DIR__.'/integration/network/security-group-import.php';
        VerifySecurityGroupImport($directory, $uuid);
        return;
    }
    if (is_file("$inputs/classic-load-balancer-only")) {
        require_once __DIR__.'/integration/loadbalancing/classic-load-balancer-import.php';
        VerifyClassicLoadBalancerImport($directory, $uuid, (int) $customer->GetKey(), $bridge);
        return;
    }
    if (is_file("$inputs/pcc-only")) {
        VerifyCrossConnectImport($directory, $uuid, (int) $customer->GetKey(), (int) $provider->GetKey());
        echo "Private Cross Connect native synchronization passed.\n";
        return;
    }
    $foreignProvider = MetaModel::NewObject('Organization');
    $foreignProvider->Set('name', 'Other cloud provider');
    $foreignProvider->DBInsert();
    $foreignCloud = MetaModel::NewObject('Cloud');
    $foreignCloud->Set('name', 'Other provider same ID');
    $foreignCloud->Set('provider_id', $foreignProvider->GetKey());
    $foreignCloud->Set('org_id', $customer->GetKey());
    $foreignCloud->Set('provider_resource_id', $uuid);
    $foreignCloud->DBInsert();
    $configPath = "$directory/conf/params.local.xml";
    // Reversing any native prerequisite must be rejected before the Base configures sources.
    $outOfOrder = ['BRIonosNatGatewayCollector', 'BRIonosNicCollector'];
    if ($bridge) {
        $outOfOrder[] = 'BRIonosNicIpv4LinkCollector';
    }
    foreach ($outOfOrder as $name) {
        $invalid = FixtureXml(file_get_contents($configPath));
        $sequence = $invalid->addChild('collectors_launch_sequence');
        $sequence->addAttribute('type', 'array');
        $early = $sequence->addChild('collector');
        $early->addChild('name', $name);
        $early->addChild('enable', 'yes');
        $early->addChild('rank', '0');
        $invalid->asXML($configPath);
        try {
            $failure = RunCollector($directory, false, '--configure_only');
            Verify(
                str_contains($failure, "prerequisites for $name"),
                "Invalid source order was not rejected for $name. ".substr($failure, -1000)
            );
        } finally {
            $xml->asXML($configPath);
        }
    }
    if (is_file("$inputs/nlb-only") && !is_file("$inputs/nat-only") && !is_file("$inputs/vpn-only")) {
        EnableFixtureSources($xml, $directory, [
            'BRIonosVdcCollector', 'BRIonosPrivateCrossConnectCollector', 'BRIonosLanCollector',
            'BRIonosVdcIpv6BlockCollector', 'BRIonosVdcIpv6AllocationCollector',
            'BRIonosNatIpv4Collector', 'BRIonosNatIpv6Collector', 'BRIonosNatGatewayCollector',
            'BRIonosNatGatewayPublicAddressCollector', 'BRIonosNlbCollector',
            'BRIonosNlbListenerAddressCollector', 'BRIonosNlbBackendAddressCollector',
            'BRIonosNlbForwardingRuleCollector', 'BRIonosNlbRuleTargetCollector',
        ]);
        $xml->asXML($configPath);
    }
    RunCollector($directory, true, '--configure_only');
    RunCollector($directory, true);
    $source = One('SELECT SynchroDataSource WHERE name = :name', [
        'name' => 'IONOS VDCs - org '.$customer->GetKey().' - provider '.$provider->GetKey(),
    ]);
    $attributes = new DBObjectSet(DBObjectSearch::FromOQL(
        'SELECT SynchroAttribute WHERE sync_source_id = :source AND attcode = :field'
    ), [], ['source' => $source->GetKey(), 'field' => 'ip_objects_list']);
    Verify(
        $attributes->Count() === 0 || !(bool) FetchFixture($attributes)->Get('update'),
        'The VDC source must never overwrite the entire Cloud IP list.'
    );
    $csv = fopen("$directory/data/BRIonosVdcCollector-1.csv", 'rb');
    if (!is_resource($csv)) {
        throw new \RuntimeException('Missing Base collection output.');
    }
    $columns = fgetcsv($csv, 0, ';', '"', '\\');
    fclose($csv);
    Verify(
        is_array($columns) && !in_array('ip_objects_list', $columns, true),
        'The VDC CSV must leave individual TeemIP links to the allocation import.'
    );
    $cloud = One($lookup, ['uuid' => $uuid, 'provider' => $provider->GetKey()]);
    $id = $cloud->GetKey();
    $otherCloud = One($lookup, ['uuid' => SECOND_VDC, 'provider' => $provider->GetKey()]);
    require_once __DIR__.'/integration/database/mariadb-import.php';
    require_once __DIR__.'/integration/database/postgresql-import.php';
    require_once __DIR__.'/integration/database/mongodb-import.php';
    if (is_file("$inputs/mongodb-only")) {
        VerifyMongoDbImport($directory, $uuid, (int) $customer->GetKey(), (int) $provider->GetKey(), $bridge);
        return;
    }
    require_once __DIR__.'/integration/database/valkey-import.php';
    if (is_file("$inputs/valkey-only")) {
        VerifyValkeyImport($directory, $uuid, (int) $customer->GetKey(), (int) $provider->GetKey(), $bridge);
        return;
    }
    if (is_file("$inputs/postgresql-only")) {
        VerifyPostgreSqlImport($directory, $uuid, (int) $customer->GetKey(), (int) $provider->GetKey(), $bridge);
        return;
    }
    if (is_file("$inputs/mariadb-only")) {
        VerifyMariaDbImport(
            $directory,
            $uuid,
            (int) $id,
            (int) $otherCloud->GetKey(),
            (int) $customer->GetKey(),
            (int) $provider->GetKey(),
            $bridge
        );
        return;
    }
    require_once __DIR__.'/integration/storage/volume-import.php';
    if (is_file("$inputs/volume-only")) {
        VerifyVolumeImport($directory, $uuid, (int) $id);
        return;
    }
    require_once __DIR__.'/integration/ipam/reservation-import.php';
    if (is_file("$inputs/reservation-only")) {
        VerifyReservationImport($directory, $uuid, (int) $id, (int) $customer->GetKey(), $bridge);
        if (!is_file("$inputs/nic-only")) {
            return;
        }
    }
    if (($argv[1] ?? '') === 'nic-only' || is_file("$inputs/nic-only")) {
        $xml->ionos_page_size = '1';
        $xml->asXML($configPath);
        require_once __DIR__.'/integration/compute/nic-import.php';
        VerifyNicImport(
            $directory,
            $uuid,
            (int) $id,
            (int) $otherCloud->GetKey(),
            (int) $customer->GetKey(),
            (int) $provider->GetKey(),
            $bridge
        );
        return;
    }
    if (($argv[1] ?? '') === 'vm-only' || is_file("$inputs/vm-only")) {
        $xml->ionos_page_size = '1';
        $xml->asXML($configPath);
        require_once __DIR__.'/integration/compute/vm-import.php';
        VerifyVmImport(
            $directory,
            $uuid,
            (int) $id,
            (int) $otherCloud->GetKey(),
            (int) $customer->GetKey(),
            (int) $provider->GetKey()
        );
        return;
    }
    $lan = One($lanLookup, ['cloud' => $id]);
    VerifyFixtureFieldLocks($lan, ['cloud_id', 'provider_resource_id', 'org_id', 'public', 'name'], true);
    $otherLan = One($lanLookup, ['cloud' => $otherCloud->GetKey()]);
    $unrelated = One($lookup, ['uuid' => $uuid, 'provider' => $foreignProvider->GetKey()]);
    $cloudFields = [
        'provider_resource_id',
        'provider_id',
        'org_id',
        'location_id',
        'ionos_sec_auth_protection',
        'name'
    ];
    VerifyFixtureFieldLocks($cloud, $cloudFields, true);
    VerifyFixtureFieldLocks($unrelated, $cloudFields, false);
    Verify(
        $unrelated->Get('provider_resource_id') === $uuid
        && ($unrelated->GetAttributeFlags('provider_resource_id') & (OPT_ATT_SLAVE | OPT_ATT_READONLY)) === 0,
        'A manually entered provider resource ID must remain editable on an unmanaged Cloud.'
    );
    Verify(
        $unrelated->GetKey() === $foreignCloud->GetKey() && $unrelated->Get('name') === 'Other provider same ID'
            && $unrelated->Get('cloud_network_resources_list')->Count() === 0,
        'The collector modified a Cloud owned by another provider.'
    );
    Verify(
        $lan->GetKey() !== $otherLan->GetKey() && $lan->Get('name') === 'Internal LAN'
            && $otherLan->Get('name') === 'LAN 1',
        'Scoped LAN IDs and fallback names must survive the first synchronization.'
    );
    foreach ([[$cloud, $lan], [$otherCloud, $otherLan]] as [$parentCloud, $expectedLan]) {
        $linked = $parentCloud->Get('cloud_network_resources_list')->GetColumnAsArray('finalclass');
        Verify(
            $linked === [$expectedLan->GetKey() => 'CloudLan'],
            'The initial Cloud network resource list must show exactly its own imported LAN.'
        );
    }
    Verify(
        (int) $lan->Get('org_id') === (int) $cloud->Get('org_id')
        && (int) $otherLan->Get('org_id') === (int) $otherCloud->Get('org_id'),
        'Each LAN must inherit its owning Cloud organization.'
    );
    Verify(
        (int) $lan->Get('public') === 0 && (int) $otherLan->Get('public') === 1,
        'Public and private LAN visibility must match the source.'
    );
    Verify(
        $cloud->Get('name') === 'VDC before rename' && $cloud->Get('ionos_sec_auth_protection') === 'yes'
        && (int)$cloud->Get('org_id') === (int)$customer->GetKey()
        && (int)$cloud->Get('provider_id') === (int)$provider->GetKey(),
        'First synchronization must create the VDC with the configured ownership and protection.'
    );
    Verify((int) $cloud->Get('location_id') === (int) One(
        'SELECT Location WHERE name = :name AND org_id = :provider',
        ['name' => 'de/txl', 'provider' => $provider->GetKey()]
    )->GetKey(), 'Wrong provider location.');
    $allocationSources = new DBObjectSet(
        DBObjectSearch::FromOQL("SELECT SynchroDataSource WHERE scope_class = 'lnkCloudToIPObject'")
    );
    Verify(
        ($allocationSources->Count() > 0) === $bridge,
        'Native VDC allocation sources must follow TeemIP availability.'
    );
    if ($bridge) {
        $allocation = PrepareAllocationFixture($cloud, $foreignCloud, $source);
    }
    $natOnly = is_file("$inputs/nat-only");
    $nlbOnly = is_file("$inputs/nlb-only");
    $vpnOnly = is_file("$inputs/vpn-only");
    if ($natOnly || $nlbOnly || $vpnOnly) {
        if ($natOnly) {
            VerifyNatImport($directory, $uuid, (int) $id, (int) $lan->GetKey(), (int) $customer->GetKey(), $bridge);
        }
        if ($nlbOnly) {
            require_once __DIR__.'/integration/loadbalancing/nlb-import.php';
            VerifyNlbImport($directory, $uuid, (int) $id, (int) $lan->GetKey(), (int) $customer->GetKey(), $bridge);
        }
        if ($vpnOnly) {
            require_once __DIR__.'/integration/vpn/vpn-import.php';
            VerifyVpnImport(
                $directory,
                $uuid,
                (int) $id,
                (int) $otherCloud->GetKey(),
                (int) $customer->GetKey(),
                $bridge
            );
        }
        return;
    }
    $cloud->Set('status', 'implementation');
    $cloud->DBUpdate();
    SetPage($directory, $uuid, 'VDC after rename', false);
    SetLan($directory, $uuid, 'Renamed LAN', true);
    RunCollector($directory, true);
    $renamed = One($lookup, ['uuid' => $uuid, 'provider' => $provider->GetKey()]);
    Verify($renamed->GetKey() === $id && $renamed->Get('name') === 'VDC after rename'
        && $renamed->Get('ionos_sec_auth_protection') === 'no', 'A second run must update the same VDC.');
    Verify($renamed->Get('status') === 'implementation', 'A synchronization changed the iTop lifecycle status.');
    $renamedLan = One($lanLookup, ['cloud' => $id]);
    Verify($renamedLan->GetKey() === $lan->GetKey() && $renamedLan->Get('name') === 'Renamed LAN'
        && (int) $renamedLan->Get('public') === 1, 'Renaming a LAN must update the same CI and its public flag.');
    $secondLan = One($lanLookup, ['cloud' => $otherCloud->GetKey()]);
    Verify(
        $secondLan->GetKey() === $otherLan->GetKey() && $secondLan->Get('name') === 'LAN 1',
        'Renaming one LAN must preserve the LAN with the same provider ID in the other VDC.'
    );
    if ($bridge) {
        Verify(
            IpLinks((int) $id) === $allocation['initialLinks'] && (new DBObjectSet(
                DBObjectSearch::FromOQL('SELECT IPv6Block WHERE org_id = :org'),
                [],
                ['org' => $customer->GetKey()]
            ))->Count() === 2,
            'A repeat import must preserve both IPv6 blocks and every original link ID.'
        );
    }
    SetLan($directory, $uuid, 'Partial inventory', false);
    SetLan($directory, SECOND_VDC, null, true, 403);
    RunCollector($directory, false);
    Verify(
        One($lanLookup, ['cloud' => $id])->Get('name') === 'Renamed LAN',
        'A failed LAN list must stop the import before writing observed LANs in other VDCs.'
    );
    SetLan($directory, $uuid, 'Renamed LAN', true);
    SetLan($directory, SECOND_VDC, null, true);
    if (!is_file("$inputs/allocation-only")) {
        VerifyLanLifecycle(
            $directory,
            $uuid,
            (int) $id,
            (int) $customer->GetKey(),
            (int) $lan->GetKey(),
            (int) $otherLan->GetKey()
        );
        if (is_file("$inputs/lan-only") || ($argv[1] ?? '') === 'lan-only') {
            echo "Native LAN retirement, incomplete inventory, relationship retention and reactivation passed.\n";
            return;
        }
    }
    $completePages = file_get_contents("$directory/pages.json");
    SetPage($directory, $uuid, 'Incomplete inventory', true, 403);
    RunCollector($directory, false);
    Verify(
        One($lookup, ['uuid' => $uuid, 'provider' => $provider->GetKey()])->Get('name') === 'VDC after rename',
        'A failed source read changed the VDC.'
    );
    file_put_contents("$directory/pages.json", $completePages);
    if ($bridge) {
        VerifyAllocationLifecycle($directory, $cloud, $otherCloud, $foreignCloud, $source, $allocation);
    }
    if (is_file("$inputs/allocation-only")) {
        echo 'VDC IPv6 allocation fixture passed '.($bridge ? 'with' : 'without')." TeemIP.\n";
        return;
    }
    VerifySubnetImport($directory, $uuid, (int) $customer->GetKey(), $bridge);
    VerifyReservationImport($directory, $uuid, (int) $id, (int) $customer->GetKey(), $bridge);
    VerifyNatImport($directory, $uuid, (int) $id, (int) $lan->GetKey(), (int) $customer->GetKey(), $bridge);
    require_once __DIR__.'/integration/loadbalancing/nlb-import.php';
    VerifyNlbImport($directory, $uuid, (int) $id, (int) $lan->GetKey(), (int) $customer->GetKey(), $bridge);
    require_once __DIR__.'/integration/vpn/vpn-import.php';
    VerifyVpnImport($directory, $uuid, (int) $id, (int) $otherCloud->GetKey(), (int) $customer->GetKey(), $bridge);
    $xml->ionos_page_size = '1';
    $xml->asXML($configPath);
    require_once __DIR__.'/integration/compute/vm-import.php';
    require_once __DIR__.'/integration/compute/nic-import.php';
    VerifyNicImport(
        $directory,
        $uuid,
        (int) $id,
        (int) $otherCloud->GetKey(),
        (int) $customer->GetKey(),
        (int) $provider->GetKey(),
        $bridge
    );
    VerifyVolumeImport($directory, $uuid, (int) $id);
    // Apply the restored default configuration to the shared sources before the VM fixture checks it.
    RunCollector($directory, true, '--configure_only');
    VerifyVmImport(
        $directory,
        $uuid,
        (int) $id,
        (int) $otherCloud->GetKey(),
        (int) $customer->GetKey(),
        (int) $provider->GetKey()
    );
    VerifyMariaDbImport(
        $directory,
        $uuid,
        (int) $id,
        (int) $otherCloud->GetKey(),
        (int) $customer->GetKey(),
        (int) $provider->GetKey(),
        $bridge
    );
    VerifyPostgreSqlImport($directory, $uuid, (int) $customer->GetKey(), (int) $provider->GetKey(), $bridge);
    VerifyValkeyImport($directory, $uuid, (int) $customer->GetKey(), (int) $provider->GetKey(), $bridge);
    VerifyMongoDbImport($directory, $uuid, (int) $customer->GetKey(), (int) $provider->GetKey(), $bridge);
    VerifyDatabaseBackupImport($directory, (int) $customer->GetKey(), (int) $provider->GetKey());
    VerifyCrossConnectImport($directory, $uuid, (int) $customer->GetKey(), (int) $provider->GetKey());
    echo 'VDC and LAN synchronization '.($bridge ? 'with' : 'without')
        ." TeemIP: create, rename, scope and partial-read checks passed.\n";
} finally {
    foreach ([$web, $ionos] as $service) {
        proc_terminate($service);
        proc_close($service);
    }
}
