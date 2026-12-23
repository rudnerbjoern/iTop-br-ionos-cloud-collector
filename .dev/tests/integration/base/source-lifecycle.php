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

/**
 * Check that every eligible collector stays dormant until its own first row.
 *
 * @throws \OQLException If iTop cannot parse the fixture query.
 * @throws \JsonException If JSON processing fails.
 * @throws \RuntimeException If a fixture check fails.
 */
function VerifySourceLifecycle(string $sDir, string $sVdc, int $iOrg, int $iProvider, bool $bBridge): void
{
    $config = FixtureXml(file_get_contents("$sDir/conf/params.local.xml"));
    $config->ionos_products = 'all';
    $config->ionos_page_size = '1';
    $config->asXML("$sDir/conf/params.local.xml");
    foreach (['/clusters', '/v2/clusters', '/ipsecgateways', '/wireguardgateways'] as $path) {
        SetEndpoint($sDir, $path, []);
    }
    SetPage($sDir, $sVdc, 'Source lifecycle VDC', true, 200, null);
    $scope = "org $iOrg - provider $iProvider";
    $vmSource = "IONOS VMs - $scope";

    RunCollector($sDir, true, '--configure_only');
    Verify(FixtureSourceIds() === [], 'Configuration on a fresh target created synchronization sources.');
    RunCollector($sDir, true);
    $initial = FixtureSourceIds();
    Verify(
        array_keys($initial) === ["IONOS LANs - $scope", "IONOS VDCs - $scope"],
        'The complete inventory contains only VDC and LAN rows. Found '.implode(', ', array_keys($initial))
    );
    RunCollector($sDir, true);
    Verify(FixtureSourceIds() === $initial, 'Replay changed the source set or its identities.');

    $servers = "/datacenters/$sVdc/servers";
    SetEndpoint($sDir, $servers, [VmServer(VM_A, 'Source lifecycle VM')]);
    SetEndpoint($sDir, '/images', [], 403);
    RunCollector($sDir, true);
    $withVm = FixtureSourceIds();
    Verify(
        array_keys(array_diff_key($withVm, $initial)) === [$vmSource],
        'A VM without an image, volumes or NICs needs only one additional source.'
    );
    $vm = One('SELECT VirtualMachine WHERE provider_resource_id = :uuid', ['uuid' => VM_A]);
    $vmId = (int) $vm->GetKey();
    Verify(
        (int) $vm->Get('osfamily_id') === 0 && (int) $vm->Get('osversion_id') === 0,
        'A denied image catalog must permit independent VM import with unknown OS fields.'
    );
    SetEndpoint($sDir, '/images', []);
    RunCollector($sDir, true);
    Verify(
        FixtureSourceIds() === $withVm,
        'Complete inventory with no mapped boot image must leave the OS sources absent.'
    );
    ExpireFixtureReplica('VirtualMachine', $vmId, 604800);
    SetEndpoint($sDir, $servers, [], 403);
    RunCollector($sDir, false);
    Verify(
        FixtureSourceIds() === $withVm && MetaModel::GetObject('VirtualMachine', $vmId)->Get('status') === 'production',
        'An unavailable server list changed the source set or expired its VM.'
    );
    SetEndpoint($sDir, $servers, []);
    RunCollector($sDir, true);
    Verify(
        FixtureSourceIds() === $withVm && MetaModel::GetObject('VirtualMachine', $vmId)->Get('status') === 'obsolete',
        'An authoritative empty load must retain the source and expire the VM.'
    );

    MetaModel::GetObject('SynchroDataSource', $withVm[$vmSource])->DBDelete();
    $replicas = new DBObjectSet(
        DBObjectSearch::FromOQL('SELECT SynchroReplica WHERE sync_source_id = :id'),
        [],
        ['id' => $withVm[$vmSource]]
    );
    Verify(
        $replicas->Count() === 0 && MetaModel::GetObject('VirtualMachine', $vmId, false) !== null,
        'Deleting a source must remove its replicas and retain the CI.'
    );
    foreach ([['--configure_only'], [], []] as $flags) {
        RunCollector($sDir, true, ...$flags);
        Verify(FixtureSourceIds() === $initial, 'An empty run recreated a manually deleted VM source.');
    }
    SetEndpoint($sDir, $servers, [VmServer(VM_A, 'Source lifecycle VM')]);
    RunCollector($sDir, true);
    $replacement = FixtureSourceIds();
    $returned = One('SELECT VirtualMachine WHERE provider_resource_id = :uuid', ['uuid' => VM_A]);
    Verify(
        (int) $returned->GetKey() === $vmId && $returned->Get('status') === 'production',
        'A recreated source must adopt and reactivate the original VM.'
    );
    Verify(
        array_keys($replacement) === array_keys($withVm) && $replacement[$vmSource] !== $withVm[$vmSource],
        'Fresh data must recreate exactly the deleted VM source.'
    );

    $cluster = 'a6e9a47f-59b0-4427-958e-96a858bd125e';
    $nasPath = 'nfs.de-fra.localhost:8443/clusters';
    $clusterRow = [
        'id' => $cluster,
        'type' => 'cluster',
        'properties' => [
            'name' => 'Source lifecycle NAS',
            'size' => 64,
            'sizeUnit' => 'GiB',
            'connections' => [['lan' => '1', 'datacenterId' => $sVdc, 'ipAddress' => '192.0.2.55/24']]
        ]
    ];
    $sharePath = "$nasPath/$cluster/shares";
    SetEndpoint($sDir, $nasPath, [$clusterRow]);
    SetEndpoint($sDir, $sharePath, []);
    RunCollector($sDir, true);
    $withNas = FixtureSourceIds();
    $new = ["IONOS NFS clusters - $scope"];
    if ($bBridge) {
        $new[] = "IONOS NAT IPv4 addresses - $scope";
    }
    sort($new);
    Verify(
        array_keys(array_diff_key($withNas, $replacement)) === $new,
        'An IPv4 NAS with no shares created unexpected sources: '.implode(
            ', ',
            array_keys(array_diff_key($withNas, $replacement))
        )
    );
    $share = '1733f5b2-6afc-4206-9805-989bd89e431c';
    SetEndpoint(
        $sDir,
        $sharePath,
        [['id' => $share, 'type' => 'share', 'properties' => ['name' => 'source-lifecycle-export']]]
    );
    RunCollector($sDir, true);
    $shareName = "IONOS NFS shares - $cluster - $scope";
    $withShare = FixtureSourceIds();
    Verify(
        array_keys(array_diff_key($withShare, $withNas)) === [$shareName],
        'First export must add exactly its parent-specific source.'
    );
    $group = ['id' => '666556ee-c034-4fb9-940e-ed042cbf9148', 'type' => 'targetgroup',
        'properties' => ['name' => 'Independent target group', 'algorithm' => 'ROUND_ROBIN', 'protocol' => 'HTTP',
            'protocolVersion' => 'HTTP1', 'targets' => []]];
    SetEndpoint($sDir, '/targetgroups', [$group]);
    RunCollector($sDir, true);
    $withGroup = FixtureSourceIds();
    Verify(
        array_keys(array_diff_key($withGroup, $withShare)) === ["IONOS ALB target groups - $scope"],
        'An independently observed target group with no members needs only its own source.'
    );

    SetEndpoint($sDir, "/datacenters/$sVdc/lans", [
        ['id' => '1', 'type' => 'lan', 'properties' => ['name' => 'Backend', 'public' => false]],
        ['id' => '2', 'type' => 'lan', 'properties' => ['name' => 'Listener', 'public' => true]],
    ]);
    $balancer = ['id' => '325546ec-6c47-4787-8b12-3d40ff725fad', 'type' => 'applicationloadbalancer',
        'properties' => ['name' => 'Fixture application ingress', 'listenerLan' => 2, 'targetLan' => 1,
            'ips' => [], 'lbPrivateIps' => []]];
    $balancers = "/datacenters/$sVdc/applicationloadbalancers";
    SetEndpoint($sDir, $balancers, [$balancer]);
    RunCollector($sDir, true);
    $withAlb = FixtureSourceIds();
    Verify(
        array_keys(array_diff_key($withAlb, $withGroup)) === ["IONOS application load balancers - $scope"],
        'An ALB without addresses or rules needs only its own source.'
    );
    $balancer['properties']['ips'] = ['198.51.100.27'];
    SetEndpoint($sDir, $balancers, [$balancer]);
    RunCollector($sDir, true);
    $withListener = FixtureSourceIds();
    Verify(
        array_keys(array_diff_key($withListener, $withAlb)) === ["IONOS ALB listener addresses - $scope"],
        'The first listener address needs only its assignment source.'
    );
    if ($bBridge) {
        $hostSource = "IONOS NAT IPv4 addresses - $scope";
        $hosts = new DBObjectSet(
            DBObjectSearch::FromOQL(
                "SELECT SynchroReplica WHERE sync_source_id = :source AND dest_class = 'IPv4Address'"
            ),
            [],
            ['source' => $withNas[$hostSource]]
        );
        Verify(
            $withListener[$hostSource] === $withNas[$hostSource] && $hosts->Count() === 2,
            'The NAS and ALB IPv4 observations must use the same host source.'
        );
    }
    $expectedConfigured = [$shareName];
    if ($bBridge) {
        SetPage($sDir, $sVdc, 'First VDC with allocation', true);
        RunCollector($sDir, true);
        $expectedConfigured[] = "IONOS VDC IPv6 - $scope - VDC $sVdc";
        $allocationSources = new DBObjectSet(
            DBObjectSearch::FromOQL("SELECT SynchroDataSource WHERE scope_class = 'lnkCloudToIPObject'")
        );
        Verify($allocationSources->Count() === 1, 'Only the VDC with a reported prefix needs an allocation source.');
    }
    $beforeConfiguration = FixtureSourceIds();
    $config->json_placeholders->full_load_interval = '172800';
    $config->asXML("$sDir/conf/params.local.xml");
    RunCollector($sDir, true, '--configure_only');
    Verify(FixtureSourceIds() === $beforeConfiguration, 'Configuration changed the source set or its identities.');
    foreach ($expectedConfigured as $name) {
        Verify(
            isset($beforeConfiguration[$name]) && (int) MetaModel::GetObject(
                'SynchroDataSource',
                $beforeConfiguration[$name]
            )->Get(
                'full_load_periodicity'
            ) === 172800,
            "Configuration must refresh the full-load interval for $name."
        );
    }
    echo "Distributed source lifecycle, failure isolation and manual source deletion passed.\n";
}
