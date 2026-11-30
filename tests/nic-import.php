<?php

declare(strict_types=1);

namespace BR\IonosCloud\Collector\Tests;

use DBObjectSearch;
use DBObjectSet;
use MetaModel;

const NIC_SERVER = 'a4d73e74-78ab-4c57-b420-fa8127e61001';
const NIC_SECOND_SERVER = 'a4d73e74-78ab-4c57-b420-fa8127e61002';
const NIC_OTHER_VDC_SERVER = 'a4d73e74-78ab-4c57-b420-fa8127e61003';
const NIC_A = '94743218-1b98-43ef-93ec-2b4576b39001';
const NIC_B = '94743218-1b98-43ef-93ec-2b4576b39002';
const NIC_C = '94743218-1b98-43ef-93ec-2b4576b39003';
const NIC_D = '94743218-1b98-43ef-93ec-2b4576b39004';
const NIC_SHARED = '10.77.20.11';
const NIC_MOVING = '10.77.20.12';
const NIC_LAST_USE = '10.77.20.13';
const NIC_CONTESTED = '10.77.24.15';
const NIC_TWO_SUBNETS = '10.77.24.17';
const NIC_IP6 = '2001:db8:dd18:1010::11';
const NIC_IP6_B = '2001:db8:dd18:1010::12';

function nicObservation(string $id, array $properties): array
{
    return ['id' => $id, 'type' => 'nic', 'properties' => $properties];
}

function nicReplica(string $class, int $destination): DBObjectSet
{
    return new DBObjectSet(DBObjectSearch::FromOQL('SELECT SynchroReplica WHERE dest_class = :class AND dest_id = :id'),
        [], ['class' => $class, 'id' => $destination]);
}

function ageNicReplica(string $class, int $id, int $period): string
{
    $set = nicReplica($class, $id);
    verify($set->Count() === 1, "Expected one replica before aging $class.");
    $replica = $set->Fetch();
    $seen = \SynchroExecution::GetDataBaseCurrentDateTime();
    $seen->modify('-'.($period + 60).' seconds');
    $timestamp = $seen->format('Y-m-d H:i:s');
    $replica->Set('status_last_seen', $timestamp);
    $replica->DBUpdate();
    return $timestamp;
}

function nicObject(string $uuid): \DBObject
{
    return one('SELECT LogicalInterface WHERE provider_resource_id = :id', ['id' => $uuid]);
}

/** Return the actual rows the interface exposes, keeping native link and host IDs. */
function nicAddresses(int $interface, bool $native = false): array
{
    $class = $native ? 'lnkIPInterfaceToIPAddress' : 'CloudInterfaceAddress';
    $parent = $native ? 'ipinterface_id' : 'interface_id';
    $set = new DBObjectSet(DBObjectSearch::FromOQL("SELECT $class WHERE $parent = :id"), [], ['id' => $interface]);
    $rows = [];
    while ($row = $set->Fetch()) {
        $host = $native ? (int) $row->Get('ipaddress_id') : null;
        $ip = $native ? MetaModel::GetObject('IPAddress', $host)->Get('ip') : $row->Get('address');
        $canonical = inet_ntop(inet_pton((string) $ip));
        $prefix = $row->Get($native ? 'cloud_prefix_length' : 'prefix_length');
        verify(!isset($rows[$canonical]), "Duplicate $class assignment for $ip.");
        $rows[$canonical] = [
            'id' => (int) $row->GetKey(), 'host' => $host, 'prefix' => $prefix === null || $prefix === '' ? null : (int) $prefix,
        ];
    }
    ksort($rows);
    return $rows;
}

function nicSubnet(int $org, int $block, string $address, string $mask, string $name): int
{
    return natFixtureObject('IPv4Subnet', ['org_id' => $org, 'block_id' => $block, 'ip' => $address,
        'name' => $name, 'mask' => $mask, 'reserve_subnet_ips' => 'reserve_no']);
}

function nicBlock(int $org, string $start, string $end, string $name, int $parent = 0): int
{
    return natFixtureObject('IPv4Block', ['org_id' => $org, 'name' => $name, 'parent_id' => $parent,
        'firstip' => $start, 'lastip' => $end]);
}

function removeNicSubnetLink(int $id): void
{
    MetaModel::GetObject('lnkCloudToIPObject', $id)->DBDelete();
}

function verifyNicReplica(string $class, int $id, string $key, bool $creator, string $sourceName): void
{
    $set = nicReplica($class, $id);
    verify($set->Count() === 1, "Expected one native replica for $class.");
    $replica = $set->Fetch();
    $source = MetaModel::GetObject('SynchroDataSource', (int) $replica->Get('sync_source_id'));
    $row = $replica->LoadExtendedDataFromTable($source->GetDataTable());
    verify($source->Get('name') === $sourceName && $source->Get('scope_class') === $class
        && $source->Get('delete_policy') === 'delete' && $replica->Get('status') === 'synchronized'
        && (bool) $replica->Get('status_dest_creator') === $creator && $row['primary_key'] === $key,
        "Unexpected native synchronization ownership or identity for $class.");
}

/** Exercise provider pages and native synchronization from the installed Base CLI. */
function verifyNicImport(string $directory, string $vdc, int $cloud, int $otherCloud, int $org, int $provider, bool $bridge): void
{
    $file = "$directory/conf/params.local.xml";
    $previous = file_get_contents($file);
    $config = simplexml_load_string($previous);
    $period = 120;
    $config->json_placeholders->full_load_interval = (string) $period;
    $config->max_chunk_size = '1';
    $config->asXML($file);
    $servers = "/datacenters/$vdc/servers";
    $otherServers = '/datacenters/'.SECOND_VDC.'/servers';
    $path = "$servers/".NIC_SERVER.'/nics';
    $secondPath = "$servers/".NIC_SECOND_SERVER.'/nics';
    $otherPath = "$otherServers/".NIC_OTHER_VDC_SERVER.'/nics';
    $observers = [vmServer(NIC_SERVER, 'NIC laboratory VM'), vmServer(NIC_SECOND_SERVER, 'NIC sibling VM')];
    $otherObservers = [vmServer(NIC_OTHER_VDC_SERVER, 'NIC VM in another VDC')];
    $scope = "org $org - provider $provider";
    $addressClass = $bridge ? 'lnkIPInterfaceToIPAddress' : 'CloudInterfaceAddress';
    $stateFile = "$directory/nic-target-state.json";
    $a = ['name' => 'Fixture NIC', 'mac' => '02:00:00:18:00:01', 'lan' => 1,
        'ips' => [NIC_SHARED.'/24', NIC_SHARED, NIC_MOVING, NIC_LAST_USE, NIC_CONTESTED],
        'ipv6Ips' => ['2001:0DB8:DD18:1010:0:0:0:11/64', NIC_IP6, NIC_IP6_B],
        'ipv6CidrBlock' => '2001:db8:dd18:1010:1::/80'];
    $b = ['name' => '', 'mac' => '02:00:00:18:00:02', 'lan' => 2, 'ips' => [NIC_CONTESTED], 'ipv6Ips' => []];
    $c = ['name' => 'NIC in second VDC', 'mac' => '02:00:00:18:00:03', 'lan' => 1, 'ips' => [NIC_SHARED], 'ipv6Ips' => []];
    $d = ['name' => 'NIC on a second active VM', 'mac' => '02:00:00:18:00:04', 'lan' => 1, 'ips' => [NIC_SHARED], 'ipv6Ips' => []];
    $publish = static function (array $a, array $b, ?int $pageTwoStatus = null) use ($directory, $path): void {
        setEndpoint($directory, $path, [nicObservation(NIC_A, $a), nicObservation(NIC_B, $b)], pageTwoStatus: $pageTwoStatus);
    };
    try {
        foreach ([$vdc, SECOND_VDC] as $datacenter) {
            setEndpoint($directory, "/datacenters/$datacenter/natgateways", []);
            setEndpoint($directory, "/datacenters/$datacenter/networkloadbalancers", []);
        }
        setEndpoint($directory, $servers, $observers);
        setEndpoint($directory, $otherServers, $otherObservers);
        setEndpoint($directory, "/datacenters/$vdc/lans", [
            ['id' => '1', 'properties' => ['name' => 'NIC internal LAN', 'public' => false]],
            ['id' => '2', 'properties' => ['name' => 'NIC alternate LAN', 'public' => false]],
        ]);
        setLan($directory, SECOND_VDC, 'NIC independent LAN', false);
        runCollector($directory, true);
        $vm = (int) vmByIdentity($cloud, NIC_SERVER)->GetKey();
        $secondVm = (int) vmByIdentity($cloud, NIC_SECOND_SERVER)->GetKey();
        $otherVm = (int) vmByIdentity($otherCloud, NIC_OTHER_VDC_SERVER)->GetKey();
        $lan = static fn (int $parent, string $number): \DBObject => one(
            'SELECT CloudLan WHERE cloud_id = :id AND provider_resource_id = :number',
            ['id' => $parent, 'number' => $number],
        );
        $lanOne = (int) $lan($cloud, '1')->GetKey();
        $lanTwo = (int) $lan($cloud, '2')->GetKey();
        $otherLan = (int) $lan($otherCloud, '1')->GetKey();
        $manual = natFixtureObject('LogicalInterface', ['name' => $a['name'], 'virtualmachine_id' => $vm,
            'macaddress' => $a['mac']] + ($bridge ? [] : ['ipaddress' => '192.0.2.44']));
        $adopted = natFixtureObject('LogicalInterface', ['name' => 'NIC reserved in advance', 'virtualmachine_id' => $vm,
            'provider_resource_id' => NIC_B, 'comment' => 'Preserved manual comment']);
        if ($bridge) {
            $root = nicBlock($org, '10.77.0.0', '10.77.255.255', 'NIC address space');
            $good = nicSubnet($org, $root, '10.77.20.0', '255.255.254.0', 'NIC active subnet');
            $original = nicSubnet($org, $root, '10.77.24.0', '255.255.252.0', 'NIC original subnet');
            $outside = nicBlock($org, '10.77.20.0', '10.77.20.255', 'NIC other VDC address space', $root);
            $otherSubnet = nicSubnet($org, $outside, '10.77.20.0', '255.255.255.0', 'NIC other VDC subnet');
            $branch = nicBlock($org, '10.77.24.0', '10.77.25.255', 'NIC alternate address space', $root);
            // TeemIP chooses the smallest containing block and checks subnet overlap inside each block.
            $firstCandidate = nicSubnet($org, $branch, '10.77.24.0', '255.255.254.0', 'NIC alternate subnet');
            foreach ([[$good, $root], [$original, $root], [$otherSubnet, $outside], [$firstCandidate, $branch]] as [$subnet, $block]) {
                verify((int) MetaModel::GetObject('IPv4Subnet', $subnet)->Get('block_id') === $block,
                    'The fixture requires overlapping subnets allocated in different eligible blocks.');
            }
            manualIpLink($cloud, $good);
            manualIpLink($cloud, $original);
            manualIpLink($otherCloud, $otherSubnet);
            $sharedHost = natFixtureObject('IPv4Address', ['org_id' => $org, 'subnet_id' => $good,
                'ip' => NIC_SHARED, 'status' => 'allocated']);
            $contestedHost = natFixtureObject('IPv4Address', ['org_id' => $org, 'subnet_id' => $original, 'ip' => NIC_CONTESTED]);
            $adoptedLink = natFixtureObject('lnkIPInterfaceToIPAddress', ['ipinterface_id' => $adopted, 'ipaddress_id' => $contestedHost]);
            $manualLink = natFixtureObject('lnkIPInterfaceToIPAddress', ['ipinterface_id' => $manual, 'ipaddress_id' => $contestedHost]);
            $v6Block = natFixtureObject('IPv6Block', ['org_id' => $org, 'name' => 'NIC IPv6 block',
                'firstip' => '2001:db8:dd18:1000::', 'lastip' => '2001:db8:dd18:10ff:ffff:ffff:ffff:ffff']);
            $v6Subnet = natFixtureObject('IPv6Subnet', ['org_id' => $org, 'block_id' => $v6Block, 'name' => 'NIC IPv6 subnet',
                'ip' => '2001:db8:dd18:1010::', 'mask' => 64]);
            manualIpLink($cloud, $v6Subnet);
        }
        $publish($a, $b);
        setEndpoint($directory, $secondPath, [nicObservation(NIC_D, $d)]);
        setEndpoint($directory, $otherPath, [nicObservation(NIC_C, $c)]);
        runCollector($directory, true);
        $aId = (int) nicObject(NIC_A)->GetKey();
        $bId = (int) nicObject(NIC_B)->GetKey();
        $cId = (int) nicObject(NIC_C)->GetKey();
        $dId = (int) nicObject(NIC_D)->GetKey();
        verify($bId === $adopted && $aId !== $manual && nicObject(NIC_B)->Get('name') === 'NIC '.NIC_B
            && nicObject(NIC_B)->Get('comment') === 'Preserved manual comment', 'NIC name fallback/adoption changed.');
        foreach ([[$aId, $vm, $lanOne], [$bId, $vm, $lanTwo], [$cId, $otherVm, $otherLan], [$dId, $secondVm, $lanOne]]
            as [$interface, $machine, $network]) {
            $object = MetaModel::GetObject('LogicalInterface', $interface);
            $vmInterfaces = MetaModel::GetObject('VirtualMachine', $machine)->Get('logicalinterface_list')->GetColumnAsArray('id');
            $lanInterfaces = MetaModel::GetObject('CloudLan', $network)->Get('logical_interfaces_list')->GetColumnAsArray('id');
            verify((int) $object->Get('virtualmachine_id') === $machine && (int) $object->Get('cloud_lan_id') === $network
                && (int) $object->Get('org_id') === $org && in_array($interface, array_map('intval', $vmInterfaces), true)
                && in_array($interface, array_map('intval', $lanInterfaces), true), 'Expected NIC navigation through VM and LAN.');
            verifyGatewayFieldLocks($object, ['provider_resource_id'], true);
        }
        verifyNicReplica('LogicalInterface', $aId, NIC_A, true, "IONOS NICs - $scope");
        verifyNicReplica('LogicalInterface', $bId, NIC_B, false, "IONOS NICs - $scope");
        $initial = nicAddresses($aId, $bridge);
        verify(count($initial) === 6 && $initial[NIC_SHARED]['prefix'] === 24 && $initial[NIC_IP6]['prefix'] === 64
            && $initial[NIC_IP6_B]['prefix'] === null && !isset($initial['2001:db8:dd18:1010:1::']),
            'Expected canonical hosts, correct prefixes and no provider allocation host.');
        verify(nicAddresses($cId)[NIC_SHARED]['prefix'] === null, 'The same private host must remain visible in the second VDC.');
        if ($bridge) {
            verify(nicAddresses($cId, true) === [] && nicAddresses($aId) === [] && $initial[NIC_SHARED]['host'] === $sharedHost,
                'A private host must never resolve to the address object registered in another Cloud.');
            verifyNicReplica($addressClass, $adoptedLink, "$bId/$contestedHost", false, "IONOS NIC IPv4 links - $scope");
            $unclaimed = '10.77.20.14';
            $aRepeated = $a;
            $aRepeated['ips'][] = $unclaimed;
            $cRepeated = $c;
            $cRepeated['ips'][] = $unclaimed;
            $publish($aRepeated, $b);
            setEndpoint($directory, $otherPath, [nicObservation(NIC_C, $cRepeated)]);
            runCollector($directory, true);
            $unclaimedLookup = 'SELECT IPv4Address WHERE org_id = :org AND ip = :host';
            $unclaimedArgs = ['org' => $org, 'host' => $unclaimed];
            $unclaimedObjects = new DBObjectSet(DBObjectSearch::FromOQL($unclaimedLookup), [], $unclaimedArgs);
            verify(isset(nicAddresses($aId)[$unclaimed], nicAddresses($cId)[$unclaimed])
                && !isset(nicAddresses($aId, true)[$unclaimed]) && !isset(nicAddresses($cId, true)[$unclaimed])
                && $unclaimedObjects->Count() === 0,
                'Two eligible Cloud scopes for one absent host must both keep literals without a native creation attempt.');
            foreach ([$aId, $cId] as $interface) {
                ageNicReplica('CloudInterfaceAddress', nicAddresses($interface)[$unclaimed]['id'], $period);
            }
            $natPath = "/datacenters/$vdc/natgateways";
            setEndpoint($directory, $natPath, [[
                'id' => '79c15726-cc56-4250-99c0-78fecd123456', 'type' => 'natgateway', 'properties' => [
                    'name' => 'NIC shared source fixture', 'publicIps' => [],
                    'lans' => [['id' => 1, 'gatewayIps' => [$unclaimed.'/24']]],
                ],
            ]]);
            $publish($a, $b);
            runCollector($directory, true);
            $natHost = one($unclaimedLookup, $unclaimedArgs);
            verify((int) $natHost->Get('subnet_id') === $good && isset(nicAddresses($cId)[$unclaimed])
                && !isset(nicAddresses($aId)[$unclaimed]) && !isset(nicAddresses($cId, true)[$unclaimed]),
                'A competing NAT request must create one host in its verified scope without cross-linking the other Cloud.');
            ageNicReplica('CloudInterfaceAddress', nicAddresses($cId)[$unclaimed]['id'], $period);
            setEndpoint($directory, $natPath, []);
            setEndpoint($directory, $otherPath, [nicObservation(NIC_C, $c)]);
        } else {
            verify(MetaModel::GetObject('LogicalInterface', $manual)->Get('ipaddress') === '192.0.2.44',
                'The native scalar address must stay available for manual data.');
        }
        $a['name'] = 'Renamed fixture NIC';
        $a['mac'] = '02:00:00:18:00:09';
        $a['lan'] = 2;
        $a['ips'] = array_values(array_filter(array_reverse($a['ips']), static fn (string $ip): bool => $ip !== NIC_SHARED.'/24'));
        $a['ipv6Ips'] = array_reverse($a['ipv6Ips']);
        $a['ipv6Ips'][] = NIC_IP6_B.'/0';
        $publish($a, $b);
        runCollector($directory, true);
        $initial[NIC_SHARED]['prefix'] = null;
        $initial[NIC_IP6_B]['prefix'] = 0;
        verify(nicObject(NIC_A)->GetKey() == $aId && nicObject(NIC_A)->Get('name') === $a['name']
            && nicObject(NIC_A)->Get('macaddress') === $a['mac'] && (int) nicObject(NIC_A)->Get('cloud_lan_id') === $lanTwo
            && nicAddresses($aId, $bridge) === $initial,
            'Rename, MAC change, LAN move and address reorder must preserve IDs. A cleared prefix must stay distinct from /0.');

        if ($bridge) {
            // Current TeemIP prohibits duplicate hosts on insert. Exercise a complete reply for pre-existing duplicates.
            file_put_contents($stateFile, json_encode(['host' => NIC_CONTESTED,
                'candidates' => [$contestedHost => $original, $initial[NIC_LAST_USE]['host'] => $firstCandidate]], JSON_THROW_ON_ERROR));
            $output = runCollector($directory, true);
            $oldLink = $initial[NIC_CONTESTED]['id'];
            verify(str_contains($output, 'NIC '.NIC_A.' address '.NIC_CONTESTED.': multiple eligible TeemIP hosts')
                && str_contains($output, "Last verified assignment: link $oldLink to address $contestedHost")
                && nicAddresses($aId)[NIC_CONTESTED]['prefix'] === null && nicAddresses($bId)[NIC_CONTESTED]['prefix'] === null
                && nicAddresses($aId, true)[NIC_CONTESTED]['id'] === $oldLink,
                'Ambiguity must report the prior verified assignment and allow its native withdrawal interval.');
            ageNicReplica($addressClass, $oldLink, $period);
            ageNicReplica($addressClass, $adoptedLink, $period);
            runCollector($directory, true);
            verify(!isset(nicAddresses($aId, true)[NIC_CONTESTED])
                && nicAddresses($aId, true)[NIC_SHARED] === $initial[NIC_SHARED]
                && nicAddresses($bId, true)[NIC_CONTESTED]['id'] === $adoptedLink && nicReplica($addressClass, $adoptedLink)->Count() === 0
                && MetaModel::GetObject($addressClass, $manualLink, false) !== null,
                'Ambiguity must withdraw only the source-created pair and preserve unrelated and adopted manual pairs.');
            unlink($stateFile);
            $overlapScope = manualIpLink($cloud, $firstCandidate);
            $overlap = $a;
            $overlap['ips'][] = NIC_TWO_SUBNETS;
            $publish($overlap, $b);
            $output = runCollector($directory, true);
            $overlapLiterals = nicAddresses($aId);
            verify(str_contains($output, 'NIC '.NIC_A.' address '.NIC_TWO_SUBNETS.': multiple eligible TeemIP subnets')
                && isset($overlapLiterals[NIC_TWO_SUBNETS]) && !isset(nicAddresses($aId, true)[NIC_TWO_SUBNETS])
                && nicAddresses($aId, true)[NIC_SHARED] === $initial[NIC_SHARED],
                'A complete lookup of two real linked subnets must also retain a single unresolved literal.');
            removeNicSubnetLink($overlapScope);
            ageNicReplica('CloudInterfaceAddress', $overlapLiterals[NIC_TWO_SUBNETS]['id'], $period);
            $publish($a, $b);
            foreach ([$aId, $bId] as $interface) {
                ageNicReplica('CloudInterfaceAddress', nicAddresses($interface)[NIC_CONTESTED]['id'], $period);
            }
            runCollector($directory, true);
            $initial = nicAddresses($aId, true);
            runCollector($directory, true);
            verify(nicAddresses($aId) === [] && nicAddresses($bId) === [] && nicAddresses($aId, true) === $initial
                && $initial[NIC_CONTESTED]['host'] === $contestedHost && nicAddresses($bId, true)[NIC_CONTESTED]['id'] === $adoptedLink,
                'Restored resolution must retire both literals and replay stable native links.');
            $seen = [];
            foreach ([NIC_SHARED, NIC_LAST_USE] as $ip) {
                $seen[$ip] = ageNicReplica($addressClass, $initial[$ip]['id'], $period);
            }
            foreach ([false, true] as $partial) {
                file_put_contents($stateFile, json_encode(['host' => NIC_LAST_USE, 'partial' => $partial], JSON_THROW_ON_ERROR));
                $failure = runCollector($directory, true);
                foreach ($seen as $ip => $timestamp) {
                    verify(nicReplica($addressClass, $initial[$ip]['id'])->Fetch()->Get('status_last_seen') === $timestamp,
                        'A failed host read must stop updates and expiry for the entire family source.');
                }
                verify(str_contains($failure, 'NIC IPv4 assignments unchanged') && nicAddresses($aId, true) === $initial,
                    'Failed or incomplete target reads must leave verified assignments in place.');
            }
            unlink($stateFile);
        }

        $lastUse = $initial[NIC_LAST_USE]['id'];
        $v6Class = $bridge ? $addressClass : 'CloudInterfaceAddress';
        ageNicReplica($addressClass, $lastUse, $period);
        ageNicReplica($v6Class, $initial[NIC_IP6]['id'], $period);
        $unknown = $a;
        unset($unknown['ips']);
        $unknown['ipv6Ips'] = [];
        $publish($unknown, $b);
        runCollector($directory, true);
        $after = nicAddresses($aId, $bridge);
        verify($after[NIC_LAST_USE]['id'] === $lastUse && !isset($after[NIC_IP6]) && isset($after[NIC_IP6_B]),
            'An omitted family must preserve aged data while an explicit empty array expires aged rows only.');
        $unknown['ips'] = (object) [];
        $unknown['ipv6Ips'] = [NIC_IP6_B.'/0'];
        $publish($unknown, $b);
        $output = runCollector($directory, true);
        verify(str_contains($output, 'omitted or malformed IPv4 host array'),
            'The native run must report an empty JSON object as a malformed family.');
        verify(nicAddresses($aId, $bridge) === $after,
            'An empty JSON object must leave IPv4 untouched while the reported IPv6 /0 retains its assignment.');

        ageNicReplica('LogicalInterface', $aId, $period);
        $publish($a, $b, 403);
        $failure = runCollector($directory, true);
        verify(str_contains($failure, 'Incomplete NIC inventory') && nicObject(NIC_A)->GetKey() == $aId
            && nicAddresses($aId, $bridge) === $after, 'A failed second NIC page must preserve aged placements and assignments.');
        $publish($a, $b);
        setEndpoint($directory, $servers, $observers, pageTwoStatus: 403);
        $failure = runCollector($directory, false);
        verify(str_contains($failure, 'Incomplete IONOS server listing') && nicObject(NIC_A)->GetKey() == $aId
            && nicAddresses($aId, $bridge) === $after, 'Incomplete parents must preserve all previously verified NIC data.');
        setEndpoint($directory, $servers, $observers);
        $conflict = natFixtureObject('LogicalInterface', ['name' => 'Conflicting NIC reservation', 'virtualmachine_id' => $otherVm,
            'provider_resource_id' => NIC_A]);
        $failure = runCollector($directory, true);
        verify(str_contains($failure, 'Conflicting prior placement for NIC '.NIC_A)
            && (int) MetaModel::GetObject('LogicalInterface', $aId)->Get('virtualmachine_id') === $vm,
            'Conflicting prior placement must leave the existing source-owned NIC untouched.');
        MetaModel::GetObject('LogicalInterface', $conflict)->DBDelete();
        runCollector($directory, true);
        verify(nicObject(NIC_A)->GetKey() == $aId && nicAddresses($aId, $bridge)[NIC_LAST_USE]['id'] === $lastUse,
            'Replay after partial input must use the original verified placement and still-existing assignment.');

        $a['ips'] = array_values(array_filter($a['ips'], static fn (string $ip): bool => $ip !== NIC_MOVING));
        $b['ips'][] = NIC_MOVING;
        ageNicReplica($addressClass, $initial[NIC_MOVING]['id'], $period);
        $publish($a, $b);
        runCollector($directory, true);
        $moved = nicAddresses($bId, $bridge)[NIC_MOVING];
        verify(!isset(nicAddresses($aId, $bridge)[NIC_MOVING]) && $moved['host'] === $initial[NIC_MOVING]['host'],
            'Moving a host between NICs must expire its original assignment and retain the IP object.');
        if ($bridge) {
            $lastHost = $initial[NIC_LAST_USE]['host'];
            foreach ([$sharedHost, $lastHost] as $host) {
                $ip = MetaModel::GetObject('IPAddress', $host);
                verify($ip->Get('status') === 'allocated' && ($ip->GetAttributeFlags('status') & (OPT_ATT_READONLY | OPT_ATT_SLAVE)) === 0,
                    'The native detachment test requires writable allocated addresses.');
            }
            verify(nicAddresses($dId, true)[NIC_SHARED]['host'] === $sharedHost, 'Expected a second active VM using the shared address.');
        }
        setEndpoint($directory, $path, [nicObservation(NIC_B, $b)]);
        runCollector($directory, true);
        verify(MetaModel::GetObject('LogicalInterface', $aId, false) !== null, 'Disappearance retains the NIC before its full-load interval.');
        ageNicReplica('LogicalInterface', $aId, $period);
        ageNicReplica($addressClass, $lastUse, $period);
        runCollector($directory, true);
        verify(MetaModel::GetObject('LogicalInterface', $aId, false) === null && nicObject(NIC_B)->GetKey() == $bId
            && nicObject(NIC_D)->GetKey() == $dId && MetaModel::GetObject('LogicalInterface', $manual, false) !== null
            && vmByIdentity($cloud, NIC_SERVER)->GetKey() == $vm && vmByIdentity($cloud, NIC_SERVER)->Get('status') === 'production'
            && MetaModel::GetObject($addressClass, $lastUse, false) === null && nicReplica($addressClass, $lastUse)->Count() === 0
            && nicAddresses($bId, $bridge)[NIC_MOVING] === $moved, 'Withdrawal must delete only the missing source-created NIC and its children.');
        if ($bridge) {
            verify(MetaModel::GetObject('IPv4Address', $sharedHost)->Get('status') === 'allocated'
                && MetaModel::GetObject('IPv4Address', $lastHost)->Get('status') === 'released'
                && MetaModel::GetObject($addressClass, $manualLink, false) !== null,
                'Native detachment must retain both IP objects and release only the last-use address.');
        }
        foreach ([[$path, $bId], [$secondPath, $dId], [$otherPath, $cId]] as [$endpoint, $interface]) {
            setEndpoint($directory, $endpoint, []);
            ageNicReplica('LogicalInterface', $interface, $period);
        }
        ageNicReplica($addressClass, $moved['id'], $period);
        runCollector($directory, true);
        runCollector($directory, true);
        verify(nicReplica('LogicalInterface', $bId)->Count() === 0 && nicObject(NIC_B)->GetKey() == $bId
            && MetaModel::GetObject('LogicalInterface', $dId, false) === null
            && MetaModel::GetObject('LogicalInterface', $cId, false) === null && !isset(nicAddresses($bId, $bridge)[NIC_MOVING]),
            'Complete empty NIC inventory must remove the last source-created NIC and only the replica of the reserved NIC.');
        if ($bridge) {
            verify(nicAddresses($bId, true)[NIC_CONTESTED]['id'] === $adoptedLink
                && MetaModel::GetObject($addressClass, $manualLink, false) !== null,
                'Removing a reconciled NIC replica must preserve the NIC and all existing manual pairs.');
        }
        $config->json_placeholders->full_load_interval = '0';
        $config->asXML($file);
        setEndpoint($directory, $secondPath, [nicObservation(NIC_D, array_replace($d, ['ips' => []]))]);
        runCollector($directory, true);
        $zero = (int) nicObject(NIC_D)->GetKey();
        setEndpoint($directory, $secondPath, []);
        runCollector($directory, true);
        verify(MetaModel::GetObject('LogicalInterface', $zero, false) === null, 'Zero interval must execute the native empty full load.');
    } finally {
        file_put_contents($file, $previous);
        if (is_file($stateFile)) {
            unlink($stateFile);
        }
    }
    if ($bridge) {
        verifyNicWithoutIpv6($directory, $provider);
    }
    echo "Native NIC placement, prefixes, address authority, replay, ownership and withdrawals passed.\n";
}

/** Exercise a Bridge capability reply without IPv6 Management while retaining real native IPv4 synchronization. */
function verifyNicWithoutIpv6(string $directory, int $provider): void
{
    $configPath = "$directory/conf/params.local.xml";
    $pagesPath = "$directory/pages.json";
    $previous = file_get_contents($configPath);
    $previousPages = file_get_contents($pagesPath);
    $config = simplexml_load_string($previous);
    $org = natFixtureObject('Organization', ['name' => 'NIC fixture without IPv6']);
    $vdc = 'f97c6ba0-91a5-43d2-8b90-ba890a718000';
    $server = 'f97c6ba0-91a5-43d2-8b90-ba890a718001';
    $vdcPath = "/datacenters/$vdc";
    $records = [];
    $models = ["br-cloud-datamodel", "br-cloud-datamodel-bridge-for-teemip", "br-ionos-cloud-datamodel"];
    $installations = new DBObjectSet(DBObjectSearch::FromOQL(
        "SELECT ModuleInstallation WHERE name = 'datamodel'"), ['id' => false]);
    $installed = $installations->Fetch()->Get('installed');
    foreach ($models as $model) {
        $item = one('SELECT ModuleInstallation WHERE name = :name AND installed = :installed',
            ['name' => $model, 'installed' => $installed]);
        $id = (int) $item->GetKey();
        $records["ModuleInstallation::$id"] = ['class' => 'ModuleInstallation', 'key' => $id, 'code' => 0,
            'fields' => ['name' => $model, 'version' => $item->Get('version')]];
    }
    $stateFile = "$directory/nic-target-state.json";
    file_put_contents($stateFile, json_encode(['modules' => ['code' => 0, 'message' => 'Found: 3', 'objects' => $records]], JSON_THROW_ON_ERROR));
    try {
        $config->ionos_org_id = (string) $org;
        $config->asXML($configPath);
        // The native Cloud reconciliation identity uses the provider and VDC UUID across customers.
        setEndpoint($directory, '/datacenters', [['id' => $vdc, 'properties' => [
            'name' => 'IPv4-only capability test VDC', 'location' => 'de/txl',
            'secAuthProtection' => false, 'ipv6CidrBlock' => null,
        ]]]);
        setLan($directory, $vdc, 'IPv4-only capability test LAN', false);
        setEndpoint($directory, "$vdcPath/natgateways", []);
        setEndpoint($directory, "$vdcPath/networkloadbalancers", []);
        setEndpoint($directory, "$vdcPath/servers", [vmServer($server, 'IPv4-only capability test VM')]);
        runCollector($directory, true);
        $cloud = one('SELECT Cloud WHERE provider_resource_id = :id AND org_id = :org AND provider_id = :p',
            ['id' => $vdc, 'org' => $org, 'p' => $provider]);
        $block = nicBlock($org, '10.78.0.0', '10.78.0.255', 'IPv4-only capability test block');
        $subnet = nicSubnet($org, $block, '10.78.0.0', '255.255.255.0', 'IPv4-only capability test subnet');
        manualIpLink((int) $cloud->GetKey(), $subnet);
        $path = "$vdcPath/servers/$server/nics";
        $uuid = '94743218-1b98-43ef-93ec-2b4576b39005';
        setEndpoint($directory, $path, [nicObservation($uuid, ['name' => 'NIC with no IPv6 capability', 'lan' => 1,
            'ips' => ['10.78.0.20'], 'ipv6Ips' => [NIC_IP6.'/64'], 'ipv6CidrBlock' => '2001:db8:dd18:1010:1::/80'])]);
        runCollector($directory, true);
        $interface = (int) nicObject($uuid)->GetKey();
        $sources = new DBObjectSet(DBObjectSearch::FromOQL('SELECT SynchroDataSource WHERE name = :name OR name = :host'),
            [], ['name' => "IONOS NIC IPv6 links - org $org - provider $provider",
                'host' => "IONOS NAT IPv6 addresses - org $org - provider $provider"]);
        verify(!is_file("$directory/unexpected-nic-ipv6-read") && $sources->Count() === 0
            && array_keys(nicAddresses($interface, true)) === ['10.78.0.20']
            && array_keys(nicAddresses($interface)) === [NIC_IP6] && nicAddresses($interface)[NIC_IP6]['prefix'] === 64,
            'Bridge without advertised IPv6 must resolve IPv4 and expose IPv6 literals without making IPv6 native reads or sources.');
    } finally {
        unlink($stateFile);
        file_put_contents($configPath, $previous);
        file_put_contents($pagesPath, $previousPages);
    }
}
