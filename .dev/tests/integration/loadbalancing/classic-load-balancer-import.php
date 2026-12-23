<?php

/**
 * Exercise Classic Load Balancer inventory on the disposable Bare and TeemIP installations.
 *
 * @copyright   Copyright (C) 2026 Björn Rudner
 * @license     https://www.gnu.org/licenses/gpl-3.0.en.html
 */

declare(strict_types=1);

namespace BR\IonosCloud\Collector\Tests;

use MetaModel;

const CLASSIC_BALANCER = 'CloudClassicLoadBalancer';
const CLASSIC_MEMBERSHIP = 'lnkCloudClassicLoadBalancerToLogicalInterface';

/**
 * Verify the forward and reverse views of all four test CIs and return the single link's ID.
 *
 * @throws \OQLException If iTop cannot parse the fixture query.
 * @throws \RuntimeException If a fixture check fails.
 */
function VerifyClassicMembership(int $iOwner, int $iEmpty, int $iNic, int $iSpare): int
{
    Verify(
        LinkedFixtureIds(CLASSIC_BALANCER, $iOwner, 'logicalinterfaces_list', 'logicalinterface_id') === [$iNic]
        && LinkedFixtureIds(CLASSIC_BALANCER, $iEmpty, 'logicalinterfaces_list', 'logicalinterface_id') === []
        && LinkedFixtureIds('LogicalInterface', $iNic, 'classic_load_balancers_list', 'load_balancer_id') === [$iOwner]
        && LinkedFixtureIds('LogicalInterface', $iSpare, 'classic_load_balancers_list', 'load_balancer_id') === [],
        'Unexpected Classic Load Balancer membership in the forward or reverse list.'
    );
    return (int) One(
        'SELECT '.CLASSIC_MEMBERSHIP.' WHERE load_balancer_id = :owner AND logicalinterface_id = :nic',
        ['owner' => $iOwner, 'nic' => $iNic]
    )->GetKey();
}

/**
 * Synchronize a VM, its two NICs and two Classic Load Balancers through the native Base.
 *
 * @throws \JsonException If JSON processing fails.
 * @throws \OQLException If iTop cannot parse the fixture query.
 * @throws \RuntimeException If a fixture check fails.
 */
function VerifyClassicLoadBalancerImport(string $sDir, string $sVdc, int $iOrg, bool $bBridge): void
{
    $period = 86400;
    $config = FixtureXml(file_get_contents("$sDir/conf/params.local.xml"));
    $config->ionos_page_size = '1';
    $config->json_placeholders->full_load_interval = (string) $period;
    EnableFixtureSources($config, $sDir, ['BRIonosVdcCollector', 'BRIonosPrivateCrossConnectCollector',
        'BRIonosLanCollector', 'BRIonosVmCollector', 'BRIonosNicCollector', 'BRIonosNatIpv4Collector',
        'BRIonosClassicLoadBalancerCollector', 'BRIonosClassicLoadBalancerNicCollector']);
    $config->asXML("$sDir/conf/params.local.xml");

    $servers = "/datacenters/$sVdc/servers";
    SetEndpoint($sDir, $servers, [VmServer(NIC_SERVER, 'Classic balancer VM')]);
    $nicA = NicObservation(NIC_A, ['name' => 'Application NIC', 'mac' => '02:00:5e:10:01:01',
        'lan' => 1, 'ips' => [], 'ipv6Ips' => []]);
    $nicB = NicObservation(NIC_B, ['name' => 'Maintenance NIC', 'mac' => '02:00:5e:10:01:02',
        'lan' => 1, 'ips' => [], 'ipv6Ips' => []]);
    SetEndpoint($sDir, "$servers/".NIC_SERVER.'/nics', [$nicA, $nicB]);
    $balancers = "/datacenters/$sVdc/loadbalancers";
    $a = ['id' => '8f75cb98-6f7a-4bb2-a57f-67b19321be01', 'type' => 'loadbalancer',
        'properties' => ['name' => 'Classic A', 'dhcp' => false, 'ip' => '192.0.2.41']];
    $b = ['id' => '8f75cb98-6f7a-4bb2-a57f-67b19321be02', 'type' => 'loadbalancer',
        'properties' => ['name' => 'Classic B', 'dhcp' => true, 'ip' => '192.0.2.42']];
    SetEndpoint($sDir, $balancers, [$a, $b]);
    $membersA = "$balancers/{$a['id']}/balancednics";
    $membersB = "$balancers/{$b['id']}/balancednics";
    SetEndpoint($sDir, $membersA, [$nicA]);
    SetEndpoint($sDir, $membersB, []);
    RunCollector($sDir, true);
    $cloud = One(
        'SELECT Cloud WHERE provider_resource_id = :uuid AND org_id = :org',
        ['uuid' => $sVdc, 'org' => $iOrg]
    );
    $balancerId = static fn (array $row): int => (int) One(
        'SELECT '.CLASSIC_BALANCER.' WHERE cloud_id = :cloud AND provider_resource_id = :uuid',
        ['cloud' => $cloud->GetKey(), 'uuid' => $row['id']]
    )->GetKey();
    $first = $balancerId($a);
    $second = $balancerId($b);
    $nic = (int) NicObject(NIC_A)->GetKey();
    $spare = (int) NicObject(NIC_B)->GetKey();
    foreach ([[$first, $a], [$second, $b]] as [$id, $row]) {
        $ci = MetaModel::GetObject(CLASSIC_BALANCER, $id);
        $field = $bBridge ? 'ip_address_id' : 'ip_address';
        $address = $bBridge ? MetaModel::GetObject('IPv4Address', $ci->Get($field)) : null;
        Verify(
            ($bBridge ? $address->Get('ip') : $ci->Get($field)) === $row['properties']['ip']
            && (!$bBridge || (int) $address->Get('org_id') === $iOrg)
            && (bool) $ci->Get('dhcp') === $row['properties']['dhcp'] && $ci->Get('status') === 'production'
            && $ci->Get('name') === $row['properties']['name'] && (int) $ci->Get('org_id') === $iOrg,
            'Classic balancer identity, IP address, DHCP setting or lifecycle differs from the fixture.'
        );
        VerifyFixtureFieldLocks($ci, ['provider_resource_id', 'cloud_id', 'org_id', 'name', 'dhcp', $field], true);
    }
    $link = VerifyClassicMembership($first, $second, $nic, $spare);
    $replica = One(
        'SELECT SynchroReplica WHERE dest_class = :class AND dest_id = :id',
        ['class' => CLASSIC_MEMBERSHIP, 'id' => $link]
    );
    $source = MetaModel::GetObject('SynchroDataSource', $replica->Get('sync_source_id'));
    $table = $source->GetDataTable();
    Verify(
        str_ends_with($table, 'synchro_data_clb_nic_'.substr(hash('sha256', $source->Get('name')), 0, 16))
        && strlen($table.'_bi') <= 64 && !$source->CheckDBConsistency(true, false),
        'Classic NIC membership must use a scoped staging table with valid native triggers.'
    );
    $raw = ReplicaData($replica, $table);
    Verify(
        $raw['primary_key'] === $a['id'].'/'.NIC_A && $raw['load_balancer_id'] === $a['id']
        && $raw['logicalinterface_id'] === NIC_A && (int) $source->Get('full_load_periodicity') === $period,
        'Expected both provider UUIDs and the configured full-load interval on the native membership source.'
    );
    RunCollector($sDir, true);
    Verify(VerifyClassicMembership($first, $second, $nic, $spare) === $link
        && $balancerId($a) === $first && $balancerId($b) === $second, 'Replay changed a Classic balancer or link ID.');

    ExpireFixtureReplica(CLASSIC_MEMBERSHIP, $link, $period);
    SetEndpoint($sDir, $membersA, [$nicB, $nicA], pageTwoStatus: 403);
    $b['properties']['name'] = 'Renamed Classic B';
    SetEndpoint($sDir, $balancers, [$a, $b]);
    $failed = RunCollector($sDir, false);
    Verify(
        str_contains($failed, $a['id']) && VerifyClassicMembership($first, $second, $nic, $spare) === $link
        && MetaModel::GetObject(CLASSIC_BALANCER, $second)->Get('name') === $b['properties']['name'],
        'A partial member list must preserve the aged assignment, report its scope and allow balancer updates.'
    );

    SetEndpoint($sDir, $membersA, []);
    SetEndpoint($sDir, $membersB, [$nicA]);
    RunCollector($sDir, true);
    VerifyClassicMembership($second, $first, $nic, $spare);
    Verify(
        (int) NicObject(NIC_A)->GetKey() === $nic && (int) NicObject(NIC_B)->GetKey() === $spare
        && MetaModel::GetObject(CLASSIC_MEMBERSHIP, $link, false) === null,
        'Moving a NIC must expire the old membership and retain both native NICs.'
    );

    ExpireFixtureReplica(CLASSIC_BALANCER, $first, $period);
    SetEndpoint($sDir, $balancers, [$b, $a], pageTwoStatus: 403);
    RunCollector($sDir, false);
    Verify(
        MetaModel::GetObject(CLASSIC_BALANCER, $first)->Get('status') === 'production',
        'An incomplete balancer list must preserve a previously observed balancer.'
    );
    SetEndpoint($sDir, $balancers, [$b]);
    RunCollector($sDir, true);
    Verify(
        MetaModel::GetObject(CLASSIC_BALANCER, $first)->Get('status') === 'obsolete',
        'Native expiry must retire a withdrawn balancer.'
    );
    SetEndpoint($sDir, $balancers, [$a, $b]);
    RunCollector($sDir, true);
    Verify(
        $balancerId($a) === $first && MetaModel::GetObject(CLASSIC_BALANCER, $first)->Get('status') === 'production',
        'A returning UUID must reactivate the original CI.'
    );
    echo "Classic Load Balancer native synchronization passed.\n";
}
