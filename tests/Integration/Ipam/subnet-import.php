<?php

/**
 * Exercise native LAN IPv4 subnet synchronization against the disposable iTop installation.
 *
 * @copyright   Copyright (C) 2026 Björn Rudner
 * @license     https://www.gnu.org/licenses/gpl-3.0.en.html
 */

declare(strict_types=1);

namespace BR\IonosCloud\Collector\Tests;

use DBObjectSearch;
use DBObjectSet;
use MetaModel;

/** Return the fixture subnets keyed by network address and reject duplicate records. */
function subnetInventory(int $org): array
{
    $records = new DBObjectSet(DBObjectSearch::FromOQL('SELECT IPv4Subnet WHERE org_id = :org'), [], ['org' => $org]);
    $subnets = [];
    while ($subnet = $records->Fetch()) {
        $ip = (string) $subnet->Get('ip');
        verify(!isset($subnets[$ip]), "Duplicate fixture subnet at $ip.");
        $subnets[$ip] = [(int) $subnet->GetKey(), (int) $subnet->Get('block_id'), $subnet->Get('mask')];
    }
    ksort($subnets);
    return $subnets;
}

/** Read a native linked set and index the link IDs by their opposite endpoint. */
function subnetMemberships(string $class, int $id): array
{
    $lan = $class === 'CloudLan';
    $links = MetaModel::GetObject($class, $id)->Get($lan ? 'ip_subnets_list' : 'cloud_lans_list');
    $members = [];
    while ($link = $links->Fetch()) {
        $other = (int) $link->Get($lan ? 'ipsubnet_id' : 'cloudlan_id');
        verify(!isset($members[$other]), "Duplicate subnet membership on $class $id.");
        $members[$other] = (int) $link->GetKey();
    }
    ksort($members);
    return $members;
}

/** Synchronize LANs with zero, one and several linked blocks. Keep the collector configuration constant. */
function verifySubnetImport(string $directory, string $vdc, int $org, bool $bridge): void
{
    $config = "$directory/conf/params.local.xml";
    $savedConfig = file_get_contents($config);
    $savedPages = file_get_contents("$directory/pages.json");
    $router = "$directory/nic-target-state.json";
    $path = "/datacenters/$vdc/lans";
    $lan = static function (string $id, ?string $cidr): array {
        return ['id' => $id, 'type' => 'lan', 'properties' => [
            'name' => "Subnet fixture LAN $id", 'public' => $cidr === null, 'ipv4CidrBlock' => $cidr,
        ]];
    };
    $lans = [$lan('81', '10.82.0.0/24'), $lan('82', '10.82.4.0/23'), $lan('83', null)];
    try {
        $settings = simplexml_load_string($savedConfig);
        unset($settings->collectors_launch_sequence);
        enableFixtureSources($settings, $directory, [
            'BRIonosVdcCollector', 'BRIonosPrivateCrossConnectCollector', 'BRIonosLanCollector', 'BRIonosLanIpv4SubnetCollector',
            'BRIonosLanIpv4SubnetLinkCollector', 'BRIonosLanIpv6SubnetLinkCollector',
            'BRIonosNatIpv4Collector', 'BRIonosReservedIpv4StatusCollector',
        ]);
        if ($bridge) {
            $ipOrg = createFixtureObject('Organization', ['name' => 'LAN subnet fixture address owner']);
            $settings->ionos_ip_org_id = (string) $ipOrg;
        }
        $settings->asXML($config);
        $configDigest = hash_file('sha256', $config);
        setPage($directory, $vdc, 'Subnet fixture VDC', true, otherLocation: 'de/txl');
        setEndpoint($directory, '/pccs', []);
        runCollector($directory, true);
        $cloudId = static fn (string $uuid): int => (int) one(
            'SELECT Cloud WHERE org_id = :org AND provider_resource_id = :uuid AND provider_id = :provider',
            ['org' => $org, 'uuid' => $uuid, 'provider' => (int) $settings->ionos_provider_id]
        )->GetKey();
        $cloud = $cloudId($vdc);
        $lanId = static fn (string $id): int => (int) one(
            'SELECT CloudLan WHERE cloud_id = :cloud AND provider_resource_id = :id', ['cloud' => $cloud, 'id' => $id]
        )->GetKey();
        setEndpoint($directory, $path, $lans);
        if (!$bridge) {
            runCollector($directory, true);
            foreach (['81', '82', '83'] as $id) {
                verify($lanId($id) > 0, 'Bare must import LANs independently of IPv4 subnet placement.');
            }
            $sources = new DBObjectSet(DBObjectSearch::FromOQL("SELECT SynchroDataSource WHERE scope_class IN ('IPv4Subnet', 'lnkCloudLanToIPSubnet')"));
            verify($sources->Count() === 0 && !MetaModel::IsValidClass('lnkCloudLanToIPSubnet')
                && !MetaModel::IsValidAttCode('CloudLan', 'ip_subnets_list'), 'Bare must import LANs without TeemIP subnet classes or sources.');
            echo "Bare LAN import skipped TeemIP subnet synchronization.\n";
            return;
        }

        $first = createFixtureBlock($ipOrg, '10.82.0.0', '10.82.3.255', 'First LAN allocation');
        $second = createFixtureBlock($ipOrg, '10.82.4.0', '10.82.7.255', 'Second LAN allocation');
        $partial = createFixtureBlock($ipOrg, '10.82.4.0', '10.82.4.255', 'Partial LAN allocation', $second);
        manualIpLink($cloud, $first);
        manualIpLink($cloud, $partial);
        $otherCloud = $cloudId(SECOND_VDC);
        manualIpLink($otherCloud, $second);
        manualIpLink($otherCloud, $first);
        $pccId = 'c88e06e4-8c3e-4541-abc2-4f829380a388';
        $pcc = ['id' => $pccId, 'type' => 'pcc', 'properties' => ['name' => 'Shared subnet fabric', 'peers' => [
            ['datacenterId' => $vdc, 'lanId' => 81], ['datacenterId' => SECOND_VDC, 'lanId' => 81],
        ]]];
        $lans[0]['properties']['pcc'] = $pccId;
        $otherFixtureLan = $lan('81', '10.82.0.0/24');
        $otherFixtureLan['properties']['pcc'] = $pccId;
        setEndpoint($directory, '/pccs', [$pcc]);
        setEndpoint($directory, '/datacenters/'.SECOND_VDC.'/lans', [$otherFixtureLan]);
        $v6Block = createFixtureObject('IPv6Block', ['org_id' => $ipOrg, 'name' => 'Subnet fixture IPv6 allocation',
            'firstip' => '2001:db8:abcd:1280::', 'lastip' => '2001:db8:abcd:128f:ffff:ffff:ffff:ffff']);
        $v6Subnet = createFixtureObject('IPv6Subnet', ['org_id' => $ipOrg, 'block_id' => $v6Block, 'name' => 'Existing LAN IPv6 subnet',
            'ip' => '2001:db8:abcd:1281::', 'mask' => 64]);
        manualIpLink($cloud, $v6Block);
        $lans[0]['properties']['ipv6CidrBlock'] = '2001:db8:abcd:1281::/64';
        setEndpoint($directory, $path, $lans);
        setEndpoint($directory, '/ipblocks', [['id' => '3bb5c278-ec0a-42ba-b31d-c889e9f876de', 'type' => 'ipblock',
            'properties' => ['name' => 'Independent IPv4 address', 'location' => 'de/txl', 'size' => 1,
                'ips' => ['192.0.2.77'], 'ipConsumers' => []]]]);
        $output = runCollector($directory, true);
        $lanIds = array_map($lanId, ['81', '82', '83']);
        $warnings = array_values(preg_grep('/Warning.*Skipping IPv4 subnet/i', explode("\n", $output)));
        verify(count($warnings) === 1 && str_contains($warnings[0], '10.82.4.0/23')
            && str_contains($warnings[0], '82') && str_contains($warnings[0], $vdc)
            && str_contains(strtolower($warnings[0]), 'no linked ipv4 block'),
            'Expected one warning for the uncovered LAN, with its VDC, LAN and prefix.');
        $host = one("SELECT IPv4Address WHERE org_id = :org AND ip = '192.0.2.77'", ['org' => $ipOrg]);
        verify($host->GetKey() > 0, 'Missing block must allow the independent IPv4 host synchronization to finish.');
        $subnets = subnetInventory($ipOrg);
        verify(array_keys($subnets) === ['10.82.0.0'] && $subnets['10.82.0.0'][1] === $first
            && $subnets['10.82.0.0'][2] === '255.255.255.0', 'Only the fully covered LAN may have a subnet.');
        verify(subnetMemberships('CloudLan', $lanIds[1]) === [], 'Missing placement must leave the LAN without a subnet link.');
        $shared = $subnets['10.82.0.0'][0];
        $firstLinks = subnetMemberships('CloudLan', $lanIds[0]);
        verify(count($firstLinks) === 2 && isset($firstLinks[$shared], $firstLinks[$v6Subnet]),
            'An uncovered sibling LAN must allow both confirmed subnet links on the first LAN to synchronize.');
        // Keep the manual membership alongside the source-owned ones during replay and withdrawal.
        $manualLink = createFixtureObject('lnkCloudLanToIPSubnet', ['cloudlan_id' => $lanIds[2], 'ipsubnet_id' => $shared]);
        $lockedFields = ['org_id', 'block_id', 'ip', 'mask'];
        $created = MetaModel::GetObject('IPv4Subnet', $subnets['10.82.0.0'][0]);
        verifyFixtureFieldLocks($created, $lockedFields, true);
        verify($created->Get('name') === 'Subnet fixture LAN 81 - 10.82.0.0/24', 'A new subnet must start with the LAN name and its CIDR.');
        verifyFixtureFieldLocks($created, ['name'], false);
        $manualId = createFixtureSubnet($ipOrg, $second, '10.82.4.0', '255.255.254.0', 'Existing LAN subnet');
        verifyFixtureFieldLocks(MetaModel::GetObject('IPv4Subnet', $manualId), $lockedFields, false);
        $adopted = createFixtureObject('lnkCloudLanToIPSubnet', ['cloudlan_id' => $lanIds[1], 'ipsubnet_id' => $manualId]);
        $link = manualIpLink($cloud, $second);
        $otherLan = (int) one("SELECT CloudLan WHERE cloud_id = :cloud AND provider_resource_id = '81'", ['cloud' => $otherCloud])->GetKey();
        $otherLinks = subnetMemberships('CloudLan', $otherLan);
        $crossConnect = (int) one('SELECT CloudPrivateCrossConnect WHERE provider_resource_id = :uuid', ['uuid' => $pccId])->GetKey();
        verify(isset($otherLinks[$shared]) && (int) MetaModel::GetObject('CloudLan', $otherLan)->Get('cross_connect_id') === $crossConnect
            && (int) MetaModel::GetObject('CloudLan', $lanIds[0])->Get('cross_connect_id') === $crossConnect,
            'Both original LANs must belong to the synchronized PCC before they share the subnet.');
        expireFixtureReplica('lnkCloudLanToIPSubnet', $firstLinks[$shared], 604800);
        expireFixtureReplica('lnkCloudLanToIPSubnet', $otherLinks[$shared], 604800);
        $conflict = $lans;
        $conflict[0]['properties']['pcc'] = null;
        $conflict[] = $lan('85', '10.82.0.0/24');
        $splitPcc = $pcc;
        $splitPcc['properties']['peers'] = [['datacenterId' => SECOND_VDC, 'lanId' => 81]];
        setEndpoint($directory, '/pccs', [$splitPcc]);
        setEndpoint($directory, $path, $conflict);
        $output = runCollector($directory, true);
        $conflictWarnings = preg_grep('/Warning.*10\.82\.0\.0\/24.*no confirmed common Private Cross Connect/i', explode("\n", $output));
        verify(count($conflictWarnings) === 1 && subnetMemberships('CloudLan', $lanId('85')) === []
            && subnetMemberships('CloudLan', $lanIds[0]) === $firstLinks && subnetMemberships('CloudLan', $otherLan) === $otherLinks
            && fixtureReplicas('lnkCloudLanToIPSubnet', $adopted)->Count() === 1,
            'A PCC conflict must warn once, preserve both aged links, leave the third LAN unassigned and import the independent membership.');
        $lans[] = $lan('85', '10.82.1.0/25');
        setEndpoint($directory, '/pccs', [$pcc]);
        setEndpoint($directory, $path, $lans);
        $output = runCollector($directory, true);
        $placed = subnetInventory($ipOrg);
        verify(!str_contains($output, 'Skipping IPv4 subnet') && array_keys($placed) === ['10.82.0.0', '10.82.1.0', '10.82.4.0']
            && $placed['10.82.0.0'] === $subnets['10.82.0.0'] && $placed['10.82.4.0'][1] === $second
            && $placed['10.82.4.0'][2] === '255.255.254.0', 'Linking the second block must reconcile the previously omitted subnet.');
        verify($placed['10.82.4.0'][0] === $manualId, 'The matching manual subnet must keep its ID.');
        $manualSubnet = MetaModel::GetObject('IPv4Subnet', $manualId);
        verify($manualSubnet->Get('name') === 'Existing LAN subnet', 'Adoption must preserve a nonempty subnet name.');
        verifyFixtureFieldLocks($manualSubnet, $lockedFields, true);
        verifyFixtureFieldLocks($manualSubnet, ['name'], false);
        $recoveredLinks = subnetMemberships('CloudLan', $lanId('85'));
        verify(array_keys($recoveredLinks) === [$placed['10.82.1.0'][0]] && subnetMemberships('CloudLan', $otherLan) === $otherLinks,
            'Corrected PCC membership and a distinct prefix must restore unambiguous placement without replacing prior links.');
        $dualStackLinks = subnetMemberships('CloudLan', $lanIds[0]);
        verify($dualStackLinks === $firstLinks
            && count($otherLinks) === 1 && isset($otherLinks[$shared]), 'Both address families and the VDC-local LAN identities must resolve.');
        $sharedLinks = [$lanIds[0] => $dualStackLinks[$shared], $otherLan => $otherLinks[$shared], $lanIds[2] => $manualLink];
        verify(subnetMemberships('IPv4Subnet', $shared) == $sharedLinks
            && subnetMemberships('IPv6Subnet', $v6Subnet) === [$lanIds[0] => $dualStackLinks[$v6Subnet]]
            && subnetMemberships('IPv4Subnet', $manualId) === [$lanIds[1] => $adopted],
            'The subnet lists must show their LANs, including manual and adopted memberships.');
        $replica = fixtureReplicas('lnkCloudLanToIPSubnet', $adopted);
        verify($replica->Count() === 1 && !(bool) $replica->Fetch()->Get('status_dest_creator'),
            'The native link source must adopt the pre-existing matching link.');
        $lans[0]['properties']['name'] = 'Renamed shared LAN';
        $lans[1]['properties']['name'] = 'Renamed adopted LAN';
        $otherFixtureLan['properties']['name'] = 'Renamed shared LAN';
        setEndpoint($directory, '/datacenters/'.SECOND_VDC.'/lans', [$otherFixtureLan]);
        setEndpoint($directory, $path, $lans);
        runCollector($directory, true);
        $created->Reload();
        $manualSubnet->Reload();
        verify(MetaModel::GetObject('CloudLan', $lanIds[0])->Get('name') === 'Renamed shared LAN'
            && MetaModel::GetObject('CloudLan', $lanIds[1])->Get('name') === 'Renamed adopted LAN'
            && $created->Get('name') === 'Subnet fixture LAN 81 - 10.82.0.0/24' && $manualSubnet->Get('name') === 'Existing LAN subnet',
            'A provider LAN rename must preserve both generated and operator-supplied subnet names.');
        $created->Set('name', 'Operator-maintained subnet');
        $created->DBUpdate();
        verify(subnetMemberships('CloudLan', $lanIds[0]) === $dualStackLinks && subnetMemberships('IPv4Subnet', $shared) == $sharedLinks
            && fixtureReplicas('lnkCloudLanToIPSubnet', $manualLink)->Count() === 0, 'Replay must preserve link IDs and manual ownership.');
        verify(subnetInventory($ipOrg) === $placed && array_map($lanId, ['81', '82', '83']) === $lanIds,
            'Replay must preserve both subnet IDs and every LAN ID.');

        expireFixtureReplica('lnkCloudLanToIPSubnet', $dualStackLinks[$shared], 604800);
        $unknown = $lans;
        unset($unknown[0]['properties']['ipv4CidrBlock']);
        $unknown[2]['properties']['ipv6CidrBlock'] = '2001:db8:abcd:1282::/64';
        setEndpoint($directory, $path, $unknown);
        runCollector($directory, true);
        $created->Reload();
        verify($created->Get('name') === 'Operator-maintained subnet', 'A manual edit after synchronization must survive the next import.');
        $ipv6Subnets = new DBObjectSet(DBObjectSearch::FromOQL('SELECT IPv6Subnet WHERE org_id = :org'), [], ['org' => $ipOrg]);
        verify($ipv6Subnets->Count() === 1 && subnetMemberships('CloudLan', $lanIds[0]) === $dualStackLinks
            && subnetMemberships('CloudLan', $lanIds[2]) === [$shared => $manualLink],
            'An omitted IPv4 property must preserve the aged membership. A missing IPv6 subnet must leave its LAN unlinked for IPv6.');

        $lans[] = $lan('84', '10.82.2.0/24');
        setEndpoint($directory, $path, $lans);
        // Exercise overlapping operator blocks inside the same address organization.
        $child = createFixtureBlock($ipOrg, '10.82.2.0', '10.82.2.255', 'Nested operator allocation', $first);
        $output = runCollector($directory, true);
        verify(str_contains($output, '10.82.2.0/24') && subnetInventory($ipOrg) === $placed,
            'An unlinked smaller block must not capture the subnet through native TeemIP parent selection.');
        $nestedLan = $lanId('84');
        $unnamed = createFixtureSubnet($ipOrg, $child, '10.82.2.0', '255.255.255.0', '');
        manualIpLink($cloud, $child);
        $output = runCollector($directory, true);
        $nested = one("SELECT IPv4Subnet WHERE org_id = :org AND block_id = :block AND ip = '10.82.2.0' AND mask = '255.255.255.0'",
            ['org' => $ipOrg, 'block' => $child]);
        verify((int) $nested->GetKey() === $unnamed && $nested->Get('name') === 'Subnet fixture LAN 84 - 10.82.2.0/24',
            'Adoption must fill an empty subnet name and retain the subnet ID.');
        $placed['10.82.2.0'] = [(int) $nested->GetKey(), $child, '255.255.255.0'];
        ksort($placed);
        verify(!str_contains($output, 'Skipping IPv4 subnet') && $lanId('84') === $nestedLan && subnetInventory($ipOrg) === $placed,
            'When both blocks are linked, the narrower block must own the subnet of the same LAN.');

        $lans[0]['properties']['ipv4CidrBlock'] = null;
        $lans[1]['properties']['ipv4CidrBlock'] = null;
        setEndpoint($directory, $path, $lans);
        runCollector($directory, true);
        verify(subnetMemberships('CloudLan', $lanIds[0]) === $dualStackLinks, 'A recent withdrawn IPv4 link keeps its grace period.');
        expireFixtureReplica('lnkCloudLanToIPSubnet', $dualStackLinks[$shared], 604800);
        expireFixtureReplica('lnkCloudLanToIPSubnet', $adopted, 604800);
        setEndpoint($directory, $path, [], 403);
        runCollector($directory, false);
        verify(subnetMemberships('CloudLan', $lanIds[0]) === $dualStackLinks && fixtureReplicas('lnkCloudLanToIPSubnet', $adopted)->Count() === 1,
            'Incomplete LAN coverage must preserve aged link replicas and their destinations.');
        setEndpoint($directory, $path, $lans);
        runCollector($directory, true);
        unset($sharedLinks[$lanIds[0]]);
        verify(subnetMemberships('CloudLan', $lanIds[0]) === [$v6Subnet => $dualStackLinks[$v6Subnet]]
            && subnetMemberships('IPv4Subnet', $shared) == $sharedLinks && subnetMemberships('CloudLan', $otherLan) === $otherLinks
            && subnetMemberships('CloudLan', $lanIds[1]) === [$manualId => $adopted]
            && fixtureReplicas('lnkCloudLanToIPSubnet', $adopted)->Count() === 0 && subnetInventory($ipOrg) === $placed,
            'Confirmed loss removes only the expired collector-created link. Shared, manual and adopted records must survive.');

        removeFixtureIpLink($link);
        expireFixtureReplica('IPv4Subnet', $placed['10.82.4.0'][0], 604800);
        runCollector($directory, true);
        verify(subnetInventory($ipOrg) === $placed, 'Unlinking a block must keep even an expired subnet.');
        file_put_contents($router, json_encode(['fail_ipv4_blocks' => true], JSON_THROW_ON_ERROR));
        $failure = runCollector($directory, false);
        unlink($router);
        verify(str_contains($failure, 'IPv4Block') && subnetInventory($ipOrg) === $placed,
            'A failed target lookup must report a technical error and preserve existing subnets.');
        setEndpoint($directory, $path, [], 403);
        runCollector($directory, false);
        $blocks = new DBObjectSet(DBObjectSearch::FromOQL('SELECT IPv4Block WHERE org_id = :org'), [], ['org' => $ipOrg]);
        verify(subnetInventory($ipOrg) === $placed && $blocks->Count() === 4 && hash_file('sha256', $config) === $configDigest,
            'An incomplete LAN inventory must retain subnets. Only operator-created blocks should exist and configuration must be stable.');
        echo "Native LAN subnet placement, bidirectional memberships, expiry, ownership, replay and partial-read retention passed.\n";
    } finally {
        if (is_file($router)) {
            unlink($router);
        }
        file_put_contents($config, $savedConfig);
        file_put_contents("$directory/pages.json", $savedPages);
    }
}
