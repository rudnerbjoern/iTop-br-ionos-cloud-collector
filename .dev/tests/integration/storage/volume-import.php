<?php

/**
 * Verify block volumes and their native VM assignments in an isolated iTop installation.
 *
 * @copyright   Copyright (C) 2026 Björn Rudner
 * @license     https://www.gnu.org/licenses/gpl-3.0.en.html
 */

declare(strict_types=1);

namespace BR\IonosCloud\Collector\Tests;

use MetaModel;

const VOLUME_LINK = 'lnkCloudBlockVolumeToVirtualMachine';

/**
 * Assert both native relations show precisely the same assignment; return its iTop link ID.
 *
 * @throws \OQLException If iTop cannot parse the fixture query.
 * @throws \RuntimeException If a fixture check fails.
 */
function VerifyVolumeAssignment(int $iDisk, int $iOwner, int $iOther): int
{
    Verify(
        LinkedFixtureIds('CloudBlockVolume', $iDisk, 'virtualmachines_list', 'virtualmachine_id') === [$iOwner]
        && LinkedFixtureIds('VirtualMachine', $iOwner, 'cloud_block_volumes_list', 'volume_id') === [$iDisk]
        && LinkedFixtureIds('VirtualMachine', $iOther, 'cloud_block_volumes_list', 'volume_id') === [],
        'Unexpected block volume assignment in the linked sets.'
    );
    return (int) One(
        'SELECT '.VOLUME_LINK.' WHERE volume_id = :disk AND virtualmachine_id = :owner',
        ['disk' => $iDisk, 'owner' => $iOwner]
    )->GetKey();
}

/**
 * Run the Base with or without OS detection and verify the actual provider requests for both features.
 *
 * @throws \OQLException If iTop cannot parse the fixture query.
 * @throws \RuntimeException If a fixture check fails.
 */
function VerifyVolumeReadPlan(string $sDir, string $sPath, bool $bOs): void
{
    $log = "$sDir/volume-requests";
    file_put_contents($log, '');
    RunCollector($sDir, true);
    $lines = file($log, FILE_IGNORE_NEW_LINES) ?: throw new \RuntimeException('Missing fixture log.');
    $pages = array_values(array_filter($lines, static fn (string $line): bool => str_starts_with($line, "$sPath ")));
    Verify(
        $pages === ["$sPath 0", "$sPath 1"],
        'Expected one shared paginated VDC volume inventory, got '.json_encode($pages)
    );
    Verify(in_array('/images 0', $lines, true) === $bOs, 'Image catalog requests differ from the OS source selection.');
}

/**
 * Exercise contract-wide backup units and their optional assignment on existing block volumes.
 *
 * @param array<array-key,mixed> $aDetached
 * @param array<array-key,mixed> $aDisk
 * @throws \JsonException If JSON processing fails.
 * @throws \OQLException If iTop cannot parse the fixture query.
 * @throws \RuntimeException If a fixture check fails.
 */
function VerifyBackupUnitImport(
    string $sDir,
    string $sVolumes,
    array $aDisk,
    array $aDetached,
    int $iCloud,
    int $iInterval
): void {
    $units = [
        ['id' => '5ac1b280-6c8c-4368-bbb8-243c667261cf', 'type' => 'backupunit',
            'properties' => ['name' => 'Primary backup unit', 'email' => 'backups@example.org']],
        ['id' => '9b224310-5649-4018-a8bc-12982d11eaeb', 'type' => 'backupunit',
            'properties' => ['name' => 'Empty backup unit']],
    ];
    $unassigned = ['id' => 'd0089ce9-fdc6-4874-bf76-5abc1b413e52', 'type' => 'volume',
        'properties' => ['name' => 'Unassigned disk', 'type' => 'HDD', 'size' => 80]];
    $aDisk['properties']['backupunitId'] = $units[0]['id'];
    $aDetached['properties']['backupunitId'] = $units[0]['id'];
    SetEndpoint($sDir, $sVolumes, [$aDisk, $aDetached, $unassigned]);
    SetEndpoint($sDir, '/backupunits', $units);
    $log = "$sDir/volume-requests";
    file_put_contents($log, '');
    RunCollector($sDir, true);
    $observed = array_filter(
        file($log, FILE_IGNORE_NEW_LINES) ?: throw new \RuntimeException('Missing log.'),
        static fn (string $line): bool => str_starts_with($line, '/backupunits ')
    );
    Verify(
        array_values($observed) === ['/backupunits 0'],
        'Expected one contract-wide backup unit read for both VDCs.'
    );

    $org = (int) MetaModel::GetObject('Cloud', $iCloud)->Get('org_id');
    $unitQuery = 'SELECT CloudBackupUnit WHERE provider_resource_id = :uuid AND org_id = :org';
    $volumeQuery = 'SELECT CloudBlockVolume WHERE provider_resource_id = :uuid AND cloud_id = :cloud';
    $first = One($unitQuery, ['uuid' => $units[0]['id'], 'org' => $org]);
    $empty = One($unitQuery, ['uuid' => $units[1]['id'], 'org' => $org]);
    $firstId = (int) $first->GetKey();
    $emptyId = (int) $empty->GetKey();
    Verify($first->Get('name') === 'Primary backup unit' && $first->Get('email') === 'backups@example.org'
        && $first->Get('status') === 'production' && (string) $empty->Get('email') === ''
        && $empty->Get('status') === 'production', 'Unexpected backup unit identity, email or lifecycle state.');
    $ids = [];
    foreach ([$aDisk, $aDetached, $unassigned] as $volume) {
        $instance = One($volumeQuery, ['uuid' => $volume['id'], 'cloud' => $iCloud]);
        $ids[] = (int) $instance->GetKey();
        Verify(
            (int) $instance->Get('backup_unit_id') === ($volume === $unassigned ? 0 : $firstId),
            'Incorrect backup unit for '.$volume['id']
        );
    }
    $assigned = [$ids[0], $ids[1]];
    sort($assigned, SORT_NUMERIC);
    RunCollector($sDir, true);
    Verify(
        (int) One($unitQuery, ['uuid' => $units[0]['id'], 'org' => $org])->GetKey() === $firstId
        && (int) One($unitQuery, ['uuid' => $units[1]['id'], 'org' => $org])->GetKey() === $emptyId
        && (int) One($volumeQuery, ['uuid' => $unassigned['id'], 'cloud' => $iCloud])->GetKey() === $ids[2]
        && LinkedFixtureIds('CloudBackupUnit', $firstId, 'volumes_list', 'id') === $assigned
        && LinkedFixtureIds('CloudBackupUnit', $emptyId, 'volumes_list', 'id') === [],
        'Replaying the inventory must retain both units and their volume lists.'
    );

    // An absent reference and an unknown UUID must both preserve assignments while other fields change.
    $unknown = 'a98223f9-c134-41af-a519-1cde1299eb98';
    $aDisk['properties']['backupunitId'] = $unknown;
    unset($aDetached['properties']['backupunitId']);
    $aDisk['properties']['size'] = 51;
    SetEndpoint($sDir, $sVolumes, [$aDisk, $aDetached, $unassigned]);
    $output = RunCollector($sDir, true);
    Verify(
        str_contains($output, $unknown) && str_contains($output, $aDisk['id'])
        && LinkedFixtureIds('CloudBackupUnit', $firstId, 'volumes_list', 'id') === $assigned
        && (float) MetaModel::GetObject('CloudBlockVolume', $ids[0])->Get('capacity_gb') === 51.0,
        'Unknown and absent unit UUIDs must preserve assignments while unrelated volume fields update.'
    );

    // Contrast a denied unit listing with a complete empty one after the grace period.
    ExpireFixtureReplica('CloudBackupUnit', $firstId, $iInterval);
    $aDisk['properties']['size'] = 53;
    $aDisk['properties']['backupunitId'] = $units[1]['id'];
    SetEndpoint($sDir, $sVolumes, [$aDisk, $aDetached, $unassigned]);
    SetEndpoint($sDir, '/backupunits', [], 403);
    $output = RunCollector($sDir, false);
    Verify(
        str_contains($output, 'BRIonosBackupUnitCollector')
        && MetaModel::GetObject('CloudBackupUnit', $firstId)->Get('status') === 'production'
        && LinkedFixtureIds('CloudBackupUnit', $firstId, 'volumes_list', 'id') === $assigned
        && (float) MetaModel::GetObject('CloudBlockVolume', $ids[0])->Get('capacity_gb') === 53.0,
        'A failed backup unit read must preserve even expired units and keep the volume import running.'
    );

    SetEndpoint($sDir, '/backupunits', []);
    RunCollector($sDir, true);
    Verify(
        MetaModel::GetObject('CloudBackupUnit', $firstId)->Get('status') === 'obsolete'
        && LinkedFixtureIds('CloudBackupUnit', $firstId, 'volumes_list', 'id') === $assigned,
        'Complete absence must retire an expired unit while retaining its volume assignments.'
    );
    $aDisk['properties']['backupunitId'] = $units[0]['id'];
    SetEndpoint($sDir, $sVolumes, [$aDisk, $aDetached, $unassigned]);
    SetEndpoint($sDir, '/backupunits', $units);
    RunCollector($sDir, true);
    $restored = One($unitQuery, ['uuid' => $units[0]['id'], 'org' => $org]);
    Verify(
        (int) $restored->GetKey() === $firstId && $restored->Get('status') === 'production'
        && LinkedFixtureIds('CloudBackupUnit', $firstId, 'volumes_list', 'id') === $assigned,
        'Reappearance must reactivate the same unit and preserve its assignments.'
    );
    echo "Backup unit and volume assignment acceptance passed.\n";
}

/**
 * Exercise stable replicas, moves, incomplete pages, conflicting claims and the CI lifecycle.
 *
 * @throws \JsonException If JSON processing fails.
 * @throws \OQLException If iTop cannot parse the fixture query.
 * @throws \RuntimeException If a fixture check fails.
 */
function VerifyVolumeImport(string $sDir, string $sVdc, int $iCloud): void
{
    $settings = "$sDir/conf/params.local.xml";
    $savedConfig = file_get_contents($settings);
    $savedPages = file_get_contents("$sDir/pages.json");
    $serverA = '72bf3ff5-0b83-4669-8808-ce73f2f50060';
    $serverB = '11dfc312-8ad5-4e51-9582-1c3e00184c69';
    $disk = ['id' => '38529418-df61-46f8-bb7e-929ca8b69167', 'type' => 'volume',
        'properties' => ['name' => 'Movable data disk', 'type' => 'SSD', 'size' => 48.5]];
    $detached = ['id' => 'b54e4d32-212b-4367-a77b-b32cc0b0517e', 'type' => 'volume',
        'properties' => ['name' => 'Detached data disk', 'size' => 64]];
    $volumes = "/datacenters/$sVdc/volumes";
    $servers = "/datacenters/$sVdc/servers";
    $attachmentsA = "$servers/$serverA/volumes";
    $attachmentsB = "$servers/$serverB/volumes";
    $interval = 86400;
    try {
        $config = FixtureXml($savedConfig);
        $config->ionos_page_size = '1';
        $config->json_placeholders->full_load_interval = (string) $interval;
        $sequence = $config->addChild('collectors_launch_sequence');
        $sequence->addAttribute('type', 'array');
        $osEntries = [];
        $backupEntry = null;
        $distributed = FixtureXml(file_get_contents("$sDir/collectors/params.distrib.xml"));
        foreach ($distributed->collectors_launch_sequence->collector as $definition) {
            $name = (string) $definition->name;
            $entry = $sequence->addChild('collector');
            $entry->addChild('name', $name);
            $entry->addChild('rank', (string) $definition->rank);
            $entry->addChild('enable', in_array($name, ['BRIonosVdcCollector', 'BRIonosVmCollector',
                'BRIonosBlockVolumeCollector', 'BRIonosVolumeAttachmentCollector'], true) ? 'yes' : 'no');
            if ($name === 'BRIonosBackupUnitCollector') {
                $backupEntry = $entry;
            }
            if (in_array($name, ['BRIonosOSFamilyCollector', 'BRIonosOSVersionCollector'], true)) {
                $osEntries[] = $entry;
            }
        }
        $config->asXML($settings);
        SetPage($sDir, $sVdc, 'Block volume VDC', true);
        SetEndpoint($sDir, '/datacenters/'.SECOND_VDC.'/servers', []);
        SetEndpoint($sDir, '/datacenters/'.SECOND_VDC.'/volumes', []);
        SetEndpoint($sDir, '/images', []);
        $machines = [VmServer($serverA, 'Block volume VM A'), VmServer($serverB, 'Block volume VM B')];
        SetEndpoint($sDir, $servers, $machines);
        SetEndpoint($sDir, $volumes, [$disk, $detached]);
        SetEndpoint($sDir, $attachmentsA, [$disk]);
        SetEndpoint($sDir, $attachmentsB, []);
        VerifyVolumeReadPlan($sDir, $volumes, false);
        $lookup = 'SELECT CloudBlockVolume WHERE cloud_id = :cloud AND provider_resource_id = :uuid';
        $current = One($lookup, ['cloud' => $iCloud, 'uuid' => $disk['id']]);
        $spare = One($lookup, ['cloud' => $iCloud, 'uuid' => $detached['id']]);
        $currentId = (int) $current->GetKey();
        $spareId = (int) $spare->GetKey();
        $vmA = (int) VmByIdentity($iCloud, $serverA)->GetKey();
        $vmB = (int) VmByIdentity($iCloud, $serverB)->GetKey();
        $cloudDisks = LinkedFixtureIds('Cloud', $iCloud, 'cloud_block_volumes_list', 'id');
        Verify(
            in_array($currentId, $cloudDisks, true) && in_array($spareId, $cloudDisks, true)
            && $current->Get('name') === 'Movable data disk' && $current->Get('status') === 'production'
            && (float) $current->Get('capacity_gb') === 48.5 && $current->Get('storage_class') === 'SSD'
            && (float) $spare->Get('capacity_gb') === 64.0 && (string) $spare->Get('storage_class') === ''
            && LinkedFixtureIds('CloudBlockVolume', $spareId, 'virtualmachines_list', 'virtualmachine_id') === [],
            'Unexpected VDC inventory or properties for its attached and detached volumes.'
        );
        $reasons = [];
        Verify(
            ($current->GetSynchroReplicaFlags('provider_resource_id', $reasons) & OPT_ATT_SLAVE) !== 0,
            'The native volume replica must lock its provider UUID.'
        );
        $oldLink = VerifyVolumeAssignment($currentId, $vmA, $vmB);
        foreach (['CloudBlockVolume' => $currentId, VOLUME_LINK => $oldLink] as $class => $id) {
            $replica = One(
                'SELECT SynchroReplica WHERE dest_class = :class AND dest_id = :id',
                ['class' => $class, 'id' => $id]
            );
            $source = MetaModel::GetObject('SynchroDataSource', $replica->Get('sync_source_id'));
            $raw = ReplicaData($replica, $source->GetDataTable());
            Verify((int) $source->Get('full_load_periodicity') === $interval, "Incorrect expiry period for $class.");
            if ($class === VOLUME_LINK) {
                Verify(
                    $raw['primary_key'] === $disk['id'].'/'.$serverA && $raw['volume_id'] === $disk['id']
                    && $raw['virtualmachine_id'] === $serverA && $source->Get('delete_policy') === 'delete',
                    'The link source must stage the observed UUIDs and delete expired assignments.'
                );
                foreach (['volume_id', 'virtualmachine_id'] as $field) {
                    $attribute = One(
                        'SELECT SynchroAttribute WHERE sync_source_id = :src AND attcode = :field',
                        ['src' => $source->GetKey(), 'field' => $field]
                    );
                    Verify(
                        $attribute->Get('reconciliation_attcode') === 'provider_resource_id',
                        "Native UUID reconciliation expected for $field."
                    );
                }
            } else {
                Verify($raw['primary_key'] === $disk['id'] && $source->Get('delete_policy') === 'update'
                    && $source->Get('delete_policy_update') === 'status:obsolete', 'Unexpected volume CI lifecycle.');
            }
        }

        foreach ($osEntries as $entry) {
            $entry->enable = 'yes';
        }
        $config->asXML($settings);
        $withoutClass = $disk;
        unset($withoutClass['properties']['type'], $withoutClass['properties']['size']);
        SetEndpoint($sDir, $volumes, [$withoutClass, $detached]);
        VerifyVolumeReadPlan($sDir, $volumes, true);
        $updated = MetaModel::GetObject('CloudBlockVolume', $currentId);
        Verify(
            (string) $updated->Get('storage_class') === '' && (float) $updated->Get('capacity_gb') === 48.5,
            'A missing storage class must become unknown while omitted capacity preserves its last observation.'
        );
        SetEndpoint($sDir, $volumes, [$disk, $detached]);
        Verify(
            VerifyVolumeAssignment($currentId, $vmA, $vmB) === $oldLink
            && (int) One($lookup, ['cloud' => $iCloud, 'uuid' => $detached['id']])->GetKey() === $spareId,
            'Repeated collection changed a volume or attachment ID.'
        );

        SetEndpoint($sDir, $attachmentsA, []);
        SetEndpoint($sDir, $attachmentsB, [$disk]);
        // Expire only the old attachment when the disk moves between VMs.
        ExpireFixtureReplica(VOLUME_LINK, $oldLink, $interval);
        RunCollector($sDir, true);
        $linkB = VerifyVolumeAssignment($currentId, $vmB, $vmA);

        ExpireFixtureReplica(VOLUME_LINK, $linkB, $interval);
        SetEndpoint($sDir, $servers, $machines, 200, 403);
        $failure = RunCollector($sDir, false);
        Verify(
            str_contains($failure, $sVdc) && VerifyVolumeAssignment($currentId, $vmB, $vmA) === $linkB,
            'A failed server page must preserve links for servers absent from the partial result.'
        );
        SetEndpoint($sDir, $servers, $machines);
        SetEndpoint($sDir, $attachmentsA, [$disk, $detached], 200, 403);
        SetEndpoint($sDir, $attachmentsB, []);
        $failure = RunCollector($sDir, false);
        Verify(
            str_contains($failure, $serverA) && VerifyVolumeAssignment($currentId, $vmB, $vmA) === $linkB,
            'A failed attachment page must report the affected server and preserve its previous assignment.'
        );

        SetEndpoint($sDir, $attachmentsA, [$disk]);
        SetEndpoint($sDir, $attachmentsB, [$disk]);
        $failure = RunCollector($sDir, false);
        Verify(
            str_contains($failure, $disk['id']) && VerifyVolumeAssignment($currentId, $vmB, $vmA) === $linkB,
            'A conflicting attachment must report the volume and preserve its previous assignment.'
        );
        SetEndpoint($sDir, $attachmentsB, []);
        RunCollector($sDir, true);
        $recovered = VerifyVolumeAssignment($currentId, $vmA, $vmB);

        ExpireFixtureReplica('CloudBlockVolume', $spareId, $interval);
        $machines[1] = VmServer($serverB, 'Block volume VM B', ['cores' => 6]);
        SetEndpoint($sDir, $servers, $machines);
        SetEndpoint($sDir, $volumes, [$disk, $detached], 200, 403);
        $failure = RunCollector($sDir, false);
        Verify(
            str_contains($failure, $sVdc) && MetaModel::GetObject(
                'CloudBlockVolume',
                $spareId
            )->Get('status') === 'production'
            && VerifyVolumeAssignment($currentId, $vmA, $vmB) === $recovered,
            'An incomplete VDC volume inventory must preserve the expired volume and its peer assignment.'
        );
        Verify(
            (int) VmByIdentity($iCloud, $serverB)->Get('cpu') === 6,
            'A failed VDC volume page must allow independent VM properties to synchronize.'
        );

        SetEndpoint($sDir, $volumes, [$disk, $detached]);
        SetEndpoint($sDir, $attachmentsA, []);
        ExpireFixtureReplica(VOLUME_LINK, $recovered, $interval);
        RunCollector($sDir, true);
        Verify(
            LinkedFixtureIds('CloudBlockVolume', $currentId, 'virtualmachines_list', 'virtualmachine_id') === []
            && MetaModel::GetObject('CloudBlockVolume', $currentId)->Get('status') === 'production',
            'A complete empty attachment inventory must remove the link while retaining its volume.'
        );

        foreach ([$currentId, $spareId] as $id) {
            ExpireFixtureReplica('CloudBlockVolume', $id, $interval);
        }
        SetEndpoint($sDir, $volumes, []);
        RunCollector($sDir, true);
        foreach ([$currentId, $spareId] as $id) {
            Verify(
                MetaModel::GetObject('CloudBlockVolume', $id)->Get('status') === 'obsolete',
                'A complete empty VDC inventory must retire expired block volumes.'
            );
        }
        $config->json_placeholders->full_load_interval = '0';
        $config->asXML($settings);
        SetEndpoint($sDir, $volumes, [$disk, $detached]);
        SetEndpoint($sDir, $attachmentsB, [$disk]);
        RunCollector($sDir, true);
        foreach ([$currentId => $disk, $spareId => $detached] as $id => $row) {
            $restored = One($lookup, ['cloud' => $iCloud, 'uuid' => $row['id']]);
            Verify(
                (int) $restored->GetKey() === $id && $restored->Get('status') === 'production',
                'A returning UUID must reactivate the same volume CI.'
            );
        }
        $immediate = VerifyVolumeAssignment($currentId, $vmB, $vmA);
        SetEndpoint($sDir, $attachmentsB, []);
        RunCollector($sDir, true);
        Verify(
            MetaModel::GetObject(VOLUME_LINK, $immediate, false) === null
            && MetaModel::GetObject('CloudBlockVolume', $currentId)->Get('status') === 'production',
            'At zero interval the next complete empty assignment must remove its native link immediately.'
        );
        echo "Block volume and VM attachment acceptance passed.\n";
        Verify($backupEntry !== null, 'The launch sequence must contain the backup unit source.');
        $backupEntry->enable = 'yes';
        $config->json_placeholders->full_load_interval = (string) $interval;
        $config->asXML($settings);
        VerifyBackupUnitImport($sDir, $volumes, $disk, $detached, $iCloud, $interval);
    } finally {
        file_put_contents($settings, $savedConfig);
        file_put_contents("$sDir/pages.json", $savedPages);
        if (is_file("$sDir/volume-requests")) {
            unlink("$sDir/volume-requests");
        }
    }
}
