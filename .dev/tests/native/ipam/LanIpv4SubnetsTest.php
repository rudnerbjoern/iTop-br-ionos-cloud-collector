<?php

/**
 * Verify operator-owned blocks, native subnet identity and isolation of missing placements.
 *
 * @copyright   Copyright (C) 2026 Björn Rudner
 * @license     https://www.gnu.org/licenses/gpl-3.0.en.html
 */

declare(strict_types=1);

namespace BR\IonosCloud\Collector\Tests\Unit\Ipam;

use BR\IonosCloud\Collector\CheckedTargetRead;
use BR\IonosCloud\Collector\Inventory;
use BR\IonosCloud\Collector\LanIpv4Subnets;
use BR\IonosCloud\Collector\Tests\Support\RestResponse;
use BR\IonosCloud\Collector\VdcChildScopes;
use PHPUnit\Framework\TestCase;

require_once __DIR__.'/../../../../collectors/src/Inventory.php';
require_once __DIR__.'/../../../../collectors/src/LanIpv4Subnets.php';
require_once __DIR__.'/../../support/RestResponse.php';

/**
 * Verify operator-owned blocks, native subnet identity and isolation of missing placements.
 *
 * @since 0.3.0
 */
final class LanIpv4SubnetsTest extends TestCase
{
    private const VDC = 'aaaaaaaa-aaaa-4aaa-aaaa-aaaaaaaaaaaa';
    private const PCC = 'eeeeeeee-eeee-4eee-beee-eeeeeeeeeeee';
    private const LAN = '/datacenters/{datacenterId}/lans';

    /**
     * Exercise collection of the actual provider property, including missing and malformed observations.
     *
     * @throws \BR\IonosCloud\Collector\InventoryError If inventory retrieval fails.
     * @throws \PHPUnit\Framework\Exception If a test assertion cannot be evaluated.
     * @throws \RuntimeException If the fixture is invalid.
     */
    public function testLanProjectionUsesOnlyTheReportedProperty(): void
    {
        $items = [
            [
                'id' => '1',
                'properties' => [
                    'name' => 'Application LAN',
                    'ipv4CidrBlock' => '10.77.0.0/23',
                    'ipv6CidrBlock' => '2001:db8:0:1::/64'
                ]
            ],
            ['id' => '2', 'properties' => ['ipv4CidrBlock' => null, 'ipv6CidrBlock' => null]],
            [
                'id' => '3',
                'ipv4CidrBlock' => '10.77.3.0/24',
                'ipv6CidrBlock' => '2001:db8:0:3::/64',
                'properties' => []
            ],
            ['id' => '4', 'properties' => ['ipv4CidrBlock' => ['unexpected' => '10.77.4.0/24'], 'ipv6CidrBlock' => []]],
        ];
        $get = static fn (string $base, string $path): array => ['items' => $path === '/datacenters'
            ? [['id' => self::VDC]] : $items];
        $inventory = (new Inventory($get))->Collect(['compute' => ['bases' => ['https://example.invalid'],
            'resources' => ['/datacenters' => ['offset' => false], self::LAN => ['offset' => false]]]]);
        $lans = VdcChildScopes::Items($inventory, [['provider_resource_id' => self::VDC]], 'lans')[self::VDC];
        self::assertSame('2001:db8:0:1::/64', $lans[0]['attributes']['ipv6CidrBlock']);
        self::assertArrayHasKey('ipv6CidrBlock', $lans[1]['attributes']);
        self::assertNull($lans[1]['attributes']['ipv6CidrBlock']);
        self::assertArrayNotHasKey('ipv6CidrBlock', $lans[2]['attributes']);
        self::assertFalse($lans[3]['attributes']['ipv6CidrBlock']);
        $lanRows = [['primary_key' => self::VDC.'/1', 'cross_connect_id' => self::PCC]];
        self::assertSame([self::VDC => [
            ['lan' => '1', 'name' => 'Application LAN', 'prefix' => '10.77.0.0/23', 'pcc' => self::PCC],
            ['lan' => '4', 'name' => '', 'prefix' => false, 'pcc' => null],
        ]], LanIpv4Subnets::Observations($inventory, [['provider_resource_id' => self::VDC]], $lanRows));
    }

    /**
     * Reconcile an identical subnet reported on two LANs exactly once using its dotted mask.
     *
     * @throws \PHPUnit\Framework\Exception If a test assertion cannot be evaluated.
     */
    public function testSharedSubnetDeduplicatesOnBlockNetworkAndMask(): void
    {
        $calls = [];
        $read = new CheckedTargetRead(static function ($class, $oql, $fields) use (&$calls): array {
            self::assertSame('IPv4Block', $class);
            $calls[] = $oql;
            if ($fields === 'id') {
                self::assertStringContainsString('l.cloud_id = 42 AND b.org_id = 7', $oql);
                return RestResponse::Rows('IPv4Block', [17 => [], 18 => [], 19 => []]);
            }
            self::assertStringContainsString("INET_ATON('10.77.0.0')", $oql);
            self::assertStringContainsString("INET_ATON('10.77.1.255')", $oql);
            return RestResponse::Rows('IPv4Block', [
                17 => ['firstip' => '10.77.0.0', 'lastip' => '10.77.15.255'],
                18 => ['firstip' => '10.77.0.0', 'lastip' => '10.77.1.255'],
            ]);
        });
        $placements = [];
        $other = 'bbbbbbbb-bbbb-4bbb-bbbb-bbbbbbbbbbbb';
        $observations = [
            $other => [['lan' => '1', 'name' => 'Other VDC', 'pcc' => self::PCC, 'prefix' => '10.77.0.0/23']],
            self::VDC => [
                ['lan' => '10', 'name' => 'Higher LAN number', 'pcc' => self::PCC, 'prefix' => '10.77.0.0/23'],
                ['lan' => '2', 'name' => '   ', 'pcc' => self::PCC, 'prefix' => '10.77.0.0/23'],
            ],
        ];
        $rows = LanIpv4Subnets::Rows(
            $observations,
            7,
            static fn () => 42,
            $read,
            self::fail(...),
            self::fail(...),
            static function ($uuid, $lan, $row) use (&$placements): void {
                $placements[$uuid][$lan] = $row['block_id'];
            }
        );
        self::assertSame([self::VDC => [2 => 18, 10 => 18], $other => [1 => 18]], $placements);
        self::assertSame([['primary_key' => '18/10.77.0.0/255.255.254.0', 'org_id' => 7, 'block_id' => 18,
            'ip' => '10.77.0.0', 'mask' => '255.255.254.0', 'name' => 'LAN 2 - 10.77.0.0/23']], $rows);
        self::assertCount(3, $calls);
        $observations[self::VDC] = array_reverse($observations[self::VDC]);
        self::assertSame($rows, LanIpv4Subnets::Rows(
            array_reverse($observations, true),
            7,
            static fn () => 42,
            $read,
            self::fail(...),
            self::fail(...)
        ));
    }

    /**
     * Reject the entire colliding group, including two agreeing members, while processing independent prefixes.
     *
     * @throws \PHPUnit\Framework\Exception If a test assertion cannot be evaluated.
     */
    public function testConflictingLanMembershipsNeverPublishPartialPlacements(): void
    {
        $other = 'bbbbbbbb-bbbb-4bbb-bbbb-bbbbbbbbbbbb';
        $read = new CheckedTargetRead(static fn ($class, $oql, $fields): array => RestResponse::Rows(
            'IPv4Block',
            $fields === 'id' ? [18 => []] : [18 => ['firstip' => '10.77.0.0', 'lastip' => '10.77.15.255']]
        ));
        foreach (
            [
            [self::PCC, 'dddddddd-dddd-4ddd-bddd-dddddddddddd'],
            [self::PCC, ''], [self::PCC, null], ['', ''], [null, null],
            ] as [$firstPcc, $otherPcc]
        ) {
            $observations = [
                self::VDC => [
                    ['lan' => '1', 'prefix' => '10.77.0.0/24', 'pcc' => $firstPcc],
                    ['lan' => '2', 'prefix' => '10.77.0.0/24', 'pcc' => $firstPcc],
                ],
                $other => [
                    ['lan' => '1', 'prefix' => '10.77.0.0/24', 'pcc' => $otherPcc],
                    ['lan' => '3', 'prefix' => '10.77.2.0/24'],
                ],
            ];
            $placements = $warnings = [];
            $rows = LanIpv4Subnets::Rows(
                $observations,
                7,
                static fn () => 42,
                $read,
                static function ($message) use (&$warnings): void {
                    $warnings[] = $message;
                },
                self::fail(...),
                static function ($vdc, $lan, $row) use (&$placements): void {
                    $placements[$vdc][$lan] = $row['ip'];
                }
            );
            self::assertSame(['10.77.2.0'], array_column($rows, 'ip'));
            self::assertSame([$other => [3 => '10.77.2.0']], $placements);
            self::assertCount(1, $warnings);
            foreach (
                ['10.77.0.0/24', 'block 18', 'LAN 1 in VDC '.self::VDC,
                'LAN 2 in VDC '.self::VDC, 'LAN 1 in VDC '.$other] as $context
            ) {
                self::assertStringContainsString($context, $warnings[0]);
            }
        }
    }

    /**
     * Keep the complete CIDR suffix within the size of iTop's AttributeString, including for Unicode LAN names.
     *
     * @throws \PHPUnit\Framework\ExpectationFailedException If the result differs from the expected value.
     */
    public function testLongLanNameKeepsTheSubnetPrefix(): void
    {
        $read = new CheckedTargetRead(static fn ($class, $oql, $fields): array => RestResponse::Rows(
            'IPv4Block',
            $fields === 'id' ? [18 => []] : [18 => ['firstip' => '10.77.0.0', 'lastip' => '10.77.0.255']]
        ));
        $suffix = ' - 10.77.0.0/24';
        $rows = LanIpv4Subnets::Rows([self::VDC => [
            ['lan' => '1', 'name' => str_repeat('é', 255), 'prefix' => '10.77.0.0/24'],
        ]], 7, static fn () => 42, $read, self::fail(...), self::fail(...));
        self::assertSame(str_repeat('é', 255 - strlen($suffix)).$suffix, $rows[0]['name']);
    }

    /**
     * A link added between runs is sufficient. Ambiguous block assignments and native parent conflicts warn.
     *
     * @throws \PHPUnit\Framework\Exception If a test assertion cannot be evaluated.
     */
    public function testMissingAmbiguousAndConflictingBlocks(): void
    {
        $blocks = [
            11 => ['firstip' => '10.77.0.0', 'lastip' => '10.77.15.255'],
            12 => ['firstip' => '10.77.0.0', 'lastip' => '10.77.1.255'],
        ];
        $tied = $blocks + [13 => $blocks[12]];
        $cases = [
            [[], $blocks, 'no linked IPv4 block'],
            [[11], $blocks, 'unlinked IPv4 block (12)'],
            [[12], $blocks, null],
            [[11, 12], $blocks, null],
            [[12, 11], array_reverse($blocks, true), null],
            [[11, 12, 13], $tied, 'multiple linked IPv4 blocks share the smallest range (12, 13)'],
            [[11, 12], $tied, 'unlinked IPv4 block (13)'],
        ];
        foreach ($cases as [$linked, $covering, $reason]) {
            $read = new CheckedTargetRead(static fn ($class, $oql, $fields): array =>
                RestResponse::Rows('IPv4Block', $fields === 'id' ? array_fill_keys($linked, []) : $covering));
            $warnings = [];
            $warn = static function (string $reason) use (&$warnings): void {
                $warnings[] = $reason;
            };
            $rows = LanIpv4Subnets::Rows(
                [self::VDC => [['lan' => '3', 'prefix' => '10.77.0.0/23']]],
                7,
                static fn () => 42,
                $read,
                $warn,
                self::fail(...)
            );
            if ($reason === null) {
                self::assertSame([], $warnings);
                self::assertSame(12, $rows[0]['block_id']);
            } else {
                self::assertSame([], $rows);
                self::assertCount(1, $warnings);
                self::assertStringContainsString('10.77.0.0/23 for LAN 3 in VDC '.self::VDC, $warnings[0]);
                self::assertStringContainsString($reason, $warnings[0]);
            }
        }
    }

    /**
     * IONOS LAN prefixes span /16 through /28 inclusive.
     *
     * @throws \PHPUnit\Framework\Exception If a test assertion cannot be evaluated.
     */
    public function testProviderPrefixBoundaries(): void
    {
        $read = new CheckedTargetRead(static fn () => RestResponse::Rows('IPv4Block', []));
        $errors = [];
        $warnings = [];
        $warn = static function ($message) use (&$warnings): void {
            $warnings[] = $message;
        };
        $error = static function ($message) use (&$errors): void {
            $errors[] = $message;
        };
        $observations = [];
        foreach ([15, 16, 28, 29] as $length) {
            $observations[] = ['lan' => $length, 'prefix' => "10.0.0.0/$length"];
        }
        LanIpv4Subnets::Rows([self::VDC => $observations], 7, static fn () => 42, $read, $warn, $error);
        self::assertCount(2, $errors);
        self::assertStringContainsString('LAN 15', $errors[0]);
        self::assertStringContainsString('LAN 29', $errors[1]);
        self::assertCount(2, $warnings);
        self::assertStringContainsString('10.0.0.0/16', $warnings[0]);
        self::assertStringContainsString('10.0.0.0/28', $warnings[1]);
    }

    /**
     * An incomplete lookup and bad provider prefix are errors; unrelated placements remain available.
     *
     * @throws \PHPUnit\Framework\Exception If a test assertion cannot be evaluated.
     */
    public function testTechnicalFailuresPreserveOtherLans(): void
    {
        $other = 'bbbbbbbb-bbbb-4bbb-bbbb-bbbbbbbbbbbb';
        $read = new CheckedTargetRead(static function ($class, $oql, $fields): array {
            if (str_contains($oql, 'l.cloud_id = 44')) {
                return ['code' => 0, 'message' => 'Found: 2', 'objects' => []];
            }
            if ($fields === 'id') {
                return RestResponse::Rows('IPv4Block', [12 => []]);
            }
            return RestResponse::Rows('IPv4Block', [12 => ['firstip' => '10.77.0.0', 'lastip' => '10.77.1.255']]);
        });
        $errors = [];
        $error = static function ($message) use (&$errors): void {
            $errors[] = $message;
        };
        $rows = LanIpv4Subnets::Rows([
            self::VDC => [['lan' => '1', 'prefix' => '10.77.0.0/23']],
            $other => [['lan' => '1', 'prefix' => '10.77.1.5/24'], ['lan' => '2', 'prefix' => '10.77.1.0/24']],
        ], 7, static fn ($uuid) => $uuid === self::VDC ? 44 : 45, $read, self::fail(...), $error);
        self::assertCount(2, $errors);
        self::assertStringContainsString('Mismatched IPv4Block lookup count', $errors[0]);
        self::assertStringContainsString('contains host bits', $errors[1]);
        self::assertSame('10.77.1.0', $rows[0]['ip']);
    }
}
