<?php

/**
 * Build synthetic Compute observations and resolve their native interface records.
 *
 * @copyright   Copyright (C) 2026 Björn Rudner
 * @license     https://www.gnu.org/licenses/gpl-3.0.en.html
 */

declare(strict_types=1);

namespace BR\IonosCloud\Collector\Tests;

use MetaModel;

const VM_A = '7ccabd99-9263-4412-934b-3609bf9957e1';

const NIC_SERVER = 'a4d73e74-78ab-4c57-b420-fa8127e61001';
const NIC_A = '94743218-1b98-43ef-93ec-2b4576b39001';
const NIC_B = '94743218-1b98-43ef-93ec-2b4576b39002';

/**
 * Return one synthetic server in IONOS response format.
 *
 * @param array<string,mixed> $aMetrics
 * @return array<string,mixed>
 */
function VmServer(string $sId, string $sName, array $aMetrics = []): array
{
    return ['id' => $sId, 'type' => 'server', 'entities' => ['securitygroups' => ['items' => []]],
        'properties' => ['name' => $sName, 'type' => 'ENTERPRISE'] + $aMetrics];
}

/**
 * Return a NIC in the Compute API response format.
 *
 * @param array<string,mixed> $aProperties
 * @return array<string,mixed>
 */
function NicObservation(string $sId, array $aProperties): array
{
    return [
        'id' => $sId,
        'type' => 'nic',
        'entities' => ['securitygroups' => ['items' => []]],
        'properties' => $aProperties
    ];
}

/**
 * Find the interface by its provider UUID.
 *
 * @throws \OQLException If iTop cannot parse the fixture query.
 * @throws \RuntimeException If a fixture check fails.
 */
function NicObject(string $sUuid): \DBObject
{
    return One('SELECT LogicalInterface WHERE provider_resource_id = :id', ['id' => $sUuid]);
}

/**
 * Return canonical addresses and the native link and host IDs exposed by TeemIP's ip_list.
 *
 * @return array<array-key,mixed>
 * @throws \RuntimeException If a fixture check fails.
 */
function NicAddresses(int $iInterface): array
{
    $links = MetaModel::GetObject('LogicalInterface', $iInterface)->Get('ip_list');
    $rows = [];
    while ($link = $links->Fetch()) {
        $host = (int) $link->Get('ipaddress_id');
        $ip = (string) MetaModel::GetObject('IPAddress', $host)->Get('ip');
        $canonical = inet_ntop((inet_pton($ip) ?: throw new \RuntimeException('Invalid IP.')));
        Verify(!isset($rows[$canonical]), "Duplicate interface assignment for $ip.");
        $rows[$canonical] = ['id' => (int) $link->GetKey(), 'host' => $host];
    }
    ksort($rows);
    return $rows;
}

/**
 * Find the VM by its native host relationship and provider server ID.
 *
 * @throws \OQLException If iTop cannot parse the fixture query.
 * @throws \RuntimeException If a fixture check fails.
 */
function VmByIdentity(int $iHost, string $sServer): \DBObject
{
    return One('SELECT VirtualMachine WHERE virtualhost_id = :host AND provider_resource_id = :server', [
        'host' => $iHost, 'server' => $sServer,
    ]);
}
