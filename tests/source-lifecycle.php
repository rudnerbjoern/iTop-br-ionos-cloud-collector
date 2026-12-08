<?php

/**
 * Exercise source creation and retention through the installed Base and native synchronization.
 *
 * @copyright   Copyright (C) 2026 Björn Rudner
 * @license     https://www.gnu.org/licenses/gpl-3.0.en.html
 */

declare(strict_types=1);

namespace BR\IonosCloud\Collector\Tests;

use DBObjectSearch;
use DBObjectSet;
use MetaModel;

require_once __DIR__.'/vm-import.php';

/** Check that every eligible collector stays dormant until its own first row. */
function verifySourceLifecycle(string $dir, string $vdc, int $org, int $provider, bool $bridge): void
{
    $config = simplexml_load_file("$dir/conf/params.local.xml");
    $config->ionos_products = 'all';
    $config->ionos_page_size = '1';
    $config->asXML("$dir/conf/params.local.xml");
    foreach (['/clusters', '/v2/clusters', '/ipsecgateways', '/wireguardgateways'] as $path) {
        setEndpoint($dir, $path, []);
    }
    setPage($dir, $vdc, 'Source lifecycle VDC', true, 200, null);
    $scope = "org $org - provider $provider";
    $vmSource = "IONOS VMs - $scope";

    runCollector($dir, true, '--configure_only');
    verify(fixtureSourceIds() === [], 'Configuration on a fresh target created synchronization sources.');
    runCollector($dir, true);
    $initial = fixtureSourceIds();
    verify(array_keys($initial) === ["IONOS LANs - $scope", "IONOS VDCs - $scope"],
        'The complete inventory contains only VDC and LAN rows. Found '.implode(', ', array_keys($initial)));
    runCollector($dir, true);
    verify(fixtureSourceIds() === $initial, 'Replay changed the source set or its identities.');

    $servers = "/datacenters/$vdc/servers";
    setEndpoint($dir, $servers, [vmServer(VM_A, 'Source lifecycle VM')]);
    setEndpoint($dir, '/images', [], 403);
    runCollector($dir, true);
    $withVm = fixtureSourceIds();
    verify(array_keys(array_diff_key($withVm, $initial)) === [$vmSource],
        'A VM without an image, volumes or NICs needs only one additional source.');
    $vm = one('SELECT VirtualMachine WHERE provider_resource_id = :uuid', ['uuid' => VM_A]);
    $vmId = (int) $vm->GetKey();
    verify((int) $vm->Get('osfamily_id') === 0 && (int) $vm->Get('osversion_id') === 0,
        'A denied image catalog must permit independent VM import with unknown OS fields.');
    setEndpoint($dir, '/images', []);
    runCollector($dir, true);
    verify(fixtureSourceIds() === $withVm, 'Complete inventory with no mapped boot image must leave the OS sources absent.');
    expireFixtureReplica('VirtualMachine', $vmId, 604800);
    setEndpoint($dir, $servers, [], 403);
    runCollector($dir, false);
    verify(fixtureSourceIds() === $withVm && MetaModel::GetObject('VirtualMachine', $vmId)->Get('status') === 'production',
        'An unavailable server list changed the source set or expired its VM.');
    setEndpoint($dir, $servers, []);
    runCollector($dir, true);
    verify(fixtureSourceIds() === $withVm && MetaModel::GetObject('VirtualMachine', $vmId)->Get('status') === 'obsolete',
        'An authoritative empty load must retain the source and expire the VM.');

    MetaModel::GetObject('SynchroDataSource', $withVm[$vmSource])->DBDelete();
    $replicas = new DBObjectSet(DBObjectSearch::FromOQL('SELECT SynchroReplica WHERE sync_source_id = :id'), [], ['id' => $withVm[$vmSource]]);
    verify($replicas->Count() === 0 && MetaModel::GetObject('VirtualMachine', $vmId, false) !== null,
        'Deleting a source must remove its replicas and retain the CI.');
    foreach ([['--configure_only'], [], []] as $flags) {
        runCollector($dir, true, ...$flags);
        verify(fixtureSourceIds() === $initial, 'An empty run recreated a manually deleted VM source.');
    }
    setEndpoint($dir, $servers, [vmServer(VM_A, 'Source lifecycle VM')]);
    runCollector($dir, true);
    $replacement = fixtureSourceIds();
    $returned = one('SELECT VirtualMachine WHERE provider_resource_id = :uuid', ['uuid' => VM_A]);
    verify((int) $returned->GetKey() === $vmId && $returned->Get('status') === 'production',
        'A recreated source must adopt and reactivate the original VM.');
    verify(array_keys($replacement) === array_keys($withVm) && $replacement[$vmSource] !== $withVm[$vmSource],
        'Fresh data must recreate exactly the deleted VM source.');

    $cluster = 'a6e9a47f-59b0-4427-958e-96a858bd125e';
    $nasPath = 'nfs.de-fra.localhost:8443/clusters';
    $clusterRow = ['id' => $cluster, 'type' => 'cluster', 'properties' => ['name' => 'Source lifecycle NAS',
        'size' => 64, 'sizeUnit' => 'GiB', 'connections' => [['lan' => '1', 'datacenterId' => $vdc, 'ipAddress' => '192.0.2.55/24']]]];
    $sharePath = "$nasPath/$cluster/shares";
    setEndpoint($dir, $nasPath, [$clusterRow]);
    setEndpoint($dir, $sharePath, []);
    runCollector($dir, true);
    $withNas = fixtureSourceIds();
    $new = ["IONOS NFS clusters - $scope"];
    if ($bridge) {
        $new[] = "IONOS NAT IPv4 addresses - $scope";
    }
    sort($new);
    verify(array_keys(array_diff_key($withNas, $replacement)) === $new,
        'An IPv4 NAS with no shares created unexpected sources: '.implode(', ', array_keys(array_diff_key($withNas, $replacement))));
    $share = '1733f5b2-6afc-4206-9805-989bd89e431c';
    setEndpoint($dir, $sharePath, [['id' => $share, 'type' => 'share', 'properties' => ['name' => 'source-lifecycle-export']]]);
    runCollector($dir, true);
    $shareName = "IONOS NFS shares - $cluster - $scope";
    $withShare = fixtureSourceIds();
    verify(array_keys(array_diff_key($withShare, $withNas)) === [$shareName], 'First export must add exactly its parent-specific source.');
    $group = ['id' => '666556ee-c034-4fb9-940e-ed042cbf9148', 'type' => 'targetgroup',
        'properties' => ['name' => 'Independent target group', 'algorithm' => 'ROUND_ROBIN', 'protocol' => 'HTTP',
            'protocolVersion' => 'HTTP1', 'targets' => []]];
    setEndpoint($dir, '/targetgroups', [$group]);
    runCollector($dir, true);
    $withGroup = fixtureSourceIds();
    verify(array_keys(array_diff_key($withGroup, $withShare)) === ["IONOS ALB target groups - $scope"],
        'An independently observed target group with no members needs only its own source.');

    setEndpoint($dir, "/datacenters/$vdc/lans", [
        ['id' => '1', 'type' => 'lan', 'properties' => ['name' => 'Backend', 'public' => false]],
        ['id' => '2', 'type' => 'lan', 'properties' => ['name' => 'Listener', 'public' => true]],
    ]);
    $balancer = ['id' => '325546ec-6c47-4787-8b12-3d40ff725fad', 'type' => 'applicationloadbalancer',
        'properties' => ['name' => 'Fixture application ingress', 'listenerLan' => 2, 'targetLan' => 1,
            'ips' => [], 'lbPrivateIps' => []]];
    $balancers = "/datacenters/$vdc/applicationloadbalancers";
    setEndpoint($dir, $balancers, [$balancer]);
    runCollector($dir, true);
    $withAlb = fixtureSourceIds();
    verify(array_keys(array_diff_key($withAlb, $withGroup)) === ["IONOS application load balancers - $scope"],
        'An ALB without addresses or rules needs only its own source.');
    $balancer['properties']['ips'] = ['198.51.100.27'];
    setEndpoint($dir, $balancers, [$balancer]);
    runCollector($dir, true);
    $withListener = fixtureSourceIds();
    verify(array_keys(array_diff_key($withListener, $withAlb)) === ["IONOS ALB listener addresses - $scope"],
        'The first listener address needs only its assignment source.');
    if ($bridge) {
        $hostSource = "IONOS NAT IPv4 addresses - $scope";
        $hosts = new DBObjectSet(DBObjectSearch::FromOQL("SELECT SynchroReplica WHERE sync_source_id = :source AND dest_class = 'IPv4Address'"),
            [], ['source' => $withNas[$hostSource]]);
        verify($withListener[$hostSource] === $withNas[$hostSource] && $hosts->Count() === 2,
            'The NAS and ALB IPv4 observations must use the same host source.');
    }
    $expectedConfigured = [$shareName];
    if ($bridge) {
        setPage($dir, $vdc, 'First VDC with allocation', true);
        runCollector($dir, true);
        $expectedConfigured[] = "IONOS VDC IPv6 - $scope - VDC $vdc";
        $allocationSources = new DBObjectSet(DBObjectSearch::FromOQL("SELECT SynchroDataSource WHERE scope_class = 'lnkCloudToIPObject'"));
        verify($allocationSources->Count() === 1, 'Only the VDC with a reported prefix needs an allocation source.');
    }
    $beforeConfiguration = fixtureSourceIds();
    $config->json_placeholders->full_load_interval = '172800';
    $config->asXML("$dir/conf/params.local.xml");
    runCollector($dir, true, '--configure_only');
    verify(fixtureSourceIds() === $beforeConfiguration, 'Configuration changed the source set or its identities.');
    foreach ($expectedConfigured as $name) {
        verify(isset($beforeConfiguration[$name]) && (int) MetaModel::GetObject('SynchroDataSource', $beforeConfiguration[$name])->Get('full_load_periodicity') === 172800,
            "Configuration must refresh the full-load interval for $name.");
    }
    echo "Distributed source lifecycle, failure isolation and manual source deletion passed.\n";
}
