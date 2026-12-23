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

/**
 * Publish one private LAN under its own VDC with the requested provider membership evidence.
 *
 * @param array<array-key,mixed> $aMembership
 * @throws \JsonException If JSON processing fails.
 * @throws \RuntimeException If a fixture check fails.
 */
function SetCrossConnectLan(string $sDir, string $sVdc, array $aMembership, int $iStatus = 200): void
{
    SetEndpoint($sDir, "/datacenters/$sVdc/lans", [['id' => '1', 'type' => 'lan',
        'properties' => ['name' => 'Private LAN', 'public' => false] + $aMembership]], $iStatus);
}

/**
 * Check the native inverse list and the owning VDC of each LAN numbered 1.
 *
 * @param array<array-key,mixed> $aExpected
 * @throws \RuntimeException If a fixture check fails.
 */
function VerifyCrossConnectLans(int $iPcc, array $aExpected): void
{
    $stored = MetaModel::GetObject('CloudPrivateCrossConnect', $iPcc)->Get('lans_list');
    $actual = [];
    while ($lan = $stored->Fetch()) {
        Verify((string) $lan->Get('provider_resource_id') === '1', 'Expected the scoped LAN number.');
        $actual[(int) $lan->GetKey()] = (int) $lan->Get('cloud_id');
    }
    ksort($aExpected);
    ksort($actual);
    Verify($actual === $aExpected, 'The PCC inverse list must show exactly the assigned LANs and their original VDCs.');
}

/**
 * Synchronize two VDCs in one region, including confirmed detaches and incomplete evidence.
 *
 * @throws \JsonException If JSON processing fails.
 * @throws \OQLException If iTop cannot parse the fixture query.
 * @throws \RuntimeException If a fixture check fails.
 */
function VerifyCrossConnectImport(string $sDir, string $sVdc, int $iOrg, int $iProvider): void
{
    $path = "$sDir/conf/params.local.xml";
    $config = file_get_contents($path);
    $pages = file_get_contents("$sDir/pages.json");
    $id = 'c88e06e4-8c3e-4541-abc2-4f829380a388';
    $item = [
        'id' => $id,
        'type' => 'pcc',
        'properties' => [
            'name' => 'Private fabric',
            'description' => 'Synthetic tenant backbone',
            'connectableDatacenters' => [['id' => $sVdc], ['id' => SECOND_VDC]]
        ]
    ];
    $pccLookup = 'SELECT CloudPrivateCrossConnect WHERE provider_resource_id = :id';
    $cloudLookup = 'SELECT Cloud WHERE provider_resource_id = :id AND org_id = :org AND provider_id = :provider';
    $lanLookup = "SELECT CloudLan WHERE cloud_id = :cloud AND provider_resource_id = '1'";
    $period = 86400;
    try {
        $xml = FixtureXml($config);
        $xml->json_placeholders->full_load_interval = (string) $period;
        EnableFixtureSources(
            $xml,
            $sDir,
            ['BRIonosVdcCollector', 'BRIonosPrivateCrossConnectCollector', 'BRIonosLanCollector']
        );
        $xml->asXML($path);
        SetPage($sDir, $sVdc, 'Private fabric A', false, cidr: null, sOtherLocation: 'de/txl');
        SetCrossConnectLan($sDir, $sVdc, ['pcc' => null]);
        SetCrossConnectLan($sDir, SECOND_VDC, ['pcc' => null]);
        $item['properties']['peers'] = [];
        SetEndpoint($sDir, '/pccs', [$item]);
        RunCollector($sDir, true);
        $pcc = One($pccLookup, ['id' => $id]);
        $ci = (int) $pcc->GetKey();
        Verify(
            $pcc->Get('status') === 'production' && (int) $pcc->Get('org_id') === $iOrg
            && $pcc->Get('name') === 'Private fabric' && str_contains(
                $pcc->Get('description'),
                'Synthetic tenant backbone'
            ),
            'Expected the reported PCC with its inventory fields even before any LAN joins.'
        );
        VerifyFixtureFieldLocks($pcc, ['provider_resource_id'], true);
        VerifyCrossConnectLans($ci, []);
        $replicaLookup = "SELECT SynchroReplica WHERE dest_class = 'CloudPrivateCrossConnect' AND dest_id = :id";
        $replica = One($replicaLookup, ['id' => $ci]);
        $replicaId = (int) $replica->GetKey();
        $source = MetaModel::GetObject('SynchroDataSource', $replica->Get('sync_source_id'));
        Verify(
            (int) $source->Get('full_load_periodicity') === $period && $source->Get('delete_policy') === 'update'
                && $source->Get('delete_policy_update') === 'status:obsolete',
            'Expected native PCC retirement with the configured interval.'
        );

        $both = [];
        foreach ([$sVdc, SECOND_VDC] as $vdcId) {
            $cloud = (int) One($cloudLookup, ['id' => $vdcId, 'org' => $iOrg, 'provider' => $iProvider])->GetKey();
            $both[(int) One($lanLookup, ['cloud' => $cloud])->GetKey()] = $cloud;
            SetCrossConnectLan($sDir, $vdcId, ['pcc' => $id]);
            $item['properties']['peers'][] = ['datacenterId' => $vdcId, 'lanId' => 1];
        }
        SetEndpoint($sDir, '/pccs', [$item]);
        RunCollector($sDir, true);
        VerifyCrossConnectLans($ci, $both);
        RunCollector($sDir, true);
        VerifyCrossConnectLans($ci, $both);

        SetCrossConnectLan($sDir, $sVdc, []);
        unset($item['properties']['peers']);
        SetEndpoint($sDir, '/pccs', [$item]);
        RunCollector($sDir, false);
        VerifyCrossConnectLans($ci, $both);

        SetPage($sDir, $sVdc, 'Independent VDC update', false, cidr: null, sOtherLocation: 'de/txl');
        ExpireFixtureReplica('CloudPrivateCrossConnect', $ci, $period);
        SetEndpoint($sDir, '/pccs', [], 403);
        RunCollector($sDir, false);
        VerifyCrossConnectLans($ci, $both);
        Verify(
            One($pccLookup, ['id' => $id])->Get('status') === 'production'
            && One(
                $cloudLookup,
                ['id' => $sVdc, 'org' => $iOrg, 'provider' => $iProvider]
            )->Get('name') === 'Independent VDC update',
            'Incomplete PCC inventory must preserve the expired connection and allow independent VDC updates.'
        );

        $item['properties']['peers'] = [['datacenterId' => SECOND_VDC, 'lanId' => 1]];
        SetEndpoint($sDir, '/pccs', [$item]);
        SetCrossConnectLan($sDir, $sVdc, ['pcc' => null]);
        SetCrossConnectLan($sDir, SECOND_VDC, ['pcc' => $id], 403);
        RunCollector($sDir, false);
        VerifyCrossConnectLans($ci, $both);
        SetCrossConnectLan($sDir, SECOND_VDC, ['pcc' => $id]);
        RunCollector($sDir, true);
        VerifyCrossConnectLans($ci, array_slice($both, 1, 1, true));

        SetCrossConnectLan($sDir, SECOND_VDC, []);
        $item['properties']['peers'] = [];
        SetEndpoint($sDir, '/pccs', [$item]);
        RunCollector($sDir, true);
        VerifyCrossConnectLans($ci, []);
        Verify(One($pccLookup, ['id' => $id])->Get('status') === 'production', 'An empty PCC stays in production.');

        SetEndpoint($sDir, '/pccs', []);
        RunCollector($sDir, true);
        Verify(One($pccLookup, ['id' => $id])->Get('status') === 'production', 'A missing PCC keeps its grace period.');
        ExpireFixtureReplica('CloudPrivateCrossConnect', $ci, $period);
        RunCollector($sDir, true);
        Verify(
            One($pccLookup, ['id' => $id])->Get('status') === 'obsolete',
            'A complete inventory retires an expired PCC.'
        );
        SetEndpoint($sDir, '/pccs', [$item]);
        RunCollector($sDir, true);
        $returned = One($pccLookup, ['id' => $id]);
        Verify(
            (int) $returned->GetKey() === $ci && $returned->Get('status') === 'production'
                && (int) One($replicaLookup, ['id' => $ci])->GetKey() === $replicaId,
            'A returning PCC must reactivate the same CI and replica.'
        );
    } finally {
        file_put_contents($path, $config);
        file_put_contents("$sDir/pages.json", $pages);
    }
}
