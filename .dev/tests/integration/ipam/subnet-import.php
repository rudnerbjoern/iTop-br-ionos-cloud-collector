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

/**
 * Return the fixture subnets keyed by network address and reject duplicate records.
 *
 * @return array<array-key,mixed>
 * @throws \OQLException If iTop cannot parse the fixture query.
 * @throws \RuntimeException If a fixture check fails.
 */
function SubnetInventory(int $iOrg): array
{
    $records = new DBObjectSet(DBObjectSearch::FromOQL('SELECT IPv4Subnet WHERE org_id = :org'), [], ['org' => $iOrg]);
    $subnets = [];
    while ($subnet = $records->Fetch()) {
        $ip = (string) $subnet->Get('ip');
        Verify(!isset($subnets[$ip]), "Duplicate fixture subnet at $ip.");
        $subnets[$ip] = [(int) $subnet->GetKey(), (int) $subnet->Get('block_id'), $subnet->Get('mask')];
    }
    ksort($subnets);
    return $subnets;
}

/**
 * Read a native linked set and index the link IDs by their opposite endpoint.
 *
 * @return array<array-key,mixed>
 * @throws \RuntimeException If a fixture check fails.
 */
function SubnetMemberships(string $sClass, int $iId): array
{
    $lan = $sClass === 'CloudLan';
    $links = MetaModel::GetObject($sClass, $iId)->Get($lan ? 'ip_subnets_list' : 'cloud_lans_list');
    $members = [];
    while ($link = $links->Fetch()) {
        $other = (int) $link->Get($lan ? 'ipsubnet_id' : 'cloudlan_id');
        Verify(!isset($members[$other]), "Duplicate subnet membership on $sClass $iId.");
        $members[$other] = (int) $link->GetKey();
    }
    ksort($members);
    return $members;
}

/**
 * Synchronize LANs with zero, one and several linked blocks. Keep the collector configuration constant.
 *
 * @throws \JsonException If JSON processing fails.
 * @throws \OQLException If iTop cannot parse the fixture query.
 * @throws \RuntimeException If a fixture check fails.
 */
function VerifySubnetImport(string $sDirectory, string $sVdc, int $iOrg, bool $bBridge): void
{
    $config = "$sDirectory/conf/params.local.xml";
    $savedConfig = file_get_contents($config);
    $savedPages = file_get_contents("$sDirectory/pages.json");
    $router = "$sDirectory/nic-target-state.json";
    $path = "/datacenters/$sVdc/lans";
    $lan = static function (string $id, ?string $cidr): array {
        return ['id' => $id, 'type' => 'lan', 'properties' => [
            'name' => "Subnet fixture LAN $id", 'public' => $cidr === null, 'ipv4CidrBlock' => $cidr,
        ]];
    };
    $lans = [$lan('81', '10.82.0.0/24'), $lan('82', '10.82.4.0/23'), $lan('83', null)];
    try {
        $settings = FixtureXml($savedConfig);
        unset($settings->collectors_launch_sequence);
        EnableFixtureSources($settings, $sDirectory, [
            'BRIonosVdcCollector',
            'BRIonosPrivateCrossConnectCollector',
            'BRIonosLanCollector',
            'BRIonosLanIpv4SubnetCollector',
            'BRIonosLanIpv4SubnetLinkCollector', 'BRIonosLanIpv6SubnetLinkCollector',
            'BRIonosNatIpv4Collector', 'BRIonosReservedIpv4StatusCollector',
        ]);
        if ($bBridge) {
            $ipOrg = CreateFixtureObject('Organization', ['name' => 'LAN subnet fixture address owner']);
            $settings->ionos_ip_org_id = (string) $ipOrg;
        }
        $settings->asXML($config);
        $configDigest = hash_file('sha256', $config);
        SetPage($sDirectory, $sVdc, 'Subnet fixture VDC', true, sOtherLocation: 'de/txl');
        SetEndpoint($sDirectory, '/pccs', []);
        RunCollector($sDirectory, true);
        $cloudId = static fn (string $uuid): int => (int) One(
            'SELECT Cloud WHERE org_id = :org AND provider_resource_id = :uuid AND provider_id = :provider',
            ['org' => $iOrg, 'uuid' => $uuid, 'provider' => (int) $settings->ionos_provider_id]
        )->GetKey();
        $cloud = $cloudId($sVdc);
        $lanId = static fn (string $id): int => (int) One(
            'SELECT CloudLan WHERE cloud_id = :cloud AND provider_resource_id = :id',
            ['cloud' => $cloud, 'id' => $id]
        )->GetKey();
        SetEndpoint($sDirectory, $path, $lans);
        if (!$bBridge) {
            RunCollector($sDirectory, true);
            foreach (['81', '82', '83'] as $id) {
                Verify($lanId($id) > 0, 'Bare must import LANs independently of IPv4 subnet placement.');
            }
            $sources = new DBObjectSet(
                DBObjectSearch::FromOQL(
                    "SELECT SynchroDataSource WHERE scope_class IN ('IPv4Subnet', 'lnkCloudLanToIPSubnet')"
                )
            );
            Verify(
                $sources->Count() === 0 && !MetaModel::IsValidClass('lnkCloudLanToIPSubnet')
                    && !MetaModel::IsValidAttCode('CloudLan', 'ip_subnets_list'),
                'Bare must import LANs without TeemIP subnet classes or sources.'
            );
            echo "Bare LAN import skipped TeemIP subnet synchronization.\n";
            return;
        }

        $first = CreateFixtureBlock($ipOrg, '10.82.0.0', '10.82.3.255', 'First LAN allocation');
        $second = CreateFixtureBlock($ipOrg, '10.82.4.0', '10.82.7.255', 'Second LAN allocation');
        $partial = CreateFixtureBlock($ipOrg, '10.82.4.0', '10.82.4.255', 'Partial LAN allocation', $second);
        ManualIpLink($cloud, $first);
        ManualIpLink($cloud, $partial);
        $otherCloud = $cloudId(SECOND_VDC);
        ManualIpLink($otherCloud, $second);
        ManualIpLink($otherCloud, $first);
        $pccId = 'c88e06e4-8c3e-4541-abc2-4f829380a388';
        $pcc = ['id' => $pccId, 'type' => 'pcc', 'properties' => ['name' => 'Shared subnet fabric', 'peers' => [
            ['datacenterId' => $sVdc, 'lanId' => 81], ['datacenterId' => SECOND_VDC, 'lanId' => 81],
        ]]];
        $lans[0]['properties']['pcc'] = $pccId;
        $otherFixtureLan = $lan('81', '10.82.0.0/24');
        $otherFixtureLan['properties']['pcc'] = $pccId;
        SetEndpoint($sDirectory, '/pccs', [$pcc]);
        SetEndpoint($sDirectory, '/datacenters/'.SECOND_VDC.'/lans', [$otherFixtureLan]);
        $v6Block = CreateFixtureObject('IPv6Block', ['org_id' => $ipOrg, 'name' => 'Subnet fixture IPv6 allocation',
            'firstip' => '2001:db8:abcd:1280::', 'lastip' => '2001:db8:abcd:128f:ffff:ffff:ffff:ffff']);
        $v6Subnet = CreateFixtureObject(
            'IPv6Subnet',
            ['org_id' => $ipOrg, 'block_id' => $v6Block, 'name' => 'Existing LAN IPv6 subnet',
                'ip' => '2001:db8:abcd:1281::', 'mask' => 64]
        );
        ManualIpLink($cloud, $v6Block);
        $lans[0]['properties']['ipv6CidrBlock'] = '2001:db8:abcd:1281::/64';
        SetEndpoint($sDirectory, $path, $lans);
        SetEndpoint($sDirectory, '/ipblocks', [['id' => '3bb5c278-ec0a-42ba-b31d-c889e9f876de', 'type' => 'ipblock',
            'properties' => ['name' => 'Independent IPv4 address', 'location' => 'de/txl', 'size' => 1,
                'ips' => ['192.0.2.77'], 'ipConsumers' => []]]]);
        $output = RunCollector($sDirectory, true);
        $lanIds = array_map($lanId, ['81', '82', '83']);
        $warnings = array_values(preg_grep('/Warning.*Skipping IPv4 subnet/i', explode("\n", $output)) ?: []);
        Verify(
            count($warnings) === 1 && str_contains($warnings[0], '10.82.4.0/23')
            && str_contains($warnings[0], '82') && str_contains($warnings[0], $sVdc)
            && str_contains(strtolower($warnings[0]), 'no linked ipv4 block'),
            'Expected one warning for the uncovered LAN, with its VDC, LAN and prefix.'
        );
        $host = One("SELECT IPv4Address WHERE org_id = :org AND ip = '192.0.2.77'", ['org' => $ipOrg]);
        Verify($host->GetKey() > 0, 'Missing block must allow the independent IPv4 host synchronization to finish.');
        $subnets = SubnetInventory($ipOrg);
        Verify(array_keys($subnets) === ['10.82.0.0'] && $subnets['10.82.0.0'][1] === $first
            && $subnets['10.82.0.0'][2] === '255.255.255.0', 'Only the fully covered LAN may have a subnet.');
        Verify(
            SubnetMemberships('CloudLan', $lanIds[1]) === [],
            'Missing placement must leave the LAN without a subnet link.'
        );
        $shared = $subnets['10.82.0.0'][0];
        $firstLinks = SubnetMemberships('CloudLan', $lanIds[0]);
        Verify(
            count($firstLinks) === 2 && isset($firstLinks[$shared], $firstLinks[$v6Subnet]),
            'An uncovered sibling LAN must allow both confirmed subnet links on the first LAN to synchronize.'
        );
        // Keep the manual membership alongside the source-owned ones during replay and withdrawal.
        $manualLink = CreateFixtureObject(
            'lnkCloudLanToIPSubnet',
            ['cloudlan_id' => $lanIds[2], 'ipsubnet_id' => $shared]
        );
        $lockedFields = ['org_id', 'block_id', 'ip', 'mask'];
        $created = MetaModel::GetObject('IPv4Subnet', $subnets['10.82.0.0'][0]);
        VerifyFixtureFieldLocks($created, $lockedFields, true);
        Verify(
            $created->Get('name') === 'Subnet fixture LAN 81 - 10.82.0.0/24',
            'A new subnet must start with the LAN name and its CIDR.'
        );
        VerifyFixtureFieldLocks($created, ['name'], false);
        $manualId = CreateFixtureSubnet($ipOrg, $second, '10.82.4.0', '255.255.254.0', 'Existing LAN subnet');
        VerifyFixtureFieldLocks(MetaModel::GetObject('IPv4Subnet', $manualId), $lockedFields, false);
        $adopted = CreateFixtureObject(
            'lnkCloudLanToIPSubnet',
            ['cloudlan_id' => $lanIds[1], 'ipsubnet_id' => $manualId]
        );
        $link = ManualIpLink($cloud, $second);
        $otherLan = (int) One(
            "SELECT CloudLan WHERE cloud_id = :cloud AND provider_resource_id = '81'",
            ['cloud' => $otherCloud]
        )->GetKey();
        $otherLinks = SubnetMemberships('CloudLan', $otherLan);
        $crossConnect = (int) One(
            'SELECT CloudPrivateCrossConnect WHERE provider_resource_id = :uuid',
            ['uuid' => $pccId]
        )->GetKey();
        Verify(
            isset($otherLinks[$shared]) && (int) MetaModel::GetObject('CloudLan', $otherLan)->Get(
                'cross_connect_id'
            ) === $crossConnect
            && (int) MetaModel::GetObject('CloudLan', $lanIds[0])->Get('cross_connect_id') === $crossConnect,
            'Both original LANs must belong to the synchronized PCC before they share the subnet.'
        );
        ExpireFixtureReplica('lnkCloudLanToIPSubnet', $firstLinks[$shared], 604800);
        ExpireFixtureReplica('lnkCloudLanToIPSubnet', $otherLinks[$shared], 604800);
        $conflict = $lans;
        $conflict[0]['properties']['pcc'] = null;
        $conflict[] = $lan('85', '10.82.0.0/24');
        $splitPcc = $pcc;
        $splitPcc['properties']['peers'] = [['datacenterId' => SECOND_VDC, 'lanId' => 81]];
        SetEndpoint($sDirectory, '/pccs', [$splitPcc]);
        SetEndpoint($sDirectory, $path, $conflict);
        $output = RunCollector($sDirectory, true);
        $conflictWarnings = preg_grep(
            '/Warning.*10\.82\.0\.0\/24.*no confirmed common Private Cross Connect/i',
            explode("\n", $output)
        );
        Verify(
            is_array($conflictWarnings) && count($conflictWarnings) === 1
            && SubnetMemberships('CloudLan', $lanId('85')) === []
            && SubnetMemberships('CloudLan', $lanIds[0]) === $firstLinks && SubnetMemberships(
                'CloudLan',
                $otherLan
            ) === $otherLinks
            && FixtureReplicas('lnkCloudLanToIPSubnet', $adopted)->Count() === 1,
            'A PCC conflict must warn once, preserve both aged links, leave the third LAN unassigned'
                .' and import the independent membership.'
        );
        $lans[] = $lan('85', '10.82.1.0/25');
        SetEndpoint($sDirectory, '/pccs', [$pcc]);
        SetEndpoint($sDirectory, $path, $lans);
        $output = RunCollector($sDirectory, true);
        $placed = SubnetInventory($ipOrg);
        Verify(
            !str_contains($output, 'Skipping IPv4 subnet') && array_keys($placed) === [
                '10.82.0.0',
                '10.82.1.0',
                '10.82.4.0'
            ]
                && $placed['10.82.0.0'] === $subnets['10.82.0.0'] && $placed['10.82.4.0'][1] === $second
                && $placed['10.82.4.0'][2] === '255.255.254.0',
            'Linking the second block must reconcile the previously omitted subnet.'
        );
        Verify($placed['10.82.4.0'][0] === $manualId, 'The matching manual subnet must keep its ID.');
        $manualSubnet = MetaModel::GetObject('IPv4Subnet', $manualId);
        Verify($manualSubnet->Get('name') === 'Existing LAN subnet', 'Adoption must preserve a nonempty subnet name.');
        VerifyFixtureFieldLocks($manualSubnet, $lockedFields, true);
        VerifyFixtureFieldLocks($manualSubnet, ['name'], false);
        $recoveredLinks = SubnetMemberships('CloudLan', $lanId('85'));
        Verify(
            array_keys($recoveredLinks) === [$placed['10.82.1.0'][0]] && SubnetMemberships(
                'CloudLan',
                $otherLan
            ) === $otherLinks,
            'Corrected PCC membership and a distinct prefix must restore unambiguous placement without'
                .' replacing prior links.'
        );
        $dualStackLinks = SubnetMemberships('CloudLan', $lanIds[0]);
        Verify(
            $dualStackLinks === $firstLinks
                && count($otherLinks) === 1 && isset($otherLinks[$shared]),
            'Both address families and the VDC-local LAN identities must resolve.'
        );
        $sharedLinks = [
            $lanIds[0] => $dualStackLinks[$shared],
            $otherLan => $otherLinks[$shared],
            $lanIds[2] => $manualLink
        ];
        ksort($sharedLinks);
        Verify(
            SubnetMemberships('IPv4Subnet', $shared) === $sharedLinks
            && SubnetMemberships('IPv6Subnet', $v6Subnet) === [$lanIds[0] => $dualStackLinks[$v6Subnet]]
            && SubnetMemberships('IPv4Subnet', $manualId) === [$lanIds[1] => $adopted],
            'The subnet lists must show their LANs, including manual and adopted memberships.'
        );
        $replica = FixtureReplicas('lnkCloudLanToIPSubnet', $adopted);
        Verify(
            $replica->Count() === 1 && !(bool) FetchFixture($replica)->Get('status_dest_creator'),
            'The native link source must adopt the pre-existing matching link.'
        );
        $lans[0]['properties']['name'] = 'Renamed shared LAN';
        $lans[1]['properties']['name'] = 'Renamed adopted LAN';
        $otherFixtureLan['properties']['name'] = 'Renamed shared LAN';
        SetEndpoint($sDirectory, '/datacenters/'.SECOND_VDC.'/lans', [$otherFixtureLan]);
        SetEndpoint($sDirectory, $path, $lans);
        RunCollector($sDirectory, true);
        $created->Reload();
        $manualSubnet->Reload();
        Verify(
            MetaModel::GetObject('CloudLan', $lanIds[0])->Get('name') === 'Renamed shared LAN'
            && MetaModel::GetObject('CloudLan', $lanIds[1])->Get('name') === 'Renamed adopted LAN'
            && $created->Get('name') === 'Subnet fixture LAN 81 - 10.82.0.0/24'
            && $manualSubnet->Get('name') === 'Existing LAN subnet',
            'A provider LAN rename must preserve both generated and operator-supplied subnet names.'
        );
        $created->Set('name', 'Operator-maintained subnet');
        $created->DBUpdate();
        Verify(
            SubnetMemberships('CloudLan', $lanIds[0]) === $dualStackLinks && SubnetMemberships(
                'IPv4Subnet',
                $shared
            ) === $sharedLinks
                && FixtureReplicas('lnkCloudLanToIPSubnet', $manualLink)->Count() === 0,
            'Replay must preserve link IDs and manual ownership.'
        );
        Verify(
            SubnetInventory($ipOrg) === $placed && array_map($lanId, ['81', '82', '83']) === $lanIds,
            'Replay must preserve both subnet IDs and every LAN ID.'
        );

        ExpireFixtureReplica('lnkCloudLanToIPSubnet', $dualStackLinks[$shared], 604800);
        $unknown = $lans;
        unset($unknown[0]['properties']['ipv4CidrBlock']);
        $unknown[2]['properties']['ipv6CidrBlock'] = '2001:db8:abcd:1282::/64';
        SetEndpoint($sDirectory, $path, $unknown);
        RunCollector($sDirectory, true);
        $created->Reload();
        Verify(
            $created->Get('name') === 'Operator-maintained subnet',
            'A manual edit after synchronization must survive the next import.'
        );
        $ipv6Subnets = new DBObjectSet(
            DBObjectSearch::FromOQL('SELECT IPv6Subnet WHERE org_id = :org'),
            [],
            ['org' => $ipOrg]
        );
        Verify(
            $ipv6Subnets->Count() === 1 && SubnetMemberships('CloudLan', $lanIds[0]) === $dualStackLinks
            && SubnetMemberships('CloudLan', $lanIds[2]) === [$shared => $manualLink],
            'An omitted IPv4 property must preserve the aged membership. A missing IPv6 subnet must'
                .' leave its LAN unlinked for IPv6.'
        );

        $lans[] = $lan('84', '10.82.2.0/24');
        SetEndpoint($sDirectory, $path, $lans);
        // Exercise overlapping operator blocks inside the same address organization.
        $child = CreateFixtureBlock($ipOrg, '10.82.2.0', '10.82.2.255', 'Nested operator allocation', $first);
        $output = RunCollector($sDirectory, true);
        Verify(
            str_contains($output, '10.82.2.0/24') && SubnetInventory($ipOrg) === $placed,
            'An unlinked smaller block must not capture the subnet through native TeemIP parent selection.'
        );
        $nestedLan = $lanId('84');
        $unnamed = CreateFixtureSubnet($ipOrg, $child, '10.82.2.0', '255.255.255.0', '');
        ManualIpLink($cloud, $child);
        $output = RunCollector($sDirectory, true);
        $nested = One(
            "SELECT IPv4Subnet WHERE org_id = :org AND block_id = :block"
                ." AND ip = '10.82.2.0' AND mask = '255.255.255.0'",
            ['org' => $ipOrg, 'block' => $child]
        );
        Verify(
            (int) $nested->GetKey() === $unnamed && $nested->Get('name') === 'Subnet fixture LAN 84 - 10.82.2.0/24',
            'Adoption must fill an empty subnet name and retain the subnet ID.'
        );
        $placed['10.82.2.0'] = [(int) $nested->GetKey(), $child, '255.255.255.0'];
        ksort($placed);
        Verify(
            !str_contains($output, 'Skipping IPv4 subnet')
            && $lanId('84') === $nestedLan
            && SubnetInventory($ipOrg) === $placed,
            'When both blocks are linked, the narrower block must own the subnet of the same LAN.'
        );

        $lans[0]['properties']['ipv4CidrBlock'] = null;
        $lans[1]['properties']['ipv4CidrBlock'] = null;
        SetEndpoint($sDirectory, $path, $lans);
        RunCollector($sDirectory, true);
        Verify(
            SubnetMemberships('CloudLan', $lanIds[0]) === $dualStackLinks,
            'A recent withdrawn IPv4 link keeps its grace period.'
        );
        ExpireFixtureReplica('lnkCloudLanToIPSubnet', $dualStackLinks[$shared], 604800);
        ExpireFixtureReplica('lnkCloudLanToIPSubnet', $adopted, 604800);
        SetEndpoint($sDirectory, $path, [], 403);
        RunCollector($sDirectory, false);
        Verify(
            SubnetMemberships('CloudLan', $lanIds[0]) === $dualStackLinks && FixtureReplicas(
                'lnkCloudLanToIPSubnet',
                $adopted
            )->Count() === 1,
            'Incomplete LAN coverage must preserve aged link replicas and their destinations.'
        );
        SetEndpoint($sDirectory, $path, $lans);
        RunCollector($sDirectory, true);
        unset($sharedLinks[$lanIds[0]]);
        Verify(
            SubnetMemberships('CloudLan', $lanIds[0]) === [$v6Subnet => $dualStackLinks[$v6Subnet]]
            && SubnetMemberships('IPv4Subnet', $shared) === $sharedLinks && SubnetMemberships(
                'CloudLan',
                $otherLan
            ) === $otherLinks
            && SubnetMemberships('CloudLan', $lanIds[1]) === [$manualId => $adopted]
            && FixtureReplicas('lnkCloudLanToIPSubnet', $adopted)->Count() === 0 && SubnetInventory($ipOrg) === $placed,
            'Confirmed loss removes only the expired collector-created link. Shared, manual and adopted'
                .' records must survive.'
        );

        RemoveFixtureIpLink($link);
        ExpireFixtureReplica('IPv4Subnet', $placed['10.82.4.0'][0], 604800);
        RunCollector($sDirectory, true);
        Verify(SubnetInventory($ipOrg) === $placed, 'Unlinking a block must keep even an expired subnet.');
        file_put_contents($router, json_encode(['fail_ipv4_blocks' => true], JSON_THROW_ON_ERROR));
        $failure = RunCollector($sDirectory, false);
        unlink($router);
        Verify(
            str_contains($failure, 'IPv4Block') && SubnetInventory($ipOrg) === $placed,
            'A failed target lookup must report a technical error and preserve existing subnets.'
        );
        SetEndpoint($sDirectory, $path, [], 403);
        RunCollector($sDirectory, false);
        $blocks = new DBObjectSet(
            DBObjectSearch::FromOQL('SELECT IPv4Block WHERE org_id = :org'),
            [],
            ['org' => $ipOrg]
        );
        Verify(
            SubnetInventory($ipOrg) === $placed && $blocks->Count() === 4 && hash_file(
                'sha256',
                $config
            ) === $configDigest,
            'An incomplete LAN inventory must retain subnets. Only operator-created blocks should exist'
                .' and configuration must be stable.'
        );
        echo "Native LAN subnet placement, bidirectional memberships, expiry, ownership, replay and"
            ." partial-read retention passed.\n";
    } finally {
        if (is_file($router)) {
            unlink($router);
        }
        file_put_contents($config, $savedConfig);
        file_put_contents("$sDirectory/pages.json", $savedPages);
    }
}
