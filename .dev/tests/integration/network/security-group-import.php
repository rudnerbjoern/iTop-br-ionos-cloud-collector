<?php

/**
 * Verify explicit IONOS security group membership and firewall ownership in native iTop synchronization.
 *
 * @copyright   Copyright (C) 2026 Björn Rudner
 * @license     https://www.gnu.org/licenses/gpl-3.0.en.html
 */

declare(strict_types=1);

namespace BR\IonosCloud\Collector\Tests;

use MetaModel;

/**
 * Synchronize a VM with two interfaces and replay complete, changed and incomplete memberships.
 *
 * @throws \JsonException If JSON processing fails.
 * @throws \OQLException If iTop cannot parse the fixture query.
 * @throws \RuntimeException If a fixture check fails.
 */
function VerifySecurityGroupImport(string $sDir, string $sVdc): void
{
    $period = 86400;
    $config = FixtureXml(file_get_contents("$sDir/conf/params.local.xml"));
    $config->ionos_page_size = '1';
    $config->json_placeholders->full_load_interval = (string) $period;
    EnableFixtureSources($config, $sDir, ['BRIonosVdcCollector', 'BRIonosPrivateCrossConnectCollector',
        'BRIonosLanCollector', 'BRIonosVmCollector', 'BRIonosNicCollector', 'BRIonosSecurityGroupCollector',
        'BRIonosSecurityGroupVmCollector', 'BRIonosSecurityGroupNicCollector',
        'BRIonosSecurityGroupRuleCollector', 'BRIonosNicFirewallRuleCollector']);
    $config->asXML("$sDir/conf/params.local.xml");

    $groups = "/datacenters/$sVdc/securitygroups";
    $vmGroup = '3b3e8b47-fa75-473f-8090-c37caf7b5ca2';
    $nicGroup = 'b93530bc-555e-4e31-bd8f-05d4d950ff32';
    SetEndpoint($sDir, $groups, [
        ['id' => $vmGroup, 'type' => 'security-group', 'properties' => ['name' => 'VM baseline']],
        ['id' => $nicGroup, 'type' => 'security-group', 'properties' => ['name' => 'Public services']],
    ]);
    $servers = "/datacenters/$sVdc/servers";
    $server = VmServer(NIC_SERVER, 'Firewall fixture VM');
    $server['entities']['securitygroups']['items'] = [['id' => $vmGroup]];
    SetEndpoint($sDir, $servers, [$server]);
    $nics = "$servers/".NIC_SERVER.'/nics';
    $public = NicObservation(NIC_A, ['name' => 'Public NIC', 'mac' => '02:00:5e:10:01:01',
        'lan' => 1, 'ips' => [], 'ipv6Ips' => []]);
    $private = NicObservation(NIC_B, ['name' => 'Private NIC', 'mac' => '02:00:5e:10:01:02',
        'lan' => 1, 'ips' => [], 'ipv6Ips' => []]);
    $public['entities']['securitygroups']['items'] = [['id' => $nicGroup]];
    $private['entities']['securitygroups']['items'] = [];
    SetEndpoint($sDir, $nics, [$public, $private]);

    $rule = ['id' => '6904854e-7dc8-41cd-a5da-367652e745d5', 'type' => 'firewall-rule',
        'properties' => ['name' => 'Partner HTTPS', 'type' => 'INGRESS', 'protocol' => 'TCP',
            'ipVersion' => 'IPv4', 'sourceIp' => '198.51.100.0/24', 'portRangeStart' => 443, 'portRangeEnd' => 443]];
    SetEndpoint($sDir, "$groups/$vmGroup/rules", []);
    SetEndpoint($sDir, "$groups/$nicGroup/rules", [$rule]);
    $echo = ['id' => '75d100ff-4922-4027-90bd-b691b7ec1007', 'type' => 'firewall-rule',
        'properties' => ['name' => 'Echo', 'type' => 'INGRESS', 'protocol' => 'ICMP',
            'ipVersion' => 'IPv4', 'icmpType' => 8, 'icmpCode' => 0]];
    SetEndpoint($sDir, "$nics/".NIC_A.'/firewallrules', [$echo]);
    $dns = ['id' => '90138f89-f0e7-4064-976b-17ff45d4be5c', 'type' => 'firewall-rule',
        'properties' => ['name' => 'DNS', 'type' => 'EGRESS', 'protocol' => 'UDP',
            'ipVersion' => 'IPv4', 'portRangeStart' => 53, 'portRangeEnd' => 53]];
    SetEndpoint($sDir, "$nics/".NIC_B.'/firewallrules', [$dns]);
    RunCollector($sDir, true);

    $byUuid = static fn (string $class, string $uuid) => One(
        "SELECT $class WHERE provider_resource_id = :uuid",
        ['uuid' => $uuid]
    );
    $first = (int) $byUuid('CloudSecurityGroup', $vmGroup)->GetKey();
    $second = (int) $byUuid('CloudSecurityGroup', $nicGroup)->GetKey();
    $machine = (int) $byUuid('VirtualMachine', NIC_SERVER)->GetKey();
    $a = (int) NicObject(NIC_A)->GetKey();
    $b = (int) NicObject(NIC_B)->GetKey();
    $members = static fn (string $class, int $id): array => LinkedFixtureIds(
        $class,
        $id,
        'security_groups_list',
        'security_group_id'
    );
    Verify($members('VirtualMachine', $machine) === [$first] && $members('LogicalInterface', $a) === [$second]
        && $members('LogicalInterface', $b) === [], 'Group membership crossed a VM or NIC boundary.');
    foreach ([[$rule, $second, 0], [$echo, 0, $a], [$dns, 0, $b]] as [$row, $groupId, $nicId]) {
        $ci = $byUuid('CloudFirewallRule', $row['id']);
        Verify(
            (int) $ci->Get('security_group_id') === $groupId && (int) $ci->Get('logicalinterface_id') === $nicId,
            'A firewall rule appeared under the wrong owner.'
        );
    }
    Verify(
        $byUuid('CloudFirewallRule', $rule['id'])->Get('source_ip') === '198.51.100.0/24'
        && (string) $byUuid('CloudFirewallRule', $echo['id'])->Get('icmp_code') === '0',
        'The external packet selector or ICMP code zero was lost.'
    );
    $linkClass = 'lnkCloudSecurityGroupToLogicalInterface';
    $link = static fn (int $group) => One(
        "SELECT $linkClass WHERE security_group_id = :g AND logicalinterface_id = :n",
        ['g' => $group, 'n' => $a]
    );
    $id = (int) $link($second)->GetKey();
    $public['entities']['securitygroups']['items'][] = ['id' => $vmGroup];
    SetEndpoint($sDir, $nics, [$public, $private]);
    RunCollector($sDir, true);
    Verify(
        (int) $link($second)->GetKey() === $id && (int) $link($first)->GetKey() > 0
        && $members('VirtualMachine', $machine) === [$first] && $members('LogicalInterface', $b) === [],
        'Adding an explicit NIC assignment changed an existing link or its VM assignment.'
    );

    ExpireFixtureReplica($linkClass, $id, $period);
    unset($public['entities']['securitygroups']);
    SetEndpoint($sDir, $nics, [$public, $private]);
    RunCollector($sDir, false);
    Verify((int) $link($second)->GetKey() === $id, 'An unknown NIC list expired an existing membership.');
    $public['entities']['securitygroups']['items'] = [['id' => $vmGroup]];
    SetEndpoint($sDir, $nics, [$public, $private]);
    RunCollector($sDir, true);
    Verify(MetaModel::GetObject($linkClass, $id, false) === null && $members('LogicalInterface', $a) === [$first]
        && $members('VirtualMachine', $machine) === [$first], 'A confirmed removal affected the wrong membership.');
    $remainingLink = (int) $link($first)->GetKey();
    ExpireFixtureReplica($linkClass, $remainingLink, $period);
    $public['entities']['securitygroups']['items'] = (object) [];
    SetEndpoint($sDir, $nics, [$public, $private]);
    RunCollector($sDir, false);
    Verify((int) $link($first)->GetKey() === $remainingLink, 'Malformed JSON membership expired a valid link.');
    $public['entities']['securitygroups']['items'] = [];
    SetEndpoint($sDir, $nics, [$public, $private]);
    RunCollector($sDir, true);
    Verify(
        $members('LogicalInterface', $a) === [] && $members('VirtualMachine', $machine) === [$first],
        'An explicit empty NIC list must expire only the NIC assignment.'
    );

    ExpireFixtureReplica('CloudSecurityGroup', $second, $period);
    $remainingGroup = ['id' => $vmGroup, 'type' => 'security-group', 'properties' => ['name' => 'VM baseline']];
    SetEndpoint($sDir, $groups, [$remainingGroup]);
    RunCollector($sDir, true);
    Verify(
        MetaModel::GetObject('CloudSecurityGroup', $second)->Get('status') === 'obsolete',
        'A withdrawn group must become obsolete after expiry.'
    );
    SetEndpoint($sDir, $groups, [$remainingGroup,
        ['id' => $nicGroup, 'type' => 'security-group', 'properties' => ['name' => 'Renamed public services']]]);
    RunCollector($sDir, true);
    $returned = $byUuid('CloudSecurityGroup', $nicGroup);
    Verify(
        (int) $returned->GetKey() === $second && $returned->Get('status') === 'production',
        'A returning group must reactivate the same CI.'
    );
    echo "Security group and firewall rule synchronization passed.\n";
}
