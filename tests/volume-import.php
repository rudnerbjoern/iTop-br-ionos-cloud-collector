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

require_once __DIR__.'/vm-import.php';

const VOLUME_LINK = 'lnkCloudBlockVolumeToVirtualMachine';

/** Return sorted external-key values from a native linked set on a freshly loaded CI. */
function volumeReferences(string $class, int $id, string $list, string $column): array
{
    $values = array_map('intval', MetaModel::GetObject($class, $id)->Get($list)->GetColumnAsArray($column));
    sort($values, SORT_NUMERIC);
    return $values;
}

/** Assert both native relations show precisely the same assignment; return its iTop link ID. */
function verifyVolumeAssignment(int $disk, int $owner, int $other): int
{
    verify(volumeReferences('CloudBlockVolume', $disk, 'virtualmachines_list', 'virtualmachine_id') === [$owner]
        && volumeReferences('VirtualMachine', $owner, 'cloud_block_volumes_list', 'volume_id') === [$disk]
        && volumeReferences('VirtualMachine', $other, 'cloud_block_volumes_list', 'volume_id') === [],
        'Unexpected block volume assignment in the linked sets.');
    return (int) one('SELECT '.VOLUME_LINK.' WHERE volume_id = :disk AND virtualmachine_id = :owner',
        compact('disk', 'owner'))->GetKey();
}

/** Run the Base with or without OS detection and verify the actual provider requests for both features. */
function verifyVolumeReadPlan(string $dir, string $path, bool $os): void
{
    $log = "$dir/volume-requests";
    file_put_contents($log, '');
    runCollector($dir, true);
    $lines = file($log, FILE_IGNORE_NEW_LINES);
    $pages = array_values(array_filter($lines, static fn (string $line): bool => str_starts_with($line, "$path ")));
    verify($pages === ["$path 0", "$path 1"], 'Expected one shared paginated VDC volume inventory, got '.json_encode($pages));
    verify(in_array('/images 0', $lines, true) === $os, 'Image catalog requests differ from the OS source selection.');
}

/** Exercise contract-wide backup units and their optional assignment on existing block volumes. */
function verifyBackupUnitImport(string $dir, string $volumes, array $disk, array $detached, int $cloud, int $interval): void
{
    $units = [
        ['id' => '5ac1b280-6c8c-4368-bbb8-243c667261cf', 'type' => 'backupunit',
            'properties' => ['name' => 'Primary backup unit', 'email' => 'backups@example.org']],
        ['id' => '9b224310-5649-4018-a8bc-12982d11eaeb', 'type' => 'backupunit',
            'properties' => ['name' => 'Empty backup unit']],
    ];
    $unassigned = ['id' => 'd0089ce9-fdc6-4874-bf76-5abc1b413e52', 'type' => 'volume',
        'properties' => ['name' => 'Unassigned disk', 'type' => 'HDD', 'size' => 80]];
    $disk['properties']['backupunitId'] = $units[0]['id'];
    $detached['properties']['backupunitId'] = $units[0]['id'];
    setEndpoint($dir, $volumes, [$disk, $detached, $unassigned]);
    setEndpoint($dir, '/backupunits', $units);
    $log = "$dir/volume-requests";
    file_put_contents($log, '');
    runCollector($dir, true);
    $observed = array_filter(file($log, FILE_IGNORE_NEW_LINES), static fn (string $line): bool => str_starts_with($line, '/backupunits '));
    verify(array_values($observed) === ['/backupunits 0'], 'Expected one contract-wide backup unit read for both VDCs.');

    $org = (int) MetaModel::GetObject('Cloud', $cloud)->Get('org_id');
    $unitQuery = 'SELECT CloudBackupUnit WHERE provider_resource_id = :uuid AND org_id = :org';
    $volumeQuery = 'SELECT CloudBlockVolume WHERE provider_resource_id = :uuid AND cloud_id = :cloud';
    $first = one($unitQuery, ['uuid' => $units[0]['id'], 'org' => $org]);
    $empty = one($unitQuery, ['uuid' => $units[1]['id'], 'org' => $org]);
    $firstId = (int) $first->GetKey();
    $emptyId = (int) $empty->GetKey();
    verify($first->Get('name') === 'Primary backup unit' && $first->Get('email') === 'backups@example.org'
        && $first->Get('status') === 'production' && (string) $empty->Get('email') === ''
        && $empty->Get('status') === 'production', 'Unexpected backup unit identity, email or lifecycle state.');
    $ids = [];
    foreach ([$disk, $detached, $unassigned] as $volume) {
        $instance = one($volumeQuery, ['uuid' => $volume['id'], 'cloud' => $cloud]);
        $ids[] = (int) $instance->GetKey();
        verify((int) $instance->Get('backup_unit_id') === ($volume === $unassigned ? 0 : $firstId),
            'Incorrect backup unit for '.$volume['id']);
    }
    $assigned = [$ids[0], $ids[1]];
    sort($assigned, SORT_NUMERIC);
    runCollector($dir, true);
    verify((int) one($unitQuery, ['uuid' => $units[0]['id'], 'org' => $org])->GetKey() === $firstId
        && (int) one($unitQuery, ['uuid' => $units[1]['id'], 'org' => $org])->GetKey() === $emptyId
        && (int) one($volumeQuery, ['uuid' => $unassigned['id'], 'cloud' => $cloud])->GetKey() === $ids[2]
        && volumeReferences('CloudBackupUnit', $firstId, 'volumes_list', 'id') === $assigned
        && volumeReferences('CloudBackupUnit', $emptyId, 'volumes_list', 'id') === [],
        'Replaying the inventory must retain both units and their volume lists.');

    $unknown = 'a98223f9-c134-41af-a519-1cde1299eb98';
    $disk['properties']['backupunitId'] = $unknown;
    unset($detached['properties']['backupunitId']);
    $disk['properties']['size'] = 51;
    setEndpoint($dir, $volumes, [$disk, $detached, $unassigned]);
    $output = runCollector($dir, true);
    verify(str_contains($output, $unknown) && str_contains($output, $disk['id'])
        && volumeReferences('CloudBackupUnit', $firstId, 'volumes_list', 'id') === $assigned
        && (float) MetaModel::GetObject('CloudBlockVolume', $ids[0])->Get('capacity_gb') === 51.0,
        'Unknown and absent unit UUIDs must preserve assignments while unrelated volume fields update.');

    expireFixtureReplica('CloudBackupUnit', $firstId, $interval);
    $disk['properties']['size'] = 53;
    $disk['properties']['backupunitId'] = $units[1]['id'];
    setEndpoint($dir, $volumes, [$disk, $detached, $unassigned]);
    setEndpoint($dir, '/backupunits', [], 403);
    $output = runCollector($dir, false);
    verify(str_contains($output, 'BRIonosBackupUnitCollector')
        && MetaModel::GetObject('CloudBackupUnit', $firstId)->Get('status') === 'production'
        && volumeReferences('CloudBackupUnit', $firstId, 'volumes_list', 'id') === $assigned
        && (float) MetaModel::GetObject('CloudBlockVolume', $ids[0])->Get('capacity_gb') === 53.0,
        'A failed backup unit read must preserve even expired units and keep the volume import running.');

    setEndpoint($dir, '/backupunits', []);
    runCollector($dir, true);
    verify(MetaModel::GetObject('CloudBackupUnit', $firstId)->Get('status') === 'obsolete'
        && volumeReferences('CloudBackupUnit', $firstId, 'volumes_list', 'id') === $assigned,
        'Complete absence must retire an expired unit while retaining its volume assignments.');
    $disk['properties']['backupunitId'] = $units[0]['id'];
    setEndpoint($dir, $volumes, [$disk, $detached, $unassigned]);
    setEndpoint($dir, '/backupunits', $units);
    runCollector($dir, true);
    $restored = one($unitQuery, ['uuid' => $units[0]['id'], 'org' => $org]);
    verify((int) $restored->GetKey() === $firstId && $restored->Get('status') === 'production'
        && volumeReferences('CloudBackupUnit', $firstId, 'volumes_list', 'id') === $assigned,
        'Reappearance must reactivate the same unit and preserve its assignments.');
    echo "Backup unit and volume assignment acceptance passed.\n";
}

/** Exercise stable replicas, moves, incomplete pages, conflicting claims and the CI lifecycle. */
function verifyVolumeImport(string $dir, string $vdc, int $cloud): void
{
    $settings = "$dir/conf/params.local.xml";
    $savedConfig = file_get_contents($settings);
    $savedPages = file_get_contents("$dir/pages.json");
    $serverA = '72bf3ff5-0b83-4669-8808-ce73f2f50060';
    $serverB = '11dfc312-8ad5-4e51-9582-1c3e00184c69';
    $disk = ['id' => '38529418-df61-46f8-bb7e-929ca8b69167', 'type' => 'volume',
        'properties' => ['name' => 'Movable data disk', 'type' => 'SSD', 'size' => 48.5]];
    $detached = ['id' => 'b54e4d32-212b-4367-a77b-b32cc0b0517e', 'type' => 'volume',
        'properties' => ['name' => 'Detached data disk', 'size' => 64]];
    $volumes = "/datacenters/$vdc/volumes";
    $servers = "/datacenters/$vdc/servers";
    $attachmentsA = "$servers/$serverA/volumes";
    $attachmentsB = "$servers/$serverB/volumes";
    $interval = 86400;
    try {
        $config = simplexml_load_string($savedConfig);
        $config->ionos_page_size = '1';
        $config->json_placeholders->full_load_interval = (string) $interval;
        $sequence = $config->addChild('collectors_launch_sequence');
        $sequence->addAttribute('type', 'array');
        $osEntries = [];
        $backupEntry = null;
        foreach (simplexml_load_file("$dir/collectors/params.distrib.xml")->collectors_launch_sequence->collector as $definition) {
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
        setPage($dir, $vdc, 'Block volume VDC', true);
        setEndpoint($dir, '/datacenters/'.SECOND_VDC.'/servers', []);
        setEndpoint($dir, '/datacenters/'.SECOND_VDC.'/volumes', []);
        setEndpoint($dir, '/images', []);
        $machines = [vmServer($serverA, 'Block volume VM A'), vmServer($serverB, 'Block volume VM B')];
        setEndpoint($dir, $servers, $machines);
        setEndpoint($dir, $volumes, [$disk, $detached]);
        setEndpoint($dir, $attachmentsA, [$disk]);
        setEndpoint($dir, $attachmentsB, []);
        verifyVolumeReadPlan($dir, $volumes, false);
        $lookup = 'SELECT CloudBlockVolume WHERE cloud_id = :cloud AND provider_resource_id = :uuid';
        $current = one($lookup, ['cloud' => $cloud, 'uuid' => $disk['id']]);
        $spare = one($lookup, ['cloud' => $cloud, 'uuid' => $detached['id']]);
        $currentId = (int) $current->GetKey();
        $spareId = (int) $spare->GetKey();
        $vmA = (int) vmByIdentity($cloud, $serverA)->GetKey();
        $vmB = (int) vmByIdentity($cloud, $serverB)->GetKey();
        $cloudDisks = volumeReferences('Cloud', $cloud, 'cloud_block_volumes_list', 'id');
        verify(in_array($currentId, $cloudDisks, true) && in_array($spareId, $cloudDisks, true)
            && $current->Get('name') === 'Movable data disk' && $current->Get('status') === 'production'
            && (float) $current->Get('capacity_gb') === 48.5 && $current->Get('storage_class') === 'SSD'
            && (float) $spare->Get('capacity_gb') === 64.0 && (string) $spare->Get('storage_class') === ''
            && volumeReferences('CloudBlockVolume', $spareId, 'virtualmachines_list', 'virtualmachine_id') === [],
            'Unexpected VDC inventory or properties for its attached and detached volumes.');
        $reasons = [];
        verify(($current->GetSynchroReplicaFlags('provider_resource_id', $reasons) & OPT_ATT_SLAVE) !== 0,
            'The native volume replica must lock its provider UUID.');
        $oldLink = verifyVolumeAssignment($currentId, $vmA, $vmB);
        foreach (['CloudBlockVolume' => $currentId, VOLUME_LINK => $oldLink] as $class => $id) {
            $replica = one('SELECT SynchroReplica WHERE dest_class = :class AND dest_id = :id', compact('class', 'id'));
            $source = MetaModel::GetObject('SynchroDataSource', $replica->Get('sync_source_id'));
            $raw = $replica->LoadExtendedDataFromTable($source->GetDataTable());
            verify((int) $source->Get('full_load_periodicity') === $interval, "Incorrect expiry period for $class.");
            if ($class === VOLUME_LINK) {
                verify($raw['primary_key'] === $disk['id'].'/'.$serverA && $raw['volume_id'] === $disk['id']
                    && $raw['virtualmachine_id'] === $serverA && $source->Get('delete_policy') === 'delete',
                    'The link source must stage the observed UUIDs and delete expired assignments.');
                foreach (['volume_id', 'virtualmachine_id'] as $field) {
                    $attribute = one('SELECT SynchroAttribute WHERE sync_source_id = :src AND attcode = :field',
                        ['src' => $source->GetKey(), 'field' => $field]);
                    verify($attribute->Get('reconciliation_attcode') === 'provider_resource_id',
                        "Native UUID reconciliation expected for $field.");
                }
            } else {
                verify($raw['primary_key'] === $disk['id'] && $source->Get('delete_policy') === 'update'
                    && $source->Get('delete_policy_update') === 'status:obsolete', 'Unexpected volume CI lifecycle.');
            }
        }

        foreach ($osEntries as $entry) {
            $entry->enable = 'yes';
        }
        $config->asXML($settings);
        $withoutClass = $disk;
        unset($withoutClass['properties']['type'], $withoutClass['properties']['size']);
        setEndpoint($dir, $volumes, [$withoutClass, $detached]);
        verifyVolumeReadPlan($dir, $volumes, true);
        $updated = MetaModel::GetObject('CloudBlockVolume', $currentId);
        verify((string) $updated->Get('storage_class') === '' && (float) $updated->Get('capacity_gb') === 48.5,
            'A missing storage class must become unknown while omitted capacity preserves its last observation.');
        setEndpoint($dir, $volumes, [$disk, $detached]);
        verify(verifyVolumeAssignment($currentId, $vmA, $vmB) === $oldLink
            && (int) one($lookup, ['cloud' => $cloud, 'uuid' => $detached['id']])->GetKey() === $spareId,
            'Repeated collection changed a volume or attachment ID.');

        setEndpoint($dir, $attachmentsA, []);
        setEndpoint($dir, $attachmentsB, [$disk]);
        expireFixtureReplica(VOLUME_LINK, $oldLink, $interval);
        runCollector($dir, true);
        $linkB = verifyVolumeAssignment($currentId, $vmB, $vmA);

        expireFixtureReplica(VOLUME_LINK, $linkB, $interval);
        setEndpoint($dir, $servers, $machines, 200, 403);
        $failure = runCollector($dir, false);
        verify(str_contains($failure, $vdc) && verifyVolumeAssignment($currentId, $vmB, $vmA) === $linkB,
            'A failed server page must preserve links for servers absent from the partial result.');
        setEndpoint($dir, $servers, $machines);
        setEndpoint($dir, $attachmentsA, [$disk, $detached], 200, 403);
        setEndpoint($dir, $attachmentsB, []);
        $failure = runCollector($dir, false);
        verify(str_contains($failure, $serverA) && verifyVolumeAssignment($currentId, $vmB, $vmA) === $linkB,
            'A failed attachment page must report the affected server and preserve its previous assignment.');

        setEndpoint($dir, $attachmentsA, [$disk]);
        setEndpoint($dir, $attachmentsB, [$disk]);
        $failure = runCollector($dir, false);
        verify(str_contains($failure, $disk['id']) && verifyVolumeAssignment($currentId, $vmB, $vmA) === $linkB,
            'A conflicting attachment must report the volume and preserve its previous assignment.');
        setEndpoint($dir, $attachmentsB, []);
        runCollector($dir, true);
        $recovered = verifyVolumeAssignment($currentId, $vmA, $vmB);

        expireFixtureReplica('CloudBlockVolume', $spareId, $interval);
        $machines[1] = vmServer($serverB, 'Block volume VM B', ['cores' => 6]);
        setEndpoint($dir, $servers, $machines);
        setEndpoint($dir, $volumes, [$disk, $detached], 200, 403);
        $failure = runCollector($dir, false);
        verify(str_contains($failure, $vdc) && MetaModel::GetObject('CloudBlockVolume', $spareId)->Get('status') === 'production'
            && verifyVolumeAssignment($currentId, $vmA, $vmB) === $recovered,
            'An incomplete VDC volume inventory must preserve the expired volume and its peer assignment.');
        verify((int) vmByIdentity($cloud, $serverB)->Get('cpu') === 6,
            'A failed VDC volume page must allow independent VM properties to synchronize.');

        setEndpoint($dir, $volumes, [$disk, $detached]);
        setEndpoint($dir, $attachmentsA, []);
        expireFixtureReplica(VOLUME_LINK, $recovered, $interval);
        runCollector($dir, true);
        verify(volumeReferences('CloudBlockVolume', $currentId, 'virtualmachines_list', 'virtualmachine_id') === []
            && MetaModel::GetObject('CloudBlockVolume', $currentId)->Get('status') === 'production',
            'A complete empty attachment inventory must remove the link while retaining its volume.');

        foreach ([$currentId, $spareId] as $id) {
            expireFixtureReplica('CloudBlockVolume', $id, $interval);
        }
        setEndpoint($dir, $volumes, []);
        runCollector($dir, true);
        foreach ([$currentId, $spareId] as $id) {
            verify(MetaModel::GetObject('CloudBlockVolume', $id)->Get('status') === 'obsolete',
                'A complete empty VDC inventory must retire expired block volumes.');
        }
        $config->json_placeholders->full_load_interval = '0';
        $config->asXML($settings);
        setEndpoint($dir, $volumes, [$disk, $detached]);
        setEndpoint($dir, $attachmentsB, [$disk]);
        runCollector($dir, true);
        foreach ([$currentId => $disk, $spareId => $detached] as $id => $row) {
            $restored = one($lookup, ['cloud' => $cloud, 'uuid' => $row['id']]);
            verify((int) $restored->GetKey() === $id && $restored->Get('status') === 'production',
                'A returning UUID must reactivate the same volume CI.');
        }
        $immediate = verifyVolumeAssignment($currentId, $vmB, $vmA);
        setEndpoint($dir, $attachmentsB, []);
        runCollector($dir, true);
        verify(MetaModel::GetObject(VOLUME_LINK, $immediate, false) === null
            && MetaModel::GetObject('CloudBlockVolume', $currentId)->Get('status') === 'production',
            'At zero interval the next complete empty assignment must remove its native link immediately.');
        echo "Block volume and VM attachment acceptance passed.\n";
        verify($backupEntry !== null, 'The launch sequence must contain the backup unit source.');
        $backupEntry->enable = 'yes';
        $config->json_placeholders->full_load_interval = (string) $interval;
        $config->asXML($settings);
        verifyBackupUnitImport($dir, $volumes, $disk, $detached, $cloud, $interval);
    } finally {
        file_put_contents($settings, $savedConfig);
        file_put_contents("$dir/pages.json", $savedPages);
        if (is_file("$dir/volume-requests")) {
            unlink("$dir/volume-requests");
        }
    }
}
