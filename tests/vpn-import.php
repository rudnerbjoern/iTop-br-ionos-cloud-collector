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

/** Verify scope isolation, reconciliation, address representation and retention. */
function verifyVpnImport(string $dir, string $uuid, int $cloud, int $otherCloud, int $org, bool $bridge): void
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
    setEndpoint($dir, "/datacenters/$uuid/natgateways", [['id' => $natId, 'type' => 'natgateway',
        'properties' => ['name' => 'Shared VPN endpoint', 'publicIps' => ['203.0.113.10'], 'lans' => []]]]);
    setEndpoint($dir, "/datacenters/$uuid/networkloadbalancers", []);
    setEndpoint($dir, '/datacenters/'.SECOND_VDC.'/networkloadbalancers', []);
    setEndpoint($dir, "/datacenters/$uuid/lans", $lans);
    setEndpoint($dir, '/datacenters/'.SECOND_VDC.'/lans', [$lans[0], $lans[1]]);
    foreach (['CloudVpnGateway', 'CloudVpnGatewayLan', 'CloudVpnGatewayLanAddress', 'CloudVpnGatewayInterfaceAddress'] as $class) {
        verify(!MetaModel::IsValidAttCode($class, 'ionos_source_key') && !MetaModel::IsValidAttCode($class, 'ionos_synced_ip_id'),
            "VPN import ownership must stay in the native replica for $class.");
    }
    $classes = ['CloudIpsecGateway', 'CloudWireGuardGateway'];
    verify(MetaModel::IsAbstract('CloudVpnGateway') && !MetaModel::IsValidAttCode('CloudVpnGateway', 'protocol')
        && !MetaModel::IsValidAttCode('CloudVpnGateway', 'source_namespace'), 'Expected the abstract VPN gateway base.');
    foreach ($classes as $class) {
        $keys = MetaModel::GetReconcKeys($class);
        sort($keys);
        verify(!MetaModel::IsValidAttCode($class, 'ionos_status'), "The VPN inventory model must omit provider runtime status on $class.");
        verify(!MetaModel::IsAbstract($class) && $keys === ['cloud_id', 'provider_resource_id'],
            "Expected Cloud and provider resource ID to identify $class.");
        verify(MetaModel::IsValidAttCode($class, 'public_endpoint_id') === $bridge
            && MetaModel::IsValidAttCode($class, 'public_endpoint') === !$bridge,
            "The public endpoint of $class must follow the installed address model.");
    }
    verify(MetaModel::GetAttributeDef('CloudVpnGatewayLan', 'vpn_gateway_id')->GetTargetClass() === 'CloudVpnGateway'
        && MetaModel::GetAttributeDef('CloudVpnGatewayInterfaceAddress', 'vpn_gateway_id')->GetTargetClass() === 'CloudWireGuardGateway',
        'LANs must support both gateway types and interface addresses must belong to WireGuard.');
    verify(!MetaModel::IsValidAttCode('CloudWireGuardGateway', 'ike_version') && !MetaModel::IsValidAttCode('CloudIpsecGateway', 'listen_port')
        && !MetaModel::IsValidAttCode('CloudIpsecGateway', 'interface_addresses_list'), 'Protocol attributes must belong to their concrete classes.');
    verify(!MetaModel::IsValidAttCode('CloudVpnGateway', 'ionos_region'), 'Read VPN locations from the owning Cloud.');
    if ($bridge) {
        foreach (['203.0.113.0', '10.20.0.0', '10.30.0.0', '10.40.0.0', '172.16.0.0'] as $first) {
            $subnets = new DBObjectSet(DBObjectSearch::FromOQL(
                'SELECT IPv4Subnet WHERE org_id = :org AND ip = :ip'), [], ['org' => $org, 'ip' => $first]);
            if ($subnets->Count() === 1) {
                continue; // Earlier network fixtures can provide the same host subnet.
            }
            $last = substr($first, 0, -1).'255';
            $block = natFixtureObject('IPv4Block', ['org_id' => $org, 'name' => "VPN block $first",
                'firstip' => $first, 'lastip' => $last]);
            natFixtureObject('IPv4Subnet', ['org_id' => $org, 'name' => "VPN subnet $first",
                'ip' => $first, 'mask' => '255.255.255.0', 'block_id' => $block]);
            if ($first !== '203.0.113.0') {
                manualIpLink($first === '10.40.0.0' ? $otherCloud : $cloud, $block);
            }
        }
        $block = natFixtureObject('IPv6Block', ['org_id' => $org, 'name' => 'VPN IPv6 block',
            'firstip' => '2001:db8:20::', 'lastip' => '2001:db8:20:0:ffff:ffff:ffff:ffff']);
        $subnet = natFixtureObject('IPv6Subnet', ['org_id' => $org, 'name' => 'VPN IPv6 subnet',
            'ip' => '2001:db8:20::', 'mask' => 64, 'block_id' => $block]);
        manualIpLink($cloud, $subnet);
    }
    $ipsec = ['id' => $ipsecResource, 'metadata' => ['status' => 'AVAILABLE'], 'properties' => [
        'name' => 'Fixture IPsec', 'description' => 'Site-to-site fixture', 'gatewayIP' => '203.0.113.10',
        'version' => 'IKEv2', 'tier' => 'STANDARD', 'connections' => [
            ['datacenterId' => $uuid, 'lanId' => '2', 'ipv4CIDR' => '10.20.0.7/24'],
            ['datacenterId' => $uuid, 'lanId' => '3', 'ipv4CIDR' => '10.30.0.9/24'],
        ],
    ]];
    $wireguard = ['id' => $wireguardResource, 'metadata' => ['status' => 'AVAILABLE'], 'properties' => [
        'name' => 'Fixture WireGuard', 'gatewayIP' => '203.0.113.11', 'listenPort' => 51820,
        'interfaceIPv4CIDR' => '172.16.0.1/30', 'tier' => 'ENHANCED', 'connections' => [
            ['datacenterId' => $uuid, 'lanId' => '2', 'ipv4CIDR' => '10.20.0.8/24',
                'ipv6CIDR' => '2001:db8:20::8/64'],
        ],
    ]];
    $ipsecPath = '/ipsecgateways';
    $wireguardPath = '/wireguardgateways';
    $publish = static function () use ($dir, $ipsecPath, $wireguardPath, &$ipsec, &$wireguard): void {
        setEndpoint($dir, $ipsecPath, [$ipsec]);
        setEndpoint($dir, $wireguardPath, [$wireguard]);
    };
    $frankfurt = $ipsec;
    $frankfurt['id'] = $frankfurtResource;
    $frankfurt['properties']['name'] = 'Frankfurt IPsec';
    $frankfurt['properties']['tier'] = 'STANDARD_HA';
    $frankfurt['properties']['gatewayIP'] = '203.0.113.12';
    $frankfurt['properties']['connections'] = [
        ['datacenterId' => SECOND_VDC, 'lanId' => '2', 'ipv4CIDR' => '10.40.0.7/24'],
    ];
    setEndpoint($dir, 'vpn.de-fra.localhost:8443'.$ipsecPath, [$frankfurt]);
    $frankfurtWireGuard = $wireguard;
    $frankfurtWireGuard['id'] = $frankfurtWireGuardResource;
    $frankfurtWireGuard['properties']['name'] = 'Frankfurt WireGuard';
    $frankfurtWireGuard['properties']['tier'] = 'PREMIUM';
    $frankfurtWireGuard['properties']['gatewayIP'] = '203.0.113.13';
    $frankfurtWireGuard['properties']['interfaceIPv4CIDR'] = '10.40.0.253/30';
    $frankfurtWireGuard['properties']['connections'] = [
        ['datacenterId' => SECOND_VDC, 'lanId' => '2', 'ipv4CIDR' => '10.40.0.8/24'],
    ];
    setEndpoint($dir, 'vpn.de-fra.localhost:8443'.$wireguardPath, [$frankfurtWireGuard]);
    $conf = simplexml_load_file("$dir/conf/params.local.xml");
    $conf->ionos_products = 'compute,vpn';
    $conf->ionos_api_bases = 'https://127.0.0.1:8443,https://vpn.de-txl.localhost:8443,https://vpn.de-fra.localhost:8443';
    $conf->ionos_page_size = '1';
    $conf->asXML("$dir/conf/params.local.xml");

    $gateway = static fn (string $resource, ?int $parent = null) => one(
        'SELECT CloudVpnGateway WHERE cloud_id = :cloud AND provider_resource_id = :resource',
        ['cloud' => $parent ?? $cloud, 'resource' => $resource],
    );
    $lan = static fn (int $gateway, string $resource, ?int $parent = null) => one(
        'SELECT CloudVpnGatewayLan AS a JOIN CloudLan AS l ON a.cloud_lan_id = l.id'
        .' WHERE a.vpn_gateway_id = :gateway AND l.cloud_id = :cloud AND l.provider_resource_id = :resource',
        ['gateway' => $gateway, 'cloud' => $parent ?? $cloud, 'resource' => $resource],
    );
    $key = static function (string $address) use ($bridge, $org): int|string {
        if (!$bridge) {
            return $address;
        }
        $ipv6 = str_contains($address, ':');
        $literal = $ipv6 ? implode(':', str_split(bin2hex(inet_pton($address)), 4)) : $address;
        $class = $ipv6 ? 'IPv6Address' : 'IPv4Address';
        $attribute = $ipv6 ? 'ip_text' : 'ip';
        return (int) one("SELECT $class WHERE org_id = :org AND $attribute = :ip", ['org' => $org, 'ip' => $literal])->GetKey();
    };
    $field = $bridge ? 'ipaddress_id' : 'address';
    $endpoint = $bridge ? 'public_endpoint_id' : 'public_endpoint';
    $assignment = static function (string $class, string $parent, int $id, string $host) use ($field, $key): int {
        $row = one("SELECT $class WHERE $parent = :parent AND $field = :host", ['parent' => $id, 'host' => $key($host)]);
        return (int) $row->GetKey();
    };
    $reservedIpsec = natFixtureObject('CloudIpsecGateway', ['org_id' => $org, 'cloud_id' => $cloud,
        'provider_resource_id' => $ipsecResource, 'name' => 'Reserved IPsec gateway']);
    $reservedWireGuard = natFixtureObject('CloudWireGuardGateway', ['org_id' => $org, 'cloud_id' => $cloud,
        'provider_resource_id' => $wireguardResource, 'name' => 'Reserved WireGuard gateway']);
    $commonLocks = ['cloud_id', 'provider_resource_id', 'org_id', 'name', 'ionos_tier', $endpoint];
    $ipsecLocks = [...$commonLocks, 'ike_version'];
    $wireGuardLocks = [...$commonLocks, 'listen_port'];
    verifyGatewayFieldLocks(MetaModel::GetObject('CloudIpsecGateway', $reservedIpsec), $ipsecLocks, false);
    verifyGatewayFieldLocks(MetaModel::GetObject('CloudWireGuardGateway', $reservedWireGuard), $wireGuardLocks, false);
    $publish();
    runCollector($dir, true);
    $abstractSources = new DBObjectSet(DBObjectSearch::FromOQL("SELECT SynchroDataSource WHERE scope_class = 'CloudVpnGateway'"));
    verify($abstractSources->Count() === 0, 'Only concrete gateway classes may have a native import source.');
    foreach ($classes as $class) {
        $source = one('SELECT SynchroDataSource WHERE scope_class = :class', ['class' => $class]);
        $attributes = $source->Get('attribute_list');
        $sourceKeys = [];
        while ($attribute = $attributes->Fetch()) {
            verify($attribute->Get('attcode') !== 'ionos_status', "Unexpected provider status mapping for $class.");
            if ($attribute->Get('reconcile')) {
                $sourceKeys[] = $attribute->Get('attcode');
            }
        }
        sort($sourceKeys);
        verify($sourceKeys === ['cloud_id', 'provider_resource_id'], "Expected native business keys for $class.");
    }
    $ipsecRow = $gateway($ipsecResource);
    $wireguardRow = $gateway($wireguardResource);
    $ipsecId = (int) $ipsecRow->GetKey();
    $wireguardId = (int) $wireguardRow->GetKey();
    verifyGatewayFieldLocks($ipsecRow, $ipsecLocks, true);
    verifyGatewayFieldLocks($wireguardRow, $wireGuardLocks, true);
    foreach ([$ipsecRow, $wireguardRow] as $managedGateway) {
        verify(($managedGateway->GetAttributeFlags('description') & (OPT_ATT_SLAVE | OPT_ATT_READONLY)) === 0,
            'A synchronized VPN gateway must allow manual description edits.');
    }
    $lan2 = (int) $lan($ipsecId, '2')->GetKey();
    $lan3 = (int) $lan($ipsecId, '3')->GetKey();
    $wgLan2 = (int) $lan($wireguardId, '2')->GetKey();
    $ipsecKey = "$uuid/$ipsecResource";
    $wireguardKey = "$uuid/$wireguardResource";
    $frankfurtKey = SECOND_VDC."/$frankfurtResource";
    $frankfurtId = (int) $gateway($frankfurtResource, $otherCloud)->GetKey();
    verify($reservedIpsec === $ipsecId && $reservedWireGuard === $wireguardId
        && $ipsecRow->Get('name') === 'Fixture IPsec' && $wireguardRow->Get('name') === 'Fixture WireGuard'
        && $gateway($frankfurtResource, $otherCloud)->Get('name') === 'Frankfurt IPsec'
        && $gateway($frankfurtWireGuardResource, $otherCloud)->Get('name') === 'Frankfurt WireGuard',
        'Both concrete sources must adopt their reservations and create the newly reported Frankfurt gateways.');
    verifyNativeReplica('CloudIpsecGateway', $ipsecId, $ipsecKey);
    verifyNativeReplica('CloudIpsecGateway', $frankfurtId, $frankfurtKey);
    verifyNativeReplica('CloudWireGuardGateway', $wireguardId, $wireguardKey);
    verifyNativeReplica('CloudVpnGatewayLan', $lan2, "$ipsecKey/2");
    verifyNativeReplica('CloudVpnGatewayLan', (int) $lan($frankfurtId, '2', $otherCloud)->GetKey(),
        "$frankfurtKey/2");
    verify(get_class($ipsecRow) === 'CloudIpsecGateway' && get_class($wireguardRow) === 'CloudWireGuardGateway',
        'A query on the abstract class must return both concrete gateway types.');
    $berlinCloud = MetaModel::GetObject('Cloud', $ipsecRow->Get('cloud_id'));
    $frankfurtCloud = MetaModel::GetObject('Cloud', $gateway($frankfurtResource, $otherCloud)->Get('cloud_id'));
    foreach ([[$berlinCloud, $ipsecId, $wireguardId],
        [$frankfurtCloud, $frankfurtId, (int) $gateway($frankfurtWireGuardResource, $otherCloud)->GetKey()]] as [$owner, $ipsecCi, $wireGuardCi]) {
        $resources = $owner->Get('cloud_network_resources_list')->GetColumnAsArray('finalclass');
        $vpnResources = array_filter($resources, static fn (string $class): bool => is_subclass_of($class, 'CloudVpnGateway'));
        verify($vpnResources == [$ipsecCi => 'CloudIpsecGateway', $wireGuardCi => 'CloudWireGuardGateway']
            && in_array('CloudLan', $resources, true), 'Each Cloud must list its own LANs and both concrete VPN gateways together.');
    }
    verify(MetaModel::GetObject('Location', $berlinCloud->Get('location_id'))->Get('name') === 'de/txl'
        && MetaModel::GetObject('Location', $frankfurtCloud->Get('location_id'))->Get('name') === 'de/fra/2',
        'Each VPN gateway must expose its site through its owning VDC and share that site with the connected LAN.');
    verify((string) $ipsecRow->Get($endpoint) === (string) $key('203.0.113.10')
        && (string) $wireguardRow->Get($endpoint) === (string) $key('203.0.113.11')
        && $ipsecRow->Get('ike_version') === 'IKEv2' && (int) $wireguardRow->Get('listen_port') === 51820
        && $ipsecRow->Get('description') === $ipsec['properties']['description'],
        'Expected endpoint roles, protocol details and provider metadata.');
    verify($ipsecRow->Get('ionos_tier') === 'STANDARD' && $wireguardRow->Get('ionos_tier') === 'ENHANCED'
        && $gateway($frankfurtResource, $otherCloud)->Get('ionos_tier') === 'STANDARD_HA'
        && $gateway($frankfurtWireGuardResource, $otherCloud)->Get('ionos_tier') === 'PREMIUM',
        'Both gateway sources must preserve the reported tier codes on adopted and newly created CIs.');
    $lanAddress = 'CloudVpnGatewayLanAddress';
    $interface = 'CloudVpnGatewayInterfaceAddress';
    $oldIp = $key('10.20.0.7');
    $old = $assignment($lanAddress, 'attachment_id', $lan2, '10.20.0.7');
    $stable = $assignment($lanAddress, 'attachment_id', $lan3, '10.30.0.9');
    $wgV4 = $assignment($lanAddress, 'attachment_id', $wgLan2, '10.20.0.8');
    $wgV6 = $assignment($lanAddress, 'attachment_id', $wgLan2, '2001:db8:20::8');
    $wgInterface = $assignment($interface, 'vpn_gateway_id', $wireguardId, '172.16.0.1');
    verifyNativeReplica($lanAddress, $old, "$ipsecKey/2/10.20.0.7");
    verifyNativeReplica($lanAddress, $wgV6, "$wireguardKey/2/2001:db8:20::8");
    verifyNativeReplica($interface, $wgInterface, "$wireguardKey/172.16.0.1");
    if ($bridge) {
        $nat = one('SELECT CloudNatGatewayPublicAddress AS a JOIN CloudNatGateway AS g ON a.nat_gateway_id = g.id'
            .' WHERE g.cloud_id = :cloud AND g.provider_resource_id = :id', ['cloud' => $cloud, 'id' => $natId]);
        verify((int) $nat->Get('ipaddress_id') === (int) $ipsecRow->Get($endpoint), 'VPN and NAT must share the same public host.');
        $host = MetaModel::GetObject('IPv4Address', $oldIp);
        verifyNativeReplica('IPv4Address', $oldIp, "$org/10.20.0.7");
    }
    verify($wireguardRow->Get('interface_addresses_list')->Count() === 1, 'Expected one WireGuard interface assignment.');

    $initialDescriptions = [$ipsecRow->Get('description'), $wireguardRow->Get('description')];
    $ipsec['properties']['connections'] = array_reverse($ipsec['properties']['connections']);
    $ipsec['metadata']['status'] = 'FAILED';
    $wireguard['metadata']['status'] = 'FAILED';
    $ipsec['properties']['tier'] = 'ENHANCED_HA';
    $wireguard['properties']['tier'] = 'PREMIUM_HA';
    $ipsec['properties']['description'] = 'Updated IPsec inventory';
    $wireguard['properties']['description'] = 'Updated WireGuard inventory';
    $publish();
    runCollector($dir, true);
    verify($gateway($ipsecResource)->Get('ionos_tier') === 'ENHANCED_HA'
        && $gateway($wireguardResource)->Get('ionos_tier') === 'PREMIUM_HA',
        'The native sources must update the tiers on the existing IPsec and WireGuard gateways.');
    $expectedDescriptions = [
        $initialDescriptions[0] ?: $ipsec['properties']['description'],
        $initialDescriptions[1] ?: $wireguard['properties']['description'],
    ];
    verify([$gateway($ipsecResource)->Get('description'), $gateway($wireguardResource)->Get('description')] === $expectedDescriptions,
        'The native write-if-empty policy must populate empty descriptions and preserve established ones.');
    verify((int) $gateway($ipsecResource)->GetKey() === $ipsecId && (int) $gateway($wireguardResource)->GetKey() === $wireguardId
        && (int) $lan($ipsecId, '2')->GetKey() === $lan2 && (int) $lan($ipsecId, '3')->GetKey() === $lan3
        && (int) $lan($wireguardId, '2')->GetKey() === $wgLan2
        && $assignment($lanAddress, 'attachment_id', $lan2, '10.20.0.7') === $old
        && $assignment($lanAddress, 'attachment_id', $lan3, '10.30.0.9') === $stable
        && $assignment($lanAddress, 'attachment_id', $wgLan2, '10.20.0.8') === $wgV4
        && $assignment($lanAddress, 'attachment_id', $wgLan2, '2001:db8:20::8') === $wgV6
        && $assignment($interface, 'vpn_gateway_id', $wireguardId, '172.16.0.1') === $wgInterface
        && $key('10.20.0.7') === $oldIp,
        'Reordering connections must retain the original CI, attachment, host and assignment IDs.');

    $manual = natFixtureObject($lanAddress, ['attachment_id' => $lan2, $field => $key('10.20.0.8')]);
    $originalEndpoint = $key('203.0.113.11');
    if ($bridge) {
        $shared = natFixtureObject($interface, ['vpn_gateway_id' => $wireguardId, $field => $oldIp]);
    }
    $frankfurt['properties']['gatewayIP'] = '203.0.113.26';
    setEndpoint($dir, 'vpn.de-fra.localhost:8443'.$ipsecPath, [$frankfurt]);
    $wireguard['properties']['gatewayIP'] = '203.0.113.25';
    $ipsec['properties']['name'] = 'Fixture IPsec renamed';
    $ipsec['properties']['connections'][1]['ipv4CIDR'] = '10.20.0.17/24';
    $ipsec['properties']['connections'][0]['ipv4CIDR'] = '10.30.0.9/25';
    $publish();
    runCollector($dir, true);
    $new = $assignment($lanAddress, 'attachment_id', $lan2, '10.20.0.17');
    $manualRow = MetaModel::GetObject($lanAddress, $manual);
    verify((int) $gateway($ipsecResource)->GetKey() === $ipsecId && $gateway($ipsecResource)->Get('name') === 'Fixture IPsec renamed'
        && (string) $gateway($ipsecResource)->Get($endpoint) === (string) $key('203.0.113.10')
        && $assignment($lanAddress, 'attachment_id', $lan3, '10.30.0.9') === $stable
        && $assignment($lanAddress, 'attachment_id', $lan2, '10.20.0.7') === $old
        && (string) $manualRow->Get($field) === (string) $key('10.20.0.8'),
        'Replacing an imported host must keep the gateway, the other LAN address and the manual assignment.');
    $manualReplicas = new DBObjectSet(DBObjectSearch::FromOQL("SELECT SynchroReplica WHERE dest_class = :class AND dest_id = :id"),
        [], ['class' => $lanAddress, 'id' => $manual]);
    verify($manualReplicas->Count() === 0, 'An unrelated manual VPN address must stay unmanaged.');
    verify((string) $gateway($wireguardResource)->Get($endpoint) === (string) $key('203.0.113.25')
        && (string) $gateway($frankfurtResource, $otherCloud)->Get($endpoint) === (string) $key('203.0.113.26'),
        'Each native VPN source must update the locked public endpoint when its provider address changes.');
    if ($bridge) {
        $natAddress = MetaModel::GetObject('CloudNatGatewayPublicAddress', $nat->GetKey());
        verify((int) $natAddress->Get('ipaddress_id') === (int) $gateway($ipsecResource)->Get($endpoint)
            && (int) MetaModel::GetObject($interface, $shared)->Get('ipaddress_id') === $oldIp
            && $key('10.20.0.7') === $oldIp && $key('203.0.113.11') === $originalEndpoint,
            'Unchanged NAT/IPsec references, manual assignments and previously reported TeemIP hosts must survive.');
    }

    // Inject a contradictory API response to exercise scope isolation.
    $conflict = $ipsec;
    $conflict['properties']['name'] = 'Conflicting Berlin IPsec report';
    setEndpoint($dir, $ipsecPath, [$conflict]);
    $conflict['properties']['name'] = 'Conflicting Frankfurt IPsec report';
    setEndpoint($dir, 'vpn.de-fra.localhost:8443'.$ipsecPath, [$conflict]);
    $wireguard['properties']['name'] = 'WireGuard during conflicting IPsec reports';
    setEndpoint($dir, $wireguardPath, [$wireguard]);
    $output = runCollector($dir, false);
    verify(str_contains($output, 'de-fra/ipsec') && str_contains($output, 'de-txl/ipsec') && str_contains($output, $ipsecKey),
        'Conflicting reports must identify both API collections and the shared gateway identity.');
    verify($gateway($ipsecResource)->Get('name') === 'Fixture IPsec renamed'
        && $gateway($frankfurtResource, $otherCloud)->Get('name') === 'Frankfurt IPsec'
        && $gateway($wireguardResource)->Get('name') === 'WireGuard during conflicting IPsec reports',
        'Conflicting reports of one gateway must preserve both IPsec inventories while WireGuard reconciles.');
    setEndpoint($dir, 'vpn.de-fra.localhost:8443'.$ipsecPath, [$frankfurt]);

    $incomplete = $ipsec;
    $incomplete['properties']['name'] = 'Incomplete IPsec';
    $second = $incomplete;
    $second['id'] = '0bf477a1-3492-45bf-983e-80788c7eeb2b';
    setEndpoint($dir, $ipsecPath, [$incomplete, $second], pageTwoStatus: 403);
    $wireguard['properties']['name'] = 'WireGuard after page failure';
    setEndpoint($dir, $wireguardPath, [$wireguard]);
    $output = runCollector($dir, false);
    verify(str_contains($output, 'de-txl/ipsec') && str_contains($output, '1 pages read'),
        'Expected an explicit second-page failure for IPsec.');
    verify($gateway($ipsecResource)->Get('name') === 'Fixture IPsec renamed'
        && $gateway($wireguardResource)->Get('name') === 'WireGuard after page failure',
        'A failed page must preserve its scope while WireGuard still reconciles.');

    $incomplete['properties']['connections'][0]['lanId'] = '999';
    setEndpoint($dir, $ipsecPath, [$incomplete]);
    $wireguard['properties']['name'] = 'WireGuard after bad LAN';
    setEndpoint($dir, $wireguardPath, [$wireguard]);
    $output = runCollector($dir, false);
    verify(str_contains($output, 'de-txl/ipsec') && str_contains($output, $ipsecResource)
        && str_contains($output, 'unresolved or duplicate LAN'), 'Expected the invalid gateway reference to be reported.');
    verify($gateway($ipsecResource)->Get('name') === 'Fixture IPsec renamed'
        && (int) $lan($ipsecId, '2')->GetKey() === $lan2 && (int) $lan($ipsecId, '3')->GetKey() === $lan3
        && $assignment($lanAddress, 'attachment_id', $lan2, '10.20.0.17') === $new
        && $assignment($lanAddress, 'attachment_id', $lan3, '10.30.0.9') === $stable
        && $gateway($wireguardResource)->Get('name') === 'WireGuard after bad LAN',
        'An invalid LAN must preserve its scope while WireGuard still reconciles.');
    if ($bridge) {
        $outsideSubnet = $ipsec;
        $outsideSubnet['properties']['name'] = 'IPsec outside managed subnet';
        $outsideSubnet['properties']['connections'][0]['ipv4CIDR'] = '10.44.0.7/24';
        setEndpoint($dir, $ipsecPath, [$outsideSubnet]);
        $wireguard['properties']['name'] = 'WireGuard after missing subnet';
        setEndpoint($dir, $wireguardPath, [$wireguard]);
        runCollector($dir, true);
        verify($gateway($ipsecResource)->Get('name') === 'IPsec outside managed subnet'
            && $gateway($wireguardResource)->Get('name') === 'WireGuard after missing subnet'
            && (int) MetaModel::GetObject('IPv4Address', $key('10.44.0.7'))->Get('subnet_id') === 0
            && $assignment($lanAddress, 'attachment_id', $lan3, '10.44.0.7') > 0,
            'The VPN attachment must reference the IPv4 host even before its subnet exists.');
    }
    // The regional service still reports the gateway while Compute hides its local VDC.
    $vdcItems = json_decode(file_get_contents("$dir/pages.json"), true, flags: JSON_THROW_ON_ERROR)['/datacenters']['items'];
    $visibleVdcs = array_values(array_filter($vdcItems, static fn (array $item): bool => $item['id'] !== $uuid));
    setEndpoint($dir, '/datacenters', $visibleVdcs);
    $lastName = $gateway($ipsecResource)->Get('name');
    $ipsec['properties']['name'] = 'IPsec updated during visibility gap';
    $publish();
    $output = runCollector($dir, true);
    verify(str_contains($output, "de-txl/ipsec: Skipping gateway $ipsecResource. VDC $uuid")
        && (int) $gateway($ipsecResource)->GetKey() === $ipsecId && $gateway($ipsecResource)->Get('name') === $lastName
        && (int) $lan($ipsecId, '2')->GetKey() === $lan2 && $assignment($lanAddress, 'attachment_id', $lan2, '10.20.0.17') === $new
        && $assignment($interface, 'vpn_gateway_id', $wireguardId, '172.16.0.1') === $wgInterface,
        'A VDC outside Compute visibility must leave existing gateways and their assignments intact.');
    setEndpoint($dir, '/datacenters', $vdcItems);
    runCollector($dir, true);
    verify((int) $gateway($ipsecResource)->GetKey() === $ipsecId
        && $gateway($ipsecResource)->Get('name') === $ipsec['properties']['name']
        && (int) $lan($ipsecId, '2')->GetKey() === $lan2,
        'Restored VDC visibility must update the original VPN gateway and preserve its LAN attachment.');

    verifyVpnConnections($dir, $ipsecResource, $wireguardResource, $ipsecId, $wireguardId);

    setEndpoint($dir, $ipsecPath, []);
    setEndpoint($dir, $wireguardPath, []);
    setEndpoint($dir, 'vpn.de-fra.localhost:8443'.$ipsecPath, []);
    setEndpoint($dir, 'vpn.de-fra.localhost:8443'.$wireguardPath, []);
    runCollector($dir, true);
    verify((int) $gateway($ipsecResource)->GetKey() === $ipsecId && (int) $gateway($wireguardResource)->GetKey() === $wireguardId
        && (int) $gateway($frankfurtResource, $otherCloud)->GetKey() === $frankfurtId
        && $assignment($lanAddress, 'attachment_id', $lan2, '10.20.0.17') === $new
        && $assignment($interface, 'vpn_gateway_id', $wireguardId, '172.16.0.1') === $wgInterface,
        'A complete empty inventory must retain the gateways and their previous relationships.');
    echo "Native VPN replicas, adoption, regional and protocol isolation, scoped hosts, retries and retention passed.\n";
}

/** Exercise native per-gateway child imports, an incomplete page and confirmed withdrawal. */
function verifyVpnConnections(string $dir, string $ipsec, string $wireguard, int $ipsecId, int $wireguardId): void
{
    $peerPath = "/wireguardgateways/$wireguard/peers";
    $tunnelPath = "/ipsecgateways/$ipsec/tunnels";
    $peer = ['id' => 'a66ed908-ec6f-4e31-b83f-3e4eb1d7964b', 'type' => 'wireguardpeer', 'properties' => [
        'name' => 'Berlin office', 'description' => 'Provider description', 'endpoint' => ['host' => 'vpn.example.org', 'port' => 51820],
        'allowedIPs' => ['198.51.100.0/24', '2001:db8:20::/64'],
    ]];
    $tunnel = ['id' => '52644c38-0ac8-49f7-b826-19e9577a611a', 'type' => 'ipsectunnel', 'properties' => [
        'name' => 'Berlin office', 'remoteHost' => '203.0.113.75', 'cloudNetworkCIDRs' => ['192.0.2.0/24'],
        'peerNetworkCIDRs' => ['198.51.100.0/24'],
    ]];
    setEndpoint($dir, $peerPath, [$peer]);
    setEndpoint($dir, $tunnelPath, [$tunnel]);
    runCollector($dir, true);
    $lookup = 'SELECT CloudVpnConnection WHERE vpn_gateway_id = :gateway AND provider_resource_id = :uuid';
    $peerKey = ['gateway' => $wireguardId, 'uuid' => $peer['id']];
    $tunnelKey = ['gateway' => $ipsecId, 'uuid' => $tunnel['id']];
    $peerCi = one($lookup, $peerKey);
    $tunnelCi = one($lookup, $tunnelKey);
    $peerId = (int) $peerCi->GetKey();
    $tunnelId = (int) $tunnelCi->GetKey();
    verify(get_class($peerCi) === 'CloudWireGuardPeer' && get_class($tunnelCi) === 'CloudIpsecTunnel'
        && $peerCi->Get('endpoint_host') === 'vpn.example.org' && (int) $peerCi->Get('endpoint_port') === 51820
        && $tunnelCi->Get('local_cidrs') === '192.0.2.0/24' && $tunnelCi->Get('remote_cidrs') === '198.51.100.0/24',
        'Each protocol must resolve its own gateway and keep its endpoint and prefix roles.');
    foreach ([[$wireguardId, $peerId], [$ipsecId, $tunnelId]] as [$gatewayId, $connectionId]) {
        $children = MetaModel::GetObject('CloudVpnGateway', $gatewayId)->Get('connections_list');
        verify($children->Count() === 1 && (int) $children->Fetch()->GetKey() === $connectionId,
            'Each gateway must display its own connection.');
    }
    $peerCi->Set('description', 'Operator description');
    $peerCi->DBUpdate();
    $prefixes = $peerCi->Get('remote_cidrs');
    $peer['properties']['allowedIPs'] = array_reverse($peer['properties']['allowedIPs']);
    $peer['properties']['name'] = 'Renamed office';
    setEndpoint($dir, $peerPath, [$peer]);
    runCollector($dir, true);
    $updated = one($lookup, $peerKey);
    verify((int) $updated->GetKey() === $peerId && $updated->Get('name') === 'Renamed office'
        && $updated->Get('description') === 'Operator description' && $updated->Get('remote_cidrs') === $prefixes,
        'Rename and prefix reordering must preserve identity, the manual description and the normalized networks.');

    expireFixtureReplica('CloudWireGuardPeer', $peerId, 604800);
    expireFixtureReplica('CloudIpsecTunnel', $tunnelId, 604800);
    $extra = $peer;
    $extra['id'] = 'f1785d60-710c-4919-8c8a-8119514e63c1';
    setEndpoint($dir, $peerPath, [$extra, $peer], pageTwoStatus: 403);
    setEndpoint($dir, $tunnelPath, []);
    runCollector($dir, false);
    verify((int) one($lookup, $peerKey)->GetKey() === $peerId
        && MetaModel::GetObject('CloudIpsecTunnel', $tunnelId, false) === null,
        'A failed peer page must preserve that gateway while a complete tunnel withdrawal expires.');
    setEndpoint($dir, $peerPath, []);
    runCollector($dir, true);
    verify(MetaModel::GetObject('CloudWireGuardPeer', $peerId, false) === null, 'A complete empty list must expire the missing peer.');
    $sources = new DBObjectSet(DBObjectSearch::FromOQL(
        "SELECT SynchroDataSource WHERE scope_class IN ('CloudWireGuardPeer','CloudIpsecTunnel')"));
    verify($sources->Count() === 2, 'Used empty sources must remain, while gateways with no observed children need no source.');
}
