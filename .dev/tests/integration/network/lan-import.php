<?php

/**
 * Exercise native LAN retirement, retained relationships and reactivation.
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
 * Exercise the native lifecycle of the last reported LAN in its VDC.
 *
 * @throws \OQLException If iTop cannot parse the fixture query.
 * @throws \JsonException If JSON processing fails.
 * @throws \RuntimeException If a fixture check fails.
 */
function VerifyLanLifecycle(string $sDirectory, string $sUuid, int $iCloud, int $iOrg, int $iLan, int $iOtherLan): void
{
    $lookup = "SELECT SynchroReplica WHERE dest_class = 'CloudLan' AND dest_id = :id";
    $replica = One($lookup, ['id' => $iLan]);
    $replicaId = (int) $replica->GetKey();
    $source = MetaModel::GetObject('SynchroDataSource', $replica->Get('sync_source_id'));
    $period = (int) $source->Get('full_load_periodicity');
    Verify(
        $period === 604800 && $source->Get('delete_policy') === 'update'
            && $source->Get('delete_policy_update') === 'status:obsolete',
        'Expected native LAN retirement after the configured grace period.'
    );
    $manual = CreateFixtureObject('CloudLan', ['name' => 'Manual LAN', 'org_id' => $iOrg, 'cloud_id' => $iCloud,
        'provider_resource_id' => '900']);
    $verifyManual = static function () use ($lookup, $manual): void {
        $replicas = new DBObjectSet(DBObjectSearch::FromOQL($lookup), [], ['id' => $manual]);
        Verify(
            MetaModel::GetObject('CloudLan', $manual)->Get('status') === 'implementation' && $replicas->Count() === 0,
            'The manual LAN must keep its default implementation status without a synchronization replica.'
        );
    };
    $verifyManual();
    RunCollector($sDirectory, true);
    $verifyManual();
    $reasons = [];
    Verify(
        (MetaModel::GetObject('CloudLan', $iLan)->GetSynchroReplicaFlags('status', $reasons) & OPT_ATT_SLAVE) !== 0
        && (MetaModel::GetObject('CloudLan', $manual)->GetAttributeFlags('status')
            & (OPT_ATT_SLAVE | OPT_ATT_READONLY)) === 0,
        'Only the synchronized LAN must have a locked status.'
    );
    $gateway = CreateFixtureObject(
        'CloudNatGateway',
        ['name' => 'LAN lifecycle gateway', 'org_id' => $iOrg, 'cloud_id' => $iCloud,
            'provider_resource_id' => '578aeeec-aa54-424a-b70b-b71337b4acae']
    );
    $link = CreateFixtureObject('CloudNatGatewayLan', ['nat_gateway_id' => $gateway, 'cloud_lan_id' => $iLan]);

    SetEndpoint($sDirectory, "/datacenters/$sUuid/lans", []);
    RunCollector($sDirectory, true);
    Verify(
        MetaModel::GetObject('CloudLan', $iLan)->Get('status') === 'production',
        'A recently seen LAN must stay in production.'
    );
    ExpireFixtureReplica('CloudLan', $iLan, $period);

    SetLan($sDirectory, SECOND_VDC, null, true, 403);
    RunCollector($sDirectory, false);
    Verify(
        MetaModel::GetObject('CloudLan', $iLan)->Get('status') === 'production'
        && One($lookup, ['id' => $iLan])->Get('status') === 'synchronized',
        'An incomplete LAN listing must preserve an expired replica and its CI.'
    );

    SetEndpoint($sDirectory, '/datacenters/'.SECOND_VDC.'/lans', []);
    RunCollector($sDirectory, true);
    $retired = MetaModel::GetObject('CloudLan', $iLan);
    $attachment = MetaModel::GetObject('CloudNatGatewayLan', $link);
    Verify(
        $retired->Get('status') === 'obsolete' && (int) $retired->Get('cloud_id') === $iCloud
        && (string) $retired->Get('provider_resource_id') === '1' && One(
            $lookup,
            ['id' => $iLan]
        )->Get('status') === 'obsolete'
        && (int) $attachment->Get('cloud_lan_id') === $iLan && (int) $attachment->Get('nat_gateway_id') === $gateway,
        'A complete empty snapshot must retire the expired LAN on its original CI and preserve the NAT attachment.'
    );
    Verify(
        MetaModel::GetObject('CloudLan', $iOtherLan)->Get('status') === 'production',
        'A recently seen LAN must keep its status.'
    );
    $verifyManual();

    SetLan($sDirectory, $sUuid, 'Renamed LAN', true);
    SetLan($sDirectory, SECOND_VDC, null, true);
    RunCollector($sDirectory, true);
    $returned = One("SELECT CloudLan WHERE cloud_id = :cloud AND provider_resource_id = '1'", ['cloud' => $iCloud]);
    $replica = One($lookup, ['id' => $iLan]);
    $attachment = MetaModel::GetObject('CloudNatGatewayLan', $link);
    Verify(
        (int) $returned->GetKey() === $iLan && $returned->Get('status') === 'production'
        && (int) $replica->GetKey() === $replicaId && $replica->Get('status') === 'synchronized'
        && (int) $attachment->Get('cloud_lan_id') === $iLan && (int) $attachment->Get('nat_gateway_id') === $gateway,
        'The unchanged provider row must reactivate the original LAN with its original replica and NAT relationship.'
    );
    $verifyManual();
}
