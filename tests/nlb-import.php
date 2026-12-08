<?php

/**
 * Exercise native NLB sources through the Base CLI in both installed address models.
 *
 * @copyright   Copyright (C) 2026 Björn Rudner
 * @license     https://www.gnu.org/licenses/gpl-3.0.en.html
 */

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
            $rows[$host] = ['id' => (int) $row->GetKey(), 'host' => $bridge ? (int) $value : $host];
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
    $adopted = natFixtureObject($backendClass, ['load_balancer_id' => $reserved, $address => $existingHost]);
    $manual = natFixtureObject($backendClass, ['load_balancer_id' => $reserved, $address => $manualHost]);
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
        && $backends['10.20.0.7']['id'] === $adopted, 'Expected one native assignment per address.');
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
        verifyNativeReplica('IPv4Address', $listeners['198.51.100.10']['host'], "$org/198.51.100.10");
        verifyNativeReplica('IPv4Address', $backends['10.20.0.7']['host'], "$org/10.20.0.7");
        verifyNativeReplica('IPv6Address', $backends[$v6]['host'], "$org/$subnet6/$v6");
    }
    runCollector($dir, true);
    $repeat = $getBalancer($cloud);
    verify($read($repeat, 'listener') === $listeners && $read($repeat, 'backend') === $backends,
        'Repeat import must retain assignment and host identities.');
    verifyNlbRules($dir, $uuid, "$endpoint/$resource/forwardingrules", "$otherEndpoint/$resource/forwardingrules",
        $reserved, $listeners['198.51.100.10']['id'], $org, $bridge);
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
        && $updated['10.20.0.7']['id'] === $adopted
        && $updated['10.20.0.8'] === $backends['10.20.0.8'] && isset($updated['10.20.0.9'])
        && $updated['10.20.0.12']['id'] === $manual,
        'Rename, a provider CIDR change and a new host must preserve omitted and manual assignments.');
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

/** Return the native target identities and weights by address and port in either model. */
function nlbRuleTargets(int $rule, bool $bridge): array
{
    $targets = [];
    $set = MetaModel::GetObject('CloudNetworkLoadBalancerForwardingRule', $rule)->Get('targets_list');
    while ($row = $set->Fetch()) {
        $ip = $bridge ? MetaModel::GetObject('IPAddress', $row->Get('ipaddress_id'))->Get('ip') : $row->Get('address');
        $key = inet_ntop(inet_pton((string) $ip)).'/'.$row->Get('port');
        verify(!isset($targets[$key]), 'The same endpoint occurs twice on one rule.');
        $targets[$key] = ['id' => (int) $row->GetKey(), 'weight' => (int) $row->Get('weight'),
            'host' => $bridge ? (int) $row->Get('ipaddress_id') : $ip];
    }
    ksort($targets);
    return $targets;
}

/** Verify creation, scoped identity, incomplete reads and native expiry of forwarding rules and targets. */
function verifyNlbRules(string $dir, string $vdc, string $path, string $otherPath, int $balancer, int $listener,
    int $org, bool $bridge): void
{
    $ruleClass = 'CloudNetworkLoadBalancerForwardingRule';
    $targetClass = 'CloudNetworkLoadBalancerRuleTarget';
    $first = ['id' => 'ef80f465-4d88-4160-a063-ad30aba727f5', 'type' => 'forwardingrule', 'properties' => [
        'name' => 'HTTPS frontend', 'listenerIp' => '198.51.100.10', 'listenerPort' => 443, 'protocol' => 'TCP',
        'algorithm' => 'ROUND_ROBIN', 'targets' => [
            ['ip' => '10.20.0.21', 'port' => 8443, 'weight' => 80], ['ip' => '10.20.0.22', 'port' => 8443, 'weight' => 20],
        ],
    ]];
    $second = $first;
    $second['id'] = '8cddf6f7-d8bb-4148-b025-0470848b5013';
    $second['properties']['name'] = 'HTTP admin';
    $second['properties']['protocol'] = 'HTTP';
    $second['properties']['listenerPort'] = 444;
    $second['properties']['targets'] = [$first['properties']['targets'][0]];
    $a = '10.20.0.21/8443';
    $b = '10.20.0.22/8443';
    $lookup = static fn (array $rule) => one('SELECT CloudNetworkLoadBalancerForwardingRule WHERE load_balancer_id = :nlb AND provider_resource_id = :uuid',
        ['nlb' => $balancer, 'uuid' => $rule['id']]);
    $balancerBefore = MetaModel::GetObject('CloudNetworkLoadBalancer', $balancer);
    $listenerIds = $balancerBefore->Get('listener_addresses_list')->GetColumnAsArray('id');
    $backendIds = $balancerBefore->Get('backend_addresses_list')->GetColumnAsArray('id');
    $savedPages = file_get_contents("$dir/pages.json");
    try {
        setEndpoint($dir, $path, [$first, $second]);
        runCollector($dir, true);
        $one = $lookup($first);
        $firstId = (int) $one->GetKey();
        $adminRule = $lookup($second);
        $secondId = (int) $adminRule->GetKey();
        verify($adminRule->Get('protocol') === 'http', 'The HTTP admin rule must keep its provider protocol.');
        $nlb = MetaModel::GetObject('CloudNetworkLoadBalancer', $balancer);
        verify((int) $one->Get('listener_address_id') === $listener && $one->Get('protocol') === 'tcp'
            && $one->Get('algorithm') === 'round_robin' && (int) $one->Get('listener_port') === 443
            && $nlb->Get('rules_list')->Count() === 2, 'Expected both native rules under the balancer and its existing listener assignment.');
        verifyGatewayFieldLocks($one, ['provider_resource_id'], true);
        $initial = nlbRuleTargets($firstId, $bridge);
        $shared = nlbRuleTargets($secondId, $bridge);
        verify(array_keys($initial) === [$a, $b] && array_keys($shared) === [$a]
            && $initial[$a]['weight'] === 80 && $initial[$b]['weight'] === 20
            && $shared[$a]['id'] !== $initial[$a]['id'] && $shared[$a]['host'] === $initial[$a]['host'],
            'The same backend endpoint must have independent memberships under the two rules.');
        if ($bridge) {
            $host = one('SELECT IPv4Address WHERE org_id = :org AND ip = :ip', ['org' => $org, 'ip' => '10.20.0.21']);
            $subnet = one("SELECT IPv4Subnet WHERE org_id = :org AND name = 'NLB backend subnet'", ['org' => $org]);
            verify((int) $host->GetKey() === $shared[$a]['host'] && (int) $host->Get('subnet_id') === (int) $subnet->GetKey(),
                'Both rules must reference the same native TeemIP address in the backend subnet.');
        }
        runCollector($dir, true);
        verify(nlbRuleTargets($firstId, $bridge) === $initial && nlbRuleTargets($secondId, $bridge) === $shared,
            'Replay must preserve both rule and target identities.');

        $first['properties']['name'] = 'HTTPS blue';
        $first['properties']['listenerPort'] = 10443;
        $first['properties']['targets'] = array_reverse($first['properties']['targets']);
        $first['properties']['targets'][0]['weight'] = 0;
        setEndpoint($dir, $path, [$second, $first]);
        runCollector($dir, true);
        $renamed = $lookup($first);
        $initial[$b]['weight'] = 0;
        verify((int) $renamed->GetKey() === $firstId && $renamed->Get('name') === 'HTTPS blue'
            && (int) $renamed->Get('listener_port') === 10443 && nlbRuleTargets($firstId, $bridge) === $initial,
            'Port, name, order and a zero weight must preserve the native rule and target IDs.');

        $period = (int) MetaModel::GetObject('SynchroDataSource', one('SELECT SynchroReplica WHERE dest_class = :class AND dest_id = :id',
            ['class' => $targetClass, 'id' => $initial[$a]['id']])->Get('sync_source_id'))->Get('full_load_periodicity');
        verify($period > 0, 'Expected a positive target withdrawal interval.');
        $first['properties']['targets'] = [$first['properties']['targets'][0]];
        setEndpoint($dir, $path, [$first, $second]);
        runCollector($dir, true);
        verify(nlbRuleTargets($firstId, $bridge) === $initial, 'A recently seen withdrawn membership must keep its grace period.');
        expireFixtureReplica($targetClass, $initial[$a]['id'], $period);
        runCollector($dir, true);
        verify(nlbRuleTargets($firstId, $bridge) === [$b => $initial[$b]] && nlbRuleTargets($secondId, $bridge) === $shared,
            'Expiring one membership must preserve the other rule and its shared endpoint.');

        expireFixtureReplica($ruleClass, $firstId, $period);
        expireFixtureReplica($targetClass, $initial[$b]['id'], $period);
        setEndpoint($dir, $path, []);
        setEndpoint($dir, $otherPath, [], 403);
        setPage($dir, $vdc, 'VDC during incomplete forwarding inventory', false);
        $error = runCollector($dir, false);
        verify(str_contains($error, $otherPath) && nlbRuleTargets($firstId, $bridge) === [$b => $initial[$b]]
            && MetaModel::GetObject('Cloud', $nlb->Get('cloud_id'))->Get('name') === 'VDC during incomplete forwarding inventory',
            'Incomplete rule coverage must retain expired rules and targets while independent sources synchronize.');

        $omitted = $first;
        unset($omitted['properties']['targets']);
        setEndpoint($dir, $otherPath, []);
        setEndpoint($dir, $path, [$omitted, $second]);
        runCollector($dir, false);
        verify(nlbRuleTargets($firstId, $bridge) === [$b => $initial[$b]], 'An omitted target list must preserve the expired target.');
        $malformed = $first;
        $malformed['properties']['targets'] = (object) ['ip' => '10.20.0.22', 'port' => 8443];
        setEndpoint($dir, $path, [$malformed, $second]);
        runCollector($dir, false);
        verify(nlbRuleTargets($firstId, $bridge) === [$b => $initial[$b]], 'A malformed target list must preserve the expired target.');
        $first['properties']['targets'] = [];
        setEndpoint($dir, $path, [$first, $second]);
        runCollector($dir, true);
        verify(nlbRuleTargets($firstId, $bridge) === [] && nlbRuleTargets($secondId, $bridge) === $shared,
            'Only an explicit empty target list may expire every target of the first rule.');

        expireFixtureReplica($ruleClass, $secondId, $period);
        expireFixtureReplica($targetClass, $shared[$a]['id'], $period);
        setEndpoint($dir, $path, [$first]);
        runCollector($dir, true);
        $remaining = MetaModel::GetObject('CloudNetworkLoadBalancer', $balancer);
        verify($remaining->Get('rules_list')->Count() === 1 && (int) $lookup($first)->GetKey() === $firstId
            && MetaModel::GetObject($ruleClass, $secondId, false) === null
            && MetaModel::GetObject($targetClass, $shared[$a]['id'], false) === null
            && $remaining->Get('listener_addresses_list')->GetColumnAsArray('id') === $listenerIds
            && $remaining->Get('backend_addresses_list')->GetColumnAsArray('id') === $backendIds,
            'Deleting the second rule and its target must preserve the first rule and all balancer address assignments.');
        if ($bridge) {
            foreach ([$a => '10.20.0.21', $b => '10.20.0.22'] as $key => $ip) {
                verify(MetaModel::GetObject('IPv4Address', $initial[$key]['host'])->Get('ip') === $ip,
                    'Deleting a target membership must retain the native IPAM address.');
            }
        }
    } finally {
        file_put_contents("$dir/pages.json", $savedPages);
    }
}
