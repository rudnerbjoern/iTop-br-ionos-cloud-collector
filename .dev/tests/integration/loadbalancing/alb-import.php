<?php

/**
 * Verify ALB synchronization through the native Base CLI on both installed address models.
 *
 * @copyright   Copyright (C) 2026 Björn Rudner
 * @license     https://www.gnu.org/licenses/gpl-3.0.en.html
 */

declare(strict_types=1);

namespace BR\IonosCloud\Collector\Tests;

use DBObject;
use MetaModel;

const ALB = 'CloudApplicationLoadBalancer';
const ALB_GROUP = 'CloudLoadBalancerTargetGroup';
const ALB_MEMBER = 'CloudLoadBalancerTargetGroupMember';
const ALB_LISTENER = 'CloudApplicationLoadBalancerForwardingRule';
const ALB_HTTP = 'CloudApplicationLoadBalancerHttpRule';

/**
 * Read a single organization's fixture CI using its provider UUID.
 *
 * @throws \OQLException If iTop cannot parse the fixture query.
 * @throws \RuntimeException If a fixture check fails.
 */
function AlbCi(string $sClass, string $sUuid, int $iOrg): DBObject
{
    return One(
        "SELECT $sClass WHERE org_id = :org AND provider_resource_id = :uuid",
        ['org' => $iOrg, 'uuid' => $sUuid]
    );
}

/**
 * Return native member IDs and settings by canonical IP and port independently of display order.
 *
 * @return array<array-key,mixed>
 * @throws \RuntimeException If a fixture check fails.
 */
function AlbMembers(int $iGroup, bool $bBridge, int $iIpOrg): array
{
    $targets = MetaModel::GetObject(ALB_GROUP, $iGroup)->Get('targets_list');
    $result = [];
    while ($target = $targets->Fetch()) {
        $ip = $bBridge ? MetaModel::GetObject('IPAddress', $target->Get('ipaddress_id')) : null;
        Verify(
            !$bBridge || (int) $ip->Get('org_id') === $iIpOrg,
            'ALB backend address imported in the wrong IP organization.'
        );
        $host = $bBridge ? $ip->Get('ip') : $target->Get('address');
        $endpoint = $host.':'.$target->Get('port');
        Verify(!isset($result[$endpoint]), "Duplicated ALB member $endpoint.");
        $result[$endpoint] = ['id' => (int) $target->GetKey(), 'host' => $ip ? (int) $ip->GetKey() : $host,
            'weight' => (int) $target->Get('weight'), 'maintenance' => $target->Get('maintenance_enabled')];
    }
    ksort($result);
    return $result;
}

/**
 * Synchronize two VDCs and separate the CMDB and IPAM owners to exercise normal configuration.
 *
 * @throws \JsonException If JSON processing fails.
 * @throws \OQLException If iTop cannot parse the fixture query.
 * @throws \RuntimeException If a fixture check fails.
 */
function VerifyAlbImport(string $sDir, string $sVdc, int $iOrg, bool $bBridge): void
{
    $period = 86400;
    $ipOrg = $bBridge ? CreateFixtureObject('Organization', ['name' => 'ALB IP address management']) : $iOrg;
    $config = FixtureXml(file_get_contents("$sDir/conf/params.local.xml"));
    $config->ionos_ip_org_id = (string) $ipOrg;
    $config->ionos_page_size = '1';
    $config->json_placeholders->full_load_interval = (string) $period;
    EnableFixtureSources($config, $sDir, [
        'BRIonosVdcCollector', 'BRIonosPrivateCrossConnectCollector', 'BRIonosLanCollector',
        'BRIonosNatIpv4Collector', 'BRIonosNatIpv6Collector', 'BRIonosAlbCollector',
        'BRIonosAlbListenerAddressCollector', 'BRIonosAlbBackendAddressCollector', 'BRIonosAlbTargetGroupCollector',
        'BRIonosAlbForwardingRuleCollector', 'BRIonosAlbHttpRuleCollector', 'BRIonosAlbTargetGroupMemberCollector',
    ]);
    $config->asXML("$sDir/conf/params.local.xml");
    $lans = [
        ['id' => '1', 'type' => 'lan', 'properties' => ['name' => 'Backend', 'public' => false]],
        ['id' => '2', 'type' => 'lan', 'properties' => ['name' => 'Listener', 'public' => true]],
    ];
    foreach ([$sVdc, SECOND_VDC] as $owner) {
        SetEndpoint($sDir, "/datacenters/$owner/lans", $lans);
    }
    RunCollector($sDir, true);
    if ($bBridge) {
        $backendSubnets = [];
        // Each backend LAN uses the same private prefix in its own TeemIP address space.
        foreach ([$sVdc => $ipOrg, SECOND_VDC => $iOrg] as $owner => $addressOrg) {
            $block = CreateFixtureBlock($addressOrg, '10.87.16.0', '10.87.16.255', 'ALB backend block');
            $subnet = CreateFixtureSubnet($addressOrg, $block, '10.87.16.0', '255.255.255.0', 'ALB backend subnet');
            $cloudId = (int) AlbCi('Cloud', $owner, $iOrg)->GetKey();
            ManualIpLink($cloudId, $subnet);
            $lan = One("SELECT CloudLan WHERE cloud_id = :cloud AND provider_resource_id = '1'", ['cloud' => $cloudId]);
            CreateFixtureObject('lnkCloudLanToIPSubnet', ['cloudlan_id' => $lan->GetKey(), 'ipsubnet_id' => $subnet]);
            $backendSubnets[$owner] = $subnet;
        }
        $otherHost = CreateFixtureObject('IPv4Address', ['org_id' => $iOrg, 'ip' => '10.87.16.21',
            'subnet_id' => $backendSubnets[SECOND_VDC]]);
    }

    $path = "/datacenters/$sVdc/applicationloadbalancers";
    $otherPath = '/datacenters/'.SECOND_VDC.'/applicationloadbalancers';
    $balancer = ['id' => '325546ec-6c47-4787-8b12-3d40ff725fad', 'type' => 'applicationloadbalancer',
        'properties' => ['name' => 'Fixture application ingress', 'listenerLan' => 2, 'targetLan' => 1,
            'ips' => ['198.51.100.27'], 'lbPrivateIps' => ['10.87.16.2/24']]];
    $remote = $balancer;
    $remote['id'] = 'efc23599-d1e0-4b9e-88ad-833774d1f24c';
    $remote['properties']['name'] = 'Other ingress';
    $remote['properties']['ips'] = ['198.51.100.28'];
    $remote['properties']['lbPrivateIps'] = [];
    $targetA = ['ip' => '10.87.16.21', 'port' => 8443, 'weight' => 32, 'maintenanceEnabled' => false];
    $targetB = ['ip' => '10.87.16.22', 'port' => 8443, 'weight' => 0, 'maintenanceEnabled' => true];
    $pool = ['id' => '165ca932-8839-4599-86e7-30ee6ab298b5', 'type' => 'targetgroup',
        'properties' => ['name' => 'Application targets', 'algorithm' => 'ROUND_ROBIN', 'protocol' => 'HTTP',
            'protocolVersion' => 'HTTP1', 'targets' => [$targetA, $targetB]]];
    $unused = $pool;
    $unused['id'] = '666556ee-c034-4fb9-940e-ed042cbf9148';
    $unused['properties']['name'] = 'Independent target group';
    $unused['properties']['targets'] = [];
    $forward = ['name' => 'Forward API traffic', 'type' => 'FORWARD', 'targetGroup' => $pool['id'],
        'conditions' => [['type' => 'PATH', 'condition' => 'STARTS_WITH', 'value' => '/api', 'negate' => false]]];
    $redirect = ['name' => 'Redirect old path', 'type' => 'REDIRECT', 'location' => 'https://app.example.org/new',
        'statusCode' => 308, 'conditions' => []];
    $static = ['name' => 'Service unavailable', 'type' => 'STATIC', 'statusCode' => 503, 'conditions' => []];
    $http = ['id' => '30618457-d70a-4659-948a-58dfe6c34054', 'type' => 'forwardingrule',
        'properties' => ['name' => 'HTTP listener', 'listenerIp' => '198.51.100.27', 'listenerPort' => 80,
            'protocol' => 'HTTP', 'httpRules' => [$redirect, $forward, $static]]];
    $https = $http;
    $https['id'] = '6b3f09f9-72e2-47a3-b7d7-5e9613c8c503';
    $https['properties'] = ['name' => 'HTTPS listener', 'listenerPort' => 443, 'protocol' => 'HTTPS',
        'httpRules' => [$forward]] + $http['properties'];
    $rulesPath = "$path/{$balancer['id']}/forwardingrules";
    SetEndpoint($sDir, $path, [$balancer]);
    SetEndpoint($sDir, $otherPath, [$remote]);
    SetEndpoint($sDir, $rulesPath, [$http, $https]);
    SetEndpoint($sDir, '/targetgroups', [$pool, $unused]);
    RunCollector($sDir, true);

    $ci = AlbCi(ALB, $balancer['id'], $iOrg);
    $group = AlbCi(ALB_GROUP, $pool['id'], $iOrg);
    $unusedGroup = AlbCi(ALB_GROUP, $unused['id'], $iOrg);
    $ciId = (int) $ci->GetKey();
    $groupId = (int) $group->GetKey();
    $unusedId = (int) $unusedGroup->GetKey();
    Verify(
        $ci->Get('status') === 'production' && $group->Get('status') === 'production'
        && $unusedGroup->Get('status') === 'production' && $group->Get('algorithm') === 'round_robin'
        && $group->Get('protocol') === 'HTTP' && $group->Get('protocol_version') === 'HTTP1',
        'The two groups and the ALB must be production CIs with the observed backend configuration.'
    );
    $cloudId = (int) AlbCi('Cloud', $sVdc, $iOrg)->GetKey();
    foreach (['listener_lan_id' => '2', 'backend_lan_id' => '1'] as $field => $providerId) {
        $lan = MetaModel::GetObject('CloudLan', $ci->Get($field));
        Verify(
            (int) $lan->Get('cloud_id') === $cloudId && $lan->Get('provider_resource_id') === $providerId,
            'The ALB role selected a LAN from the wrong VDC.'
        );
    }
    $assignments = [];
    foreach (['listener' => '198.51.100.27', 'backend' => '10.87.16.2'] as $role => $literal) {
        $rows = $ci->Get($role.'_addresses_list');
        Verify($rows->Count() === 1, "Expected one ALB $role address assignment.");
        $assignment = $rows->Fetch();
        $assignments[$role] = (int) $assignment->GetKey();
        $address = $bBridge ? MetaModel::GetObject('IPAddress', $assignment->Get('ipaddress_id')) : null;
        Verify(($bBridge ? $address->Get('ip') : $assignment->Get('address')) === $literal
            && (!$bBridge || (int) $address->Get('org_id') === $ipOrg), "Incorrect $role host or IP address owner.");
    }
    $listeners = $ci->Get('rules_list')->GetColumnAsArray('provider_resource_id');
    $httpId = (int) array_search($http['id'], $listeners, true);
    $httpsId = (int) array_search($https['id'], $listeners, true);
    Verify(
        count($listeners) === 2 && $httpId > 0 && $httpsId > 0 && $httpId !== $httpsId,
        'Both ALB listeners must exist.'
    );
    foreach ([[$httpId, 'http', 80], [$httpsId, 'https', 443]] as [$id, $protocol, $port]) {
        $listener = MetaModel::GetObject(ALB_LISTENER, $id);
        Verify(
            $listener->Get('protocol') === $protocol && (int) $listener->Get('listener_port') === $port
                && (int) $listener->Get('listener_address_id') === $assignments['listener'],
            'Listener address, port or protocol is wrong.'
        );
    }
    $members = AlbMembers($groupId, $bBridge, $ipOrg);
    $a = '10.87.16.21:8443';
    $b = '10.87.16.22:8443';
    Verify(
        array_keys($members) === [$a, $b] && $members[$a]['weight'] === 32 && $members[$a]['maintenance'] === 'disabled'
            && $members[$b]['weight'] === 0 && $members[$b]['maintenance'] === 'enabled',
        'Unexpected initial ALB target settings.'
    );
    $httpRules = static fn (int $id): array => MetaModel::GetObject(ALB_LISTENER, $id)->Get(
        'http_rules_list'
    )->GetColumnAsArray('name');
    $original = $httpRules($httpId);
    $httpsOriginal = $httpRules($httpsId);
    if (
        array_values($original) !== [$redirect['name'], $forward['name'], $static['name']]
        || array_values($httpsOriginal) !== [$forward['name']]
    ) {
        $source = One('SELECT SynchroDataSource WHERE scope_class = :class', ['class' => ALB_HTTP]);
        $replicas = new \DBObjectSet(
            \DBObjectSearch::FromOQL('SELECT SynchroReplica WHERE sync_source_id = :source'),
            [],
            ['source' => $source->GetKey()]
        );
        throw new \RuntimeException(
            'Expected ordered HTTP actions. Actual lists and replica errors: '
                .json_encode(
                    [$original, $httpsOriginal, $replicas->GetColumnAsArray('status_last_error')],
                    JSON_THROW_ON_ERROR
                )
        );
    }
    $forwardId = (int) array_search($forward['name'], $original, true);
    $redirectId = (int) array_search($redirect['name'], $original, true);
    $staticId = (int) array_search($static['name'], $original, true);
    $otherForwardId = (int) array_key_first($httpsOriginal);
    $action = MetaModel::GetObject(ALB_HTTP, $forwardId);
    Verify(
        (int) $action->Get('target_group_id') === $groupId && str_contains((string) $action->Get('conditions'), '/api')
        && $forwardId !== $otherForwardId && (int) MetaModel::GetObject(ALB_HTTP, $otherForwardId)->Get(
            'target_group_id'
        ) === $groupId
        && MetaModel::GetObject(ALB_HTTP, $redirectId)->Get('redirect_location') === $redirect['location']
        && (int) MetaModel::GetObject(ALB_HTTP, $staticId)->Get('status_code') === 503,
        'Expected both forward actions to use the same group and each action to retain its configuration.'
    );

    RunCollector($sDir, true);
    Verify(
        (int) AlbCi(ALB, $balancer['id'], $iOrg)->GetKey() === $ciId && (int) AlbCi(
            ALB_GROUP,
            $pool['id'],
            $iOrg
        )->GetKey() === $groupId
            && $httpRules($httpId) === $original && $httpRules($httpsId) === $httpsOriginal
            && AlbMembers($groupId, $bBridge, $ipOrg) === $members,
        'Re-import created or replaced ALB objects.'
    );

    $http['properties']['httpRules'] = [$static, $redirect, $forward];
    $pool['properties']['targets'][0]['weight'] = 0;
    SetEndpoint($sDir, $rulesPath, [$http, $https]);
    SetEndpoint($sDir, '/targetgroups', [$pool, $unused]);
    RunCollector($sDir, true);
    $members[$a]['weight'] = 0;
    Verify(array_map('intval', array_keys($httpRules($httpId))) === [$staticId, $redirectId, $forwardId]
        && AlbMembers($groupId, $bBridge, $ipOrg) === $members, 'Reordering or weight zero changed target identity.');

    ExpireFixtureReplica(ALB_LISTENER, $httpsId, $period);
    ExpireFixtureReplica(ALB_HTTP, $otherForwardId, $period);
    SetEndpoint($sDir, $rulesPath, [$http, $https], pageTwoStatus: 403);
    $unused['properties']['name'] = 'Group refreshed during listener failure';
    SetEndpoint($sDir, '/targetgroups', [$pool, $unused]);
    $error = RunCollector($sDir, false);
    Verify(
        str_contains($error, 'forwardingrule') && $httpRules($httpsId) === $httpsOriginal
        && MetaModel::GetObject(ALB_GROUP, $unusedId)->Get('name') === $unused['properties']['name'],
        'A failed forwarding page must preserve old listeners and actions while independent groups update.'
    );
    SetEndpoint($sDir, $rulesPath, [$http]);
    RunCollector($sDir, true);
    Verify(
        MetaModel::GetObject(ALB_LISTENER, $httpsId, false) === null && MetaModel::GetObject(
            ALB_HTTP,
            $otherForwardId,
            false
        ) === null
            && (int) MetaModel::GetObject(ALB_HTTP, $forwardId)->Get('target_group_id') === $groupId
            && AlbMembers($groupId, $bBridge, $ipOrg) === $members,
        'Removing a listener must preserve the shared group and its targets.'
    );

    foreach ($members as $member) {
        ExpireFixtureReplica(ALB_MEMBER, $member['id'], $period);
    }
    $unreportedTargets = $pool;
    unset($unreportedTargets['properties']['targets']);
    unset($http['properties']['httpRules'][2]['conditions']);
    SetEndpoint($sDir, $rulesPath, [$http]);
    SetEndpoint($sDir, '/targetgroups', [$unreportedTargets, $unused]);
    RunCollector($sDir, false);
    Verify(
        AlbMembers($groupId, $bBridge, $ipOrg) === $members
        && str_contains((string) MetaModel::GetObject(ALB_HTTP, $forwardId)->Get('conditions'), '/api'),
        'Omitted target membership or conditions must retain the previously confirmed inventory.'
    );
    ExpireFixtureReplica(ALB_GROUP, $unusedId, $period);
    $balancer['properties']['name'] = 'Renamed during target group outage';
    SetEndpoint($sDir, $path, [$balancer]);
    SetEndpoint($sDir, '/targetgroups', [$pool, $unused], pageTwoStatus: 403);
    $error = RunCollector($sDir, false);
    Verify(
        str_contains($error, 'targetgroups') && AlbMembers($groupId, $bBridge, $ipOrg) === $members
        && MetaModel::GetObject(ALB_GROUP, $unusedId)->Get('status') === 'production'
        && MetaModel::GetObject(ALB, $ciId)->Get('name') === $balancer['properties']['name'],
        'Partial group coverage must preserve its CIs and targets while independent ALB synchronization continues.'
    );

    if ($bBridge) {
        $originalHost = MetaModel::GetObject('IPv4Address', $members[$a]['host']);
        $overlappingHost = MetaModel::GetObject('IPv4Address', $otherHost);
        Verify(
            $originalHost->Get('ip') === $overlappingHost->Get('ip')
            && $backendSubnets[$sVdc] !== $backendSubnets[SECOND_VDC]
            && (int) $originalHost->Get('subnet_id') === $backendSubnets[$sVdc]
            && (int) $overlappingHost->Get('subnet_id') === $backendSubnets[SECOND_VDC],
            'The same private target must exist in the two VDC backend subnets.'
        );
        $otherRules = "$otherPath/{$remote['id']}/forwardingrules";
        $secondContext = $https;
        $secondContext['properties']['listenerIp'] = $remote['properties']['ips'][0];
        $pool['properties']['name'] = 'Pool seen with ambiguous backend context';
        SetEndpoint($sDir, $otherRules, [$secondContext]);
        SetEndpoint($sDir, '/targetgroups', [$pool, $unused]);
        $warning = RunCollector($sDir, true);
        Verify(
            str_contains($warning, $pool['id']) && str_contains(
                $warning,
                $targetA['ip']
            ) && str_contains($warning, (string) $targetA['port'])
            && AlbMembers($groupId, true, $ipOrg) === $members
            && MetaModel::GetObject(ALB_GROUP, $groupId)->Get('name') === $pool['properties']['name'],
            'Ambiguous private target placement must report the affected endpoint and preserve its last'
                .' confirmed assignment.'
        );
        SetEndpoint($sDir, $otherRules, []);
    }

    $pool['properties']['targets'] = [];
    $http['properties']['httpRules'][2]['conditions'] = [];
    SetEndpoint($sDir, $rulesPath, [$http]);
    SetEndpoint($sDir, '/targetgroups', [$pool, $unused]);
    RunCollector($sDir, true);
    Verify(
        AlbMembers($groupId, $bBridge, $ipOrg) === [] && (int) MetaModel::GetObject(ALB_HTTP, $forwardId)->Get(
            'target_group_id'
        ) === $groupId
        && (string) MetaModel::GetObject(ALB_HTTP, $forwardId)->Get('conditions') === '',
        'Only the complete empty target list may expire those memberships.'
    );
    if ($bBridge) {
        foreach ($members as $member) {
            Verify(
                MetaModel::GetObject('IPAddress', $member['host'], false) !== null,
                'Removing an ALB member deleted its IPAM address.'
            );
        }
    }

    $remoteId = (int) AlbCi(ALB, $remote['id'], $iOrg)->GetKey();
    ExpireFixtureReplica(ALB, $remoteId, $period);
    ExpireFixtureReplica(ALB_GROUP, $unusedId, $period);
    SetEndpoint($sDir, $otherPath, []);
    SetEndpoint($sDir, '/targetgroups', [$pool]);
    RunCollector($sDir, true);
    Verify(
        MetaModel::GetObject(ALB, $remoteId)->Get('status') === 'obsolete'
            && MetaModel::GetObject(ALB_GROUP, $unusedId)->Get('status') === 'obsolete',
        'Complete inventories must retire withdrawn CIs.'
    );
    SetEndpoint($sDir, $otherPath, [$remote]);
    $pool['properties']['targets'] = [$targetA];
    SetEndpoint($sDir, '/targetgroups', [$pool, $unused]);
    RunCollector($sDir, true);
    Verify(
        (int) AlbCi(ALB, $remote['id'], $iOrg)->GetKey() === $remoteId
        && MetaModel::GetObject(ALB, $remoteId)->Get('status') === 'production'
        && (int) AlbCi(ALB_GROUP, $unused['id'], $iOrg)->GetKey() === $unusedId && MetaModel::GetObject(
            ALB_GROUP,
            $unusedId
        )->Get('status') === 'production',
        'Returning ALB and group UUIDs must reactivate the original CIs.'
    );
    $restored = AlbMembers($groupId, $bBridge, $ipOrg);
    Verify(
        isset($restored[$a]) && $restored[$a]['maintenance'] === 'disabled',
        'Expected a target with a known maintenance setting.'
    );
    unset($pool['properties']['targets'][0]['maintenanceEnabled']);
    $pool['properties']['targets'][] = ['ip' => '10.87.16.23', 'port' => 80, 'weight' => 2];
    SetEndpoint($sDir, '/targetgroups', [$pool, $unused]);
    RunCollector($sDir, true);
    $actual = AlbMembers($groupId, $bBridge, $ipOrg);
    Verify(
        $actual[$a]['id'] === $restored[$a]['id'] && $actual[$a]['maintenance'] === 'disabled'
        && isset($actual['10.87.16.23:80']) && $actual['10.87.16.23:80']['maintenance'] === null,
        'An omitted maintenance setting must leave a new member unset and preserve an existing setting.'
    );
    echo "ALB synchronization, HTTP routing, group members, address ownership, partial coverage and"
        ." lifecycle passed.\n";
}
