<?php

/**
 * Prepare TeemIP blocks and subnets shared by IP address placement scenarios.
 *
 * @copyright   Copyright (C) 2026 Björn Rudner
 * @license     https://www.gnu.org/licenses/gpl-3.0.en.html
 */

declare(strict_types=1);

namespace BR\IonosCloud\Collector\Tests;

use MetaModel;

/** Create an operator-owned IPv4 block with optional hierarchy. */
function createFixtureBlock(int $org, string $start, string $end, string $name, int $parent = 0): int
{
    return createFixtureObject('IPv4Block', ['org_id' => $org, 'name' => $name, 'parent_id' => $parent,
        'firstip' => $start, 'lastip' => $end]);
}

/** Create an operator-owned IPv4 subnet without reserved host addresses. */
function createFixtureSubnet(int $org, int $block, string $address, string $mask, string $name): int
{
    return createFixtureObject('IPv4Subnet', ['org_id' => $org, 'block_id' => $block, 'ip' => $address,
        'name' => $name, 'mask' => $mask, 'reserve_subnet_ips' => 'reserve_no']);
}

/** Remove a Cloud-to-IP-object link before testing changed placement. */
function removeFixtureIpLink(int $id): void
{
    MetaModel::GetObject('lnkCloudToIPObject', $id)->DBDelete();
}
