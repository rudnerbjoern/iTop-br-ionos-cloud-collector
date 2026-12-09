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

/** Exercise the native lifecycle of the last reported LAN in its VDC. */
function verifyLanLifecycle(string $directory, string $uuid, int $cloud, int $org, int $lan, int $otherLan): void
{
    $lookup = "SELECT SynchroReplica WHERE dest_class = 'CloudLan' AND dest_id = :id";
    $replica = one($lookup, ['id' => $lan]);
    $replicaId = (int) $replica->GetKey();
    $source = MetaModel::GetObject('SynchroDataSource', $replica->Get('sync_source_id'));
    $period = (int) $source->Get('full_load_periodicity');
    verify($period === 604800 && $source->Get('delete_policy') === 'update'
        && $source->Get('delete_policy_update') === 'status:obsolete', 'Expected native LAN retirement after the configured grace period.');
    $manual = createFixtureObject('CloudLan', ['name' => 'Manual LAN', 'org_id' => $org, 'cloud_id' => $cloud,
        'provider_resource_id' => '900']);
    $verifyManual = static function () use ($lookup, $manual): void {
        $replicas = new DBObjectSet(DBObjectSearch::FromOQL($lookup), [], ['id' => $manual]);
        verify(MetaModel::GetObject('CloudLan', $manual)->Get('status') === 'implementation' && $replicas->Count() === 0,
            'The manual LAN must keep its default implementation status without a synchronization replica.');
    };
    $verifyManual();
    runCollector($directory, true);
    $verifyManual();
    $reasons = [];
    verify((MetaModel::GetObject('CloudLan', $lan)->GetSynchroReplicaFlags('status', $reasons) & OPT_ATT_SLAVE) !== 0
        && (MetaModel::GetObject('CloudLan', $manual)->GetAttributeFlags('status') & (OPT_ATT_SLAVE | OPT_ATT_READONLY)) === 0,
        'Only the synchronized LAN must have a locked status.');
    $gateway = createFixtureObject('CloudNatGateway', ['name' => 'LAN lifecycle gateway', 'org_id' => $org, 'cloud_id' => $cloud,
        'provider_resource_id' => '578aeeec-aa54-424a-b70b-b71337b4acae']);
    $link = createFixtureObject('CloudNatGatewayLan', ['nat_gateway_id' => $gateway, 'cloud_lan_id' => $lan]);

    setEndpoint($directory, "/datacenters/$uuid/lans", []);
    runCollector($directory, true);
    verify(MetaModel::GetObject('CloudLan', $lan)->Get('status') === 'production', 'A recently seen LAN must stay in production.');
    expireFixtureReplica('CloudLan', $lan, $period);

    setLan($directory, SECOND_VDC, null, true, 403);
    runCollector($directory, false);
    verify(MetaModel::GetObject('CloudLan', $lan)->Get('status') === 'production'
        && one($lookup, ['id' => $lan])->Get('status') === 'synchronized',
        'An incomplete LAN listing must preserve an expired replica and its CI.');

    setEndpoint($directory, '/datacenters/'.SECOND_VDC.'/lans', []);
    runCollector($directory, true);
    $retired = MetaModel::GetObject('CloudLan', $lan);
    $attachment = MetaModel::GetObject('CloudNatGatewayLan', $link);
    verify($retired->Get('status') === 'obsolete' && (int) $retired->Get('cloud_id') === $cloud
        && (string) $retired->Get('provider_resource_id') === '1' && one($lookup, ['id' => $lan])->Get('status') === 'obsolete'
        && (int) $attachment->Get('cloud_lan_id') === $lan && (int) $attachment->Get('nat_gateway_id') === $gateway,
        'A complete empty snapshot must retire the expired LAN on its original CI and preserve the NAT attachment.');
    verify(MetaModel::GetObject('CloudLan', $otherLan)->Get('status') === 'production', 'A recently seen LAN must keep its status.');
    $verifyManual();

    setLan($directory, $uuid, 'Renamed LAN', true);
    setLan($directory, SECOND_VDC, null, true);
    runCollector($directory, true);
    $returned = one("SELECT CloudLan WHERE cloud_id = :cloud AND provider_resource_id = '1'", ['cloud' => $cloud]);
    $replica = one($lookup, ['id' => $lan]);
    $attachment = MetaModel::GetObject('CloudNatGatewayLan', $link);
    verify((int) $returned->GetKey() === $lan && $returned->Get('status') === 'production'
        && (int) $replica->GetKey() === $replicaId && $replica->Get('status') === 'synchronized'
        && (int) $attachment->Get('cloud_lan_id') === $lan && (int) $attachment->Get('nat_gateway_id') === $gateway,
        'The unchanged provider row must reactivate the original LAN with its original replica and NAT relationship.');
    $verifyManual();
}
