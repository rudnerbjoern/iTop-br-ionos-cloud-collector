<?php

/**
 * Check public and Cloud-specific reference selection used by the native IP sources.
 *
 * @copyright   Copyright (C) 2026 Björn Rudner
 * @license     https://www.gnu.org/licenses/gpl-3.0.en.html
 */

declare(strict_types=1);

namespace BR\IonosCloud\Collector\Tests\Unit\Ipam;

use BR\IonosCloud\Collector\TeemIpHostQueries;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

require_once __DIR__.'/../../../../collectors/src/TeemIpHostQueries.php';

/**
 * Check public and Cloud-specific reference selection used by the native IP sources.
 *
 * @since 0.3.0
 */
final class TeemIpHostQueriesTest extends TestCase
{
    /**
     * Public IPv6 matches the expanded TeemIP value within the customer organization.
     *
     * @throws \PHPUnit\Framework\ExpectationFailedException If the result differs from the expected value.
     * @throws \RuntimeException If the fixture is invalid.
     */
    public function testPublicIpv6MatchesTheExactAddressInItsOrganization(): void
    {
        [$host, $subnet] = TeemIpHostQueries::ForHost(4, 0, '2001:db8::7', false, true);
        self::assertStringContainsString("a.ip_text = '2001:0db8:0000:0000:0000:0000:0000:0007'", $host);
        self::assertStringContainsString('a.org_id = 4', $host);
        self::assertStringNotContainsString('lnkCloudToIPObject', $host);
        self::assertStringContainsString('s.lastip_text', $subnet);
        self::assertStringContainsString('s.org_id NOT IN', $subnet);
    }

    /**
     * Private IPv4 accepts an orphan or a host in this Cloud and scopes subnets by organization.
     *
     * @throws \PHPUnit\Framework\ExpectationFailedException If the result differs from the expected value.
     * @throws \RuntimeException If the fixture is invalid.
     */
    public function testPrivateIpv4PlacementUsesCloudSubnetAndOrganizationWideIdentity(): void
    {
        [$host, $subnet] = TeemIpHostQueries::ForHost(4, 12, '192.0.2.7', true, true);
        self::assertStringContainsString('a.subnet_id = 0 OR', $host);
        self::assertSame(2, substr_count($host, 'cloud_id = 12'));
        self::assertSame(2, substr_count($subnet, 'cloud_id = 12'));
        self::assertStringContainsString("ON a.org_id = owner.id WHERE a.org_id = 4 AND a.ip = '192.0.2.7'", $subnet);
        self::assertStringContainsString('INET_ATON(s.broadcastip)', $subnet);
        self::assertStringContainsString('s.org_id NOT IN', $subnet);
        preg_match_all('/\bAS (\w+)/', $subnet, $aliases);
        self::assertSame($aliases[1], array_values(array_unique($aliases[1])));
    }

    /** @return list<array{int,int,string,bool}> Inputs that cannot identify a scoped host. */
    public static function InvalidHosts(): array
    {
        return [[0, 0, '192.0.2.7', false], [4, 0, '192.0.2.7', true],
            [4, 12, '192.0.2.7/24', true], [4, 12, 'invalid', true]];
    }

    /**
     * Invalid inputs must fail before any native lookup can run.
     *
     * @throws \RuntimeException If the fixture is invalid.
     */
    #[DataProvider('invalidHosts')]
    public function testInvalidHostIsRejected(int $iOrg, int $iCloud, string $sIp, bool $bPrivate): void
    {
        $this->expectException(RuntimeException::class);
        TeemIpHostQueries::ForHost($iOrg, $iCloud, $sIp, $bPrivate);
    }
}
