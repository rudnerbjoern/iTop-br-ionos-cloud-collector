<?php

/**
 * Exercise regional native VPN synchronization sources through the Combodo Base CLI.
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
 * Verify scope isolation, reconciliation, address representation and retention.
 *
 * @throws \JsonException If JSON processing fails.
 * @throws \OQLException If iTop cannot parse the fixture query.
 * @throws \RuntimeException If a fixture check fails.
 */
function VerifyVpnImport(string $sDir, string $sUuid, int $iCloud, int $iOtherCloud, int $iOrg, bool $bBridge): void
{
    $ipsecResource = '6b3f6803-be6e-4247-8431-1031ff09f688';
    $wireguardResource = '6c84528a-5f2c-4b56-9fa3-8445463bf7cc';
    $frankfurtResource = 'c78ed266-f4ea-4977-bef5-700889215cf3';
    $frankfurtWireGuardResource = 'e9be92bf-2fc3-407f-82a7-cd6055f166e8';
    $lans = [
        ['id' => '1', 'properties' => ['name' => 'Original LAN', 'public' => false]],
        ['id' => '2', 'properties' => ['name' => 'VPN LAN 2', 'public' => false]],
        ['id' => '3', 'properties' => ['name' => 'VPN LAN 3', 'public' => false]],
    ];
    $natId = 'f27ffa77-d81f-4086-9994-7338d80def82';
    SetEndpoint($sDir, "/datacenters/$sUuid/natgateways", [['id' => $natId, 'type' => 'natgateway',
        'properties' => ['name' => 'Shared VPN endpoint', 'publicIps' => ['203.0.113.10'], 'lans' => []]]]);
    SetEndpoint($sDir, "/datacenters/$sUuid/networkloadbalancers", []);
    SetEndpoint($sDir, '/datacenters/'.SECOND_VDC.'/networkloadbalancers', []);
    SetEndpoint($sDir, "/datacenters/$sUuid/lans", $lans);
    SetEndpoint($sDir, '/datacenters/'.SECOND_VDC.'/lans', [$lans[0], $lans[1]]);
    $classes = ['CloudIpsecGateway', 'CloudWireGuardGateway'];
    Verify(MetaModel::IsAbstract('CloudVpnGateway'), 'Expected the abstract VPN gateway base.');
    foreach ($classes as $class) {
        $keys = MetaModel::GetReconcKeys($class);
        sort($keys);
        Verify(
            !MetaModel::IsAbstract($class) && $keys === ['cloud_id', 'provider_resource_id'],
            "Expected Cloud and provider resource ID to identify $class."
        );
        Verify(
            MetaModel::IsValidAttCode($class, 'public_endpoint_id') === $bBridge
            && MetaModel::IsValidAttCode($class, 'public_endpoint') === !$bBridge,
            "The public endpoint of $class must follow the installed address model."
        );
    }
    Verify(
        FixtureKeyTarget('CloudVpnGatewayLan', 'vpn_gateway_id') === 'CloudVpnGateway'
        && FixtureKeyTarget('CloudVpnGatewayInterfaceAddress', 'vpn_gateway_id') === 'CloudWireGuardGateway',
        'LANs must support both gateway types and interface addresses must belong to WireGuard.'
    );
    Verify(
        !MetaModel::IsValidAttCode(
            'CloudWireGuardGateway',
            'ike_version'
        ) && !MetaModel::IsValidAttCode('CloudIpsecGateway', 'listen_port')
            && !MetaModel::IsValidAttCode('CloudIpsecGateway', 'interface_addresses_list'),
        'Protocol attributes must belong to their concrete classes.'
    );
    if ($bBridge) {
        foreach (['203.0.113.0', '10.20.0.0', '10.30.0.0', '10.40.0.0', '172.16.0.0'] as $first) {
            $subnets = new DBObjectSet(DBObjectSearch::FromOQL(
                'SELECT IPv4Subnet WHERE org_id = :org AND ip = :ip'
            ), [], ['org' => $iOrg, 'ip' => $first]);
            if ($subnets->Count() === 1) {
                continue; // Earlier network fixtures can provide the same host subnet.
            }
            $last = substr($first, 0, -1).'255';
            $block = CreateFixtureObject('IPv4Block', ['org_id' => $iOrg, 'name' => "VPN block $first",
                'firstip' => $first, 'lastip' => $last]);
            CreateFixtureObject('IPv4Subnet', ['org_id' => $iOrg, 'name' => "VPN subnet $first",
                'ip' => $first, 'mask' => '255.255.255.0', 'block_id' => $block]);
            if ($first !== '203.0.113.0') {
                ManualIpLink($first === '10.40.0.0' ? $iOtherCloud : $iCloud, $block);
            }
        }
        $block = CreateFixtureObject('IPv6Block', ['org_id' => $iOrg, 'name' => 'VPN IPv6 block',
            'firstip' => '2001:db8:20::', 'lastip' => '2001:db8:20:0:ffff:ffff:ffff:ffff']);
        $subnet = CreateFixtureObject('IPv6Subnet', ['org_id' => $iOrg, 'name' => 'VPN IPv6 subnet',
            'ip' => '2001:db8:20::', 'mask' => 64, 'block_id' => $block]);
        ManualIpLink($iCloud, $subnet);
    }
    $ipsec = ['id' => $ipsecResource, 'metadata' => ['status' => 'AVAILABLE'], 'properties' => [
        'name' => 'Fixture IPsec', 'description' => 'Site-to-site fixture', 'gatewayIP' => '203.0.113.10',
        'version' => 'IKEv2', 'tier' => 'STANDARD', 'connections' => [
            ['datacenterId' => $sUuid, 'lanId' => '2', 'ipv4CIDR' => '10.20.0.7/24'],
            ['datacenterId' => $sUuid, 'lanId' => '3', 'ipv4CIDR' => '10.30.0.9/24'],
        ],
    ]];
    $wireguard = ['id' => $wireguardResource, 'metadata' => ['status' => 'AVAILABLE'], 'properties' => [
        'name' => 'Fixture WireGuard', 'gatewayIP' => '203.0.113.11', 'listenPort' => 51820,
        'interfaceIPv4CIDR' => '172.16.0.1/30', 'tier' => 'ENHANCED', 'connections' => [
            ['datacenterId' => $sUuid, 'lanId' => '2', 'ipv4CIDR' => '10.20.0.8/24',
                'ipv6CIDR' => '2001:db8:20::8/64'],
        ],
    ]];
    $ipsecPath = '/ipsecgateways';
    $wireguardPath = '/wireguardgateways';
    $publish = static function () use ($sDir, $ipsecPath, $wireguardPath, &$ipsec, &$wireguard): void {
        SetEndpoint($sDir, $ipsecPath, [$ipsec]);
        SetEndpoint($sDir, $wireguardPath, [$wireguard]);
    };
    $frankfurt = $ipsec;
    $frankfurt['id'] = $frankfurtResource;
    $frankfurt['properties']['name'] = 'Frankfurt IPsec';
    $frankfurt['properties']['tier'] = 'STANDARD_HA';
    $frankfurt['properties']['gatewayIP'] = '203.0.113.12';
    $frankfurt['properties']['connections'] = [
        ['datacenterId' => SECOND_VDC, 'lanId' => '2', 'ipv4CIDR' => '10.40.0.7/24'],
    ];
    SetEndpoint($sDir, 'vpn.de-fra.localhost:8443'.$ipsecPath, [$frankfurt]);
    $frankfurtWireGuard = $wireguard;
    $frankfurtWireGuard['id'] = $frankfurtWireGuardResource;
    $frankfurtWireGuard['properties']['name'] = 'Frankfurt WireGuard';
    $frankfurtWireGuard['properties']['tier'] = 'PREMIUM';
    $frankfurtWireGuard['properties']['gatewayIP'] = '203.0.113.13';
    $frankfurtWireGuard['properties']['interfaceIPv4CIDR'] = '10.40.0.253/30';
    $frankfurtWireGuard['properties']['connections'] = [
        ['datacenterId' => SECOND_VDC, 'lanId' => '2', 'ipv4CIDR' => '10.40.0.8/24'],
    ];
    SetEndpoint($sDir, 'vpn.de-fra.localhost:8443'.$wireguardPath, [$frankfurtWireGuard]);
    $conf = FixtureXml(file_get_contents("$sDir/conf/params.local.xml"));
    $conf->ionos_products = 'compute,vpn';
    $conf->ionos_api_bases = 'https://127.0.0.1:8443,'
        .'https://vpn.de-txl.localhost:8443,'
        .'https://vpn.de-fra.localhost:8443';
    $conf->ionos_page_size = '1';
    $conf->asXML("$sDir/conf/params.local.xml");

    $gateway = static fn (string $resource, ?int $parent = null) => One(
        'SELECT CloudVpnGateway WHERE cloud_id = :cloud AND provider_resource_id = :resource',
        ['cloud' => $parent ?? $iCloud, 'resource' => $resource],
    );
    $lan = static fn (int $gateway, string $resource, ?int $parent = null) => One(
        'SELECT CloudVpnGatewayLan AS a JOIN CloudLan AS l ON a.cloud_lan_id = l.id'
        .' WHERE a.vpn_gateway_id = :gateway AND l.cloud_id = :cloud AND l.provider_resource_id = :resource',
        ['gateway' => $gateway, 'cloud' => $parent ?? $iCloud, 'resource' => $resource],
    );
    $key = static function (string $address) use ($bBridge, $iOrg): int|string {
        if (!$bBridge) {
            return $address;
        }
        $ipv6 = str_contains($address, ':');
        $packed = inet_pton($address) ?: throw new \RuntimeException('Invalid IP.');
        $literal = $ipv6 ? implode(':', str_split(bin2hex($packed), 4)) : $address;
        $class = $ipv6 ? 'IPv6Address' : 'IPv4Address';
        $attribute = $ipv6 ? 'ip_text' : 'ip';
        return (int) One(
            "SELECT $class WHERE org_id = :org AND $attribute = :ip",
            ['org' => $iOrg, 'ip' => $literal]
        )->GetKey();
    };
    $field = $bBridge ? 'ipaddress_id' : 'address';
    $endpoint = $bBridge ? 'public_endpoint_id' : 'public_endpoint';
    $assignment = static function (string $class, string $parent, int $id, string $host) use ($field, $key): int {
        $row = One(
            "SELECT $class WHERE $parent = :parent AND $field = :host",
            ['parent' => $id, 'host' => $key($host)]
        );
        return (int) $row->GetKey();
    };
    $reservedIpsec = CreateFixtureObject('CloudIpsecGateway', ['org_id' => $iOrg, 'cloud_id' => $iCloud,
        'provider_resource_id' => $ipsecResource, 'name' => 'Reserved IPsec gateway']);
    $reservedWireGuard = CreateFixtureObject('CloudWireGuardGateway', ['org_id' => $iOrg, 'cloud_id' => $iCloud,
        'provider_resource_id' => $wireguardResource, 'name' => 'Reserved WireGuard gateway']);
    $commonLocks = ['cloud_id', 'provider_resource_id', 'org_id', 'name', 'ionos_tier', $endpoint];
    $ipsecLocks = [...$commonLocks, 'ike_version'];
    $wireGuardLocks = [...$commonLocks, 'listen_port'];
    VerifyFixtureFieldLocks(MetaModel::GetObject('CloudIpsecGateway', $reservedIpsec), $ipsecLocks, false);
    VerifyFixtureFieldLocks(MetaModel::GetObject('CloudWireGuardGateway', $reservedWireGuard), $wireGuardLocks, false);
    $publish();
    RunCollector($sDir, true);
    $abstractSources = new DBObjectSet(
        DBObjectSearch::FromOQL("SELECT SynchroDataSource WHERE scope_class = 'CloudVpnGateway'")
    );
    Verify($abstractSources->Count() === 0, 'Only concrete gateway classes may have a native import source.');
    foreach ($classes as $class) {
        $source = One('SELECT SynchroDataSource WHERE scope_class = :class', ['class' => $class]);
        $attributes = $source->Get('attribute_list');
        $sourceKeys = [];
        while ($attribute = $attributes->Fetch()) {
            Verify($attribute->Get('attcode') !== 'ionos_status', "Unexpected provider status mapping for $class.");
            if ($attribute->Get('reconcile')) {
                $sourceKeys[] = $attribute->Get('attcode');
            }
        }
        sort($sourceKeys);
        Verify($sourceKeys === ['cloud_id', 'provider_resource_id'], "Expected native business keys for $class.");
    }
    $ipsecRow = $gateway($ipsecResource);
    $wireguardRow = $gateway($wireguardResource);
    $ipsecId = (int) $ipsecRow->GetKey();
    $wireguardId = (int) $wireguardRow->GetKey();
    VerifyFixtureFieldLocks($ipsecRow, $ipsecLocks, true);
    VerifyFixtureFieldLocks($wireguardRow, $wireGuardLocks, true);
    foreach ([$ipsecRow, $wireguardRow] as $managedGateway) {
        Verify(
            ($managedGateway->GetAttributeFlags('description') & (OPT_ATT_SLAVE | OPT_ATT_READONLY)) === 0,
            'A synchronized VPN gateway must allow manual description edits.'
        );
    }
    $lan2 = (int) $lan($ipsecId, '2')->GetKey();
    $lan3 = (int) $lan($ipsecId, '3')->GetKey();
    $wgLan2 = (int) $lan($wireguardId, '2')->GetKey();
    $ipsecKey = "$sUuid/$ipsecResource";
    $wireguardKey = "$sUuid/$wireguardResource";
    $frankfurtKey = SECOND_VDC."/$frankfurtResource";
    $frankfurtId = (int) $gateway($frankfurtResource, $iOtherCloud)->GetKey();
    Verify(
        $reservedIpsec === $ipsecId && $reservedWireGuard === $wireguardId
        && $ipsecRow->Get('name') === 'Fixture IPsec' && $wireguardRow->Get('name') === 'Fixture WireGuard'
        && $gateway($frankfurtResource, $iOtherCloud)->Get('name') === 'Frankfurt IPsec'
        && $gateway($frankfurtWireGuardResource, $iOtherCloud)->Get('name') === 'Frankfurt WireGuard',
        'Both concrete sources must adopt their reservations and create the newly reported Frankfurt gateways.'
    );
    VerifyNativeReplica('CloudIpsecGateway', $ipsecId, $ipsecKey);
    VerifyNativeReplica('CloudIpsecGateway', $frankfurtId, $frankfurtKey);
    VerifyNativeReplica('CloudWireGuardGateway', $wireguardId, $wireguardKey);
    VerifyNativeReplica('CloudVpnGatewayLan', $lan2, "$ipsecKey/2");
    VerifyNativeReplica(
        'CloudVpnGatewayLan',
        (int) $lan($frankfurtId, '2', $iOtherCloud)->GetKey(),
        "$frankfurtKey/2"
    );
    Verify(
        get_class($ipsecRow) === 'CloudIpsecGateway' && get_class($wireguardRow) === 'CloudWireGuardGateway',
        'A query on the abstract class must return both concrete gateway types.'
    );
    $berlinCloud = MetaModel::GetObject('Cloud', $ipsecRow->Get('cloud_id'));
    $frankfurtCloud = MetaModel::GetObject('Cloud', $gateway($frankfurtResource, $iOtherCloud)->Get('cloud_id'));
    $frankfurtWireGuardId = (int) $gateway($frankfurtWireGuardResource, $iOtherCloud)->GetKey();
    $testedGateways = array_flip([$ipsecId, $wireguardId, $frankfurtId, $frankfurtWireGuardId]);
    foreach (
        [[$berlinCloud, $ipsecId, $wireguardId],
        [$frankfurtCloud, $frankfurtId, $frankfurtWireGuardId]] as [$owner, $ipsecCi, $wireGuardCi]
    ) {
        $resources = $owner->Get('cloud_network_resources_list')->GetColumnAsArray('finalclass');
        $vpnResources = array_intersect_key($resources, $testedGateways);
        $expected = [$ipsecCi => 'CloudIpsecGateway', $wireGuardCi => 'CloudWireGuardGateway'];
        ksort($vpnResources);
        ksort($expected);
        Verify(
            $vpnResources === $expected
                && in_array('CloudLan', $resources, true),
            'Each Cloud must list its own LANs and both concrete VPN gateways together.'
        );
    }
    Verify(
        MetaModel::GetObject('Location', $berlinCloud->Get('location_id'))->Get('name') === 'de/txl'
        && MetaModel::GetObject('Location', $frankfurtCloud->Get('location_id'))->Get('name') === 'de/fra/2',
        'Each VPN gateway must expose its site through its owning VDC and share that site with the connected LAN.'
    );
    Verify(
        (string) $ipsecRow->Get($endpoint) === (string) $key('203.0.113.10')
        && (string) $wireguardRow->Get($endpoint) === (string) $key('203.0.113.11')
        && $ipsecRow->Get('ike_version') === 'IKEv2' && (int) $wireguardRow->Get('listen_port') === 51820
        && $ipsecRow->Get('description') === $ipsec['properties']['description'],
        'Expected endpoint roles, protocol details and provider metadata.'
    );
    Verify(
        $ipsecRow->Get('ionos_tier') === 'STANDARD' && $wireguardRow->Get('ionos_tier') === 'ENHANCED'
        && $gateway($frankfurtResource, $iOtherCloud)->Get('ionos_tier') === 'STANDARD_HA'
        && $gateway($frankfurtWireGuardResource, $iOtherCloud)->Get('ionos_tier') === 'PREMIUM',
        'Both gateway sources must preserve the reported tier codes on adopted and newly created CIs.'
    );
    $lanAddress = 'CloudVpnGatewayLanAddress';
    $interface = 'CloudVpnGatewayInterfaceAddress';
    $oldIp = $key('10.20.0.7');
    $old = $assignment($lanAddress, 'attachment_id', $lan2, '10.20.0.7');
    $stable = $assignment($lanAddress, 'attachment_id', $lan3, '10.30.0.9');
    $wgV4 = $assignment($lanAddress, 'attachment_id', $wgLan2, '10.20.0.8');
    $wgV6 = $assignment($lanAddress, 'attachment_id', $wgLan2, '2001:db8:20::8');
    $wgInterface = $assignment($interface, 'vpn_gateway_id', $wireguardId, '172.16.0.1');
    VerifyNativeReplica($lanAddress, $old, "$ipsecKey/2/10.20.0.7");
    VerifyNativeReplica($lanAddress, $wgV6, "$wireguardKey/2/2001:db8:20::8");
    VerifyNativeReplica($interface, $wgInterface, "$wireguardKey/172.16.0.1");
    if ($bBridge) {
        $nat = One('SELECT CloudNatGatewayPublicAddress AS a JOIN CloudNatGateway AS g ON a.nat_gateway_id = g.id'
            .' WHERE g.cloud_id = :cloud AND g.provider_resource_id = :id', ['cloud' => $iCloud, 'id' => $natId]);
        Verify(
            (int) $nat->Get('ipaddress_id') === (int) $ipsecRow->Get($endpoint),
            'VPN and NAT must share the same public host.'
        );
        $host = MetaModel::GetObject('IPv4Address', $oldIp);
        VerifyNativeReplica('IPv4Address', (int) $oldIp, "$iOrg/10.20.0.7");
    }
    Verify(
        $wireguardRow->Get('interface_addresses_list')->Count() === 1,
        'Expected one WireGuard interface assignment.'
    );

    $initialDescriptions = [$ipsecRow->Get('description'), $wireguardRow->Get('description')];
    $ipsec['properties']['connections'] = array_reverse($ipsec['properties']['connections']);
    $ipsec['metadata']['status'] = 'FAILED';
    $wireguard['metadata']['status'] = 'FAILED';
    $ipsec['properties']['tier'] = 'ENHANCED_HA';
    $wireguard['properties']['tier'] = 'PREMIUM_HA';
    $ipsec['properties']['description'] = 'Updated IPsec inventory';
    $wireguard['properties']['description'] = 'Updated WireGuard inventory';
    $publish();
    RunCollector($sDir, true);
    Verify(
        $gateway($ipsecResource)->Get('ionos_tier') === 'ENHANCED_HA'
        && $gateway($wireguardResource)->Get('ionos_tier') === 'PREMIUM_HA',
        'The native sources must update the tiers on the existing IPsec and WireGuard gateways.'
    );
    $expectedDescriptions = [
        $initialDescriptions[0] ?: $ipsec['properties']['description'],
        $initialDescriptions[1] ?: $wireguard['properties']['description'],
    ];
    Verify(
        [
            $gateway($ipsecResource)->Get('description'),
            $gateway($wireguardResource)->Get('description')
        ] === $expectedDescriptions,
        'The native write-if-empty policy must populate empty descriptions and preserve established ones.'
    );
    Verify(
        (int) $gateway($ipsecResource)->GetKey() === $ipsecId && (int) $gateway(
            $wireguardResource
        )->GetKey() === $wireguardId
        && (int) $lan($ipsecId, '2')->GetKey() === $lan2 && (int) $lan($ipsecId, '3')->GetKey() === $lan3
        && (int) $lan($wireguardId, '2')->GetKey() === $wgLan2
        && $assignment($lanAddress, 'attachment_id', $lan2, '10.20.0.7') === $old
        && $assignment($lanAddress, 'attachment_id', $lan3, '10.30.0.9') === $stable
        && $assignment($lanAddress, 'attachment_id', $wgLan2, '10.20.0.8') === $wgV4
        && $assignment($lanAddress, 'attachment_id', $wgLan2, '2001:db8:20::8') === $wgV6
        && $assignment($interface, 'vpn_gateway_id', $wireguardId, '172.16.0.1') === $wgInterface
        && $key('10.20.0.7') === $oldIp,
        'Reordering connections must retain the original CI, attachment, host and assignment IDs.'
    );

    $manual = CreateFixtureObject($lanAddress, ['attachment_id' => $lan2, $field => $key('10.20.0.8')]);
    $originalEndpoint = $key('203.0.113.11');
    if ($bBridge) {
        $shared = CreateFixtureObject($interface, ['vpn_gateway_id' => $wireguardId, $field => $oldIp]);
    }
    $frankfurt['properties']['gatewayIP'] = '203.0.113.26';
    SetEndpoint($sDir, 'vpn.de-fra.localhost:8443'.$ipsecPath, [$frankfurt]);
    $wireguard['properties']['gatewayIP'] = '203.0.113.25';
    $ipsec['properties']['name'] = 'Fixture IPsec renamed';
    $ipsec['properties']['connections'][1]['ipv4CIDR'] = '10.20.0.17/24';
    $ipsec['properties']['connections'][0]['ipv4CIDR'] = '10.30.0.9/25';
    $publish();
    RunCollector($sDir, true);
    $new = $assignment($lanAddress, 'attachment_id', $lan2, '10.20.0.17');
    $manualRow = MetaModel::GetObject($lanAddress, $manual);
    Verify(
        (int) $gateway($ipsecResource)->GetKey() === $ipsecId
        && $gateway($ipsecResource)->Get('name') === 'Fixture IPsec renamed'
        && (string) $gateway($ipsecResource)->Get($endpoint) === (string) $key('203.0.113.10')
        && $assignment($lanAddress, 'attachment_id', $lan3, '10.30.0.9') === $stable
        && $assignment($lanAddress, 'attachment_id', $lan2, '10.20.0.7') === $old
        && (string) $manualRow->Get($field) === (string) $key('10.20.0.8'),
        'Replacing an imported host must keep the gateway, the other LAN address and the manual assignment.'
    );
    $manualReplicas = new DBObjectSet(
        DBObjectSearch::FromOQL("SELECT SynchroReplica WHERE dest_class = :class AND dest_id = :id"),
        [],
        ['class' => $lanAddress, 'id' => $manual]
    );
    Verify($manualReplicas->Count() === 0, 'An unrelated manual VPN address must stay unmanaged.');
    Verify(
        (string) $gateway($wireguardResource)->Get($endpoint) === (string) $key('203.0.113.25')
        && (string) $gateway($frankfurtResource, $iOtherCloud)->Get($endpoint) === (string) $key('203.0.113.26'),
        'Each native VPN source must update the locked public endpoint when its provider address changes.'
    );
    if ($bBridge) {
        $natAddress = MetaModel::GetObject('CloudNatGatewayPublicAddress', $nat->GetKey());
        Verify(
            (int) $natAddress->Get('ipaddress_id') === (int) $gateway($ipsecResource)->Get($endpoint)
            && (int) MetaModel::GetObject($interface, $shared)->Get('ipaddress_id') === $oldIp
            && $key('10.20.0.7') === $oldIp && $key('203.0.113.11') === $originalEndpoint,
            'Unchanged NAT/IPsec references, manual assignments and previously reported TeemIP hosts must survive.'
        );
    }

    // Inject a contradictory API response to exercise scope isolation.
    $conflict = $ipsec;
    $conflict['properties']['name'] = 'Conflicting Berlin IPsec report';
    SetEndpoint($sDir, $ipsecPath, [$conflict]);
    $conflict['properties']['name'] = 'Conflicting Frankfurt IPsec report';
    SetEndpoint($sDir, 'vpn.de-fra.localhost:8443'.$ipsecPath, [$conflict]);
    $wireguard['properties']['name'] = 'WireGuard during conflicting IPsec reports';
    SetEndpoint($sDir, $wireguardPath, [$wireguard]);
    $output = RunCollector($sDir, false);
    Verify(
        str_contains($output, 'de-fra/ipsec') && str_contains(
            $output,
            'de-txl/ipsec'
        ) && str_contains($output, $ipsecKey),
        'Conflicting reports must identify both API collections and the shared gateway identity.'
    );
    Verify(
        $gateway($ipsecResource)->Get('name') === 'Fixture IPsec renamed'
        && $gateway($frankfurtResource, $iOtherCloud)->Get('name') === 'Frankfurt IPsec'
        && $gateway($wireguardResource)->Get('name') === 'WireGuard during conflicting IPsec reports',
        'Conflicting reports of one gateway must preserve both IPsec inventories while WireGuard reconciles.'
    );
    SetEndpoint($sDir, 'vpn.de-fra.localhost:8443'.$ipsecPath, [$frankfurt]);

    $incomplete = $ipsec;
    $incomplete['properties']['name'] = 'Incomplete IPsec';
    $second = $incomplete;
    $second['id'] = '0bf477a1-3492-45bf-983e-80788c7eeb2b';
    SetEndpoint($sDir, $ipsecPath, [$incomplete, $second], pageTwoStatus: 403);
    $wireguard['properties']['name'] = 'WireGuard after page failure';
    SetEndpoint($sDir, $wireguardPath, [$wireguard]);
    $output = RunCollector($sDir, false);
    Verify(
        str_contains($output, 'de-txl/ipsec') && str_contains($output, '1 pages read'),
        'Expected an explicit second-page failure for IPsec.'
    );
    Verify(
        $gateway($ipsecResource)->Get('name') === 'Fixture IPsec renamed'
        && $gateway($wireguardResource)->Get('name') === 'WireGuard after page failure',
        'A failed page must preserve its scope while WireGuard still reconciles.'
    );

    $incomplete['properties']['connections'][0]['lanId'] = '999';
    SetEndpoint($sDir, $ipsecPath, [$incomplete]);
    $wireguard['properties']['name'] = 'WireGuard after bad LAN';
    SetEndpoint($sDir, $wireguardPath, [$wireguard]);
    $output = RunCollector($sDir, false);
    Verify(
        str_contains($output, 'de-txl/ipsec') && str_contains($output, $ipsecResource)
            && str_contains($output, 'unresolved or duplicate LAN'),
        'Expected the invalid gateway reference to be reported.'
    );
    Verify(
        $gateway($ipsecResource)->Get('name') === 'Fixture IPsec renamed'
        && (int) $lan($ipsecId, '2')->GetKey() === $lan2 && (int) $lan($ipsecId, '3')->GetKey() === $lan3
        && $assignment($lanAddress, 'attachment_id', $lan2, '10.20.0.17') === $new
        && $assignment($lanAddress, 'attachment_id', $lan3, '10.30.0.9') === $stable
        && $gateway($wireguardResource)->Get('name') === 'WireGuard after bad LAN',
        'An invalid LAN must preserve its scope while WireGuard still reconciles.'
    );
    if ($bBridge) {
        $outsideSubnet = $ipsec;
        $outsideSubnet['properties']['name'] = 'IPsec outside managed subnet';
        $outsideSubnet['properties']['connections'][0]['ipv4CIDR'] = '10.44.0.7/24';
        SetEndpoint($sDir, $ipsecPath, [$outsideSubnet]);
        $wireguard['properties']['name'] = 'WireGuard after missing subnet';
        SetEndpoint($sDir, $wireguardPath, [$wireguard]);
        RunCollector($sDir, true);
        Verify(
            $gateway($ipsecResource)->Get('name') === 'IPsec outside managed subnet'
            && $gateway($wireguardResource)->Get('name') === 'WireGuard after missing subnet'
            && (int) MetaModel::GetObject('IPv4Address', $key('10.44.0.7'))->Get('subnet_id') === 0
            && $assignment($lanAddress, 'attachment_id', $lan3, '10.44.0.7') > 0,
            'The VPN attachment must reference the IPv4 host even before its subnet exists.'
        );
    }
    // The regional service still reports the gateway while Compute hides its local VDC.
    $vdcItems = json_decode(
        file_get_contents("$sDir/pages.json") ?: throw new \RuntimeException('Missing pages.'),
        true,
        flags: JSON_THROW_ON_ERROR
    )['/datacenters']['items'];
    $visibleVdcs = array_values(array_filter($vdcItems, static fn (array $item): bool => $item['id'] !== $sUuid));
    SetEndpoint($sDir, '/datacenters', $visibleVdcs);
    $lastName = $gateway($ipsecResource)->Get('name');
    $ipsec['properties']['name'] = 'IPsec updated during visibility gap';
    $publish();
    $output = RunCollector($sDir, true);
    Verify(
        str_contains($output, "de-txl/ipsec: Skipping gateway $ipsecResource. VDC $sUuid")
        && (int) $gateway($ipsecResource)->GetKey() === $ipsecId && $gateway($ipsecResource)->Get('name') === $lastName
        && (int) $lan($ipsecId, '2')->GetKey() === $lan2 && $assignment(
            $lanAddress,
            'attachment_id',
            $lan2,
            '10.20.0.17'
        ) === $new
        && $assignment($interface, 'vpn_gateway_id', $wireguardId, '172.16.0.1') === $wgInterface,
        'A VDC outside Compute visibility must leave existing gateways and their assignments intact.'
    );
    SetEndpoint($sDir, '/datacenters', $vdcItems);
    RunCollector($sDir, true);
    Verify(
        (int) $gateway($ipsecResource)->GetKey() === $ipsecId
        && $gateway($ipsecResource)->Get('name') === $ipsec['properties']['name']
        && (int) $lan($ipsecId, '2')->GetKey() === $lan2,
        'Restored VDC visibility must update the original VPN gateway and preserve its LAN attachment.'
    );

    VerifyVpnConnections($sDir, $ipsecResource, $wireguardResource, $ipsecId, $wireguardId);

    SetEndpoint($sDir, $ipsecPath, []);
    SetEndpoint($sDir, $wireguardPath, []);
    SetEndpoint($sDir, 'vpn.de-fra.localhost:8443'.$ipsecPath, []);
    SetEndpoint($sDir, 'vpn.de-fra.localhost:8443'.$wireguardPath, []);
    RunCollector($sDir, true);
    Verify(
        (int) $gateway($ipsecResource)->GetKey() === $ipsecId && (int) $gateway(
            $wireguardResource
        )->GetKey() === $wireguardId
        && (int) $gateway($frankfurtResource, $iOtherCloud)->GetKey() === $frankfurtId
        && $assignment($lanAddress, 'attachment_id', $lan2, '10.20.0.17') === $new
        && $assignment($interface, 'vpn_gateway_id', $wireguardId, '172.16.0.1') === $wgInterface,
        'A complete empty inventory must retain the gateways and their previous relationships.'
    );
    echo "Native VPN replicas, adoption, regional and protocol isolation, scoped hosts, retries and"
        ." retention passed.\n";
}

/**
 * Exercise native per-gateway child imports, an incomplete page and confirmed withdrawal.
 *
 * @throws \OQLException If iTop cannot parse the fixture query.
 * @throws \JsonException If JSON processing fails.
 * @throws \RuntimeException If a fixture check fails.
 */
function VerifyVpnConnections(string $sDir, string $sIpsec, string $sWireguard, int $iIpsecId, int $iWireguardId): void
{
    $peerPath = "/wireguardgateways/$sWireguard/peers";
    $tunnelPath = "/ipsecgateways/$sIpsec/tunnels";
    $peer = ['id' => 'a66ed908-ec6f-4e31-b83f-3e4eb1d7964b', 'type' => 'wireguardpeer', 'properties' => [
        'name' => 'Berlin office', 'description' => 'Provider description', 'endpoint' => [
            'host' => 'vpn.example.org',
            'port' => 51820
        ],
        'allowedIPs' => ['198.51.100.0/24', '2001:db8:20::/64'],
    ]];
    $tunnel = ['id' => '52644c38-0ac8-49f7-b826-19e9577a611a', 'type' => 'ipsectunnel', 'properties' => [
        'name' => 'Berlin office', 'remoteHost' => '203.0.113.75', 'cloudNetworkCIDRs' => ['192.0.2.0/24'],
        'peerNetworkCIDRs' => ['198.51.100.0/24'],
    ]];
    SetEndpoint($sDir, $peerPath, [$peer]);
    SetEndpoint($sDir, $tunnelPath, [$tunnel]);
    RunCollector($sDir, true);
    $lookup = 'SELECT CloudVpnConnection WHERE vpn_gateway_id = :gateway AND provider_resource_id = :uuid';
    $peerKey = ['gateway' => $iWireguardId, 'uuid' => $peer['id']];
    $tunnelKey = ['gateway' => $iIpsecId, 'uuid' => $tunnel['id']];
    $peerCi = One($lookup, $peerKey);
    $tunnelCi = One($lookup, $tunnelKey);
    $peerId = (int) $peerCi->GetKey();
    $tunnelId = (int) $tunnelCi->GetKey();
    Verify(
        get_class($peerCi) === 'CloudWireGuardPeer' && get_class($tunnelCi) === 'CloudIpsecTunnel'
        && $peerCi->Get('endpoint_host') === 'vpn.example.org' && (int) $peerCi->Get('endpoint_port') === 51820
        && $tunnelCi->Get('local_cidrs') === '192.0.2.0/24' && $tunnelCi->Get('remote_cidrs') === '198.51.100.0/24',
        'Each protocol must resolve its own gateway and keep its endpoint and prefix roles.'
    );
    foreach ([[$iWireguardId, $peerId], [$iIpsecId, $tunnelId]] as [$gatewayId, $connectionId]) {
        $children = MetaModel::GetObject('CloudVpnGateway', $gatewayId)->Get('connections_list');
        Verify(
            $children->Count() === 1 && (int) $children->Fetch()->GetKey() === $connectionId,
            'Each gateway must display its own connection.'
        );
    }
    $peerCi->Set('description', 'Operator description');
    $peerCi->DBUpdate();
    $prefixes = $peerCi->Get('remote_cidrs');
    $peer['properties']['allowedIPs'] = array_reverse($peer['properties']['allowedIPs']);
    $peer['properties']['name'] = 'Renamed office';
    SetEndpoint($sDir, $peerPath, [$peer]);
    RunCollector($sDir, true);
    $updated = One($lookup, $peerKey);
    Verify(
        (int) $updated->GetKey() === $peerId && $updated->Get('name') === 'Renamed office'
        && $updated->Get('description') === 'Operator description' && $updated->Get('remote_cidrs') === $prefixes,
        'Rename and prefix reordering must preserve identity, the manual description and the normalized networks.'
    );

    ExpireFixtureReplica('CloudWireGuardPeer', $peerId, 604800);
    ExpireFixtureReplica('CloudIpsecTunnel', $tunnelId, 604800);
    $extra = $peer;
    $extra['id'] = 'f1785d60-710c-4919-8c8a-8119514e63c1';
    SetEndpoint($sDir, $peerPath, [$extra, $peer], pageTwoStatus: 403);
    SetEndpoint($sDir, $tunnelPath, []);
    RunCollector($sDir, false);
    Verify(
        (int) One($lookup, $peerKey)->GetKey() === $peerId
        && MetaModel::GetObject('CloudIpsecTunnel', $tunnelId, false) === null,
        'A failed peer page must preserve that gateway while a complete tunnel withdrawal expires.'
    );
    SetEndpoint($sDir, $peerPath, []);
    RunCollector($sDir, true);
    Verify(
        MetaModel::GetObject('CloudWireGuardPeer', $peerId, false) === null,
        'A complete empty list must expire the missing peer.'
    );
    $sources = new DBObjectSet(DBObjectSearch::FromOQL(
        "SELECT SynchroDataSource WHERE scope_class IN ('CloudWireGuardPeer','CloudIpsecTunnel')"
    ));
    Verify(
        $sources->Count() === 2,
        'Used empty sources must remain, while gateways with no observed children need no source.'
    );
}
