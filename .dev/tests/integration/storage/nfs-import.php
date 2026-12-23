<?php

/**
 * Verify regional NFS inventory through the normal Base CLI and native iTop synchronization.
 *
 * @copyright   Copyright (C) 2026 Björn Rudner
 * @license     https://www.gnu.org/licenses/gpl-3.0.en.html
 */

declare(strict_types=1);

namespace BR\IonosCloud\Collector\Tests;

use MetaModel;

/**
 * Run the cluster and share sources on a disposable Bare or Bridge installation.
 *
 * @throws \OQLException If iTop cannot parse the fixture query.
 * @throws \JsonException If JSON processing fails.
 * @throws \RuntimeException If a fixture check fails.
 */
function VerifyNfsImport(string $sDir, string $sVdc, bool $bBridge): void
{
    $config = FixtureXml(file_get_contents("$sDir/conf/params.local.xml"));
    if ($bBridge) {
        $bootstrap = FixtureXml($config->asXML());
        EnableFixtureSources($bootstrap, $sDir, ['BRIonosVdcCollector', 'BRIonosLanCollector']);
        $bootstrap->asXML("$sDir/conf/params.local.xml");
        RunCollector($sDir, true);
        $cloud = One('SELECT Cloud WHERE provider_resource_id = :uuid', ['uuid' => SECOND_VDC]);
        $org = (int) $cloud->Get('org_id');
        $block = CreateFixtureObject('IPv6Block', ['org_id' => $org, 'name' => 'NFS fixture IPv6 block',
            'firstip' => '2001:db8:61::', 'lastip' => '2001:db8:61:0:ffff:ffff:ffff:ffff']);
        $subnet = CreateFixtureObject('IPv6Subnet', ['org_id' => $org, 'name' => 'NFS fixture IPv6 subnet',
            'ip' => '2001:db8:61::', 'mask' => 64, 'block_id' => $block]);
        ManualIpLink((int) $cloud->GetKey(), $subnet);
    }
    $config->ionos_products = 'compute,nfs';
    $base = 'nfs.de-fra.localhost:8443';
    $config->ionos_api_bases = "https://127.0.0.1:8443,https://$base";
    $config->ionos_page_size = '1';
    EnableFixtureSources($config, $sDir, ['BRIonosVdcCollector', 'BRIonosLanCollector', 'BRIonosNatIpv4Collector',
        'BRIonosNatIpv6Collector', 'BRIonosNfsClusterCollector', 'BRIonosNfsShareCollector']);
    $config->asXML("$sDir/conf/params.local.xml");

    $clusters = ['3f103e4f-2ae9-43b7-bb91-de5d31c89eb4', 'bc566d61-bc93-4618-94c9-22a65f4c655c'];
    $shares = ['b4400d51-f650-4da5-8e15-ef7819494f1b', '6b9f4b52-5354-4f98-8612-92fe81492b19'];
    $hosts = ['192.0.2.61', '2001:db8:61::2'];
    $vdcs = [$sVdc, SECOND_VDC];
    $inventory = [];
    $exports = [];
    foreach ($clusters as $i => $uuid) {
        $inventory[] = ['id' => $uuid, 'type' => 'cluster', 'properties' => [
            'name' => "File storage $i", 'size' => $i === 0 ? 4 : 4096, 'sizeUnit' => $i === 0 ? 'TiB' : 'GiB',
            'nfs' => ['minVersion' => '4.2'], 'connections' => [['lan' => '1', 'datacenterId' => $vdcs[$i],
                'ipAddress' => $hosts[$i].($i === 0 ? '/24' : '/64')]],
        ]];
        $props = ['name' => 'orders-archive'];
        if ($i === 0) {
            $props['quota'] = 0;
        }
        $exports[] = [
            'id' => $shares[$i],
            'type' => 'share',
            'properties' => $props,
            'metadata' => ['nfsPath' => $shares[$i]]
        ];
    }
    $clusterPath = "$base/clusters";
    $pathA = "$clusterPath/$clusters[0]/shares";
    $pathB = "$clusterPath/$clusters[1]/shares";
    $scope = 'org '.$config->ionos_org_id.' - provider '.$config->ionos_provider_id;
    $source = static fn (string $name) => new \DBObjectSet(
        \DBObjectSearch::FromOQL('SELECT SynchroDataSource WHERE name = :name'),
        [],
        ['name' => "$name - $scope"]
    );
    $clusterSource = 'IONOS NFS clusters';
    $shareSourceA = "IONOS NFS shares - $clusters[0]";
    $shareSourceB = "IONOS NFS shares - $clusters[1]";
    SetEndpoint($sDir, $clusterPath, []);
    RunCollector($sDir, true, '--configure_only');
    RunCollector($sDir, true);
    Verify($source($clusterSource)->Count() === 0, 'Unused NFS must create no cluster source.');

    SetEndpoint($sDir, $clusterPath, $inventory);
    SetEndpoint($sDir, $pathA, []);
    SetEndpoint($sDir, $pathB, [$exports[1]]);
    RunCollector($sDir, true);
    Verify($source($clusterSource)->Count() === 1 && $source($shareSourceA)->Count() === 0
        && $source($shareSourceB)->Count() === 1, 'Only the cluster with an export needs a share source.');
    $existingSource = FetchFixture($source($shareSourceB));
    $existingSource->Set('full_load_periodicity', 172800);
    $existingSource->DBUpdate();
    RunCollector($sDir, true, '--configure_only');
    Verify((int) FetchFixture($source($shareSourceB))->Get('full_load_periodicity') === 604800
        && $source($shareSourceA)->Count() === 0, 'Configuration must refresh only existing per-cluster sources.');

    SetEndpoint($sDir, $pathA, [$exports[0]]);
    RunCollector($sDir, true);

    $nas = static fn (int $i) => One('SELECT CloudNAS WHERE provider_resource_id = :uuid', ['uuid' => $clusters[$i]]);
    $share = static fn (int $i) => One(
        'SELECT NASFileSystem WHERE provider_resource_id = :uuid',
        ['uuid' => $shares[$i]]
    );
    $nasIds = $shareIds = [];
    foreach ($clusters as $i => $uuid) {
        $cluster = $nas($i);
        $export = $share($i);
        $nasIds[$i] = (int) $cluster->GetKey();
        $shareIds[] = (int) $export->GetKey();
        $cloud = MetaModel::GetObject('Cloud', $cluster->Get('cloud_id'));
        $lan = MetaModel::GetObject('CloudLan', $cluster->Get('cloud_lan_id'));
        $host = $bBridge ? (string) MetaModel::GetObject('IPAddress', $cluster->Get('ipaddress_id'))->Get('ip')
            : $cluster->Get('address');
        Verify(
            (inet_pton($host) ?: throw new \RuntimeException('Invalid IP.')) === inet_pton($hosts[$i])
                && $cloud->Get('provider_resource_id') === $vdcs[$i]
                && (int) $lan->Get('cloud_id') === (int) $cloud->GetKey() && $lan->Get('provider_resource_id') === '1',
            'Incorrect NFS endpoint or LAN.'
        );
        Verify((int) $cluster->Get('capacity_gib') === 4096 && $cluster->Get('nfs_min_version') === '4.2'
            && $cluster->Get('status') === 'production', 'Incorrect cluster capacity, protocol or lifecycle.');
        Verify((int) $export->Get('nas_id') === $nasIds[$i] && $export->Get('name') === 'orders-archive'
            && $export->Get('export_path') === $shares[$i], 'Incorrect NFS share identity, parent or path.');
        Verify(
            $i === 0 ? (string) $export->Get('quota_mib') === '0' : $export->Get('quota_mib') === null,
            'Zero and absent quota must remain distinct.'
        );
    }
    Verify($nasIds[0] !== $nasIds[1] && $shareIds[0] !== $shareIds[1], 'Equal share names must identify separate CIs.');

    $exports[0]['properties']['name'] = 'renamed-orders';
    SetEndpoint($sDir, $pathA, [$exports[0]]);
    RunCollector($sDir, true);
    Verify(
        (int) $share(0)->GetKey() === $shareIds[0] && (int) $share(1)->GetKey() === $shareIds[1]
            && $share(0)->Get('name') === 'renamed-orders' && $share(1)->Get('name') === 'orders-archive',
        'NFS share rename or replay changed identity.'
    );

    ExpireFixtureReplica('NASFileSystem', $shareIds[0], 604800);
    $sibling = $exports[0];
    $sibling['id'] = '516f8be3-3cd1-4304-bd5b-e6b35fd42a3c';
    $sibling['properties']['name'] = 'separate';
    SetEndpoint($sDir, $pathA, [$sibling, $exports[0]], 200, 403);
    $exports[1]['properties']['name'] = 'confirmed-on-other-cluster';
    SetEndpoint($sDir, $pathB, [$exports[1]]);
    RunCollector($sDir, false);
    Verify(
        (int) $share(0)->GetKey() === $shareIds[0] && $share(1)->Get('name') === 'confirmed-on-other-cluster',
        'Failed page two must preserve its own expired share and allow the independent cluster to synchronize.'
    );

    ExpireFixtureReplica('CloudNAS', $nasIds[0], 604800);
    SetEndpoint($sDir, $clusterPath, [$inventory[1], $inventory[0]], 200, 403);
    RunCollector($sDir, false);
    Verify(
        $nas(0)->Get('status') === 'production' && (int) $share(0)->GetKey() === $shareIds[0],
        'Incomplete regional coverage must preserve the expired cluster and its share.'
    );
    SetEndpoint($sDir, $clusterPath, [$inventory[1]]);
    RunCollector($sDir, true);
    Verify($nas(0)->Get('status') === 'obsolete' && $share(0)->IsObsolete()
        && (int) $share(0)->Get('nas_id') === $nasIds[0], 'Withdrawing a cluster must retain all of its shares.');
    SetEndpoint($sDir, $clusterPath, $inventory);
    SetEndpoint($sDir, $pathA, [$exports[0]]);
    RunCollector($sDir, true);
    Verify(
        (int) $nas(0)->GetKey() === $nasIds[0] && $nas(0)->Get('status') === 'production'
            && (int) $share(0)->GetKey() === $shareIds[0] && !$share(0)->IsObsolete(),
        'Returning cluster must reactivate the same NAS and share.'
    );

    ExpireFixtureReplica('NASFileSystem', $shareIds[0], 604800);
    SetEndpoint($sDir, $pathA, []);
    RunCollector($sDir, true);
    Verify(
        MetaModel::GetObject(
            'NASFileSystem',
            $shareIds[0],
            false
        ) === null && (int) $share(1)->GetKey() === $shareIds[1]
            && (int) $nas(0)->GetKey() === $nasIds[0],
        'An authoritative empty share list must expire only its own withdrawn share.'
    );
    Verify($source($shareSourceA)->Count() === 1, 'The collector must retain the empty share source.');
    FetchFixture($source($shareSourceA))->DBDelete();
    RunCollector($sDir, true, '--configure_only');
    RunCollector($sDir, true);
    Verify(
        $source($shareSourceA)->Count() === 0 && $source($shareSourceB)->Count() === 1,
        'A manually removed empty source must stay absent while its sibling continues.'
    );
    SetEndpoint($sDir, $pathA, [$exports[0]]);
    RunCollector($sDir, true);
    Verify(
        $source($shareSourceA)->Count() === 1 && (int) $share(0)->Get('nas_id') === $nasIds[0],
        'A new export must automatically restore its missing per-cluster source.'
    );

    echo "NFS cluster and share synchronization, incomplete reads, withdrawal and reactivation passed.\n";
}
