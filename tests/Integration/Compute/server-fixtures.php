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

/** Return one synthetic server in IONOS response format. */
function vmServer(string $id, string $name, array $metrics = []): array
{
    return ['id' => $id, 'type' => 'server', 'entities' => ['securitygroups' => ['items' => []]],
        'properties' => ['name' => $name, 'type' => 'ENTERPRISE'] + $metrics];
}

/** Return a NIC in the Compute API response format. */
function nicObservation(string $id, array $properties): array
{
    return ['id' => $id, 'type' => 'nic', 'entities' => ['securitygroups' => ['items' => []]], 'properties' => $properties];
}

/** Find the interface by its provider UUID. */
function nicObject(string $uuid): \DBObject
{
    return one('SELECT LogicalInterface WHERE provider_resource_id = :id', ['id' => $uuid]);
}

/** Return canonical addresses and the native link and host IDs exposed by TeemIP's ip_list. */
function nicAddresses(int $interface): array
{
    $links = MetaModel::GetObject('LogicalInterface', $interface)->Get('ip_list');
    $rows = [];
    while ($link = $links->Fetch()) {
        $host = (int) $link->Get('ipaddress_id');
        $ip = (string) MetaModel::GetObject('IPAddress', $host)->Get('ip');
        $canonical = inet_ntop(inet_pton($ip));
        verify(!isset($rows[$canonical]), "Duplicate interface assignment for $ip.");
        $rows[$canonical] = ['id' => (int) $link->GetKey(), 'host' => $host];
    }
    ksort($rows);
    return $rows;
}

/** Find the VM by its native host relationship and provider server ID. */
function vmByIdentity(int $host, string $server)
{
    return one('SELECT VirtualMachine WHERE virtualhost_id = :host AND provider_resource_id = :server', [
        'host' => $host, 'server' => $server,
    ]);
}
