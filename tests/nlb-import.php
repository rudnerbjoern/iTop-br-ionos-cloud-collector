<?php
/** Exercise native NLB sources through the Base CLI in both installed address models. */
declare(strict_types=1);

namespace BR\IonosCloud\Collector\Tests;

use DBObjectSearch;
use DBObjectSet;
use MetaModel;

/** Verify scoped adoption, repeated imports, manual relationships and retention of absent inventory. */
function verifyNlbImport(string $dir, string $uuid, int $cloud, int $backendLan, int $org, bool $bridge): void
{
    $resource = '12ea7840-01e1-428e-ac33-e33b99cd4971';
    $endpoint = "/datacenters/$uuid/networkloadbalancers";
    $otherEndpoint = '/datacenters/'.SECOND_VDC.'/networkloadbalancers';
    $properties = ['name' => 'Fixture load balancer', 'listenerLan' => 2, 'targetLan' => 1,
        'ips' => ['198.51.100.10', '198.51.100.11'], 'lbPrivateIps' => ['10.20.0.7/24', '10.20.0.8/24']];
    $item = static fn (array $fields): array =>
        ['id' => $resource, 'type' => 'networkloadbalancer', 'properties' => $fields];
    $lanItems = [
        ['id' => '1', 'properties' => ['name' => 'Backend LAN', 'public' => false]],
        ['id' => '2', 'properties' => ['name' => 'Listener LAN', 'public' => true]],
    ];
    setEndpoint($dir, "/datacenters/$uuid/lans", $lanItems);
    setLan($dir, SECOND_VDC, 'Private listener LAN in second VDC', false);
    $gateway = '26ea7840-01e1-428e-ac33-e33b99cd4971';
    setEndpoint($dir, "/datacenters/$uuid/natgateways", [['id' => $gateway, 'type' => 'natgateway',
        'properties' => ['name' => 'Shared public host fixture', 'publicIps' => ['198.51.100.10'], 'lans' => []]]]);
    $address = $bridge ? 'ipaddress_id' : 'address';
    $rootClass = 'CloudNetworkLoadBalancer';
    $listenerClass = $rootClass.'ListenerAddress';
    $backendClass = $rootClass.'BackendAddress';
    foreach ([$rootClass, $listenerClass, $backendClass] as $class) {
        verify(!MetaModel::IsValidAttCode($class, 'ionos_source_key'), "Unexpected NLB ownership field on $class.");
    }
    foreach ([$listenerClass, $backendClass] as $class) {
        verify(MetaModel::IsValidAttCode($class, 'address') === !$bridge
            && MetaModel::IsValidAttCode($class, 'ipaddress_id') === $bridge
            && !MetaModel::IsValidAttCode($class, 'ionos_synced_ip_id'), "Unexpected NLB address model on $class.");
    }
    $parent = MetaModel::GetObject('Cloud', $cloud);
    $other = one('SELECT Cloud WHERE provider_resource_id = :vdc AND org_id = :org AND provider_id = :provider',
        ['vdc' => SECOND_VDC, 'org' => $org, 'provider' => $parent->Get('provider_id')]);
    $otherCloud = (int) $other->GetKey();
    $lanLookup = "SELECT CloudLan WHERE cloud_id = :cloud AND provider_resource_id = :lan";
    $otherLan = (int) one($lanLookup, ['cloud' => $otherCloud, 'lan' => '1'])->GetKey();
    $getBalancer = static fn (int $vdc) => one(
        'SELECT CloudNetworkLoadBalancer WHERE cloud_id = :cloud AND provider_resource_id = :resource',
        ['cloud' => $vdc, 'resource' => $resource]
    );
    $read = static function ($balancer, string $role) use ($bridge, $address): array {
        $rows = [];
        $set = $balancer->Get($role.'_addresses_list');
        while ($row = $set->Fetch()) {
            $value = $row->Get($address);
            $ip = $bridge ? MetaModel::GetObject('IPAddress', $value)->Get('ip') : $value;
            $host = inet_ntop(inet_pton((string) $ip));
            verify(!isset($rows[$host]), "Duplicate NLB $role assignment for $host.");
            $rows[$host] = ['id' => (int) $row->GetKey(), 'host' => $bridge ? (int) $value : $host,
                'prefix' => $role === 'backend' ? (int) $row->Get('prefix_length') : null];
        }
        ksort($rows);
        return $rows;
    };
    // Reserve the CI before the source runs. Reconciliation must populate its listener LAN and retain its CI identity.
    $reserved = natFixtureObject($rootClass, ['cloud_id' => $cloud, 'org_id' => $org, 'provider_resource_id' => $resource,
        'name' => 'Reserved balancer', 'listener_lan_id' => $backendLan, 'backend_lan_id' => $backendLan]);
    $lockedFields = ['cloud_id', 'provider_resource_id', 'org_id', 'name', 'listener_lan_id', 'backend_lan_id'];
    verifyGatewayFieldLocks(MetaModel::GetObject($rootClass, $reserved), $lockedFields, false);
    $existingHost = '10.20.0.7';
    $manualHost = '10.20.0.12';
    if ($bridge) {
        $publicBlock = natFixtureObject('IPv4Block', ['org_id' => $org, 'name' => 'NLB public block',
            'firstip' => '198.51.100.0', 'lastip' => '198.51.100.255']);
        $publicSubnet = natFixtureObject('IPv4Subnet', ['org_id' => $org, 'name' => 'NLB public subnet',
            'ip' => '198.51.100.0', 'mask' => '255.255.255.0', 'block_id' => $publicBlock]);
        $block = natFixtureObject('IPv4Block', ['org_id' => $org, 'name' => 'NLB backend block',
            'firstip' => '10.20.0.0', 'lastip' => '10.20.0.255']);
        $subnet = natFixtureObject('IPv4Subnet', ['org_id' => $org, 'name' => 'NLB backend subnet',
            'ip' => '10.20.0.0', 'mask' => '255.255.255.0', 'block_id' => $block]);
        manualIpLink($cloud, $subnet);
        $manual6 = one("SELECT IPv6Block WHERE org_id = :org AND name = 'Manual IPv6 block'", ['org' => $org]);
        $subnet6 = natFixtureObject('IPv6Subnet', ['org_id' => $org, 'name' => 'NLB backend IPv6 subnet',
            'ip' => '2001:db8:abcd:3433::', 'mask' => 64, 'block_id' => $manual6->GetKey()]);
        $existingHost = natFixtureObject('IPv4Address', ['org_id' => $org, 'ip' => $existingHost, 'subnet_id' => $subnet]);
        $manualHost = natFixtureObject('IPv4Address', ['org_id' => $org, 'ip' => $manualHost, 'subnet_id' => $subnet]);
    }
    $v6 = '2001:db8:abcd:3433::7';
    $properties['lbPrivateIps'][] = "$v6/64";
    $adopted = natFixtureObject($backendClass, ['load_balancer_id' => $reserved, $address => $existingHost, 'prefix_length' => 30]);
    $manual = natFixtureObject($backendClass, ['load_balancer_id' => $reserved, $address => $manualHost, 'prefix_length' => 28]);
    setEndpoint($dir, $endpoint, [$item($properties)]);
    setEndpoint($dir, $otherEndpoint, [$item(['name' => 'Other VDC balancer', 'listenerLan' => 1, 'targetLan' => 1,
        'ips' => [], 'lbPrivateIps' => []])]);
    runCollector($dir, true);
    $initial = $getBalancer($cloud);
    verifyGatewayFieldLocks($initial, $lockedFields, true);
    $listenerLan = one($lanLookup, ['cloud' => $cloud, 'lan' => '2']);
    $otherBalancer = $getBalancer($otherCloud);
    verify((int) $initial->GetKey() === $reserved && $initial->Get('name') === $properties['name']
        && (int) $initial->Get('listener_lan_id') === (int) $listenerLan->GetKey()
        && (int) $initial->Get('backend_lan_id') === $backendLan, 'Expected NLB reservation adoption and scoped LAN roles.');
    verify((int) $otherBalancer->GetKey() !== $reserved && (int) $otherBalancer->Get('backend_lan_id') === $otherLan
        && (int) $otherBalancer->Get('listener_lan_id') === $otherLan, 'The same resource ID in a second VDC needs its own CI.');
    $listeners = $read($initial, 'listener');
    $backends = $read($initial, 'backend');
    verify(array_keys($listeners) === $properties['ips'] && array_keys($backends) === ['10.20.0.12', '10.20.0.7', '10.20.0.8', $v6]
        && $backends['10.20.0.7']['id'] === $adopted && $backends['10.20.0.7']['prefix'] === 24
        && $backends[$v6]['prefix'] === 64, 'Expected one native assignment per address and the reported backend prefixes.');
    $key = "$uuid/$resource";
    verifyNativeReplica($rootClass, $reserved, $key);
    verifyNativeReplica($rootClass, (int) $otherBalancer->GetKey(), SECOND_VDC."/$resource");
    $listenerKey = $bridge ? "$key/public" : $key;
    verifyNativeReplica($listenerClass, $listeners['198.51.100.10']['id'], "$listenerKey/198.51.100.10");
    verifyNativeReplica($backendClass, $adopted, "$key/10.20.0.7");
    verifyNativeReplica($backendClass, $backends[$v6]['id'], "$key/$v6");
    if ($bridge) {
        $shared = one('SELECT CloudNatGatewayPublicAddress AS a JOIN CloudNatGateway AS g ON a.nat_gateway_id = g.id'
            .' WHERE g.cloud_id = :cloud AND g.provider_resource_id = :gateway', ['cloud' => $cloud, 'gateway' => $gateway]);
        verify((int) $shared->Get('ipaddress_id') === $listeners['198.51.100.10']['host'], 'NAT and NLB must share the same public host.');
        verifyNativeReplica('IPv4Address', $listeners['198.51.100.10']['host'], "$org/$publicSubnet/198.51.100.10");
        verifyNativeReplica('IPv4Address', $backends['10.20.0.7']['host'], "$org/$subnet/10.20.0.7");
        verifyNativeReplica('IPv6Address', $backends[$v6]['host'], "$org/$subnet6/$v6");
    }
    runCollector($dir, true);
    $repeat = $getBalancer($cloud);
    verify($read($repeat, 'listener') === $listeners && $read($repeat, 'backend') === $backends,
        'Repeat import must retain assignment and host identities.');
    $lanItems[] = ['id' => '3', 'properties' => ['name' => 'Replacement listener LAN', 'public' => true]];
    setEndpoint($dir, "/datacenters/$uuid/lans", $lanItems);
    $properties['listenerLan'] = 3;
    $properties['name'] = 'Renamed load balancer';
    $properties['lbPrivateIps'][0] = '10.20.0.7/26';
    $properties['lbPrivateIps'][1] = '10.20.0.9/24';
    setEndpoint($dir, $endpoint, [$item($properties)]);
    runCollector($dir, true);
    $renamed = $getBalancer($cloud);
    $updated = $read($renamed, 'backend');
    $movedLan = one($lanLookup, ['cloud' => $cloud, 'lan' => '3']);
    verify((int) $renamed->GetKey() === $reserved && $renamed->Get('name') === $properties['name']
        && $renamed->Get('listener_lan_id') == $movedLan->GetKey() && (int) $renamed->Get('backend_lan_id') === $backendLan
        && $updated['10.20.0.7']['id'] === $adopted && $updated['10.20.0.7']['prefix'] === 26
        && $updated['10.20.0.8'] === $backends['10.20.0.8'] && $updated['10.20.0.9']['prefix'] === 24
        && $updated['10.20.0.12']['id'] === $manual && $updated['10.20.0.12']['prefix'] === 28,
        'Rename, prefix update and a new host must preserve omitted and manual assignments.');
    $owners = new DBObjectSet(DBObjectSearch::FromOQL('SELECT SynchroReplica WHERE dest_class = :class AND dest_id = :id'),
        [], ['class' => $backendClass, 'id' => $manual]);
    verify($owners->Count() === 0, 'The unrelated manual NLB assignment must stay unbound.');
    $properties['name'] = 'Incomplete inventory';
    setEndpoint($dir, $endpoint, [$item($properties)]);
    setEndpoint($dir, $otherEndpoint, [], 403);
    $failure = runCollector($dir, false);
    verify(str_contains($failure, $otherEndpoint) && $getBalancer($cloud)->Get('name') === 'Renamed load balancer',
        'A failed fetch in a second VDC must prevent an update from the partial inventory.');
    if ($bridge) {
        // The public subnet is also linked to this Cloud. Switching the listener to its private LAN must reuse these hosts.
        manualIpLink($cloud, $publicSubnet);
        $properties['name'] = 'Listener in private LAN';
        $properties['listenerLan'] = 1;
        setEndpoint($dir, $endpoint, [$item($properties)]);
        setEndpoint($dir, $otherEndpoint, []);
        runCollector($dir, true);
        $privateListener = $getBalancer($cloud);
        verify((int) $privateListener->Get('listener_lan_id') === $backendLan && $read($privateListener, 'listener') === $listeners,
            'A visibility change resolving to the same TeemIP hosts must reuse both assignment CIs.');

        // The existing host and subnet belong to the first Cloud. The second Cloud's private listener cannot reuse them.
        setEndpoint($dir, $endpoint, []);
        setEndpoint($dir, $otherEndpoint, [$item(['name' => 'Other VDC balancer', 'listenerLan' => 1, 'targetLan' => 1,
            'ips' => ['10.20.0.7'], 'lbPrivateIps' => []])]);
        runCollector($dir, false);
        verify($read($getBalancer($otherCloud), 'listener') === [],
            'A private listener must not import a host that only resolves in a different Cloud.');
    }
    setEndpoint($dir, $endpoint, []);
    setEndpoint($dir, $otherEndpoint, []);
    setEndpoint($dir, "/datacenters/$uuid/natgateways", []);
    runCollector($dir, true);
    $retained = $getBalancer($cloud);
    verify((int) $retained->GetKey() === $reserved && $read($retained, 'listener') === $listeners
        && $read($retained, 'backend') === $updated && $getBalancer($otherCloud)->GetKey() == $otherBalancer->GetKey(),
        'An empty inventory must retain load balancers, manual assignments, native assignments and their hosts.');
    echo "Native NLB replicas, adoption, scoped LANs, address updates, partial coverage and retention passed.\n";
}
