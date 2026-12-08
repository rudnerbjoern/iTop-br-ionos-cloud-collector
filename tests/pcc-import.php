<?php

/**
 * Exercise private cross-connect membership and lifecycle through native synchronization.
 *
 * @copyright   Copyright (C) 2026 Björn Rudner
 * @license     https://www.gnu.org/licenses/gpl-3.0.en.html
 */

declare(strict_types=1);

namespace BR\IonosCloud\Collector\Tests;

use MetaModel;

/** Publish one private LAN under its own VDC with the requested provider membership evidence. */
function setCrossConnectLan(string $dir, string $vdc, array $membership, int $status = 200): void
{
    setEndpoint($dir, "/datacenters/$vdc/lans", [['id' => '1', 'type' => 'lan',
        'properties' => ['name' => 'Private LAN', 'public' => false] + $membership]], $status);
}

/** Check the native inverse list and the owning VDC of each LAN numbered 1. */
function verifyCrossConnectLans(int $pcc, array $expected): void
{
    $stored = MetaModel::GetObject('CloudPrivateCrossConnect', $pcc)->Get('lans_list');
    $actual = [];
    while ($lan = $stored->Fetch()) {
        verify((string) $lan->Get('provider_resource_id') === '1', 'Expected the scoped LAN number.');
        $actual[(int) $lan->GetKey()] = (int) $lan->Get('cloud_id');
    }
    ksort($expected);
    ksort($actual);
    verify($actual === $expected, 'The PCC inverse list must show exactly the assigned LANs and their original VDCs.');
}

/** Synchronize two VDCs in one region, including confirmed detaches and incomplete evidence. */
function verifyCrossConnectImport(string $dir, string $vdc, int $org, int $provider): void
{
    $path = "$dir/conf/params.local.xml";
    $config = file_get_contents($path);
    $pages = file_get_contents("$dir/pages.json");
    $id = 'c88e06e4-8c3e-4541-abc2-4f829380a388';
    $item = ['id' => $id, 'type' => 'pcc', 'properties' => ['name' => 'Private fabric',
        'description' => 'Synthetic tenant backbone', 'connectableDatacenters' => [['id' => $vdc], ['id' => SECOND_VDC]]]];
    $pccLookup = 'SELECT CloudPrivateCrossConnect WHERE provider_resource_id = :id';
    $cloudLookup = 'SELECT Cloud WHERE provider_resource_id = :id AND org_id = :org AND provider_id = :provider';
    $lanLookup = "SELECT CloudLan WHERE cloud_id = :cloud AND provider_resource_id = '1'";
    $period = 86400;
    try {
        $xml = simplexml_load_string($config);
        $xml->json_placeholders->full_load_interval = (string) $period;
        enableDatabaseFixtureSources($xml, $dir, ['BRIonosVdcCollector', 'BRIonosPrivateCrossConnectCollector', 'BRIonosLanCollector']);
        $xml->asXML($path);
        setPage($dir, $vdc, 'Private fabric A', false, cidr: null, otherLocation: 'de/txl');
        setCrossConnectLan($dir, $vdc, ['pcc' => null]);
        setCrossConnectLan($dir, SECOND_VDC, ['pcc' => null]);
        $item['properties']['peers'] = [];
        setEndpoint($dir, '/pccs', [$item]);
        runCollector($dir, true);
        $pcc = one($pccLookup, ['id' => $id]);
        $ci = (int) $pcc->GetKey();
        verify($pcc->Get('status') === 'production' && (int) $pcc->Get('org_id') === $org
            && $pcc->Get('name') === 'Private fabric' && str_contains($pcc->Get('description'), 'Synthetic tenant backbone'),
            'Expected the reported PCC with its inventory fields even before any LAN joins.');
        verifyGatewayFieldLocks($pcc, ['provider_resource_id'], true);
        verifyCrossConnectLans($ci, []);
        $replicaLookup = "SELECT SynchroReplica WHERE dest_class = 'CloudPrivateCrossConnect' AND dest_id = :id";
        $replica = one($replicaLookup, ['id' => $ci]);
        $replicaId = (int) $replica->GetKey();
        $source = MetaModel::GetObject('SynchroDataSource', $replica->Get('sync_source_id'));
        verify((int) $source->Get('full_load_periodicity') === $period && $source->Get('delete_policy') === 'update'
            && $source->Get('delete_policy_update') === 'status:obsolete', 'Expected native PCC retirement with the configured interval.');

        $both = [];
        foreach ([$vdc, SECOND_VDC] as $vdcId) {
            $cloud = (int) one($cloudLookup, ['id' => $vdcId, 'org' => $org, 'provider' => $provider])->GetKey();
            $both[(int) one($lanLookup, ['cloud' => $cloud])->GetKey()] = $cloud;
            setCrossConnectLan($dir, $vdcId, ['pcc' => $id]);
            $item['properties']['peers'][] = ['datacenterId' => $vdcId, 'lanId' => 1];
        }
        setEndpoint($dir, '/pccs', [$item]);
        runCollector($dir, true);
        verifyCrossConnectLans($ci, $both);
        runCollector($dir, true);
        verifyCrossConnectLans($ci, $both);

        setCrossConnectLan($dir, $vdc, []);
        unset($item['properties']['peers']);
        setEndpoint($dir, '/pccs', [$item]);
        runCollector($dir, false);
        verifyCrossConnectLans($ci, $both);

        setPage($dir, $vdc, 'Independent VDC update', false, cidr: null, otherLocation: 'de/txl');
        expireFixtureReplica('CloudPrivateCrossConnect', $ci, $period);
        setEndpoint($dir, '/pccs', [], 403);
        runCollector($dir, false);
        verifyCrossConnectLans($ci, $both);
        verify(one($pccLookup, ['id' => $id])->Get('status') === 'production'
            && one($cloudLookup, ['id' => $vdc, 'org' => $org, 'provider' => $provider])->Get('name') === 'Independent VDC update',
            'Incomplete PCC inventory must preserve the expired connection and allow independent VDC updates.');

        $item['properties']['peers'] = [['datacenterId' => SECOND_VDC, 'lanId' => 1]];
        setEndpoint($dir, '/pccs', [$item]);
        setCrossConnectLan($dir, $vdc, ['pcc' => null]);
        setCrossConnectLan($dir, SECOND_VDC, ['pcc' => $id], 403);
        runCollector($dir, false);
        verifyCrossConnectLans($ci, $both);
        setCrossConnectLan($dir, SECOND_VDC, ['pcc' => $id]);
        runCollector($dir, true);
        verifyCrossConnectLans($ci, array_slice($both, 1, 1, true));

        setCrossConnectLan($dir, SECOND_VDC, []);
        $item['properties']['peers'] = [];
        setEndpoint($dir, '/pccs', [$item]);
        runCollector($dir, true);
        verifyCrossConnectLans($ci, []);
        verify(one($pccLookup, ['id' => $id])->Get('status') === 'production', 'An empty PCC stays in production.');

        setEndpoint($dir, '/pccs', []);
        runCollector($dir, true);
        verify(one($pccLookup, ['id' => $id])->Get('status') === 'production', 'A missing PCC keeps its grace period.');
        expireFixtureReplica('CloudPrivateCrossConnect', $ci, $period);
        runCollector($dir, true);
        verify(one($pccLookup, ['id' => $id])->Get('status') === 'obsolete', 'A complete inventory retires an expired PCC.');
        setEndpoint($dir, '/pccs', [$item]);
        runCollector($dir, true);
        $returned = one($pccLookup, ['id' => $id]);
        verify((int) $returned->GetKey() === $ci && $returned->Get('status') === 'production'
            && (int) one($replicaLookup, ['id' => $ci])->GetKey() === $replicaId, 'A returning PCC must reactivate the same CI and replica.');
    } finally {
        file_put_contents($path, $config);
        file_put_contents("$dir/pages.json", $pages);
    }
}
