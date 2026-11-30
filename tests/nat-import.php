<?php
/** Exercise native NAT synchronization through the real Base CLI on an installed iTop. */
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
    foreach ([4, 6] as $family) {
        $hostSource = new DBObjectSet(DBObjectSearch::FromOQL('SELECT SynchroDataSource WHERE name = :name'), [], [
            'name' => "IONOS NAT IPv$family addresses - org $org - provider ".$parent->Get('provider_id'),
        ]);
        verify($hostSource->Count() === (int) $bridge, 'Native TeemIP host sources must follow the installed modules.');
    }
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
    verify((int) $private->Get('prefix_length') === 25 && $gateway->Get('public_addresses_list')->Count() === 2,
        'Expected two public addresses and the reported host prefix on the LAN.');
    if ($bridge) {
        $v6 = one($v6Lookup, ['org'=>$org]);
        $v6Key = (int) $v6->GetKey();
        $v6Assignment = one($addressLookup, ['attachment'=>$attachment->GetKey(), 'host'=>$v6Key]);
        verify((int) $v6->Get('subnet_id') === $v6Subnet && (int) $v6Assignment->Get('prefix_length') === 64,
            'A discovered IPv6 host must be created and linked in the VDC subnet.');
        $privateIp = $key('192.0.2.33');
        $createdIp = $key('203.0.113.11');
        verifyNativeReplica('IPv4Address', $privateIp, "$org/$privateSubnet/192.0.2.33");
        verifyNativeReplica('IPv4Address', $createdIp, "$org/$publicSubnet/203.0.113.11");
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
        && $updated->GetKey() == $private->GetKey() && (int) $updated->Get('prefix_length') === 26,
        'Expected an in-place rename and prefix update on repeated import.');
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
