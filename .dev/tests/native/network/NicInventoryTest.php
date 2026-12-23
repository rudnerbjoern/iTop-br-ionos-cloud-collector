<?php

/**
 * Verify the inventory of VM interfaces, LAN memberships and IP addresses.
 *
 * @copyright   Copyright (C) 2026 Björn Rudner
 * @license     https://www.gnu.org/licenses/gpl-3.0.en.html
 */

declare(strict_types=1);

namespace BR\IonosCloud\Collector\Tests\Unit\Network;

use BR\IonosCloud\Collector\Inventory;
use BR\IonosCloud\Collector\InventoryError;
use BR\IonosCloud\Collector\NicInventory;
use BR\IonosCloud\Collector\VmInventory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

require_once __DIR__.'/../../../../collectors/src/Inventory.php';
require_once __DIR__.'/../../../../collectors/src/IonosApi.php';
require_once __DIR__.'/../../../../collectors/src/NicInventory.php';

/**
 * Verify the inventory of VM interfaces, LAN memberships and IP addresses.
 *
 * @since 0.3.0
 */
final class NicInventoryTest extends TestCase
{
    private const CLOUD = 'c0d8e17a-117c-46c1-8c09-32aab3a40401';
    private const VM = 'c0d8e17a-117c-46c1-8c09-32aab3a40402';
    private const NIC = 'c0d8e17a-117c-46c1-8c09-32aab3a40403';
    private const VDCS = [['provider_resource_id' => self::CLOUD]];
    private const LANS = [['cloud_id' => self::CLOUD, 'provider_resource_id' => '1', 'public' => '0']];

    /**
     * Read NICs through a synthetic Compute transport, optionally interrupting the second page.
     *
     * @param array<string,mixed> $aProperties
     * @return array<array-key,mixed>
     * @throws \BR\IonosCloud\Collector\InventoryError If inventory retrieval fails.
     * @throws \RuntimeException If the fixture is invalid.
     */
    private static function Observe(array $aProperties, bool $bFailSecond = false): array
    {
        $inventory = new Inventory(static function ($base, $path, $query) use ($aProperties, $bFailSecond): array {
            if ($path === '/datacenters') {
                return ['totalCount' => 1, 'items' => [['id' => self::CLOUD]]];
            }
            if (str_ends_with($path, '/servers')) {
                return ['totalCount' => 1, 'items' => [['id' => self::VM]]];
            }
            if ($bFailSecond && $query['offset'] === 1) {
                throw new InventoryError('forbidden');
            }
            return ['totalCount' => $bFailSecond ? 2 : 1, 'items' => [[
                'id' => self::NIC, 'ips' => ['10.0.0.9'], 'metadata' => ['state' => 'AVAILABLE'],
                'properties' => $aProperties + ['lan' => 1, 'ipv6CidrBlock' => '2001:db8:18:4::/80', 'dhcp' => true],
            ]]];
        }, 1);
        $options = ['offset' => true];
        return $inventory->Collect(['compute' => ['bases' => ['https://example.invalid'], 'resources' => [
            '/datacenters' => $options, VmInventory::TEMPLATE => $options, NicInventory::TEMPLATE => $options,
        ]]]);
    }

    /**
     * @throws \PHPUnit\Framework\Exception If a test assertion cannot be evaluated.
     * @throws \RuntimeException If the fixture is invalid.
     */
    public function testPropertiesOnlyHostAuthorityAndStandaloneMetadata(): void
    {
        $report = self::Observe(['ipv6Ips' => ['2001:0DB8:18:4:0:0:0:11/64', '2001:db8:18:4::11']]);
        $last = $report['scopes'][2]['items'][0];
        self::assertSame('AVAILABLE', $last['attributes']['providerState']);
        self::assertTrue($last['attributes']['dhcp']);
        self::assertArrayNotHasKey('ips', $last['attributes']);
        self::assertSame('2001:db8:18:4::/80', $last['attributes']['ipv6CidrBlock']);
        self::assertSame(['ipv6Ips', 'ipv6Ips', 'ipv6CidrBlock'], array_column($last['ipFacts'], 'field'));
        $nic = NicInventory::Observations($report, self::VDCS, self::LANS)[self::NIC];
        self::assertSame('NIC '.self::NIC, $nic['name']);
        self::assertSame([4 => null, 6 => ['2001:db8:18:4::11' => 64]], $nic['hosts']);
    }

    /**
     * Distinguish an authoritative empty address family from a missing or invalid observation.
     *
     * @return iterable<array<mixed>>
     */
    public static function Families(): iterable
    {
        yield 'provider order with duplicate' => [['10.0.0.9/24', '10.0.0.1', '10.0.0.9'],
            ['10.0.0.9' => 24, '10.0.0.1' => null]];
        yield 'explicit empty' => [[], []];
        yield 'null' => [null, null];
        yield 'malformed member' => [['10.0.0.8', []], null];
        yield 'wrong address family' => [['2001:db8:18:4::11'], null];
        yield 'conflicting prefixes' => [['10.0.0.8/23', '10.0.0.8/24'], null];
        yield 'bare prefix merge and zero' => [['10.0.0.8', '10.0.0.8/0'], ['10.0.0.8' => 0]];
    }

    /**
     * @param array<array-key,mixed>|null $expected
     * @throws \PHPUnit\Framework\ExpectationFailedException If the result differs from the expected value.
     * @throws \RuntimeException If the fixture is invalid.
     */
    #[DataProvider('families')]
    public function testFamilyAuthority(mixed $Raw, ?array $expected): void
    {
        $report = self::Observe(['ips' => $Raw, 'ipv6Ips' => []]);
        $nic = NicInventory::Observations($report, self::VDCS, self::LANS)[self::NIC];
        self::assertSame([4 => $expected, 6 => []], $nic['hosts']);
    }

    /**
     * @throws \PHPUnit\Framework\Exception If a test assertion cannot be evaluated.
     * @throws \RuntimeException If the fixture is invalid.
     */
    public function testFailedLaterPageCannotAuthorizeAnyPlacement(): void
    {
        $report = self::Observe(['ips' => [], 'ipv6Ips' => []], true);
        self::assertFalse($report['complete']);
        self::assertCount(1, $report['scopes'][2]['items']);
        $this->expectExceptionMessage('Incomplete NIC inventory');
        NicInventory::Observations($report, self::VDCS, self::LANS);
    }

    /**
     * @throws \PHPUnit\Framework\ExpectationFailedException If the result differs from the expected value.
     * @throws \RuntimeException If the fixture is invalid.
     */
    public function testUnverifiedLanFailsPlacementEvenWithCompleteRead(): void
    {
        $report = self::Observe(['lan' => 2, 'ips' => [], 'ipv6Ips' => []]);
        self::assertTrue($report['complete']);
        $this->expectException(RuntimeException::class);
        NicInventory::Observations($report, self::VDCS, self::LANS);
    }
}
