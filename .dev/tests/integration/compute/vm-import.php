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

const VM_OTHER_VDC = '0ddd17e6-cfda-4019-a4e8-a3cf2da54ca2';
const VM_B = '44cb5bc9-8f13-473d-a8ad-7764466c23b5';
const VM_C = '60db2b3a-556a-456c-9b0d-a4f6f4572d2c';

/**
 * Check the native synchronization record and its external key on the disposable target.
 *
 * @throws \OQLException If iTop cannot parse the fixture query.
 * @throws \RuntimeException If a fixture check fails.
 */
function VerifyVmReplica(int $iSource, int $iVm, string $sPrimaryKey, string $sStatus = 'synchronized'): void
{
    $replica = One("SELECT SynchroReplica WHERE dest_class = 'VirtualMachine' AND dest_id = :vm", ['vm' => $iVm]);
    Verify(
        (int) $replica->Get('sync_source_id') === $iSource && $replica->Get('status') === $sStatus,
        'Unexpected source or lifecycle state for the native VM replica.'
    );
    $table = MetaModel::GetObject('SynchroDataSource', $iSource)->GetDataTable();
    $data = ReplicaData($replica, $table);
    Verify($data['primary_key'] === $sPrimaryKey, 'Base must stage the stable VDC/server identity.');
}

/**
 * A missing or ambiguous provider observation must leave the reservation intact.
 *
 * @throws \OQLException If iTop cannot parse the fixture query.
 * @throws \RuntimeException If a fixture check fails.
 */
function VerifyManualVm(int $iId): void
{
    $vm = MetaModel::GetObject('VirtualMachine', $iId);
    $owners = new DBObjectSet(DBObjectSearch::FromOQL(
        "SELECT SynchroReplica WHERE dest_class = 'VirtualMachine' AND dest_id = :vm"
    ), [], ['vm' => $iId]);
    Verify(
        (string) $vm->Get('provider_resource_id') === '' && $owners->Count() === 0,
        'An ineligible or ambiguous reservation changed.'
    );
}

/**
 * Verify OS catalog reconciliation, first-fill policies and editable OS references on a real VM.
 *
 * @throws \JsonException If JSON processing fails.
 * @throws \OQLException If iTop cannot parse the fixture query.
 * @throws \RuntimeException If a fixture check fails.
 */
function VerifyVmOperatingSystems(string $sDir, string $sVdc, int $iHost, int $iOrg): void
{
    $familyQuery = 'SELECT OSFamily WHERE name = :name';
    $versionQuery = 'SELECT OSVersion WHERE osfamily_id = :family AND name = :name';
    $ubuntu = (int) One($familyQuery, ['name' => 'Ubuntu server'])->GetKey();
    $desktop = (int) One($familyQuery, ['name' => 'Ubuntu'])->GetKey();
    $windows = (int) One($familyQuery, ['name' => 'Windows server'])->GetKey();
    $release = (int) One($versionQuery, ['family' => $ubuntu, 'name' => '22.04 LTS'])->GetKey();
    $desktopRelease = (int) One($versionQuery, ['family' => $desktop, 'name' => '22.04 LTS'])->GetKey();
    $windowsRelease = (int) One($versionQuery, ['family' => $windows, 'name' => '2022'])->GetKey();
    Verify($release !== $desktopRelease, 'The fixture requires both native Ubuntu releases with the same name.');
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
    $placement = ['virtualhost_id' => $iHost, 'org_id' => $iOrg];
    $reservation = CreateFixtureObject('VirtualMachine', $placement + ['name' => 'Reserved OS fixture']);
    $pinned = CreateFixtureObject(
        'VirtualMachine',
        $placement + ['name' => 'Reserved alternate OS', 'osfamily_id' => $desktop]
    );

    SetEndpoint($sDir, '/images', [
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
        [
            'id' => $unknownVolume,
            'type' => 'volume',
            'properties' => ['image' => 'e1c4c6cf-7842-4581-9f4d-6a776ba26a55']
        ],
        ['id' => $windowsVolume, 'type' => 'volume', 'properties' => ['image' => $windowsImage]],
        ['id' => $genericVolume, 'type' => 'volume', 'properties' => ['image' => $genericImage]],
        ['id' => $createdVolume, 'type' => 'volume', 'properties' => ['image' => $image]],
        ['id' => $adoptedVolume, 'type' => 'volume', 'properties' => ['image' => $image]],
        ['id' => $conflictingVolume, 'type' => 'volume', 'properties' => ['image' => $image]],
    ];
    SetEndpoint($sDir, "/datacenters/$sVdc/volumes", $volumes);
    $boot = static fn (string $id): array => ['bootVolume' => ['id' => $id, 'type' => 'volume']];
    $servers = [
        VmServer($created, 'Created OS fixture', $boot($createdVolume)),
        VmServer($adopted, 'Reserved OS fixture', $boot($adoptedVolume)),
        VmServer($conflicting, 'Reserved alternate OS', $boot($conflictingVolume)),
        VmServer($unknown, 'Unknown boot image', $boot($unknownVolume)),
        VmServer($windowsVm, 'Windows OS fixture', $boot($windowsVolume)),
        VmServer($genericVm, 'Generic Linux appliance', $boot($genericVolume)),
    ];
    $path = "/datacenters/$sVdc/servers";
    SetEndpoint($sDir, $path, $servers);
    RunCollector($sDir, true);

    Verify(
        (new DBObjectSet($families))->Count() === $familyCount
        && (new DBObjectSet($versions))->Count() === $versionCount,
        'The supplied images must reuse the installed catalog without creating additional families or versions.'
    );
    VerifyNativeReplica('OSFamily', $ubuntu, 'Ubuntu server');
    VerifyNativeReplica('OSVersion', $release, 'Ubuntu server_22.04 LTS');
    VerifyNativeReplica('OSFamily', $windows, 'Windows server');
    VerifyNativeReplica('OSVersion', $windowsRelease, 'Windows server_2022');
    $windowsGuest = VmByIdentity($iHost, $windowsVm);
    Verify(
        (int) $windowsGuest->Get('osfamily_id') === $windows
        && (int) $windowsGuest->Get('osversion_id') === $windowsRelease,
        'The Windows VM must reference the installed Windows server family and its 2022 release.'
    );
    Verify((int) VmByIdentity($iHost, $adopted)->GetKey() === $reservation
        && (int) VmByIdentity($iHost, $conflicting)->GetKey() === $pinned, 'Both VM reservations must be adopted.');
    foreach ([$created, $adopted] as $server) {
        $vm = VmByIdentity($iHost, $server);
        Verify(
            (int) $vm->Get('osfamily_id') === $ubuntu && (int) $vm->Get('osversion_id') === $release,
            'Created and adopted VMs must reference the installed Ubuntu server family and its 22.04 LTS release.'
        );
        VerifyFixtureFieldLocks($vm, ['osfamily_id', 'osversion_id'], false);
    }
    foreach ([$unknown, $genericVm] as $unmapped) {
        $unresolved = VmByIdentity($iHost, $unmapped);
        Verify(
            (int) $unresolved->Get('osfamily_id') === 0 && (int) $unresolved->Get('osversion_id') === 0,
            'A missing image or generic LINUX licence alone must leave both OS fields empty.'
        );
    }
    $alternate = VmByIdentity($iHost, $conflicting);
    Verify(
        (int) $alternate->Get('osfamily_id') === $desktop && (int) $alternate->Get('osversion_id') === $release,
        'Independent first-fill policies preserve the manual family and can seed a version from another family.'
    );

    $vm = VmByIdentity($iHost, $adopted);
    $vm->Set('osfamily_id', $windows);
    $vm->Set('osversion_id', $windowsRelease);
    $vm->DBUpdate();
    $volumes[0]['properties']['licenceType'] = 'WINDOWS2025';
    SetEndpoint($sDir, "/datacenters/$sVdc/volumes", $volumes);
    $servers[1]['properties']['cores'] = 7; // Exercise a changed replica with the original boot image.
    SetEndpoint($sDir, $path, $servers);
    RunCollector($sDir, true);
    $licensedGuest = VmByIdentity($iHost, $unknown);
    $licensedRelease = (int) One($versionQuery, ['family' => $windows, 'name' => '2025'])->GetKey();
    Verify(
        (int) $licensedGuest->Get('osfamily_id') === $windows
        && (int) $licensedGuest->Get('osversion_id') === $licensedRelease,
        'A missing source image and WINDOWS2025 boot volume must initialize the native Windows server /'
            .' 2025 references.'
    );
    $replayed = VmByIdentity($iHost, $adopted);
    Verify(
        (int) $replayed->Get('osfamily_id') === $windows && (int) $replayed->Get('osversion_id') === $windowsRelease
        && $replayed->Get('cpu') === '7'
        && (int) VmByIdentity($iHost, $created)->Get('osversion_id') === $release,
        'Replay must preserve the operator edit while updating unrelated VM inventory.'
    );

    SetEndpoint($sDir, '/images', [], 403);
    $servers[1]['properties']['cores'] = 8;
    SetEndpoint($sDir, $path, $servers);
    RunCollector($sDir, true);
    $partial = VmByIdentity($iHost, $adopted);
    Verify(
        $partial->Get('cpu') === '8' && (int) $partial->Get('osfamily_id') === $windows
        && (int) $partial->Get('osversion_id') === $windowsRelease,
        'An unreadable image catalog must preserve the OS assignment and allow the VM inventory to refresh.'
    );
    SetEndpoint($sDir, '/images', []);
    echo "Native OS catalog reuse, boot-image seeding and manual OS ownership passed.\n";
}

/**
 * Exercise first reconciliation, later observations, linkage, missing data and rejected matches.
 *
 * @throws \OQLException If iTop cannot parse the fixture query.
 * @throws \RuntimeException If a fixture check fails.
 * @throws \JsonException If JSON processing fails.
 */
function VerifyVmImport(string $sDir, string $sVdc, int $iHost, int $iOtherHost, int $iOrg, int $iProvider): void
{
    $name = 'Fixture same-name VM';
    $path = "/datacenters/$sVdc/servers";
    $otherPath = '/datacenters/'.SECOND_VDC.'/servers';
    SetPage($sDir, $sVdc, 'Equal cloud display name', false, 200, null, 'Equal cloud display name');
    VerifyVmOperatingSystems($sDir, $sVdc, $iHost, $iOrg);
    $source = One(
        'SELECT SynchroDataSource WHERE name = :name',
        ['name' => "IONOS VMs - org $iOrg - provider $iProvider"]
    );
    $sourceId = (int) $source->GetKey();
    foreach (['osfamily_id', 'osversion_id'] as $code) {
        $att = One(
            'SELECT SynchroAttribute WHERE sync_source_id = :source AND attcode = :code',
            ['source' => $sourceId, 'code' => $code]
        );
        Verify(
            (bool) $att->Get('update') && !(bool) $att->Get('reconcile')
            && $att->Get('update_policy') === 'write_if_empty',
            "The native VM source must only seed an empty $code."
        );
    }
    $period = (int) $source->Get('full_load_periodicity');
    Verify($period === 604800, 'The VM source must default to a seven-day full-load period.');
    $locked = [
        'name',
        'hostname',
        'status',
        'provider_resource_id',
        'ionos_server_type',
        'virtualhost_id',
        'org_id',
        'cpu',
        'ram'
    ];
    foreach ($locked as $code) {
        $attribute = One('SELECT SynchroAttribute WHERE sync_source_id = :source AND attcode = :code', [
            'source' => $sourceId, 'code' => $code,
        ]);
        Verify(
            (bool) $attribute->Get('update') && $attribute->Get('update_policy') === 'master_locked'
            && (bool) $attribute->Get('reconcile') === in_array($code, ['name', 'virtualhost_id', 'org_id'], true),
            "Unexpected native VM synchronization settings for $code."
        );
    }
    Verify(
        $source->Get('reconciliation_policy') === 'use_attributes' && $source->Get('action_on_zero') === 'create'
        && $source->Get('action_on_one') === 'update' && $source->Get('action_on_multiple') === 'error'
        && $source->Get('delete_policy') === 'update' && $source->Get('delete_policy_update') === 'status:obsolete',
        'Expected native obsolescence for missing VMs.'
    );

    $fields = ['org_id' => $iOrg, 'virtualhost_id' => $iHost];
    // Seed a reservation to adopt and unrelated manual VMs with similar identifying fields.
    $reservation = CreateFixtureObject('VirtualMachine', $fields + ['name' => $name, 'hostname' => 'reserved-guest',
        'business_criticity' => 'high', 'status' => 'implementation']);
    $manual = CreateFixtureObject(
        'VirtualMachine',
        $fields + ['name' => 'Manual VM outside this import', 'status' => 'production']
    );
    $interface = CreateFixtureObject(
        'LogicalInterface',
        ['name' => 'Existing VM interface', 'virtualmachine_id' => $reservation]
    );
    $wrongOrg = CreateFixtureObject('Organization', ['name' => 'Alternate customer '.$iOrg]);
    $otherOrgVm = CreateFixtureObject(
        'VirtualMachine',
        ['org_id' => $wrongOrg, 'virtualhost_id' => $iHost, 'name' => $name]
    );

    $unbound = MetaModel::GetObject('VirtualMachine', $reservation);
    foreach ($locked as $code) {
        $reasons = [];
        Verify(
            ($unbound->GetSynchroReplicaFlags($code, $reasons) & OPT_ATT_SLAVE) === 0,
            "An unbound VM reservation must be free of synchronization locks on $code."
        );
    }

    SetEndpoint($sDir, $path, [VmServer(VM_A, $name, ['cores' => 4, 'ram' => 2048])]);
    SetEndpoint($sDir, $otherPath, [VmServer(VM_OTHER_VDC, $name, ['hostname' => 'second-guest'])]);
    RunCollector($sDir, true);
    $first = VmByIdentity($iHost, VM_A);
    $second = VmByIdentity($iOtherHost, VM_OTHER_VDC);
    $secondId = (int) $second->GetKey();
    Verify(
        $first->Get('hostname') === 'reserved-guest' && $second->Get('hostname') === 'second-guest',
        'An absent hostname must preserve a reservation, and a reported hostname must populate a new VM.'
    );
    Verify(
        (int) $first->GetKey() === $reservation && $secondId !== $reservation
            && $first->Get('ram') === '2048 MB' && $first->Get('cpu') === '4' && $first->Get(
                'ionos_server_type'
            ) === 'ENTERPRISE'
            && (string) $second->Get('ram') === '' && (string) $second->Get('cpu') === '',
        'VM metrics or reservation binding differ.'
    );
    foreach (
        [
        [$iHost, $first, $sVdc, VM_A],
        [$iOtherHost, $second, SECOND_VDC, VM_OTHER_VDC]
        ] as [$cloud, $vm, $uuid, $serverId]
    ) {
        $listed = MetaModel::GetObject('Cloud', $cloud)->Get('virtualmachine_list');
        Verify(
            $listed->Count() >= 1 && in_array(
                (string) $vm->GetKey(),
                array_map('strval', $listed->GetColumnAsArray('id')),
                true
            )
                && (int) $vm->Get('org_id') === $iOrg,
            'Incorrect VM placement.'
        );
        Verify($vm->Get('status') === 'production', 'Each reported VM must be in production.');
        foreach ($locked as $code) {
            $reasons = [];
            Verify(
                ($vm->GetSynchroReplicaFlags($code, $reasons) & OPT_ATT_SLAVE) !== 0,
                "The native VM replica must lock $code."
            );
        }
        VerifyVmReplica($sourceId, (int) $vm->GetKey(), $uuid.'/'.$serverId);
    }
    VerifyManualVm($otherOrgVm);
    $manualVm = MetaModel::GetObject('VirtualMachine', $manual);
    Verify(
        ($manualVm->GetAttributeFlags('status') & (OPT_ATT_SLAVE | OPT_ATT_READONLY)) === 0,
        'An unmanaged VM must allow manual status edits.'
    );
    $manualVm->Set('status', 'stock');
    $manualVm->DBUpdate();

    RunCollector($sDir, true);
    SetEndpoint($sDir, $path, [VmServer(VM_A, 'Renamed fixture VM', ['hostname' => 'renamed-guest'])]);
    RunCollector($sDir, true);
    $first = VmByIdentity($iHost, VM_A);
    Verify(
        (int) $first->GetKey() === $reservation && $first->Get('name') === 'Renamed fixture VM'
        && $first->Get('hostname') === 'renamed-guest'
        && (int) $first->Get('virtualhost_id') === $iHost
        && $first->Get('cpu') === '4'
        && $first->Get('ram') === '2048 MB'
        && $first->Get('business_criticity') === 'high' && (int) VmByIdentity(
            $iOtherHost,
            VM_OTHER_VDC
        )->GetKey() === $secondId,
        'Renaming must preserve identity, placement, omitted metrics and unmanaged fields.'
    );
    Verify(
        (int) MetaModel::GetObject('LogicalInterface', $interface)->Get('virtualmachine_id') === $reservation,
        'Adopting a reservation must preserve its existing relationship.'
    );

    ExpireFixtureReplica('VirtualMachine', $secondId, $period);
    // Stage a pending rename so the failed inventory also exercises unprocessed data on the native source.
    StageFixtureCsv($sourceId, "primary_key;name\n".$sVdc.'/'.VM_A.";Stale queued VM name\n");
    SetEndpoint($sDir, $path, [VmServer(VM_A, 'Partial page'), VmServer(VM_B, 'Missing page')], pageTwoStatus: 403);
    SetEndpoint($sDir, $otherPath, []);
    $output = RunCollector($sDir, false);
    Verify(
        str_contains($output, "Incomplete IONOS server listing for VDC $sVdc")
        && VmByIdentity($iHost, VM_A)->Get('name') === 'Renamed fixture VM'
        && VmByIdentity($iHost, VM_A)->Get('status') === 'production' && VmByIdentity(
            $iOtherHost,
            VM_OTHER_VDC
        )->Get('status') === 'production',
        'A partial page must prevent pending updates and retirement, including for a VDC with an empty server list.'
    );
    VerifyVmReplica($sourceId, $secondId, SECOND_VDC.'/'.VM_OTHER_VDC);

    $verifiedSnapshot = [VmServer(VM_A, 'Verified after retry', ['cores' => 6, 'hostname' => ''])];
    SetEndpoint($sDir, $path, $verifiedSnapshot);
    SetEndpoint($sDir, $otherPath, [VmServer(VM_OTHER_VDC, $name)]);
    RunCollector($sDir, true);
    $verified = VmByIdentity($iHost, VM_A);
    Verify(
        (int) $verified->GetKey() === $reservation && $verified->Get('name') === 'Verified after retry'
            && $verified->Get('hostname') === 'renamed-guest' && VmByIdentity(
                $iOtherHost,
                VM_OTHER_VDC
            )->Get('hostname') === 'second-guest'
            && $verified->Get('cpu') === '6' && $verified->Get('ram') === '2048 MB',
        'A retry must reconcile fresh source rows.'
    );

    SetEndpoint($sDir, $path, []);
    RunCollector($sDir, true);
    Verify(
        VmByIdentity($iHost, VM_A)->Get('status') === 'production',
        'A recently seen VM must keep its lifecycle status during the full-load grace period.'
    );
    VerifyVmReplica($sourceId, $reservation, $sVdc.'/'.VM_A);
    ExpireFixtureReplica('VirtualMachine', $reservation, $period);
    RunCollector($sDir, true);
    $retired = MetaModel::GetObject('VirtualMachine', $reservation);
    Verify(
        $retired->Get('status') === 'obsolete' && (int) $retired->Get('virtualhost_id') === $iHost
        && $retired->Get('business_criticity') === 'high' && $retired->Get('provider_resource_id') === VM_A
        && (int) MetaModel::GetObject('LogicalInterface', $interface)->Get('virtualmachine_id') === $reservation,
        'Retiring an absent VM must preserve its native CI, provider identity and existing relationships.'
    );
    VerifyVmReplica($sourceId, $reservation, $sVdc.'/'.VM_A, 'obsolete');
    Verify(
        VmByIdentity($iOtherHost, VM_OTHER_VDC)->Get('status') === 'production',
        'The still-reported VM must keep its lifecycle status.'
    );
    VerifyVmReplica($sourceId, $secondId, SECOND_VDC.'/'.VM_OTHER_VDC);

    SetEndpoint($sDir, $otherPath, []);
    ExpireFixtureReplica('VirtualMachine', $secondId, $period);
    RunCollector($sDir, true);
    $secondRetired = MetaModel::GetObject('VirtualMachine', $secondId);
    Verify(
        $secondRetired->Get('status') === 'obsolete' && (int) $secondRetired->Get('virtualhost_id') === $iOtherHost
            && $secondRetired->Get('provider_resource_id') === VM_OTHER_VDC,
        'A complete empty inventory must retain and retire the last reported VM.'
    );
    VerifyVmReplica($sourceId, $secondId, SECOND_VDC.'/'.VM_OTHER_VDC, 'obsolete');
    VerifyVmReplica($sourceId, $reservation, $sVdc.'/'.VM_A, 'obsolete');
    VerifyManualVm($manual);
    Verify(
        MetaModel::GetObject('VirtualMachine', $manual)->Get('status') === 'stock',
        'An unmanaged VM must retain its status.'
    );

    SetEndpoint($sDir, $path, $verifiedSnapshot);
    RunCollector($sDir, true);
    $returned = MetaModel::GetObject('VirtualMachine', $reservation);
    Verify(
        $returned->Get('status') === 'production' && $returned->Get('name') === 'Verified after retry'
        && (int) MetaModel::GetObject('LogicalInterface', $interface)->Get('virtualmachine_id') === $reservation,
        'An unchanged provider row must reactivate the original VM without losing its links.'
    );
    VerifyVmReplica($sourceId, $reservation, $sVdc.'/'.VM_A);

    $overridePeriod = 172800;
    ExpireFixtureReplica('VirtualMachine', $reservation, $overridePeriod);
    SetEndpoint($sDir, $path, []);
    RunCollector($sDir, true);
    Verify(
        MetaModel::GetObject('VirtualMachine', $reservation)->Get('status') === 'production',
        'The default period must protect a VM last seen just over two days ago.'
    );
    $configPath = "$sDir/conf/params.local.xml";
    $config = FixtureXml(file_get_contents($configPath));
    $config->json_placeholders->full_load_interval = (string) $overridePeriod;
    $config->asXML($configPath);
    RunCollector($sDir, true);
    Verify(
        (int) MetaModel::GetObject('SynchroDataSource', $sourceId)->Get('full_load_periodicity') === $overridePeriod
        && MetaModel::GetObject('VirtualMachine', $reservation)->Get('status') === 'obsolete',
        'The configured full-load period must apply to the existing native source and its replica.'
    );

    // Exercise both ambiguity directions: two source rows competing for one VM, then one row matching two VMs.
    $shared = CreateFixtureObject('VirtualMachine', $fields + ['name' => 'Contested reservation']);
    SetEndpoint($sDir, $path, [VmServer(VM_B, 'Contested reservation'), VmServer(VM_C, 'Contested reservation')]);
    SetEndpoint($sDir, $otherPath, []);
    $output = RunCollector($sDir, false);
    Verify(str_contains($output, 'Multiple IONOS servers have the same name'), 'Expected a conflicting source tuple.');
    VerifyManualVm($shared);

    $left = CreateFixtureObject('VirtualMachine', $fields + ['name' => 'Ambiguous reservations']);
    $right = CreateFixtureObject('VirtualMachine', $fields + ['name' => 'Ambiguous reservations']);
    SetEndpoint($sDir, $path, [VmServer(VM_B, 'Ambiguous reservations')]);
    $output = RunCollector($sDir, false);
    Verify(str_contains($output, 'Objects reconciliation errors: 1'), 'Expected a native iTop reconciliation error.');
    VerifyManualVm($left);
    VerifyManualVm($right);
    $matches = new DBObjectSet(
        DBObjectSearch::FromOQL('SELECT VirtualMachine WHERE name = :name AND virtualhost_id = :host'),
        [],
        ['name' => 'Ambiguous reservations', 'host' => $iHost]
    );
    Verify($matches->Count() === 2, 'The native multiple-match policy must not create another VM.');
    echo "Native VM adoption, scoped replicas, updates, retirement, empty inventory, retained links,"
        ." partial input and ambiguity passed.\n";
}
