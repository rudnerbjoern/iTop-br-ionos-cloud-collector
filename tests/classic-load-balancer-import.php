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

require_once __DIR__.'/nic-import.php';
require_once __DIR__.'/volume-import.php';

const CLASSIC_BALANCER = 'CloudClassicLoadBalancer';
const CLASSIC_MEMBERSHIP = 'lnkCloudClassicLoadBalancerToLogicalInterface';

/** Verify the forward and reverse views of all four test CIs and return the single link's ID. */
function verifyClassicMembership(int $owner, int $empty, int $nic, int $spare): int
{
    verify(volumeReferences(CLASSIC_BALANCER, $owner, 'logicalinterfaces_list', 'logicalinterface_id') === [$nic]
        && volumeReferences(CLASSIC_BALANCER, $empty, 'logicalinterfaces_list', 'logicalinterface_id') === []
        && volumeReferences('LogicalInterface', $nic, 'classic_load_balancers_list', 'load_balancer_id') === [$owner]
        && volumeReferences('LogicalInterface', $spare, 'classic_load_balancers_list', 'load_balancer_id') === [],
        'Unexpected Classic Load Balancer membership in the forward or reverse list.');
    return (int) one('SELECT '.CLASSIC_MEMBERSHIP.' WHERE load_balancer_id = :owner AND logicalinterface_id = :nic',
        compact('owner', 'nic'))->GetKey();
}

/** Synchronize a VM, its two NICs and two Classic Load Balancers through the native Base. */
function verifyClassicLoadBalancerImport(string $dir, string $vdc, int $org, bool $bridge): void
{
    $period = 86400;
    $config = simplexml_load_file("$dir/conf/params.local.xml");
    $config->ionos_page_size = '1';
    $config->json_placeholders->full_load_interval = (string) $period;
    enableDatabaseFixtureSources($config, $dir, ['BRIonosVdcCollector', 'BRIonosPrivateCrossConnectCollector',
        'BRIonosLanCollector', 'BRIonosVmCollector', 'BRIonosNicCollector', 'BRIonosNatIpv4Collector',
        'BRIonosClassicLoadBalancerCollector', 'BRIonosClassicLoadBalancerNicCollector']);
    $config->asXML("$dir/conf/params.local.xml");

    $servers = "/datacenters/$vdc/servers";
    setEndpoint($dir, $servers, [vmServer(NIC_SERVER, 'Classic balancer VM')]);
    $nicA = nicObservation(NIC_A, ['name' => 'Application NIC', 'mac' => '02:00:5e:10:01:01',
        'lan' => 1, 'ips' => [], 'ipv6Ips' => []]);
    $nicB = nicObservation(NIC_B, ['name' => 'Maintenance NIC', 'mac' => '02:00:5e:10:01:02',
        'lan' => 1, 'ips' => [], 'ipv6Ips' => []]);
    setEndpoint($dir, "$servers/".NIC_SERVER.'/nics', [$nicA, $nicB]);
    $balancers = "/datacenters/$vdc/loadbalancers";
    $a = ['id' => '8f75cb98-6f7a-4bb2-a57f-67b19321be01', 'type' => 'loadbalancer',
        'properties' => ['name' => 'Classic A', 'dhcp' => false, 'ip' => '192.0.2.41']];
    $b = ['id' => '8f75cb98-6f7a-4bb2-a57f-67b19321be02', 'type' => 'loadbalancer',
        'properties' => ['name' => 'Classic B', 'dhcp' => true, 'ip' => '192.0.2.42']];
    setEndpoint($dir, $balancers, [$a, $b]);
    $membersA = "$balancers/{$a['id']}/balancednics";
    $membersB = "$balancers/{$b['id']}/balancednics";
    setEndpoint($dir, $membersA, [$nicA]);
    setEndpoint($dir, $membersB, []);
    runCollector($dir, true);
    $cloud = one('SELECT Cloud WHERE provider_resource_id = :uuid AND org_id = :org', ['uuid' => $vdc, 'org' => $org]);
    $balancerId = static fn (array $row): int => (int) one('SELECT '.CLASSIC_BALANCER.' WHERE cloud_id = :cloud AND provider_resource_id = :uuid',
        ['cloud' => $cloud->GetKey(), 'uuid' => $row['id']])->GetKey();
    $first = $balancerId($a);
    $second = $balancerId($b);
    $nic = (int) nicObject(NIC_A)->GetKey();
    $spare = (int) nicObject(NIC_B)->GetKey();
    foreach ([[$first, $a], [$second, $b]] as [$id, $row]) {
        $ci = MetaModel::GetObject(CLASSIC_BALANCER, $id);
        $field = $bridge ? 'ip_address_id' : 'ip_address';
        $address = $bridge ? MetaModel::GetObject('IPv4Address', $ci->Get($field)) : null;
        verify(($bridge ? $address->Get('ip') : $ci->Get($field)) === $row['properties']['ip']
            && (!$bridge || (int) $address->Get('org_id') === $org)
            && (bool) $ci->Get('dhcp') === $row['properties']['dhcp'] && $ci->Get('status') === 'production'
            && $ci->Get('name') === $row['properties']['name'] && (int) $ci->Get('org_id') === $org,
            'Classic balancer identity, IP address, DHCP setting or lifecycle differs from the fixture.');
        verifyGatewayFieldLocks($ci, ['provider_resource_id', 'cloud_id', 'org_id', 'name', 'dhcp', $field], true);
    }
    $link = verifyClassicMembership($first, $second, $nic, $spare);
    $replica = one('SELECT SynchroReplica WHERE dest_class = :class AND dest_id = :id',
        ['class' => CLASSIC_MEMBERSHIP, 'id' => $link]);
    $source = MetaModel::GetObject('SynchroDataSource', $replica->Get('sync_source_id'));
    $table = $source->GetDataTable();
    verify(str_ends_with($table, 'synchro_data_clb_nic_' . substr(hash('sha256', $source->Get('name')), 0, 16))
        && strlen($table . '_bi') <= 64 && !$source->CheckDBConsistency(true, false),
        'Classic NIC membership must use a scoped staging table with valid native triggers.');
    $raw = $replica->LoadExtendedDataFromTable($table);
    verify($raw['primary_key'] === $a['id'].'/'.NIC_A && $raw['load_balancer_id'] === $a['id']
        && $raw['logicalinterface_id'] === NIC_A && (int) $source->Get('full_load_periodicity') === $period,
        'Expected both provider UUIDs and the configured full-load interval on the native membership source.');
    runCollector($dir, true);
    verify(verifyClassicMembership($first, $second, $nic, $spare) === $link
        && $balancerId($a) === $first && $balancerId($b) === $second, 'Replay changed a Classic balancer or link ID.');

    expireFixtureReplica(CLASSIC_MEMBERSHIP, $link, $period);
    setEndpoint($dir, $membersA, [$nicB, $nicA], pageTwoStatus: 403);
    $b['properties']['name'] = 'Renamed Classic B';
    setEndpoint($dir, $balancers, [$a, $b]);
    $failed = runCollector($dir, false);
    verify(str_contains($failed, $a['id']) && verifyClassicMembership($first, $second, $nic, $spare) === $link
        && MetaModel::GetObject(CLASSIC_BALANCER, $second)->Get('name') === $b['properties']['name'],
        'A partial member list must preserve the aged assignment, report its scope and allow balancer updates.');

    setEndpoint($dir, $membersA, []);
    setEndpoint($dir, $membersB, [$nicA]);
    runCollector($dir, true);
    verifyClassicMembership($second, $first, $nic, $spare);
    verify((int) nicObject(NIC_A)->GetKey() === $nic && (int) nicObject(NIC_B)->GetKey() === $spare
        && MetaModel::GetObject(CLASSIC_MEMBERSHIP, $link, false) === null,
        'Moving a NIC must expire the old membership and retain both native NICs.');

    expireFixtureReplica(CLASSIC_BALANCER, $first, $period);
    setEndpoint($dir, $balancers, [$b, $a], pageTwoStatus: 403);
    runCollector($dir, false);
    verify(MetaModel::GetObject(CLASSIC_BALANCER, $first)->Get('status') === 'production',
        'An incomplete balancer list must preserve a previously observed balancer.');
    setEndpoint($dir, $balancers, [$b]);
    runCollector($dir, true);
    verify(MetaModel::GetObject(CLASSIC_BALANCER, $first)->Get('status') === 'obsolete',
        'Native expiry must retire a withdrawn balancer.');
    setEndpoint($dir, $balancers, [$a, $b]);
    runCollector($dir, true);
    verify($balancerId($a) === $first && MetaModel::GetObject(CLASSIC_BALANCER, $first)->Get('status') === 'production',
        'A returning UUID must reactivate the original CI.');
    echo "Classic Load Balancer native synchronization passed.\n";
}
