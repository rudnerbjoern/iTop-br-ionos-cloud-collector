<?php

/**
 * Verify the complete VM import through Combodo Base against native iTop objects.
 *
 * @copyright   Copyright (C) 2026 Björn Rudner
 * @license     https://www.gnu.org/licenses/gpl-3.0.en.html
 */

declare(strict_types=1);

namespace BR\IonosCloud\Collector\Tests;

use DBObjectSearch;
use DBObjectSet;
use MetaModel;

const VM_A = '7ccabd99-9263-4412-934b-3609bf9957e1';
const VM_B = '44cb5bc9-8f13-473d-a8ad-7764466c23b5';
const VM_C = '60db2b3a-556a-456c-9b0d-a4f6f4572d2c';

/** Return one synthetic server in IONOS response format. */
function vmServer(string $id, string $name, array $metrics = []): array
{
    return ['id' => $id, 'type' => 'server', 'entities' => ['securitygroups' => ['items' => []]],
        'properties' => ['name' => $name, 'type' => 'ENTERPRISE'] + $metrics];
}

/** Find the VM by its native host relationship and provider server ID. */
function vmByIdentity(int $host, string $server)
{
    return one('SELECT VirtualMachine WHERE virtualhost_id = :host AND provider_resource_id = :server', [
        'host' => $host, 'server' => $server,
    ]);
}

/** Check the native synchronization record and its external key on the disposable target. */
function verifyVmReplica(int $source, int $vm, string $primaryKey, string $status = 'synchronized'): void
{
    $replica = one("SELECT SynchroReplica WHERE dest_class = 'VirtualMachine' AND dest_id = :vm", ['vm' => $vm]);
    verify((int) $replica->Get('sync_source_id') === $source && $replica->Get('status') === $status,
        'Unexpected source or lifecycle state for the native VM replica.');
    $table = MetaModel::GetObject('SynchroDataSource', $source)->GetDataTable();
    $data = $replica->LoadExtendedDataFromTable($table);
    verify($data['primary_key'] === $primaryKey, 'Base must stage the stable VDC/server identity.');
}

/** Age one native replica on the disposable target beyond the configured full-load period. */
function ageVmReplica(int $vm, int $period): void
{
    $replica = one("SELECT SynchroReplica WHERE dest_class = 'VirtualMachine' AND dest_id = :vm", ['vm' => $vm]);
    $replica->Set('status_last_seen', date('Y-m-d H:i:s', time() - $period - 3600));
    $replica->DBUpdate();
}

/** A missing or ambiguous provider observation must leave the reservation intact. */
function verifyManualVm(int $id): void
{
    $vm = MetaModel::GetObject('VirtualMachine', $id);
    $owners = new DBObjectSet(DBObjectSearch::FromOQL(
        "SELECT SynchroReplica WHERE dest_class = 'VirtualMachine' AND dest_id = :vm"), [], ['vm' => $id]);
    verify((string) $vm->Get('provider_resource_id') === '' && $owners->Count() === 0,
        'An ineligible or ambiguous reservation changed.');
}

/** Stage a pending update to simulate a run interrupted before native synchronization. */
function stageVmName(int $source, string $key): void
{
    $request = curl_init('http://127.0.0.1:8082/synchro/synchro_import.php?login_mode=form');
    curl_setopt_array($request, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POSTFIELDS => http_build_query([
            'auth_user' => 'admin', 'auth_pwd' => getenv('ITOP_TEST_ADMIN_PASSWORD'),
            'data_source_id' => $source, 'csvdata' => "primary_key;name\n$key;Stale queued VM name\n",
            'output' => 'retcode', 'synchronize' => '0',
        ]),
    ]);
    $output = curl_exec($request);
    verify(curl_getinfo($request, CURLINFO_RESPONSE_CODE) === 200 && trim((string) $output) === '0',
        'Could not stage an interrupted VM import.');
}

/** Verify OS catalog reconciliation, first-fill policies and editable OS references on a real VM. */
function verifyVmOperatingSystems(string $dir, string $vdc, int $host, int $org): void
{
    $familyQuery = 'SELECT OSFamily WHERE name = :name';
    $versionQuery = 'SELECT OSVersion WHERE osfamily_id = :family AND name = :name';
    $ubuntu = (int) one($familyQuery, ['name' => 'Ubuntu server'])->GetKey();
    $desktop = (int) one($familyQuery, ['name' => 'Ubuntu'])->GetKey();
    $windows = (int) one($familyQuery, ['name' => 'Windows server'])->GetKey();
    $release = (int) one($versionQuery, ['family' => $ubuntu, 'name' => '22.04 LTS'])->GetKey();
    $desktopRelease = (int) one($versionQuery, ['family' => $desktop, 'name' => '22.04 LTS'])->GetKey();
    $windowsRelease = (int) one($versionQuery, ['family' => $windows, 'name' => '2022'])->GetKey();
    verify($release !== $desktopRelease, 'The fixture requires both native Ubuntu releases with the same name.');
    $families = new DBObjectSearch('OSFamily');
    $versions = new DBObjectSearch('OSVersion');
    $familyCount = (new DBObjectSet($families))->Count();
    $versionCount = (new DBObjectSet($versions))->Count();

    $image = '9c84741f-30f5-4e16-9bc5-cb06480b8e3f';
    $windowsImage = '25290b93-cba5-41e6-b591-59f9aa9ef7a9';
    $genericImage = 'cd2457c1-a19f-4de0-812a-e62b8b350174';
    $createdVolume = 'bf184fb6-5428-45d7-87cc-1942d83aa413';
    $adoptedVolume = '556e8f4c-9f3c-47b6-a506-444b764903cc';
    $conflictingVolume = 'b2dbb627-fbc5-47cf-b78e-b8deb70358e1';
    $unknownVolume = '808fe80e-6e32-4e0e-9441-9af694f99242';
    $created = '434de61d-a870-48a0-9700-bcffc67a8564';
    $adopted = 'ca2fd1ec-0312-4549-a28c-a6153aaa5f5e';
    $conflicting = 'aea8d42f-81e6-41a6-a8f7-72b6b151a507';
    $unknown = '4e5056a2-fdda-4428-94a9-9b67fa0e4dc1';
    $windowsVm = '84ba9cfc-9054-4a56-872f-0c01df746e8f';
    $windowsVolume = '2de6a320-63bf-423b-9258-382f00844a64';
    $genericVm = 'f53397bb-7158-4581-8c8f-ddb667970bf7';
    $genericVolume = 'f2189828-a198-4ea2-9089-3d613fe52ec1';
    $placement = ['virtualhost_id' => $host, 'org_id' => $org];
    $reservation = natFixtureObject('VirtualMachine', $placement + ['name' => 'Reserved OS fixture']);
    $pinned = natFixtureObject('VirtualMachine', $placement + ['name' => 'Reserved alternate OS', 'osfamily_id' => $desktop]);

    setEndpoint($dir, '/images', [
        ['id' => $image, 'type' => 'image', 'properties' => [
            'name' => 'ubuntu-22.04-server-cloudimg-amd64', 'imageAliases' => ['ubuntu:22.04'],
            'imageType' => 'HDD', 'licenceType' => 'LINUX',
        ]],
        ['id' => $windowsImage, 'type' => 'image', 'properties' => [
            'name' => 'Windows Server 2022', 'imageType' => 'HDD', 'licenceType' => 'WINDOWS',
        ]],
        ['id' => $genericImage, 'type' => 'image', 'properties' => [
            'name' => 'Private appliance', 'imageType' => 'HDD', 'licenceType' => 'LINUX',
        ]],
    ]);
    $volumes = [
        ['id' => $unknownVolume, 'type' => 'volume', 'properties' => ['image' => 'e1c4c6cf-7842-4581-9f4d-6a776ba26a55']],
        ['id' => $windowsVolume, 'type' => 'volume', 'properties' => ['image' => $windowsImage]],
        ['id' => $genericVolume, 'type' => 'volume', 'properties' => ['image' => $genericImage]],
        ['id' => $createdVolume, 'type' => 'volume', 'properties' => ['image' => $image]],
        ['id' => $adoptedVolume, 'type' => 'volume', 'properties' => ['image' => $image]],
        ['id' => $conflictingVolume, 'type' => 'volume', 'properties' => ['image' => $image]],
    ];
    setEndpoint($dir, "/datacenters/$vdc/volumes", $volumes);
    $boot = static fn (string $id): array => ['bootVolume' => ['id' => $id, 'type' => 'volume']];
    $servers = [
        vmServer($created, 'Created OS fixture', $boot($createdVolume)),
        vmServer($adopted, 'Reserved OS fixture', $boot($adoptedVolume)),
        vmServer($conflicting, 'Reserved alternate OS', $boot($conflictingVolume)),
        vmServer($unknown, 'Unknown boot image', $boot($unknownVolume)),
        vmServer($windowsVm, 'Windows OS fixture', $boot($windowsVolume)),
        vmServer($genericVm, 'Generic Linux appliance', $boot($genericVolume)),
    ];
    $path = "/datacenters/$vdc/servers";
    setEndpoint($dir, $path, $servers);
    runCollector($dir, true);

    verify((new DBObjectSet($families))->Count() === $familyCount && (new DBObjectSet($versions))->Count() === $versionCount,
        'The supplied images must reuse the installed catalog without creating additional families or versions.');
    verifyNativeReplica('OSFamily', $ubuntu, 'Ubuntu server');
    verifyNativeReplica('OSVersion', $release, 'Ubuntu server_22.04 LTS');
    verifyNativeReplica('OSFamily', $windows, 'Windows server');
    verifyNativeReplica('OSVersion', $windowsRelease, 'Windows server_2022');
    $windowsGuest = vmByIdentity($host, $windowsVm);
    verify((int) $windowsGuest->Get('osfamily_id') === $windows && (int) $windowsGuest->Get('osversion_id') === $windowsRelease,
        'The Windows VM must reference the installed Windows server family and its 2022 release.');
    verify((int) vmByIdentity($host, $adopted)->GetKey() === $reservation
        && (int) vmByIdentity($host, $conflicting)->GetKey() === $pinned, 'Both VM reservations must be adopted.');
    foreach ([$created, $adopted] as $server) {
        $vm = vmByIdentity($host, $server);
        verify((int) $vm->Get('osfamily_id') === $ubuntu && (int) $vm->Get('osversion_id') === $release,
            'Created and adopted VMs must reference the installed Ubuntu server family and its 22.04 LTS release.');
        verifyGatewayFieldLocks($vm, ['osfamily_id', 'osversion_id'], false);
    }
    foreach ([$unknown, $genericVm] as $unmapped) {
        $unresolved = vmByIdentity($host, $unmapped);
        verify((int) $unresolved->Get('osfamily_id') === 0 && (int) $unresolved->Get('osversion_id') === 0,
            'A missing image or generic LINUX licence alone must leave both OS fields empty.');
    }
    $alternate = vmByIdentity($host, $conflicting);
    verify((int) $alternate->Get('osfamily_id') === $desktop && (int) $alternate->Get('osversion_id') === $release,
        'Independent first-fill policies preserve the manual family and can seed a version from another family.');

    $vm = vmByIdentity($host, $adopted);
    $vm->Set('osfamily_id', $windows);
    $vm->Set('osversion_id', $windowsRelease);
    $vm->DBUpdate();
    $volumes[0]['properties']['licenceType'] = 'WINDOWS2025';
    setEndpoint($dir, "/datacenters/$vdc/volumes", $volumes);
    $servers[1]['properties']['cores'] = 7; // Exercise a changed replica with the original boot image.
    setEndpoint($dir, $path, $servers);
    runCollector($dir, true);
    $licensedGuest = vmByIdentity($host, $unknown);
    $licensedRelease = (int) one($versionQuery, ['family' => $windows, 'name' => '2025'])->GetKey();
    verify((int) $licensedGuest->Get('osfamily_id') === $windows && (int) $licensedGuest->Get('osversion_id') === $licensedRelease,
        'A missing source image and WINDOWS2025 boot volume must initialize the native Windows server / 2025 references.');
    $replayed = vmByIdentity($host, $adopted);
    verify((int) $replayed->Get('osfamily_id') === $windows && (int) $replayed->Get('osversion_id') === $windowsRelease
        && $replayed->Get('cpu') === '7'
        && (int) vmByIdentity($host, $created)->Get('osversion_id') === $release,
        'Replay must preserve the operator edit while updating unrelated VM inventory.');

    setEndpoint($dir, '/images', [], 403);
    $servers[1]['properties']['cores'] = 8;
    setEndpoint($dir, $path, $servers);
    runCollector($dir, true);
    $partial = vmByIdentity($host, $adopted);
    verify($partial->Get('cpu') === '8' && (int) $partial->Get('osfamily_id') === $windows
        && (int) $partial->Get('osversion_id') === $windowsRelease,
        'An unreadable image catalog must preserve the OS assignment and allow the VM inventory to refresh.');
    setEndpoint($dir, '/images', []);
    echo "Native OS catalog reuse, boot-image seeding and manual OS ownership passed.\n";
}

/** Exercise first reconciliation, later observations, linkage, missing data and rejected matches. */
function verifyVmImport(string $dir, string $vdc, int $host, int $otherHost, int $org, int $provider): void
{
    verify(!MetaModel::IsValidAttCode('VirtualMachine', 'ionos_source_key'),
        'Import ownership on VirtualMachine belongs to the native replica.');
    verify(!MetaModel::IsValidAttCode('VirtualMachine', 'ionos_vdc_id'),
        'The VDC must be represented by the native host relationship.');
    $name = 'Fixture same-name VM';
    $path = "/datacenters/$vdc/servers";
    $otherPath = '/datacenters/'.SECOND_VDC.'/servers';
    setPage($dir, $vdc, 'Equal cloud display name', false, 200, null, 'Equal cloud display name');
    verifyVmOperatingSystems($dir, $vdc, $host, $org);
    $source = one('SELECT SynchroDataSource WHERE name = :name', ['name' => "IONOS VMs - org $org - provider $provider"]);
    $sourceId = (int) $source->GetKey();
    foreach (['osfamily_id', 'osversion_id'] as $code) {
        $att = one('SELECT SynchroAttribute WHERE sync_source_id = :source AND attcode = :code',
            ['source' => $sourceId, 'code' => $code]);
        verify((bool) $att->Get('update') && !(bool) $att->Get('reconcile')
            && $att->Get('update_policy') === 'write_if_empty',
            "The native VM source must only seed an empty $code.");
    }
    $period = (int) $source->Get('full_load_periodicity');
    verify($period === 604800, 'The VM source must default to a seven-day full-load period.');
    $locked = ['name', 'hostname', 'status', 'provider_resource_id', 'ionos_server_type', 'virtualhost_id', 'org_id', 'cpu', 'ram'];
    foreach ($locked as $code) {
        $attribute = one('SELECT SynchroAttribute WHERE sync_source_id = :source AND attcode = :code', [
            'source' => $sourceId, 'code' => $code,
        ]);
        verify((bool) $attribute->Get('update') && $attribute->Get('update_policy') === 'master_locked'
            && (bool) $attribute->Get('reconcile') === in_array($code, ['name', 'virtualhost_id', 'org_id'], true),
            "Unexpected native VM synchronization settings for $code.");
    }
    verify($source->Get('reconciliation_policy') === 'use_attributes' && $source->Get('action_on_zero') === 'create'
        && $source->Get('action_on_one') === 'update' && $source->Get('action_on_multiple') === 'error'
        && $source->Get('delete_policy') === 'update' && $source->Get('delete_policy_update') === 'status:obsolete',
        'Expected native obsolescence for missing VMs.');

    $fields = ['org_id' => $org, 'virtualhost_id' => $host];
    $reservation = natFixtureObject('VirtualMachine', $fields + ['name' => $name, 'hostname' => 'reserved-guest',
        'business_criticity' => 'high', 'status' => 'implementation']);
    $manual = natFixtureObject('VirtualMachine', $fields + ['name' => 'Manual VM outside this import', 'status' => 'production']);
    $interface = natFixtureObject('LogicalInterface', ['name' => 'Existing VM interface', 'virtualmachine_id' => $reservation]);
    $wrongOrg = natFixtureObject('Organization', ['name' => 'Alternate customer '.$org]);
    $otherOrgVm = natFixtureObject('VirtualMachine', ['org_id' => $wrongOrg, 'virtualhost_id' => $host, 'name' => $name]);

    $unbound = MetaModel::GetObject('VirtualMachine', $reservation);
    foreach ($locked as $code) {
        $reasons = [];
        verify(($unbound->GetSynchroReplicaFlags($code, $reasons) & OPT_ATT_SLAVE) === 0,
            "An unbound VM reservation must be free of synchronization locks on $code.");
    }

    setEndpoint($dir, $path, [vmServer(VM_A, $name, ['cores' => 4, 'ram' => 2048])]);
    setEndpoint($dir, $otherPath, [vmServer(VM_A, $name, ['hostname' => 'second-guest'])]);
    runCollector($dir, true);
    $first = vmByIdentity($host, VM_A);
    $second = vmByIdentity($otherHost, VM_A);
    $secondId = (int) $second->GetKey();
    verify($first->Get('hostname') === 'reserved-guest' && $second->Get('hostname') === 'second-guest',
        'An absent hostname must preserve a reservation, and a reported hostname must populate a new VM.');
    verify((int) $first->GetKey() === $reservation && $secondId !== $reservation
        && $first->Get('ram') === '2048 MB' && $first->Get('cpu') === '4' && $first->Get('ionos_server_type') === 'ENTERPRISE'
        && (string) $second->Get('ram') === '' && (string) $second->Get('cpu') === '', 'VM metrics or reservation binding differ.');
    foreach ([[$host, $first, $vdc], [$otherHost, $second, SECOND_VDC]] as [$cloud, $vm, $uuid]) {
        $listed = MetaModel::GetObject('Cloud', $cloud)->Get('virtualmachine_list');
        verify($listed->Count() >= 1 && in_array($vm->GetKey(), $listed->GetColumnAsArray('id'))
            && (int) $vm->Get('org_id') === $org, 'Incorrect VM placement.');
        verify($vm->Get('status') === 'production', 'Each reported VM must be in production.');
        foreach ($locked as $code) {
            $reasons = [];
            verify(($vm->GetSynchroReplicaFlags($code, $reasons) & OPT_ATT_SLAVE) !== 0,
                "The native VM replica must lock $code.");
        }
        verifyVmReplica($sourceId, (int) $vm->GetKey(), $uuid.'/'.VM_A);
    }
    verifyManualVm($otherOrgVm);
    $manualVm = MetaModel::GetObject('VirtualMachine', $manual);
    verify(($manualVm->GetAttributeFlags('status') & (OPT_ATT_SLAVE | OPT_ATT_READONLY)) === 0,
        'An unmanaged VM must allow manual status edits.');
    $manualVm->Set('status', 'stock');
    $manualVm->DBUpdate();

    runCollector($dir, true);
    setEndpoint($dir, $path, [vmServer(VM_A, 'Renamed fixture VM', ['hostname' => 'renamed-guest'])]);
    runCollector($dir, true);
    $first = vmByIdentity($host, VM_A);
    verify((int) $first->GetKey() === $reservation && $first->Get('name') === 'Renamed fixture VM'
        && $first->Get('hostname') === 'renamed-guest'
        && (int) $first->Get('virtualhost_id') === $host && $first->Get('cpu') === '4' && $first->Get('ram') === '2048 MB'
        && $first->Get('business_criticity') === 'high' && (int) vmByIdentity($otherHost, VM_A)->GetKey() === $secondId,
        'Renaming must preserve identity, placement, omitted metrics and unmanaged fields.');
    verify((int) MetaModel::GetObject('LogicalInterface', $interface)->Get('virtualmachine_id') === $reservation,
        'Adopting a reservation must preserve its existing relationship.');

    ageVmReplica($secondId, $period);
    stageVmName($sourceId, $vdc.'/'.VM_A);
    setEndpoint($dir, $path, [vmServer(VM_A, 'Partial page'), vmServer(VM_B, 'Missing page')], pageTwoStatus: 403);
    setEndpoint($dir, $otherPath, []);
    $output = runCollector($dir, false);
    verify(str_contains($output, "Incomplete IONOS server listing for VDC $vdc")
        && vmByIdentity($host, VM_A)->Get('name') === 'Renamed fixture VM'
        && vmByIdentity($host, VM_A)->Get('status') === 'production' && vmByIdentity($otherHost, VM_A)->Get('status') === 'production',
        'A partial page must prevent pending updates and retirement, including for a VDC with an empty server list.');
    verifyVmReplica($sourceId, $secondId, SECOND_VDC.'/'.VM_A);

    $verifiedSnapshot = [vmServer(VM_A, 'Verified after retry', ['cores' => 6, 'hostname' => ''])];
    setEndpoint($dir, $path, $verifiedSnapshot);
    setEndpoint($dir, $otherPath, [vmServer(VM_A, $name)]);
    runCollector($dir, true);
    $verified = vmByIdentity($host, VM_A);
    verify((int) $verified->GetKey() === $reservation && $verified->Get('name') === 'Verified after retry'
        && $verified->Get('hostname') === 'renamed-guest' && vmByIdentity($otherHost, VM_A)->Get('hostname') === 'second-guest'
        && $verified->Get('cpu') === '6' && $verified->Get('ram') === '2048 MB', 'A retry must reconcile fresh source rows.');

    setEndpoint($dir, $path, []);
    runCollector($dir, true);
    verify(vmByIdentity($host, VM_A)->Get('status') === 'production',
        'A recently seen VM must keep its lifecycle status during the full-load grace period.');
    verifyVmReplica($sourceId, $reservation, $vdc.'/'.VM_A);
    ageVmReplica($reservation, $period);
    runCollector($dir, true);
    $retired = MetaModel::GetObject('VirtualMachine', $reservation);
    verify($retired->Get('status') === 'obsolete' && (int) $retired->Get('virtualhost_id') === $host
        && $retired->Get('business_criticity') === 'high' && $retired->Get('provider_resource_id') === VM_A
        && (int) MetaModel::GetObject('LogicalInterface', $interface)->Get('virtualmachine_id') === $reservation,
        'Retiring an absent VM must preserve its native CI, provider identity and existing relationships.');
    verifyVmReplica($sourceId, $reservation, $vdc.'/'.VM_A, 'obsolete');
    verify(vmByIdentity($otherHost, VM_A)->Get('status') === 'production', 'The still-reported VM must keep its lifecycle status.');
    verifyVmReplica($sourceId, $secondId, SECOND_VDC.'/'.VM_A);

    setEndpoint($dir, $otherPath, []);
    ageVmReplica($secondId, $period);
    runCollector($dir, true);
    $secondRetired = MetaModel::GetObject('VirtualMachine', $secondId);
    verify($secondRetired->Get('status') === 'obsolete' && (int) $secondRetired->Get('virtualhost_id') === $otherHost
        && $secondRetired->Get('provider_resource_id') === VM_A, 'A complete empty inventory must retain and retire the last reported VM.');
    verifyVmReplica($sourceId, $secondId, SECOND_VDC.'/'.VM_A, 'obsolete');
    verifyVmReplica($sourceId, $reservation, $vdc.'/'.VM_A, 'obsolete');
    verifyManualVm($manual);
    verify(MetaModel::GetObject('VirtualMachine', $manual)->Get('status') === 'stock', 'An unmanaged VM must retain its status.');

    setEndpoint($dir, $path, $verifiedSnapshot);
    runCollector($dir, true);
    $returned = MetaModel::GetObject('VirtualMachine', $reservation);
    verify($returned->Get('status') === 'production' && $returned->Get('name') === 'Verified after retry'
        && (int) MetaModel::GetObject('LogicalInterface', $interface)->Get('virtualmachine_id') === $reservation,
        'An unchanged provider row must reactivate the original VM without losing its links.');
    verifyVmReplica($sourceId, $reservation, $vdc.'/'.VM_A);

    $overridePeriod = 172800;
    ageVmReplica($reservation, $overridePeriod);
    setEndpoint($dir, $path, []);
    runCollector($dir, true);
    verify(MetaModel::GetObject('VirtualMachine', $reservation)->Get('status') === 'production',
        'The default period must protect a VM last seen just over two days ago.');
    $configPath = "$dir/conf/params.local.xml";
    $config = simplexml_load_file($configPath);
    $config->json_placeholders->full_load_interval = (string) $overridePeriod;
    $config->asXML($configPath);
    runCollector($dir, true);
    verify((int) MetaModel::GetObject('SynchroDataSource', $sourceId)->Get('full_load_periodicity') === $overridePeriod
        && MetaModel::GetObject('VirtualMachine', $reservation)->Get('status') === 'obsolete',
        'The configured full-load period must apply to the existing native source and its replica.');

    $shared = natFixtureObject('VirtualMachine', $fields + ['name' => 'Contested reservation']);
    setEndpoint($dir, $path, [vmServer(VM_B, 'Contested reservation'), vmServer(VM_C, 'Contested reservation')]);
    setEndpoint($dir, $otherPath, []);
    $output = runCollector($dir, false);
    verify(str_contains($output, 'Multiple IONOS servers have the same name'), 'Expected a conflicting source tuple.');
    verifyManualVm($shared);

    $left = natFixtureObject('VirtualMachine', $fields + ['name' => 'Ambiguous reservations']);
    $right = natFixtureObject('VirtualMachine', $fields + ['name' => 'Ambiguous reservations']);
    setEndpoint($dir, $path, [vmServer(VM_B, 'Ambiguous reservations')]);
    $output = runCollector($dir, false);
    verify(str_contains($output, 'Objects reconciliation errors: 1'), 'Expected a native iTop reconciliation error.');
    verifyManualVm($left);
    verifyManualVm($right);
    $matches = new DBObjectSet(DBObjectSearch::FromOQL('SELECT VirtualMachine WHERE name = :name AND virtualhost_id = :host'),
        [], ['name' => 'Ambiguous reservations', 'host' => $host]);
    verify($matches->Count() === 2, 'The native multiple-match policy must not create another VM.');
    echo "Native VM adoption, scoped replicas, updates, retirement, empty inventory, retained links, partial input and ambiguity passed.\n";
}
