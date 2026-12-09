<?php

/**
 * Check native IPv6 block and VDC link identity in the installed TeemIP profile.
 *
 * @copyright   Copyright (C) 2026 Björn Rudner
 * @license     https://www.gnu.org/licenses/gpl-3.0.en.html
 */

declare(strict_types=1);

namespace BR\IonosCloud\Collector\Tests;

use DBObjectSearch;
use DBObjectSet;
use MetaModel;

/** Return link IDs indexed by TeemIP object ID to check the list without relying on display order. */
function ipLinks(int $cloudId): array
{
    $set = new DBObjectSet(DBObjectSearch::FromOQL('SELECT lnkCloudToIPObject WHERE cloud_id = :cloud'), [], ['cloud' => $cloudId]);
    $links = [];
    while ($link = $set->Fetch()) {
        $key = (int) $link->Get('ipobject_id');
        verify(!isset($links[$key]), 'Duplicate TeemIP link.');
        $links[$key] = (int) $link->GetKey();
    }
    ksort($links);
    return $links;
}

/** Check link ownership recorded by the native iTop synchronization engine. */
function verifyAllocationReplica(int $linkId, bool $created, string $sourceName, string $key): void
{
    $replica = one('SELECT SynchroReplica WHERE dest_class = :class AND dest_id = :id', [
        'class' => 'lnkCloudToIPObject', 'id' => $linkId,
    ]);
    $source = MetaModel::GetObject('SynchroDataSource', $replica->Get('sync_source_id'));
    $row = $replica->LoadExtendedDataFromTable($source->GetDataTable());
    verify($source->Get('name') === $sourceName && $source->Get('scope_class') === 'lnkCloudToIPObject'
        && $row['primary_key'] === $key && $replica->Get('status') === 'synchronized'
        && (bool) $replica->Get('status_dest_creator') === $created,
        'Unexpected native VDC allocation link ownership or replica status.');
}

/** Create a manual link whose identity must survive subsequent synchronizations. */
function manualIpLink(int $cloudId, int $objectId): int
{
    $link = MetaModel::NewObject('lnkCloudToIPObject');
    $link->Set('cloud_id', $cloudId);
    $link->Set('ipobject_id', $objectId);
    $link->DBInsert();
    return (int) $link->GetKey();
}

/** Verify the first import and keep IDs of both native and operator-owned links for replay and expiry checks. */
function prepareAllocationFixture(\DBObject $cloud, \DBObject $foreignCloud, \DBObject $source): array
{
    $uuid = $cloud->Get('provider_resource_id');
    $id = (int) $cloud->GetKey();
    $firstBlock = one('SELECT IPv6Block WHERE org_id = :org AND firstip_text = :first AND lastip_text = :last', [
        'org' => $cloud->Get('org_id'), 'first' => '2001:0db8:abcd:1200:0000:0000:0000:0000',
        'last' => '2001:0db8:abcd:12ff:ffff:ffff:ffff:ffff',
    ]);
    $blockId = (int) $firstBlock->GetKey();
    $blockReplica = one("SELECT SynchroReplica WHERE dest_class = 'IPv6Block' AND dest_id = :id", ['id' => $blockId]);
    verify($blockReplica->Get('status') === 'synchronized' && (bool) $blockReplica->Get('status_dest_creator'),
        'The native IPv6 block source must create the reported /56 in the empty customer address space.');
    $initial = ipLinks((int) $id);
    verify(array_keys($initial) === [$blockId], 'The first import must link the newly synchronized block.');
    $allocationSourceName = 'IONOS VDC IPv6 - org '.$cloud->Get('org_id').' - provider '.$cloud->Get('provider_id').' - VDC '.$uuid;
    verifyAllocationReplica($initial[$blockId], true, $allocationSourceName, "$uuid/$blockId");
    $defaultPeriod = 604800;
    $allocationScope = ['name' => $allocationSourceName];
    verify((int) one('SELECT SynchroDataSource WHERE name = :name', $allocationScope)->Get('full_load_periodicity') === $defaultPeriod
        && (int) $source->Get('full_load_periodicity') === $defaultPeriod,
        'VDC and allocation sources must both use the default seven-day interval.');
    $foreignLinkId = manualIpLink((int) $foreignCloud->GetKey(), $blockId);
    $manual4 = MetaModel::NewObject('IPv4Block');
    $manual4->Set('name', 'Manual IPv4 block');
    $manual4->Set('org_id', $cloud->Get('org_id'));
    $manual4->Set('firstip', '192.0.2.0');
    $manual4->Set('lastip', '192.0.2.255');
    $manual4->DBInsert();
    $manual6 = MetaModel::NewObject('IPv6Block');
    $manual6->Set('name', 'Manual IPv6 block');
    $manual6->Set('org_id', $cloud->Get('org_id'));
    $manual6->Set('firstip', '2001:db8:abcd:3400::');
    $manual6->Set('lastip', '2001:db8:abcd:34ff:ffff:ffff:ffff:ffff');
    $manual6->DBInsert();
    $manual = [
        (int) $manual4->GetKey() => manualIpLink((int) $id, (int) $manual4->GetKey()),
        (int) $manual6->GetKey() => manualIpLink((int) $id, (int) $manual6->GetKey()),
    ];
    ksort($manual);
    $combined = $manual + $initial;
    ksort($combined);
    return [
        'importedBlock' => $blockId, 'initialLinks' => $combined, 'manualLinks' => $manual,
        'manualIpv6Block' => (int) $manual6->GetKey(), 'foreignLink' => $foreignLinkId,
    ];
}

/** Exercise replacement, withdrawal, reappearance and independent manual links across complete and partial inventories. */
function verifyAllocationLifecycle(string $directory, \DBObject $cloud, \DBObject $otherCloud, \DBObject $foreignCloud,
    \DBObject $source, array $fixture): void
{
    $id = (int) $cloud->GetKey();
    $uuid = $cloud->Get('provider_resource_id');
    $lookup = 'SELECT Cloud WHERE provider_id = :provider AND provider_resource_id = :uuid';
    $allocationSourceName = 'IONOS VDC IPv6 - org '.$cloud->Get('org_id').' - provider '.$cloud->Get('provider_id').' - VDC '.$uuid;
    $allocationScope = ['name' => $allocationSourceName];
    $sourceLookup = 'SELECT SynchroDataSource WHERE name = :name';
    $configPath = "$directory/conf/params.local.xml";
    $settings = file_get_contents($configPath);
    $blockId = $fixture['importedBlock'];
    $combined = $fixture['initialLinks'];
    $manual = $fixture['manualLinks'];

    // The block and link sources reject the prefix; the independent Cloud source can still apply the rename.
    setPage($directory, $uuid, 'Renamed VDC with invalid allocation', true, 200, '2001:db8:dead:ab01::/56');
    $failure = runCollector($directory, false);
    verify(str_contains($failure, 'The IPv6 /56 prefix contains host bits.'),
        'Expected the allocation source to report the misaligned prefix.');
    verify(ipLinks($id) === $combined, 'A misaligned IPv6 allocation must preserve all existing link IDs.');
    $renamed = one($lookup, ['uuid' => $uuid, 'provider' => $cloud->Get('provider_id')]);
    verify((int) $renamed->GetKey() === $id && $renamed->Get('name') === 'Renamed VDC with invalid allocation',
        'The independent Cloud source must rename the same VDC despite the invalid IPv6 allocation.');
    $pages = (array) json_decode(file_get_contents("$directory/pages.json"), flags: JSON_THROW_ON_ERROR);
    setEndpoint($directory, '/datacenters', [$pages['/datacenters']->items[1]]);
    runCollector($directory, true);
    verify(ipLinks((int) $id) === $combined, 'An absent VDC must retain all of its allocations.');

    $replacement = MetaModel::NewObject('IPv6Block');
    $replacement->Set('name', 'Replacement IPv6 block');
    $replacement->Set('org_id', $cloud->Get('org_id'));
    $replacement->Set('firstip', '2001:db8:abcd:5600::');
    $replacement->Set('lastip', '2001:db8:abcd:56ff:ffff:ffff:ffff:ffff');
    $replacement->DBInsert();
    setPage($directory, $uuid, 'VDC with replacement allocation', true, 200, '2001:db8:abcd:5600::/56',
        otherCidr: '2001:db8:abcd:1200::/56');
    runCollector($directory, true);
    $replaced = ipLinks((int) $id);
    $replacementId = (int) $replacement->GetKey();
    $adopted = one("SELECT SynchroReplica WHERE dest_class = 'IPv6Block' AND dest_id = :id", ['id' => $replacementId]);
    verify($adopted->Get('status') === 'synchronized' && !(bool) $adopted->Get('status_dest_creator'),
        'The native block source must reconcile the pre-existing replacement block.');
    verify(isset($replaced[$replacementId]) && array_diff_key($replaced, [$replacementId => true]) === $combined,
        'A new allocation must appear immediately while the previous allocation and manual links remain.');
    verifyAllocationReplica($replaced[$replacementId], true, $allocationSourceName, "$uuid/$replacementId");
    $otherLinks = ipLinks((int) $otherCloud->GetKey());
    verify(array_keys($otherLinks) === [$blockId], 'Both observed VDCs must receive their own reported allocation.');
    // The old allocation is older than two days but remains valid under the seven-day default.
    $overridePeriod = 172800;
    expireFixtureReplica('lnkCloudToIPObject', $combined[$blockId], $overridePeriod);
    runCollector($directory, true);
    verify(ipLinks((int) $id) === $replaced, 'The old allocation must survive within the default interval.');
    $overrideConfig = simplexml_load_file($configPath);
    $overrideConfig->json_placeholders->full_load_interval = (string) $overridePeriod;
    $overrideConfig->asXML($configPath);
    try {
        runCollector($directory, true);
        verify((int) one($sourceLookup, $allocationScope)->Get('full_load_periodicity') === $overridePeriod
            && (int) one($sourceLookup, ['name' => $source->Get('name')])->Get('full_load_periodicity') === $overridePeriod,
            'Both sources must apply the configured full-load interval.');
        $afterExpiry = $replaced;
        unset($afterExpiry[$blockId]);
        verify(ipLinks((int) $id) === $afterExpiry, 'The shorter interval must retire only the expired imported link.');
    } finally {
        file_put_contents($configPath, $settings);
    }
    setPage($directory, $uuid, 'VDC without allocation', true, 200, null, otherCidr: '2001:db8:abcd:1200::/56');
    runCollector($directory, true);
    $cleared = one($lookup, ['uuid' => $uuid, 'provider' => $cloud->Get('provider_id')]);
    verify(ipLinks((int) $otherCloud->GetKey()) === $otherLinks, 'Clearing one VDC must preserve the link of the other VDC.');
    verify(ipLinks((int) $id) === $afterExpiry && $cleared->Get('name') === 'VDC without allocation',
        'An explicitly empty allocation list must retain recently seen links until expiry.');
    expireFixtureReplica('lnkCloudToIPObject', $replaced[$replacementId], 604800);
    runCollector($directory, true);
    verify(ipLinks((int) $id) === $manual && ipLinks((int) $otherCloud->GetKey()) === $otherLinks,
        'An empty snapshot must remove only expired imported links in its own VDC.');
    setPage($directory, $uuid, 'VDC with allocation', true);
    runCollector($directory, true);
    $recurring = ipLinks((int) $id);
    verify(isset($recurring[$blockId]), 'A recurring allocation must recreate its link.');
    setPage($directory, $uuid, 'VDC matching manual allocation', true, 200, '2001:db8:abcd:3400::/56');
    runCollector($directory, true);
    verify(ipLinks((int) $id) === $recurring, 'Matching a manual link must retain the previous imported link within the interval.');
    $manualBlockId = $fixture['manualIpv6Block'];
    verifyAllocationReplica($manual[$manualBlockId], false, $allocationSourceName, "$uuid/$manualBlockId");
    expireFixtureReplica('lnkCloudToIPObject', $recurring[$blockId], 604800);
    expireFixtureReplica('lnkCloudToIPObject', $manual[$manualBlockId], 604800);
    setPage($directory, $uuid, 'VDC after manual match', true, 200, null);
    runCollector($directory, true);
    verify(ipLinks((int) $id) === $manual, 'A matching manual link must never become importer-owned.');
    $overrideConfig->json_placeholders->full_load_interval = '0';
    $overrideConfig->asXML($configPath);
    try {
        setPage($directory, $uuid, 'VDC with immediate allocation', true);
        runCollector($directory, true);
        verify(isset(ipLinks((int) $id)[$blockId]), 'An interval of zero must still import the allocation.');
        setPage($directory, $uuid, 'VDC with immediate withdrawal', true, 200, null);
        runCollector($directory, true);
        verify((int) one($sourceLookup, $allocationScope)->Get('full_load_periodicity') === 0
            && ipLinks((int) $id) === $manual,
            'An interval of zero must withdraw the reported link immediately and preserve manual links.');
    } finally {
        file_put_contents($configPath, $settings);
    }
    verify(one('SELECT IPv6Block WHERE id = :id', ['id' => $replacementId])->Get('name') === 'Replacement IPv6 block',
        'A withdrawn allocation must retain the pre-existing IPv6 block with its manual name.');
    verify(ipLinks((int) $foreignCloud->GetKey()) === [$blockId => $fixture['foreignLink']],
        'A Cloud with the same provider resource ID under a different provider must retain its original link.');
}
