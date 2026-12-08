<?php

/**
 * Exercise native NAT synchronization through the real Base CLI on an installed iTop.
 *
 * @copyright   Copyright (C) 2026 Björn Rudner
 * @license     https://www.gnu.org/licenses/gpl-3.0.en.html
 */

declare(strict_types=1);

namespace BR\IonosCloud\Collector\Tests;

use DBObjectSearch;
use DBObjectSet;
use MetaModel;

/** Create a fixture object in the disposable installation. */
function natFixtureObject(string $class, array $fields): int
{
    $object = MetaModel::NewObject($class);
    foreach ($fields as $field => $value) {
        $object->Set($field, $value);
    }
    $object->DBInsert();
    return (int) $object->GetKey();
}

/** Check which fields iTop locks through a reservation's native replica. */
function verifyGatewayFieldLocks(\DBObject $object, array $fields, bool $locked): void
{
    foreach ($fields as $code) {
        $reasons = [];
        $flags = $object->GetSynchroReplicaFlags($code, $reasons);
        verify((($flags & OPT_ATT_SLAVE) !== 0) === $locked, 'Unexpected synchronization lock for '.get_class($object).'.'.$code);
    }
}

/** Test adoption, native replicas, scoped IPAM matches, retries and retention. */
function verifyNatImport(string $dir, string $uuid, int $cloud, int $lan, int $org, bool $bridge): void
{
    $natUuid = 'f0ea7840-01e1-428e-ac33-e33b99cd4971';
    $endpoint = "/datacenters/$uuid/natgateways";
    $properties = [
        'name' => 'Fixture egress', 'publicIps' => ['203.0.113.10', '203.0.113.11'],
        'lans' => [['id' => 1, 'gatewayIps' => ['192.0.2.33/25']]],
    ];
    $retiredUuid = '9b23e5d2-7bcd-4a3b-9041-5b8a9cfe081f';
    $publish = static function (array $properties) use ($dir, $endpoint, $natUuid, $retiredUuid): void {
        setEndpoint($dir, $endpoint, [
            ['id' => $natUuid, 'type' => 'natgateway', 'properties' => $properties],
            ['id' => $retiredUuid, 'type' => 'natgateway', 'properties' => [
                'name' => 'Retired gateway', 'publicIps' => ['203.0.113.15'], 'lans' => [],
            ]],
        ]);
    };
    setPage($dir, $uuid, 'NAT inventory fixture', false, 200, null);
    setLan($dir, $uuid, 'Fixture private LAN', false);

    $publicParent = 'SELECT CloudNatGatewayPublicAddress WHERE nat_gateway_id = :gateway';
    $field = $bridge ? 'ipaddress_id' : 'address';
    foreach (['CloudNatGatewayPublicAddress', 'CloudNatGatewayLanAddress'] as $class) {
        verify(MetaModel::IsValidAttCode($class, 'address') === !$bridge
            && MetaModel::IsValidAttCode($class, 'ipaddress_id') === $bridge, 'Expected one active NAT address representation.');
    }
    $addressLookup = "SELECT CloudNatGatewayLanAddress WHERE attachment_id = :attachment AND $field = :host";
    $publicLookup = $publicParent." AND $field = :host";
    $key = static fn (string $host) => $bridge
        ? (int) one('SELECT IPv4Address WHERE org_id = :org AND ip = :host', ['org'=>$org, 'host'=>$host])->GetKey()
        : $host;
    $gatewayLookup = 'SELECT CloudNatGateway WHERE cloud_id = :cloud AND provider_resource_id = :resource';
    if ($bridge) {
        $publicBlock = natFixtureObject('IPv4Block', ['org_id'=>$org, 'name'=>'NAT public fixtures',
            'firstip'=>'203.0.113.0', 'lastip'=>'203.0.113.255']);
        $publicSubnet = natFixtureObject('IPv4Subnet', ['org_id'=>$org, 'name'=>'NAT public subnet',
            'ip'=>'203.0.113.0', 'mask'=>'255.255.255.0', 'block_id'=>$publicBlock]);
        $publicIp = natFixtureObject('IPv4Address', ['org_id'=>$org, 'ip'=>'203.0.113.10', 'subnet_id'=>$publicSubnet]);
        $block = one("SELECT IPv4Block WHERE org_id = :org AND name = 'Manual IPv4 block'", ['org'=>$org]);
        $privateSubnet = natFixtureObject('IPv4Subnet', ['org_id'=>$org, 'name'=>'NAT private subnet',
            'ip'=>'192.0.2.0', 'mask'=>'255.255.255.128', 'block_id'=>$block->GetKey()]);
        $manual6 = one("SELECT IPv6Block WHERE org_id = :org AND name = 'Manual IPv6 block'", ['org'=>$org]);
        $v6Subnet = natFixtureObject('IPv6Subnet', ['org_id'=>$org, 'name'=>'NAT private IPv6 subnet',
            'ip'=>'2001:db8:abcd:3412::', 'mask'=>64, 'block_id'=>$manual6->GetKey()]);
        $properties['lans'][0]['gatewayIps'][] = '2001:db8:abcd:3412::1234/64';
        $v6Lookup = "SELECT IPv6Address WHERE org_id = :org AND ip_text = '2001:0db8:abcd:3412:0000:0000:0000:1234'";
        // The collector must create the private hosts and the second public host.
        natFixtureObject('IPv4Address', ['org_id'=>$org, 'ip'=>'203.0.113.12', 'subnet_id'=>$publicSubnet]);
        natFixtureObject('IPv4Address', ['org_id'=>$org, 'ip'=>'203.0.113.13', 'subnet_id'=>$publicSubnet]);
        $alternateIp = natFixtureObject('IPv4Address', ['org_id'=>$org, 'ip'=>'203.0.113.14', 'subnet_id'=>$publicSubnet]);
    }
    foreach (['CloudNatGateway', 'CloudNatGatewayLan', 'CloudNatGatewayLanAddress', 'CloudNatGatewayPublicAddress'] as $class) {
        verify(!MetaModel::IsValidAttCode($class, 'ionos_source_key'), "Native NAT ownership belongs on the replica for $class.");
    }
    $parent = MetaModel::GetObject('Cloud', $cloud);
    $other = one('SELECT Cloud WHERE provider_resource_id = :vdc AND org_id = :org AND provider_id = :provider',
        ['vdc' => SECOND_VDC, 'org' => $org, 'provider' => $parent->Get('provider_id')]);
    setEndpoint($dir, '/datacenters/'.SECOND_VDC.'/natgateways', [['id' => $natUuid, 'type' => 'natgateway',
        'properties' => ['name' => 'Gateway in second VDC', 'publicIps' => [], 'lans' => []]]]);
    $reserved = natFixtureObject('CloudNatGateway', ['org_id' => $org, 'cloud_id' => $cloud,
        'provider_resource_id' => $natUuid, 'name' => 'Reserved NAT gateway']);
    $lockedFields = ['cloud_id', 'provider_resource_id', 'org_id', 'name'];
    verifyGatewayFieldLocks(MetaModel::GetObject('CloudNatGateway', $reserved), $lockedFields, false);
    $publish($properties);
    runCollector($dir, true);
    foreach ([4, 6] as $family) {
        $hostSource = new DBObjectSet(DBObjectSearch::FromOQL('SELECT SynchroDataSource WHERE name = :name'), [], [
            'name' => "IONOS NAT IPv$family addresses - org $org - provider ".$parent->Get('provider_id'),
        ]);
        verify($hostSource->Count() === (int) $bridge, 'Native TeemIP host sources must follow the installed modules.');
    }
    $gateway = one($gatewayLookup, ['cloud'=>$cloud, 'resource'=>$natUuid]);
    $gid = (int) $gateway->GetKey();
    verifyGatewayFieldLocks($gateway, $lockedFields, true);
    verify($gid === $reserved && $gateway->Get('name') === $properties['name'], 'Expected adoption of the reserved NAT gateway.');
    $retired = one($gatewayLookup, ['cloud'=>$cloud, 'resource'=>$retiredUuid]);
    $attachment = one('SELECT CloudNatGatewayLan WHERE nat_gateway_id = :g AND cloud_lan_id = :l', ['g'=>$gid, 'l'=>$lan]);
    $private = one($addressLookup, ['attachment'=>$attachment->GetKey(), 'host'=>$key('192.0.2.33')]);
    $public = one($publicLookup, ['gateway'=>$gid, 'host'=>$key('203.0.113.10')]);
    $secondGateway = one($gatewayLookup, ['cloud' => $other->GetKey(), 'resource' => $natUuid]);
    verify($secondGateway->GetKey() != $gid && $secondGateway->Get('name') === 'Gateway in second VDC',
        'Identical gateway UUIDs in two VDCs must resolve to separate CIs.');
    verifyNativeReplica('CloudNatGateway', (int) $secondGateway->GetKey(), SECOND_VDC."/$natUuid");
    $gatewayKey = "$uuid/$natUuid";
    verifyNativeReplica('CloudNatGateway', $gid, $gatewayKey);
    verifyNativeReplica('CloudNatGatewayLan', (int) $attachment->GetKey(), "$gatewayKey/1");
    verifyNativeReplica('CloudNatGatewayLanAddress', (int) $private->GetKey(), "$gatewayKey/1/192.0.2.33");
    verifyNativeReplica('CloudNatGatewayPublicAddress', (int) $public->GetKey(), "$gatewayKey/203.0.113.10");
    verify($gateway->Get('public_addresses_list')->Count() === 2,
        'Expected both public addresses on the gateway.');
    verifyNatRuleImport($dir, $gatewayKey, "$uuid/$retiredUuid", $gid, (int) $retired->GetKey(),
        (int) $public->GetKey(), $org, $bridge);
    if ($bridge) {
        $v6 = one($v6Lookup, ['org'=>$org]);
        $v6Key = (int) $v6->GetKey();
        $v6Assignment = one($addressLookup, ['attachment'=>$attachment->GetKey(), 'host'=>$v6Key]);
        verify((int) $v6->Get('subnet_id') === $v6Subnet && (int) $v6Assignment->Get('ipaddress_id') === (int) $v6Key,
            'A discovered IPv6 host must be created and linked in the VDC subnet.');
        $privateIp = $key('192.0.2.33');
        $createdIp = $key('203.0.113.11');
        verifyNativeReplica('IPv4Address', $privateIp, "$org/192.0.2.33");
        verifyNativeReplica('IPv4Address', $createdIp, "$org/203.0.113.11");
        verifyNativeReplica('IPv6Address', $v6Key, "$org/$v6Subnet/2001:db8:abcd:3412::1234");
        verify((int) $public->Get('ipaddress_id') === $publicIp && (int) $private->Get('ipaddress_id') === $privateIp
            && (int) MetaModel::GetObject('IPv4Address', $privateIp)->Get('subnet_id') === $privateSubnet
            && (int) MetaModel::GetObject('IPv4Address', $createdIp)->Get('subnet_id') === $publicSubnet,
            'Expected reuse of the public host and creation in the matching public and private subnets.');
        $public->Set('ipaddress_id', $alternateIp);
        $public->DBUpdate();
    }
    $manual = natFixtureObject('CloudNatGatewayPublicAddress', ['nat_gateway_id'=>$gid, $field=>$key('203.0.113.12')]);
    $adopted = natFixtureObject('CloudNatGatewayPublicAddress', ['nat_gateway_id'=>$gid, $field=>$key('203.0.113.13')]);
    $properties['name'] = 'Renamed fixture gateway';
    $properties['publicIps'] = ['203.0.113.10','203.0.113.13'];
    $properties['lans'][0]['gatewayIps'][0] = '192.0.2.33/26';
    $publish($properties);
    runCollector($dir, true);
    runCollector($dir, true);
    $current = one($gatewayLookup, ['cloud'=>$cloud, 'resource'=>$natUuid]);
    $updated = one($addressLookup, ['attachment'=>$attachment->GetKey(), 'host'=>$key('192.0.2.33')]);
    verify($current->GetKey() == $gid && $current->Get('name') === $properties['name']
        && $updated->GetKey() == $private->GetKey(),
        'Expected an in-place rename and stable host assignment after a CIDR change.');
    $survivor = one($publicLookup, ['gateway'=>$gid, 'host'=>$key('203.0.113.12')]);
    $manualReplicas = new DBObjectSet(DBObjectSearch::FromOQL(
        "SELECT SynchroReplica WHERE dest_class = 'CloudNatGatewayPublicAddress' AND dest_id = :id"), [], ['id'=>$manual]);
    verify((int) $survivor->GetKey() === $manual && $manualReplicas->Count() === 0
        && $current->Get('public_addresses_list')->Count() === 4, 'An unrelated manual assignment must stay unmanaged.');
    verifyNativeReplica('CloudNatGatewayPublicAddress', $adopted, "$gatewayKey/203.0.113.13");
    if ($bridge) {
        verify((int) one($v6Lookup, ['org'=>$org])->GetKey() === $v6Key
            && one($addressLookup, ['attachment'=>$attachment->GetKey(), 'host'=>$v6Key])->GetKey() == $v6Assignment->GetKey(),
            'Repeated imports must reuse the same IPv6 host and its LAN assignment.');
        $public->Reload();
        verify((int) $public->Get('ipaddress_id') === $alternateIp,
            'A bound native replica must preserve a manually reassigned IP reference.');
        verify((int) $updated->Get('ipaddress_id') === $privateIp,
            'Changing the reported prefix must keep the unique host associated with the VDC.');
    }
    setEndpoint($dir, "/datacenters/".SECOND_VDC."/natgateways", [], 403);
    $properties['name'] = 'Incomplete inventory';
    $publish($properties);
    runCollector($dir, false);
    verify(one($gatewayLookup, ['cloud'=>$cloud, 'resource'=>$natUuid])->Get('name') === 'Renamed fixture gateway',
        'A forbidden NAT page must prevent changes based on the partial inventory.');
    setEndpoint($dir, "/datacenters/".SECOND_VDC."/natgateways", []);
    setEndpoint($dir, $endpoint, []);
    runCollector($dir, true);
    verify(MetaModel::GetObject('CloudNatGatewayPublicAddress', $manual, false) !== null
        && MetaModel::GetObject('CloudNatGateway', $gid, false) !== null,
        'A withdrawn gateway with a manual child must retain that assignment.');
    verify(MetaModel::GetObject('CloudNatGateway', $retired->GetKey(), false) !== null,
        'The native ignore policy must retain a gateway absent from the next inventory.');
    if ($bridge) {
        verify($key('203.0.113.11') === $createdIp && $key('192.0.2.33') === $privateIp,
            'The native NAT sources must retain shared IPAM hosts.');
    }
    $privateSet = new DBObjectSet(DBObjectSearch::FromOQL($addressLookup), [], ['attachment'=>$attachment->GetKey(), 'host'=>$key('192.0.2.33')]);
    verify($privateSet->Count() === 1 && $privateSet->Fetch()->GetKey() == $private->GetKey(),
        'An omitted private assignment must retain its identity.');
    echo "Native NAT adoption, replica keys, rename, prefix changes, scoped IPs, retries and retention passed.\n";
}

/** Verify scoped SNAT rules and failure handling through native synchronization in both profiles. */
function verifyNatRuleImport(string $dir, string $gatewayKey, string $otherKey, int $gatewayId,
    int $otherId, int $publicId, int $org, bool $bridge): void
{
    $path = static function (string $key): string {
        [$vdc, $gateway] = explode('/', $key);
        return "/datacenters/$vdc/natgateways/$gateway/rules";
    };
    $id = '02379f88-aa48-41f0-a16f-8510f62d8bd9';
    $item = ['id' => $id, 'type' => 'natgateway-rule', 'properties' => [
        'name' => 'HTTPS egress', 'type' => 'SNAT', 'protocol' => 'TCP', 'sourceSubnet' => '192.0.2.0/25',
        'targetSubnet' => '198.51.100.192/26', 'targetPortRange' => ['start' => 0, 'end' => 443],
        'publicIp' => '203.0.113.10',
    ]];
    $other = $item;
    $other['properties']['publicIp'] = '203.0.113.15';
    unset($other['properties']['protocol'], $other['properties']['targetPortRange']);
    $lookup = static fn (int $gateway) => one(
        'SELECT CloudNatGatewayRule WHERE nat_gateway_id = :gateway AND provider_resource_id = :uuid',
        ['gateway' => $gateway, 'uuid' => $id]
    );
    $allocationCount = static fn (string $class) => (new DBObjectSet(
        DBObjectSearch::FromOQL("SELECT $class WHERE org_id = :org"), [], ['org' => $org]
    ))->Count();
    if ($bridge) {
        $addresses = $allocationCount('IPv4Address');
        $subnets = $allocationCount('IPv4Subnet');
    }
    setEndpoint($dir, $path($gatewayKey), [$item]);
    setEndpoint($dir, $path($otherKey), [$other]);
    runCollector($dir, true);
    $rule = $lookup($gatewayId);
    $ruleId = (int) $rule->GetKey();
    $sibling = $lookup($otherId);
    verify($ruleId !== (int) $sibling->GetKey() && $sibling->Get('protocol') === 'all'
        && $sibling->Get('destination_port_start') === null && $sibling->Get('destination_port_end') === null,
        'A rule UUID must be scoped by its gateway; an omitted protocol defaults to all.');
    verifyNativeReplica('CloudNatGatewayRule', $ruleId, "$gatewayKey/$id");
    verifyNativeReplica('CloudNatGatewayRule', (int) $sibling->GetKey(), "$otherKey/$id");
    verifyGatewayFieldLocks($rule, ['provider_resource_id'], true);
    verify($rule->Get('rule_type') === 'snat' && $rule->Get('protocol') === 'tcp'
        && $rule->Get('source_cidr') === '192.0.2.0/25' && $rule->Get('destination_cidr') === '198.51.100.192/26'
        && (string) $rule->Get('destination_port_start') === '0' && (string) $rule->Get('destination_port_end') === '443'
        && (int) $rule->Get('public_address_id') === $publicId,
        'Expected the observed rule and its existing translation address assignment.');
    $rules = MetaModel::GetObject('CloudNatGateway', $gatewayId)->Get('rules_list');
    verify($rules->Count() === 1 && (int) $rules->Fetch()->GetKey() === $ruleId, 'The gateway must list its rule.');
    if ($bridge) {
        verify($allocationCount('IPv4Address') === $addresses && $allocationCount('IPv4Subnet') === $subnets,
            'Rule filter CIDRs must not create IPAM hosts or subnets.');
    }

    runCollector($dir, true);
    verify((int) $lookup($gatewayId)->GetKey() === $ruleId, 'Replaying the same rule must preserve its identity.');
    verifyNativeReplica('CloudNatGatewayRule', $ruleId, "$gatewayKey/$id");

    $item['properties']['name'] = 'TCP egress';
    $item['properties']['targetPortRange'] = ['start' => 80];
    unset($item['properties']['targetSubnet']);
    setEndpoint($dir, $path($gatewayKey), [$item]);
    runCollector($dir, true);
    $renamed = $lookup($gatewayId);
    verify((int) $renamed->GetKey() === $ruleId && $renamed->Get('name') === 'TCP egress'
        && $renamed->Get('protocol') === 'tcp' && (string) $renamed->Get('destination_cidr') === ''
        && (string) $renamed->Get('destination_port_start') === '80' && (string) $renamed->Get('destination_port_end') === '443',
        'The same TCP rule must update its reported lower bound and preserve the omitted upper bound.');

    $item['properties']['name'] = 'Incomplete rule refresh';
    verifyNetworkSourceIsolation($dir, explode('/', $gatewayKey)[0], $path($gatewayKey), $item);
    verify($lookup($gatewayId)->Get('name') === 'TCP egress',
        'A truncated rule response must preserve the last confirmed settings.');
    $item['properties']['publicIp'] = '203.0.113.15';
    setEndpoint($dir, $path($gatewayKey), [$item]);
    runCollector($dir, false);
    verify((int) $lookup($gatewayId)->Get('public_address_id') === $publicId,
        'A rule must never select a translation address belonging to another gateway.');

    setEndpoint($dir, $path($gatewayKey), []);
    setEndpoint($dir, $path($otherKey), []);
    runCollector($dir, true);
    verify((int) $lookup($gatewayId)->GetKey() === $ruleId, 'The source retains omitted rules.');
}

/** A failed source preserves its CIs while independent later sources still finish before the CLI reports failure. */
function verifyNetworkSourceIsolation(string $dir, string $vdc, string $rulePath, array $rule): void
{
    $configPath = "$dir/conf/params.local.xml";
    $settings = file_get_contents($configPath);
    $pages = file_get_contents("$dir/pages.json");
    $balancerId = '5162258f-8c03-48ca-9baa-e05c97e64b53';
    $vpnId = 'ec7aabbe-96ac-4285-a27d-dc881343033b';
    $databaseId = 'e86079af-fc05-4d40-8909-8b5a11f486ba';
    try {
        $config = simplexml_load_string($settings);
        $config->ionos_products = 'compute,vpn,dbaas/mariadb';
        $config->ionos_api_bases = 'https://127.0.0.1:8443,https://vpn.de-txl.localhost:8443,https://mariadb.de-txl.localhost:8443/v2';
        $config->asXML($configPath);
        setEndpoint($dir, "/datacenters/$vdc/lans", [
            ['id' => '1', 'properties' => ['name' => 'Fixture private LAN', 'public' => false]],
            ['id' => '2', 'properties' => ['name' => 'Fixture listener LAN', 'public' => true]],
        ]);
        $balancer = ['id' => $balancerId, 'type' => 'networkloadbalancer',
            'properties' => ['name' => 'Independent listener', 'listenerLan' => 2, 'targetLan' => 1,
                'ips' => [], 'lbPrivateIps' => []]];
        $ipsec = ['id' => $vpnId, 'properties' => ['name' => 'Independent IPsec', 'version' => 'IKEv2',
            'tier' => 'STANDARD', 'gatewayIP' => '203.0.113.10',
            'connections' => [['datacenterId' => $vdc, 'lanId' => '1', 'ipv4CIDR' => '192.0.2.33/25']]]];
        $publish = static function () use ($dir, $vdc, &$balancer, &$ipsec): void {
            setEndpoint($dir, "/datacenters/$vdc/networkloadbalancers", [$balancer]);
            setEndpoint($dir, '/ipsecgateways', [$ipsec]);
        };
        $check = static function () use (&$balancer, &$ipsec): void {
            foreach (['CloudNetworkLoadBalancer' => $balancer, 'CloudIpsecGateway' => $ipsec] as $class => $item) {
                $ci = one("SELECT $class WHERE provider_resource_id = :uuid", ['uuid' => $item['id']]);
                verify($ci->Get('name') === $item['properties']['name'], "Expected $class to import despite the NAT failure.");
            }
        };
        $publish();
        setEndpoint($dir, '/wireguardgateways', []);
        setEndpoint($dir, 'mariadb.de-txl.localhost:8443/v2/clusters', []);
        setEndpoint($dir, $rulePath, [$rule], totalCount: 2);
        $output = runCollector($dir, false);
        verify(str_contains($output, $rulePath), 'The failed run must identify the incomplete NAT rule scope.');
        $check();

        setEndpoint($dir, $rulePath, []);
        $natPath = '/datacenters/'.SECOND_VDC.'/natgateways';
        setEndpoint($dir, $natPath, [], 403);
        $balancer['properties']['name'] = 'Renamed during gateway failure';
        $ipsec['properties']['name'] = 'Renamed during gateway failure';
        $publish();
        $output = runCollector($dir, false);
        verify(str_contains($output, $natPath), 'The failed run must identify the incomplete NAT gateway scope.');
        $check();

        setEndpoint($dir, $natPath, []);
        setEndpoint($dir, '/ipsecgateways', [], 403);
        publishMariaDbCluster($dir, 'de-txl', $databaseId, $vdc, 'Database during VPN failure', '192.0.2.33');
        $output = runCollector($dir, false);
        verify(str_contains($output, 'de-txl/ipsec'), 'The failed run must identify the incomplete VPN scope.');
        $service = one("SELECT CloudDatabaseService WHERE engine = 'MariaDB' AND provider_resource_id = :id",
            ['id' => $databaseId]);
        verify($service->Get('name') === 'Database during VPN failure',
            'An incomplete VPN inventory must allow the later MariaDB service source to import.');
    } finally {
        file_put_contents($configPath, $settings);
        file_put_contents("$dir/pages.json", $pages);
    }
}
