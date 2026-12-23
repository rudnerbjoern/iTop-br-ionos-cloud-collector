<?php

/**
 * Verify provider evidence, scoped endpoint reconciliation and family-specific withdrawal.
 *
 * @copyright   Copyright (C) 2026 Björn Rudner
 * @license     https://www.gnu.org/licenses/gpl-3.0.en.html
 */

declare(strict_types=1);

namespace BR\IonosCloud\Collector\Tests\Unit\Ipam;

use BR\IonosCloud\Collector\CheckedTargetRead;
use BR\IonosCloud\Collector\LanSubnetLinks;
use BR\IonosCloud\Collector\Tests\Support\RestResponse;
use Closure;
use PHPUnit\Framework\TestCase;
use RuntimeException;

require_once __DIR__.'/../../../../collectors/src/LanSubnetLinks.php';
require_once __DIR__.'/../../support/RestResponse.php';

/**
 * Verify provider evidence, scoped endpoint reconciliation and family-specific withdrawal.
 *
 * @since 0.3.0
 */
final class LanSubnetLinksTest extends TestCase
{
    /** Wrap synthetic responses in the Base REST response shape. */
    private static function Read(Closure $lookup): CheckedTargetRead
    {
        return new CheckedTargetRead(static fn (string $class, string $query): array =>
            RestResponse::Rows($class, $lookup($class, $query)));
    }

    /**
     * Explicit withdrawal and empty complete lists can expire links without reading the parent again.
     *
     * @throws \PHPUnit\Framework\ExpectationFailedException If the result differs from the expected value.
     * @throws \RuntimeException If the fixture is invalid.
     */
    public function testCompleteEmptyAndExplicitWithdrawal(): void
    {
        $links = new LanSubnetLinks(2, 9, self::fail(...), self::read(self::fail(...)));
        self::assertSame([], $links->Rows(4, 72, [], [], self::fail(...), self::fail(...)));
        self::assertSame([], $links->Rows(
            6,
            73,
            ['vdc' => [['id' => '1', 'attributes' => ['ipv6CidrBlock' => null]]]],
            [],
            self::fail(...),
            self::fail(...)
        ));
    }

    /**
     * A null prefix on an unidentified LAN does not constitute a verified empty inventory.
     *
     * @throws \RuntimeException If the fixture is invalid.
     */
    public function testMissingLanIdentityBlocksWithdrawal(): void
    {
        $links = new LanSubnetLinks(2, 9, self::fail(...), self::read(self::fail(...)));
        $this->expectException(RuntimeException::class);
        $links->Rows(
            4,
            72,
            ['vdc' => [['attributes' => ['ipv4CidrBlock' => null]]]],
            [],
            self::fail(...),
            self::fail(...)
        );
    }

    /**
     * The same LAN number in two VDCs and a shared IPv4 CIDR still yield distinct target pairs.
     *
     * @throws \PHPUnit\Framework\ExpectationFailedException If the result differs from the expected value.
     * @throws \RuntimeException If the fixture is invalid.
     */
    public function testIpv4UsesEffectiveBlockAndScopedLanIdentity(): void
    {
        $read = self::read(static function ($class, $query): array {
            if ($class === 'CloudLan') {
                self::assertStringContainsString("org_id = 2 AND provider_resource_id = '1'", $query);
                return [str_contains($query, 'cloud_id = 11') ? 21 : 22 => []];
            }
            self::assertSame('IPv4Subnet', $class);
            self::assertStringContainsString('org_id = 9', $query);
            self::assertStringContainsString("ip = '10.77.0.0' AND mask = '255.255.255.0'", $query);
            return [str_contains($query, 'block_id = 31') ? 41 : 42 => []];
        });
        $links = new LanSubnetLinks(2, 9, static fn ($vdc) => $vdc === 'first' ? 11 : 12, $read);
        $lan = [['id' => '1', 'attributes' => ['ipv4CidrBlock' => '10.77.0.0/24']]];
        $network = ['ip' => '10.77.0.0', 'mask' => '255.255.255.0'];
        $rows = $links->Rows(
            4,
            72,
            ['first' => $lan, 'second' => $lan],
            ['first' => [1 => $network + ['block_id' => 31]], 'second' => [1 => $network + ['block_id' => 32]]],
            self::fail(...),
            self::fail(...)
        );
        self::assertSame(['21/41', '22/42'], array_column($rows, 'primary_key'));
    }

    /**
     * Positive IPv6 links proceed while active own links on unknown LANs are retained without adopting manual ones.
     *
     * @throws \PHPUnit\Framework\Exception If a test assertion cannot be evaluated.
     * @throws \RuntimeException If the fixture is invalid.
     */
    public function testIpv6LookupAndScopedRetention(): void
    {
        $warnings = [];
        $warn = static function ($message) use (&$warnings): void {
            $warnings[] = $message;
        };
        $read = self::read(static function ($class, $query): array {
            if ($class === 'CloudLan') {
                preg_match("/provider_resource_id = '([0-9]+)'/", $query, $id);
                return [(int) ($id[1] ?? self::fail('Missing LAN identity.')) => []];
            }
            if ($class === 'IPv6Subnet') {
                self::assertStringContainsString('s.org_id = 9', $query);
                self::assertStringContainsString('lb.cloud_id = 11', $query);
                self::assertStringContainsString('ls.cloud_id = 11', $query);
                self::assertStringContainsString("s.mask = '64'", $query);
                if (str_contains($query, "s.ip_text = '2001:0db8:0000:0001:0000:0000:0000:0000'")) {
                    return [40 => []];
                }
                return [41 => [], 42 => []];
            }
            if ($class === 'lnkCloudLanToIPSubnet') {
                self::assertStringContainsString('cloudlan_id IN (2,3)', $query);
                return [
                    51 => ['cloudlan_id' => 2, 'ipsubnet_id' => 41],
                    52 => ['cloudlan_id' => 3, 'ipsubnet_id' => 42],
                    53 => ['cloudlan_id' => 3, 'ipsubnet_id' => 43]
                ];
            }
            self::assertSame('SynchroReplica', $class);
            self::assertStringContainsString('sync_source_id = 73', $query);
            self::assertStringContainsString('dest_id IN (51,52,53)', $query);
            self::assertStringContainsString("status IN ('synchronized', 'modified')", $query);
            return [61 => ['dest_id' => 52]];
        });
        $links = new LanSubnetLinks(2, 9, static fn () => 11, $read);
        $rows = $links->Rows(6, 73, ['vdc' => [
            ['id' => '1', 'attributes' => ['ipv6CidrBlock' => '2001:DB8:0:1::/64']],
            ['id' => '2', 'attributes' => ['ipv6CidrBlock' => '2001:DB8:0:2::/64']],
            ['id' => '3', 'attributes' => []],
            ['id' => '4', 'attributes' => ['ipv6CidrBlock' => null]],
        ]], [], $warn, self::fail(...));
        self::assertSame(['1/40', '3/42'], array_column($rows, 'primary_key'));
        self::assertCount(1, $warnings);
        self::assertStringContainsString('2 eligible subnets', $warnings[0]);
    }

    /**
     * Unsupported IPv6 lengths and host bits cannot create a subnet or withdraw a previous link.
     *
     * @throws \PHPUnit\Framework\Exception If a test assertion cannot be evaluated.
     * @throws \RuntimeException If the fixture is invalid.
     */
    public function testInvalidIpv6PrefixesProtectAffectedLinks(): void
    {
        $errors = [];
        $error = static function ($message) use (&$errors): void {
            $errors[] = $message;
        };
        $read = self::read(static function ($class): array {
            self::assertContains($class, ['CloudLan', 'lnkCloudLanToIPSubnet']);
            return $class === 'CloudLan' ? [21 => []] : [];
        });
        $links = new LanSubnetLinks(2, 9, static fn () => 11, $read);
        foreach (['2001:db8::1/64', '2001:db8::/80', false] as $prefix) {
            self::assertSame([], $links->Rows(
                6,
                73,
                ['vdc' => [['id' => '1', 'attributes' => ['ipv6CidrBlock' => $prefix]]]],
                [],
                self::fail(...),
                $error
            ));
        }
        self::assertCount(3, $errors);
    }
}
