<?php
/** Verify block volumes and their native VM assignments in an isolated iTop installation. */
declare(strict_types=1);

namespace BR\IonosCloud\Collector\Tests;

use MetaModel;

require_once __DIR__.'/vm-import.php';

const VOLUME_LINK = 'lnkCloudBlockVolumeToVirtualMachine';

/** Age a replica on the disposable target relative to the database clock. */
function expireVolumeReplica(string $class, int $id, int $interval): void
{
    $replica = one('SELECT SynchroReplica WHERE dest_class = :class AND dest_id = :id', compact('class', 'id'));
    $cutoff = \SynchroExecution::GetDataBaseCurrentDateTime();
    $cutoff->modify('-'.($interval + 120).' seconds');
    $replica->Set('status_last_seen', $cutoff->format('Y-m-d H:i:s'));
    $replica->DBUpdate();
}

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
        foreach (simplexml_load_file("$dir/collectors/params.distrib.xml")->collectors_launch_sequence->collector as $definition) {
            $name = (string) $definition->name;
            $entry = $sequence->addChild('collector');
            $entry->addChild('name', $name);
            $entry->addChild('rank', (string) $definition->rank);
            $entry->addChild('enable', in_array($name, ['BRIonosVdcCollector', 'BRIonosVmCollector',
                'BRIonosBlockVolumeCollector', 'BRIonosVolumeAttachmentCollector'], true) ? 'yes' : 'no');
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
        expireVolumeReplica(VOLUME_LINK, $oldLink, $interval);
        runCollector($dir, true);
        $linkB = verifyVolumeAssignment($currentId, $vmB, $vmA);

        expireVolumeReplica(VOLUME_LINK, $linkB, $interval);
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

        expireVolumeReplica('CloudBlockVolume', $spareId, $interval);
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
        expireVolumeReplica(VOLUME_LINK, $recovered, $interval);
        runCollector($dir, true);
        verify(volumeReferences('CloudBlockVolume', $currentId, 'virtualmachines_list', 'virtualmachine_id') === []
            && MetaModel::GetObject('CloudBlockVolume', $currentId)->Get('status') === 'production',
            'A complete empty attachment inventory must remove the link while retaining its volume.');

        foreach ([$currentId, $spareId] as $id) {
            expireVolumeReplica('CloudBlockVolume', $id, $interval);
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
    } finally {
        file_put_contents($settings, $savedConfig);
        file_put_contents("$dir/pages.json", $savedPages);
        if (is_file("$dir/volume-requests")) {
            unlink("$dir/volume-requests");
        }
    }
}
