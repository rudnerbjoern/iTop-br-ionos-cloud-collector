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
function CreateFixtureBlock(int $iOrg, string $sStart, string $sEnd, string $sName, int $iParent = 0): int
{
    return CreateFixtureObject('IPv4Block', ['org_id' => $iOrg, 'name' => $sName, 'parent_id' => $iParent,
        'firstip' => $sStart, 'lastip' => $sEnd]);
}

/** Create an operator-owned IPv4 subnet without reserved host addresses. */
function CreateFixtureSubnet(int $iOrg, int $iBlock, string $sAddress, string $sMask, string $sName): int
{
    return CreateFixtureObject('IPv4Subnet', ['org_id' => $iOrg, 'block_id' => $iBlock, 'ip' => $sAddress,
        'name' => $sName, 'mask' => $sMask, 'reserve_subnet_ips' => 'reserve_no']);
}

/** Remove a Cloud-to-IP-object link before testing changed placement. */
function RemoveFixtureIpLink(int $iId): void
{
    MetaModel::GetObject('lnkCloudToIPObject', $iId)->DBDelete();
}
