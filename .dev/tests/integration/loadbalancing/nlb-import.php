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

/**
 * Verify scoped adoption, repeated imports, manual relationships and retention of absent inventory.
 *
 * @throws \OQLException If iTop cannot parse the fixture query.
 * @throws \JsonException If JSON processing fails.
 * @throws \RuntimeException If a fixture check fails.
 */
function VerifyNlbImport(string $sDir, string $sUuid, int $iCloud, int $iBackendLan, int $iOrg, bool $bBridge): void
{
    $resource = '12ea7840-01e1-428e-ac33-e33b99cd4971';
    $endpoint = "/datacenters/$sUuid/networkloadbalancers";
    $otherEndpoint = '/datacenters/'.SECOND_VDC.'/networkloadbalancers';
    $properties = ['name' => 'Fixture load balancer', 'listenerLan' => 2, 'targetLan' => 1,
        'ips' => ['198.51.100.10', '198.51.100.11'], 'lbPrivateIps' => ['10.20.0.7/24', '10.20.0.8/24']];
    $item = static fn (array $fields): array =>
        ['id' => $resource, 'type' => 'networkloadbalancer', 'properties' => $fields];
    $lanItems = [
        ['id' => '1', 'properties' => ['name' => 'Backend LAN', 'public' => false]],
        ['id' => '2', 'properties' => ['name' => 'Listener LAN', 'public' => true]],
    ];
    SetEndpoint($sDir, "/datacenters/$sUuid/lans", $lanItems);
    SetLan($sDir, SECOND_VDC, 'Private listener LAN in second VDC', false);
    $gateway = '26ea7840-01e1-428e-ac33-e33b99cd4971';
    SetEndpoint($sDir, "/datacenters/$sUuid/natgateways", [['id' => $gateway, 'type' => 'natgateway',
        'properties' => ['name' => 'Shared public host fixture', 'publicIps' => ['198.51.100.10'], 'lans' => []]]]);
    $address = $bBridge ? 'ipaddress_id' : 'address';
    $rootClass = 'CloudNetworkLoadBalancer';
    $listenerClass = $rootClass.'ListenerAddress';
    $backendClass = $rootClass.'BackendAddress';
    foreach ([$listenerClass, $backendClass] as $class) {
        Verify(
            MetaModel::IsValidAttCode($class, 'address') === !$bBridge
                && MetaModel::IsValidAttCode($class, 'ipaddress_id') === $bBridge,
            "Unexpected NLB address model on $class."
        );
    }
    $parent = MetaModel::GetObject('Cloud', $iCloud);
    $other = One(
        'SELECT Cloud WHERE provider_resource_id = :vdc AND org_id = :org AND provider_id = :provider',
        ['vdc' => SECOND_VDC, 'org' => $iOrg, 'provider' => $parent->Get('provider_id')]
    );
    $otherCloud = (int) $other->GetKey();
    $lanLookup = "SELECT CloudLan WHERE cloud_id = :cloud AND provider_resource_id = :lan";
    $otherLan = (int) One($lanLookup, ['cloud' => $otherCloud, 'lan' => '1'])->GetKey();
    $getBalancer = static fn (int $vdc) => One(
        'SELECT CloudNetworkLoadBalancer WHERE cloud_id = :cloud AND provider_resource_id = :resource',
        ['cloud' => $vdc, 'resource' => $resource]
    );
    $read = static function ($balancer, string $role) use ($bBridge, $address): array {
        $rows = [];
        $set = $balancer->Get($role.'_addresses_list');
        while ($row = $set->Fetch()) {
            $value = $row->Get($address);
            $ip = $bBridge ? MetaModel::GetObject('IPAddress', $value)->Get('ip') : $value;
            $host = inet_ntop((inet_pton((string) $ip) ?: throw new \RuntimeException('Invalid IP.')));
            Verify(!isset($rows[$host]), "Duplicate NLB $role assignment for $host.");
            $rows[$host] = ['id' => (int) $row->GetKey(), 'host' => $bBridge ? (int) $value : $host];
        }
        ksort($rows);
        return $rows;
    };
    // Reserve the CI before the source runs. Reconciliation must populate its listener LAN and retain its CI identity.
    $reserved = CreateFixtureObject(
        $rootClass,
        ['cloud_id' => $iCloud, 'org_id' => $iOrg, 'provider_resource_id' => $resource,
            'name' => 'Reserved balancer', 'listener_lan_id' => $iBackendLan, 'backend_lan_id' => $iBackendLan]
    );
    $lockedFields = ['cloud_id', 'provider_resource_id', 'org_id', 'name', 'listener_lan_id', 'backend_lan_id'];
    VerifyFixtureFieldLocks(MetaModel::GetObject($rootClass, $reserved), $lockedFields, false);
    $existingHost = '10.20.0.7';
    $manualHost = '10.20.0.12';
    if ($bBridge) {
        $publicBlock = CreateFixtureObject('IPv4Block', ['org_id' => $iOrg, 'name' => 'NLB public block',
            'firstip' => '198.51.100.0', 'lastip' => '198.51.100.255']);
        $publicSubnet = CreateFixtureObject('IPv4Subnet', ['org_id' => $iOrg, 'name' => 'NLB public subnet',
            'ip' => '198.51.100.0', 'mask' => '255.255.255.0', 'block_id' => $publicBlock]);
        $block = CreateFixtureObject('IPv4Block', ['org_id' => $iOrg, 'name' => 'NLB backend block',
            'firstip' => '10.20.0.0', 'lastip' => '10.20.0.255']);
        $subnet = CreateFixtureObject('IPv4Subnet', ['org_id' => $iOrg, 'name' => 'NLB backend subnet',
            'ip' => '10.20.0.0', 'mask' => '255.255.255.0', 'block_id' => $block]);
        ManualIpLink($iCloud, $subnet);
        $manual6 = One("SELECT IPv6Block WHERE org_id = :org AND name = 'Manual IPv6 block'", ['org' => $iOrg]);
        $subnet6 = CreateFixtureObject('IPv6Subnet', ['org_id' => $iOrg, 'name' => 'NLB backend IPv6 subnet',
            'ip' => '2001:db8:abcd:3433::', 'mask' => 64, 'block_id' => $manual6->GetKey()]);
        $existingHost = CreateFixtureObject(
            'IPv4Address',
            ['org_id' => $iOrg, 'ip' => $existingHost, 'subnet_id' => $subnet]
        );
        $manualHost = CreateFixtureObject(
            'IPv4Address',
            ['org_id' => $iOrg, 'ip' => $manualHost, 'subnet_id' => $subnet]
        );
    }
    $v6 = '2001:db8:abcd:3433::7';
    $properties['lbPrivateIps'][] = "$v6/64";
    $adopted = CreateFixtureObject($backendClass, ['load_balancer_id' => $reserved, $address => $existingHost]);
    $manual = CreateFixtureObject($backendClass, ['load_balancer_id' => $reserved, $address => $manualHost]);
    SetEndpoint($sDir, $endpoint, [$item($properties)]);
    SetEndpoint($sDir, $otherEndpoint, [$item(['name' => 'Other VDC balancer', 'listenerLan' => 1, 'targetLan' => 1,
        'ips' => [], 'lbPrivateIps' => []])]);
    RunCollector($sDir, true);
    $initial = $getBalancer($iCloud);
    VerifyFixtureFieldLocks($initial, $lockedFields, true);
    $listenerLan = One($lanLookup, ['cloud' => $iCloud, 'lan' => '2']);
    $otherBalancer = $getBalancer($otherCloud);
    Verify(
        (int) $initial->GetKey() === $reserved && $initial->Get('name') === $properties['name']
            && (int) $initial->Get('listener_lan_id') === (int) $listenerLan->GetKey()
            && (int) $initial->Get('backend_lan_id') === $iBackendLan,
        'Expected NLB reservation adoption and scoped LAN roles.'
    );
    Verify(
        (int) $otherBalancer->GetKey() !== $reserved && (int) $otherBalancer->Get('backend_lan_id') === $otherLan
            && (int) $otherBalancer->Get('listener_lan_id') === $otherLan,
        'The same resource ID in a second VDC needs its own CI.'
    );
    $listeners = $read($initial, 'listener');
    $backends = $read($initial, 'backend');
    Verify(
        array_keys($listeners) === $properties['ips'] && array_keys($backends) === [
            '10.20.0.12',
            '10.20.0.7',
            '10.20.0.8',
            $v6
        ]
            && $backends['10.20.0.7']['id'] === $adopted,
        'Expected one native assignment per address.'
    );
    $key = "$sUuid/$resource";
    VerifyNativeReplica($rootClass, $reserved, $key);
    VerifyNativeReplica($rootClass, (int) $otherBalancer->GetKey(), SECOND_VDC."/$resource");
    $listenerKey = $bBridge ? "$key/public" : $key;
    VerifyNativeReplica($listenerClass, $listeners['198.51.100.10']['id'], "$listenerKey/198.51.100.10");
    VerifyNativeReplica($backendClass, $adopted, "$key/10.20.0.7");
    VerifyNativeReplica($backendClass, $backends[$v6]['id'], "$key/$v6");
    if ($bBridge) {
        $shared = One(
            'SELECT CloudNatGatewayPublicAddress AS a JOIN CloudNatGateway AS g ON a.nat_gateway_id = g.id'
                .' WHERE g.cloud_id = :cloud AND g.provider_resource_id = :gateway',
            ['cloud' => $iCloud, 'gateway' => $gateway]
        );
        Verify(
            (int) $shared->Get('ipaddress_id') === $listeners['198.51.100.10']['host'],
            'NAT and NLB must share the same public host.'
        );
        VerifyNativeReplica('IPv4Address', (int) $listeners['198.51.100.10']['host'], "$iOrg/198.51.100.10");
        VerifyNativeReplica('IPv4Address', (int) $backends['10.20.0.7']['host'], "$iOrg/10.20.0.7");
        VerifyNativeReplica('IPv6Address', (int) $backends[$v6]['host'], "$iOrg/$subnet6/$v6");
    }
    RunCollector($sDir, true);
    $repeat = $getBalancer($iCloud);
    Verify(
        $read($repeat, 'listener') === $listeners && $read($repeat, 'backend') === $backends,
        'Repeat import must retain assignment and host identities.'
    );
    VerifyNlbRules(
        $sDir,
        $sUuid,
        "$endpoint/$resource/forwardingrules",
        "$otherEndpoint/$resource/forwardingrules",
        $reserved,
        $listeners['198.51.100.10']['id'],
        $iOrg,
        $bBridge
    );
    $lanItems[] = ['id' => '3', 'properties' => ['name' => 'Replacement listener LAN', 'public' => true]];
    SetEndpoint($sDir, "/datacenters/$sUuid/lans", $lanItems);
    $properties['listenerLan'] = 3;
    $properties['name'] = 'Renamed load balancer';
    $properties['lbPrivateIps'][0] = '10.20.0.7/26';
    $properties['lbPrivateIps'][1] = '10.20.0.9/24';
    SetEndpoint($sDir, $endpoint, [$item($properties)]);
    RunCollector($sDir, true);
    $renamed = $getBalancer($iCloud);
    $updated = $read($renamed, 'backend');
    $movedLan = One($lanLookup, ['cloud' => $iCloud, 'lan' => '3']);
    Verify(
        (int) $renamed->GetKey() === $reserved && $renamed->Get('name') === $properties['name']
        && (int) $renamed->Get('listener_lan_id') === (int) $movedLan->GetKey() && (int) $renamed->Get(
            'backend_lan_id'
        ) === $iBackendLan
        && $updated['10.20.0.7']['id'] === $adopted
        && $updated['10.20.0.8'] === $backends['10.20.0.8'] && isset($updated['10.20.0.9'])
        && $updated['10.20.0.12']['id'] === $manual,
        'Rename, a provider CIDR change and a new host must preserve omitted and manual assignments.'
    );
    $owners = new DBObjectSet(
        DBObjectSearch::FromOQL('SELECT SynchroReplica WHERE dest_class = :class AND dest_id = :id'),
        [],
        ['class' => $backendClass, 'id' => $manual]
    );
    Verify($owners->Count() === 0, 'The unrelated manual NLB assignment must stay unbound.');
    $properties['name'] = 'Incomplete inventory';
    SetEndpoint($sDir, $endpoint, [$item($properties)]);
    SetEndpoint($sDir, $otherEndpoint, [], 403);
    $failure = RunCollector($sDir, false);
    Verify(
        str_contains($failure, $otherEndpoint) && $getBalancer($iCloud)->Get('name') === 'Renamed load balancer',
        'A failed fetch in a second VDC must prevent an update from the partial inventory.'
    );
    if ($bBridge) {
        // The public subnet is also linked to this Cloud. Switching the listener to its private LAN must reuse these
        // hosts.
        ManualIpLink($iCloud, $publicSubnet);
        $properties['name'] = 'Listener in private LAN';
        $properties['listenerLan'] = 1;
        SetEndpoint($sDir, $endpoint, [$item($properties)]);
        SetEndpoint($sDir, $otherEndpoint, []);
        RunCollector($sDir, true);
        $privateListener = $getBalancer($iCloud);
        Verify(
            (int) $privateListener->Get('listener_lan_id') === $iBackendLan && $read(
                $privateListener,
                'listener'
            ) === $listeners,
            'A visibility change resolving to the same TeemIP hosts must reuse both assignment CIs.'
        );

        // The existing host and subnet belong to the first Cloud. The second Cloud's private listener cannot reuse
        // them.
        SetEndpoint($sDir, $endpoint, []);
        SetEndpoint($sDir, $otherEndpoint, [$item(['name' => 'Other VDC balancer', 'listenerLan' => 1, 'targetLan' => 1,
            'ips' => ['10.20.0.7'], 'lbPrivateIps' => []])]);
        RunCollector($sDir, false);
        Verify(
            $read($getBalancer($otherCloud), 'listener') === [],
            'A private listener must not import a host that only resolves in a different Cloud.'
        );
    }
    SetEndpoint($sDir, $endpoint, []);
    SetEndpoint($sDir, $otherEndpoint, []);
    SetEndpoint($sDir, "/datacenters/$sUuid/natgateways", []);
    RunCollector($sDir, true);
    $retained = $getBalancer($iCloud);
    Verify(
        (int) $retained->GetKey() === $reserved && $read($retained, 'listener') === $listeners
        && $read($retained, 'backend') === $updated && $getBalancer($otherCloud)->GetKey() === $otherBalancer->GetKey(),
        'An empty inventory must retain load balancers, manual assignments, native assignments and their hosts.'
    );
    echo "Native NLB replicas, adoption, scoped LANs, address updates, partial coverage and retention passed.\n";
}

/**
 * Return the native target identities and weights by address and port in either model.
 *
 * @return array<array-key,mixed>
 * @throws \RuntimeException If a fixture check fails.
 */
function NlbRuleTargets(int $iRule, bool $bBridge): array
{
    $targets = [];
    $set = MetaModel::GetObject('CloudNetworkLoadBalancerForwardingRule', $iRule)->Get('targets_list');
    while ($row = $set->Fetch()) {
        $ip = $bBridge ? MetaModel::GetObject('IPAddress', $row->Get('ipaddress_id'))->Get('ip') : $row->Get('address');
        $key = inet_ntop((inet_pton((string) $ip) ?: throw new \RuntimeException('Invalid IP.'))).'/'.$row->Get('port');
        Verify(!isset($targets[$key]), 'The same endpoint occurs twice on one rule.');
        $targets[$key] = ['id' => (int) $row->GetKey(), 'weight' => (int) $row->Get('weight'),
            'host' => $bBridge ? (int) $row->Get('ipaddress_id') : $ip];
    }
    ksort($targets);
    return $targets;
}

/**
 * Verify creation, scoped identity, incomplete reads and native expiry of forwarding rules and targets.
 *
 * @throws \JsonException If JSON processing fails.
 * @throws \OQLException If iTop cannot parse the fixture query.
 * @throws \RuntimeException If a fixture check fails.
 */
function VerifyNlbRules(
    string $sDir,
    string $sVdc,
    string $sPath,
    string $sOtherPath,
    int $iBalancer,
    int $iListener,
    int $iOrg,
    bool $bBridge
): void {
    $ruleClass = 'CloudNetworkLoadBalancerForwardingRule';
    $targetClass = 'CloudNetworkLoadBalancerRuleTarget';
    $first = ['id' => 'ef80f465-4d88-4160-a063-ad30aba727f5', 'type' => 'forwardingrule', 'properties' => [
        'name' => 'HTTPS frontend', 'listenerIp' => '198.51.100.10', 'listenerPort' => 443, 'protocol' => 'TCP',
        'algorithm' => 'ROUND_ROBIN', 'targets' => [
            [
                'ip' => '10.20.0.21',
                'port' => 8443,
                'weight' => 80
            ], ['ip' => '10.20.0.22', 'port' => 8443, 'weight' => 20],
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
    $lookup = static fn (array $rule) => One(
        'SELECT CloudNetworkLoadBalancerForwardingRule WHERE load_balancer_id = :nlb AND provider_resource_id = :uuid',
        ['nlb' => $iBalancer, 'uuid' => $rule['id']]
    );
    $balancerBefore = MetaModel::GetObject('CloudNetworkLoadBalancer', $iBalancer);
    $listenerIds = $balancerBefore->Get('listener_addresses_list')->GetColumnAsArray('id');
    $backendIds = $balancerBefore->Get('backend_addresses_list')->GetColumnAsArray('id');
    $savedPages = file_get_contents("$sDir/pages.json");
    try {
        SetEndpoint($sDir, $sPath, [$first, $second]);
        RunCollector($sDir, true);
        $one = $lookup($first);
        $firstId = (int) $one->GetKey();
        $adminRule = $lookup($second);
        $secondId = (int) $adminRule->GetKey();
        Verify($adminRule->Get('protocol') === 'http', 'The HTTP admin rule must keep its provider protocol.');
        $nlb = MetaModel::GetObject('CloudNetworkLoadBalancer', $iBalancer);
        Verify(
            (int) $one->Get('listener_address_id') === $iListener && $one->Get('protocol') === 'tcp'
                && $one->Get('algorithm') === 'round_robin' && (int) $one->Get('listener_port') === 443
                && $nlb->Get('rules_list')->Count() === 2,
            'Expected both native rules under the balancer and its existing listener assignment.'
        );
        VerifyFixtureFieldLocks($one, ['provider_resource_id'], true);
        $initial = NlbRuleTargets($firstId, $bBridge);
        $shared = NlbRuleTargets($secondId, $bBridge);
        Verify(
            array_keys($initial) === [$a, $b] && array_keys($shared) === [$a]
            && $initial[$a]['weight'] === 80 && $initial[$b]['weight'] === 20
            && $shared[$a]['id'] !== $initial[$a]['id'] && $shared[$a]['host'] === $initial[$a]['host'],
            'The same backend endpoint must have independent memberships under the two rules.'
        );
        if ($bBridge) {
            $host = One('SELECT IPv4Address WHERE org_id = :org AND ip = :ip', ['org' => $iOrg, 'ip' => '10.20.0.21']);
            $subnet = One("SELECT IPv4Subnet WHERE org_id = :org AND name = 'NLB backend subnet'", ['org' => $iOrg]);
            Verify(
                (int) $host->GetKey() === $shared[$a]['host']
                && (int) $host->Get('subnet_id') === (int) $subnet->GetKey(),
                'Both rules must reference the same native TeemIP address in the backend subnet.'
            );
        }
        RunCollector($sDir, true);
        Verify(
            NlbRuleTargets($firstId, $bBridge) === $initial && NlbRuleTargets($secondId, $bBridge) === $shared,
            'Replay must preserve both rule and target identities.'
        );

        $first['properties']['name'] = 'HTTPS blue';
        $first['properties']['listenerPort'] = 10443;
        $first['properties']['targets'] = array_reverse($first['properties']['targets']);
        $first['properties']['targets'][0]['weight'] = 0;
        SetEndpoint($sDir, $sPath, [$second, $first]);
        RunCollector($sDir, true);
        $renamed = $lookup($first);
        $initial[$b]['weight'] = 0;
        Verify(
            (int) $renamed->GetKey() === $firstId && $renamed->Get('name') === 'HTTPS blue'
            && (int) $renamed->Get('listener_port') === 10443 && NlbRuleTargets($firstId, $bBridge) === $initial,
            'Port, name, order and a zero weight must preserve the native rule and target IDs.'
        );

        $period = (int) MetaModel::GetObject('SynchroDataSource', One(
            'SELECT SynchroReplica WHERE dest_class = :class AND dest_id = :id',
            ['class' => $targetClass, 'id' => $initial[$a]['id']]
        )->Get('sync_source_id'))->Get('full_load_periodicity');
        Verify($period > 0, 'Expected a positive target withdrawal interval.');
        $first['properties']['targets'] = [$first['properties']['targets'][0]];
        SetEndpoint($sDir, $sPath, [$first, $second]);
        RunCollector($sDir, true);
        Verify(
            NlbRuleTargets($firstId, $bBridge) === $initial,
            'A recently seen withdrawn membership must keep its grace period.'
        );
        ExpireFixtureReplica($targetClass, $initial[$a]['id'], $period);
        RunCollector($sDir, true);
        Verify(
            NlbRuleTargets($firstId, $bBridge) === [$b => $initial[$b]] && NlbRuleTargets(
                $secondId,
                $bBridge
            ) === $shared,
            'Expiring one membership must preserve the other rule and its shared endpoint.'
        );

        ExpireFixtureReplica($ruleClass, $firstId, $period);
        ExpireFixtureReplica($targetClass, $initial[$b]['id'], $period);
        SetEndpoint($sDir, $sPath, []);
        SetEndpoint($sDir, $sOtherPath, [], 403);
        SetPage($sDir, $sVdc, 'VDC during incomplete forwarding inventory', false);
        $error = RunCollector($sDir, false);
        Verify(
            str_contains($error, $sOtherPath) && NlbRuleTargets($firstId, $bBridge) === [$b => $initial[$b]]
            && MetaModel::GetObject('Cloud', $nlb->Get('cloud_id'))->Get('name') ===
                'VDC during incomplete forwarding inventory',
            'Incomplete rule coverage must retain expired rules and targets while independent sources synchronize.'
        );

        $omitted = $first;
        unset($omitted['properties']['targets']);
        SetEndpoint($sDir, $sOtherPath, []);
        SetEndpoint($sDir, $sPath, [$omitted, $second]);
        RunCollector($sDir, false);
        Verify(
            NlbRuleTargets($firstId, $bBridge) === [$b => $initial[$b]],
            'An omitted target list must preserve the expired target.'
        );
        $malformed = $first;
        $malformed['properties']['targets'] = (object) ['ip' => '10.20.0.22', 'port' => 8443];
        SetEndpoint($sDir, $sPath, [$malformed, $second]);
        RunCollector($sDir, false);
        Verify(
            NlbRuleTargets($firstId, $bBridge) === [$b => $initial[$b]],
            'A malformed target list must preserve the expired target.'
        );
        $first['properties']['targets'] = [];
        SetEndpoint($sDir, $sPath, [$first, $second]);
        RunCollector($sDir, true);
        Verify(
            NlbRuleTargets($firstId, $bBridge) === [] && NlbRuleTargets($secondId, $bBridge) === $shared,
            'Only an explicit empty target list may expire every target of the first rule.'
        );

        ExpireFixtureReplica($ruleClass, $secondId, $period);
        ExpireFixtureReplica($targetClass, $shared[$a]['id'], $period);
        SetEndpoint($sDir, $sPath, [$first]);
        RunCollector($sDir, true);
        $remaining = MetaModel::GetObject('CloudNetworkLoadBalancer', $iBalancer);
        Verify(
            $remaining->Get('rules_list')->Count() === 1 && (int) $lookup($first)->GetKey() === $firstId
            && MetaModel::GetObject($ruleClass, $secondId, false) === null
            && MetaModel::GetObject($targetClass, $shared[$a]['id'], false) === null
            && $remaining->Get('listener_addresses_list')->GetColumnAsArray('id') === $listenerIds
            && $remaining->Get('backend_addresses_list')->GetColumnAsArray('id') === $backendIds,
            'Deleting the second rule and its target must preserve the first rule and all balancer address assignments.'
        );
        if ($bBridge) {
            foreach ([$a => '10.20.0.21', $b => '10.20.0.22'] as $key => $ip) {
                Verify(
                    MetaModel::GetObject('IPv4Address', $initial[$key]['host'])->Get('ip') === $ip,
                    'Deleting a target membership must retain the native IPAM address.'
                );
            }
        }
    } finally {
        file_put_contents("$sDir/pages.json", $savedPages);
    }
}
