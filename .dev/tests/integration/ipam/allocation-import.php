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

/**
 * Return link IDs indexed by TeemIP object ID to check the list without relying on display order.
 *
 * @return array<array-key,mixed>
 * @throws \OQLException If iTop cannot parse the fixture query.
 * @throws \RuntimeException If a fixture check fails.
 */
function IpLinks(int $iCloudId): array
{
    $set = new DBObjectSet(
        DBObjectSearch::FromOQL('SELECT lnkCloudToIPObject WHERE cloud_id = :cloud'),
        [],
        ['cloud' => $iCloudId]
    );
    $links = [];
    while ($link = $set->Fetch()) {
        $key = (int) $link->Get('ipobject_id');
        Verify(!isset($links[$key]), 'Duplicate TeemIP link.');
        $links[$key] = (int) $link->GetKey();
    }
    ksort($links);
    return $links;
}

/**
 * Check link ownership recorded by the native iTop synchronization engine.
 *
 * @throws \OQLException If iTop cannot parse the fixture query.
 * @throws \RuntimeException If a fixture check fails.
 */
function VerifyAllocationReplica(int $iLinkId, bool $bCreated, string $sSourceName, string $sKey): void
{
    $replica = One('SELECT SynchroReplica WHERE dest_class = :class AND dest_id = :id', [
        'class' => 'lnkCloudToIPObject', 'id' => $iLinkId,
    ]);
    $source = MetaModel::GetObject('SynchroDataSource', $replica->Get('sync_source_id'));
    $row = ReplicaData($replica, $source->GetDataTable());
    Verify(
        $source->Get('name') === $sSourceName && $source->Get('scope_class') === 'lnkCloudToIPObject'
        && $row['primary_key'] === $sKey && $replica->Get('status') === 'synchronized'
        && (bool) $replica->Get('status_dest_creator') === $bCreated,
        'Unexpected native VDC allocation link ownership or replica status.'
    );
}

/** Create a manual link whose identity must survive subsequent synchronizations. */
function ManualIpLink(int $iCloudId, int $iObjectId): int
{
    $link = MetaModel::NewObject('lnkCloudToIPObject');
    $link->Set('cloud_id', $iCloudId);
    $link->Set('ipobject_id', $iObjectId);
    $link->DBInsert();
    return (int) $link->GetKey();
}

/**
 * Verify the first import and keep IDs of both native and operator-owned links for replay and expiry checks.
 *
 * @return array{importedBlock:int,initialLinks:array<mixed>,manualLinks:array<mixed>,
 *     manualIpv6Block:int,foreignLink:int}
 * @throws \OQLException If iTop cannot parse the fixture query.
 * @throws \RuntimeException If a fixture check fails.
 */
function PrepareAllocationFixture(\DBObject $cloud, \DBObject $foreignCloud, \DBObject $source): array
{
    $uuid = $cloud->Get('provider_resource_id');
    $id = (int) $cloud->GetKey();
    $firstBlock = One('SELECT IPv6Block WHERE org_id = :org AND firstip_text = :first AND lastip_text = :last', [
        'org' => $cloud->Get('org_id'), 'first' => '2001:0db8:abcd:1200:0000:0000:0000:0000',
        'last' => '2001:0db8:abcd:12ff:ffff:ffff:ffff:ffff',
    ]);
    $blockId = (int) $firstBlock->GetKey();
    $blockReplica = One("SELECT SynchroReplica WHERE dest_class = 'IPv6Block' AND dest_id = :id", ['id' => $blockId]);
    Verify(
        $blockReplica->Get('status') === 'synchronized' && (bool) $blockReplica->Get('status_dest_creator'),
        'The native IPv6 block source must create the reported /56 in the empty customer address space.'
    );
    $initial = IpLinks((int) $id);
    Verify(array_keys($initial) === [$blockId], 'The first import must link the newly synchronized block.');
    $allocationSourceName = 'IONOS VDC IPv6 - org '.$cloud->Get('org_id')
        .' - provider '.$cloud->Get('provider_id').' - VDC '.$uuid;
    VerifyAllocationReplica($initial[$blockId], true, $allocationSourceName, "$uuid/$blockId");
    $defaultPeriod = 604800;
    $allocationScope = ['name' => $allocationSourceName];
    Verify(
        (int) One('SELECT SynchroDataSource WHERE name = :name', $allocationScope)->Get(
            'full_load_periodicity'
        ) === $defaultPeriod
        && (int) $source->Get('full_load_periodicity') === $defaultPeriod,
        'VDC and allocation sources must both use the default seven-day interval.'
    );
    $foreignLinkId = ManualIpLink((int) $foreignCloud->GetKey(), $blockId);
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
        (int) $manual4->GetKey() => ManualIpLink((int) $id, (int) $manual4->GetKey()),
        (int) $manual6->GetKey() => ManualIpLink((int) $id, (int) $manual6->GetKey()),
    ];
    ksort($manual);
    $combined = $manual + $initial;
    ksort($combined);
    return [
        'importedBlock' => $blockId, 'initialLinks' => $combined, 'manualLinks' => $manual,
        'manualIpv6Block' => (int) $manual6->GetKey(), 'foreignLink' => $foreignLinkId,
    ];
}

/**
 * Exercise replacement, withdrawal, reappearance and independent manual links across complete and partial inventories.
 *
 * @param array{importedBlock:int,initialLinks:array<mixed>,manualLinks:array<mixed>,
 *     manualIpv6Block:int,foreignLink:int} $aFixture
 * @throws \JsonException If JSON processing fails.
 * @throws \OQLException If iTop cannot parse the fixture query.
 * @throws \RuntimeException If a fixture check fails.
 */
function VerifyAllocationLifecycle(
    string $sDirectory,
    \DBObject $cloud,
    \DBObject $otherCloud,
    \DBObject $foreignCloud,
    \DBObject $source,
    array $aFixture
): void {
    $id = (int) $cloud->GetKey();
    $uuid = $cloud->Get('provider_resource_id');
    $lookup = 'SELECT Cloud WHERE provider_id = :provider AND provider_resource_id = :uuid';
    $allocationSourceName = 'IONOS VDC IPv6 - org '.$cloud->Get('org_id')
        .' - provider '.$cloud->Get('provider_id').' - VDC '.$uuid;
    $allocationScope = ['name' => $allocationSourceName];
    $sourceLookup = 'SELECT SynchroDataSource WHERE name = :name';
    $configPath = "$sDirectory/conf/params.local.xml";
    $settings = file_get_contents($configPath);
    $blockId = $aFixture['importedBlock'];
    $combined = $aFixture['initialLinks'];
    $manual = $aFixture['manualLinks'];

    // The block and link sources reject the prefix; the independent Cloud source can still apply the rename.
    SetPage($sDirectory, $uuid, 'Renamed VDC with invalid allocation', true, 200, '2001:db8:dead:ab01::/56');
    $failure = RunCollector($sDirectory, false);
    Verify(
        str_contains($failure, 'The IPv6 /56 prefix contains host bits.'),
        'Expected the allocation source to report the misaligned prefix.'
    );
    Verify(IpLinks($id) === $combined, 'A misaligned IPv6 allocation must preserve all existing link IDs.');
    $renamed = One($lookup, ['uuid' => $uuid, 'provider' => $cloud->Get('provider_id')]);
    Verify(
        (int) $renamed->GetKey() === $id && $renamed->Get('name') === 'Renamed VDC with invalid allocation',
        'The independent Cloud source must rename the same VDC despite the invalid IPv6 allocation.'
    );
    $pages = (array) json_decode(
        file_get_contents("$sDirectory/pages.json") ?: throw new \RuntimeException('Missing JSON input.'),
        flags: JSON_THROW_ON_ERROR
    );
    SetEndpoint($sDirectory, '/datacenters', [$pages['/datacenters']->items[1]]);
    RunCollector($sDirectory, true);
    Verify(IpLinks((int) $id) === $combined, 'An absent VDC must retain all of its allocations.');

    $replacement = MetaModel::NewObject('IPv6Block');
    $replacement->Set('name', 'Replacement IPv6 block');
    $replacement->Set('org_id', $cloud->Get('org_id'));
    $replacement->Set('firstip', '2001:db8:abcd:5600::');
    $replacement->Set('lastip', '2001:db8:abcd:56ff:ffff:ffff:ffff:ffff');
    $replacement->DBInsert();
    SetPage(
        $sDirectory,
        $uuid,
        'VDC with replacement allocation',
        true,
        200,
        '2001:db8:abcd:5600::/56',
        otherCidr: '2001:db8:abcd:1200::/56'
    );
    RunCollector($sDirectory, true);
    $replaced = IpLinks((int) $id);
    $replacementId = (int) $replacement->GetKey();
    $adopted = One("SELECT SynchroReplica WHERE dest_class = 'IPv6Block' AND dest_id = :id", ['id' => $replacementId]);
    Verify(
        $adopted->Get('status') === 'synchronized' && !(bool) $adopted->Get('status_dest_creator'),
        'The native block source must reconcile the pre-existing replacement block.'
    );
    Verify(
        isset($replaced[$replacementId]) && array_diff_key($replaced, [$replacementId => true]) === $combined,
        'A new allocation must appear immediately while the previous allocation and manual links remain.'
    );
    VerifyAllocationReplica($replaced[$replacementId], true, $allocationSourceName, "$uuid/$replacementId");
    $otherLinks = IpLinks((int) $otherCloud->GetKey());
    Verify(array_keys($otherLinks) === [$blockId], 'Both observed VDCs must receive their own reported allocation.');
    // The old allocation is older than two days but remains valid under the seven-day default.
    $overridePeriod = 172800;
    ExpireFixtureReplica('lnkCloudToIPObject', $combined[$blockId], $overridePeriod);
    RunCollector($sDirectory, true);
    Verify(IpLinks((int) $id) === $replaced, 'The old allocation must survive within the default interval.');
    $overrideConfig = FixtureXml(file_get_contents($configPath));
    $overrideConfig->json_placeholders->full_load_interval = (string) $overridePeriod;
    $overrideConfig->asXML($configPath);
    try {
        RunCollector($sDirectory, true);
        Verify(
            (int) One($sourceLookup, $allocationScope)->Get('full_load_periodicity') === $overridePeriod
            && (int) One($sourceLookup, ['name' => $source->Get('name')])->Get(
                'full_load_periodicity'
            ) === $overridePeriod,
            'Both sources must apply the configured full-load interval.'
        );
        $afterExpiry = $replaced;
        unset($afterExpiry[$blockId]);
        Verify(IpLinks((int) $id) === $afterExpiry, 'The shorter interval must retire only the expired imported link.');
    } finally {
        file_put_contents($configPath, $settings);
    }
    SetPage($sDirectory, $uuid, 'VDC without allocation', true, 200, null, otherCidr: '2001:db8:abcd:1200::/56');
    RunCollector($sDirectory, true);
    $cleared = One($lookup, ['uuid' => $uuid, 'provider' => $cloud->Get('provider_id')]);
    Verify(
        IpLinks((int) $otherCloud->GetKey()) === $otherLinks,
        'Clearing one VDC must preserve the link of the other VDC.'
    );
    Verify(
        IpLinks((int) $id) === $afterExpiry && $cleared->Get('name') === 'VDC without allocation',
        'An explicitly empty allocation list must retain recently seen links until expiry.'
    );
    ExpireFixtureReplica('lnkCloudToIPObject', $replaced[$replacementId], 604800);
    RunCollector($sDirectory, true);
    Verify(
        IpLinks((int) $id) === $manual && IpLinks((int) $otherCloud->GetKey()) === $otherLinks,
        'An empty snapshot must remove only expired imported links in its own VDC.'
    );
    SetPage($sDirectory, $uuid, 'VDC with allocation', true);
    RunCollector($sDirectory, true);
    $recurring = IpLinks((int) $id);
    Verify(isset($recurring[$blockId]), 'A recurring allocation must recreate its link.');
    SetPage($sDirectory, $uuid, 'VDC matching manual allocation', true, 200, '2001:db8:abcd:3400::/56');
    RunCollector($sDirectory, true);
    Verify(
        IpLinks((int) $id) === $recurring,
        'Matching a manual link must retain the previous imported link within the interval.'
    );
    $manualBlockId = $aFixture['manualIpv6Block'];
    VerifyAllocationReplica($manual[$manualBlockId], false, $allocationSourceName, "$uuid/$manualBlockId");
    ExpireFixtureReplica('lnkCloudToIPObject', $recurring[$blockId], 604800);
    ExpireFixtureReplica('lnkCloudToIPObject', $manual[$manualBlockId], 604800);
    SetPage($sDirectory, $uuid, 'VDC after manual match', true, 200, null);
    RunCollector($sDirectory, true);
    Verify(IpLinks((int) $id) === $manual, 'A matching manual link must never become importer-owned.');
    $overrideConfig->json_placeholders->full_load_interval = '0';
    $overrideConfig->asXML($configPath);
    try {
        SetPage($sDirectory, $uuid, 'VDC with immediate allocation', true);
        RunCollector($sDirectory, true);
        Verify(isset(IpLinks((int) $id)[$blockId]), 'An interval of zero must still import the allocation.');
        SetPage($sDirectory, $uuid, 'VDC with immediate withdrawal', true, 200, null);
        RunCollector($sDirectory, true);
        Verify(
            (int) One($sourceLookup, $allocationScope)->Get('full_load_periodicity') === 0
            && IpLinks((int) $id) === $manual,
            'An interval of zero must withdraw the reported link immediately and preserve manual links.'
        );
    } finally {
        file_put_contents($configPath, $settings);
    }
    Verify(
        One('SELECT IPv6Block WHERE id = :id', ['id' => $replacementId])->Get('name') === 'Replacement IPv6 block',
        'A withdrawn allocation must retain the pre-existing IPv6 block with its manual name.'
    );
    Verify(
        IpLinks((int) $foreignCloud->GetKey()) === [$blockId => $aFixture['foreignLink']],
        'A Cloud with the same provider resource ID under a different provider must retain its original link.'
    );
}
