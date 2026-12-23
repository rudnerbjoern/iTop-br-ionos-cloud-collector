<?php

/**
 * Validate reservation membership and consumer evidence in actual compute inventory snapshots.
 *
 * @copyright   Copyright (C) 2026 Björn Rudner
 * @license     https://www.gnu.org/licenses/gpl-3.0.en.html
 */

declare(strict_types=1);

namespace BR\IonosCloud\Collector\Tests\Unit\Ipam;

use BR\IonosCloud\Collector\Inventory;
use BR\IonosCloud\Collector\InventoryError;
use BR\IonosCloud\Collector\Ipv4Reservations;
use BR\IonosCloud\Collector\Run;
use PHPUnit\Framework\TestCase;

require_once __DIR__.'/../../../../collectors/src/Run.php';

/**
 * Validate reservation membership and consumer evidence in actual compute inventory snapshots.
 *
 * @since 0.3.0
 */
final class Ipv4ReservationsTest extends TestCase
{
    private const FIRST = '30722945-ead7-49e1-876e-54720db3b72a';
    private const SECOND = '88f46eb4-2b9c-4265-8501-1bfc711863fb';
    private const NIC = 'b98fda14-cba3-4f16-8434-9f7fe5938e54';
    private const USED = '203.0.113.4';
    private const UNUSED = '203.0.113.202';

    /**
     * Multiple pages, sparse members and a completely unused reservation are all represented.
     *
     * @throws \BR\IonosCloud\Collector\InventoryError If inventory retrieval fails.
     * @throws \JsonException If JSON processing fails.
     * @throws \PHPUnit\Framework\ExpectationFailedException If the result differs from the expected value.
     * @throws \RuntimeException If the fixture is invalid.
     */
    public function testReadsEveryPageAndExcludesUnrelatedFields(): void
    {
        $items = [
            ['id' => strtoupper(self::FIRST), 'properties' => [
                'name' => 'Example reservation', 'location' => 'de/fra', 'size' => 2,
                'ips' => [self::USED, self::UNUSED], 'ipConsumers' => [
                    ['ip' => self::USED, 'nicId' => self::NIC, 'extra' => 'secret-marker'],
                ], 'description' => 'secret-marker',
            ]],
            ['id' => self::SECOND, 'properties' => ['ips' => ['198.51.100.40'], 'ipConsumers' => []]],
        ];
        $report = $this->Snapshot($items);
        self::assertTrue($report['complete']);
        self::assertSame(2, $report['scopes'][0]['pages']);
        self::assertStringNotContainsString('secret-marker', json_encode($report, JSON_THROW_ON_ERROR));
        $blocks = Ipv4Reservations::Blocks($report);
        self::assertSame(['name' => 'Example reservation', 'location' => 'de/fra', 'complete' => true,
            'members' => [self::USED => true, self::UNUSED => false]], $blocks[self::FIRST]);
        self::assertSame(['198.51.100.40' => false], $blocks[self::SECOND]['members']);
    }

    /**
     * A public ALB listener occupies a reservation even if the provider omits it from the consumer list.
     *
     * @throws \PHPUnit\Framework\ExpectationFailedException If the result differs from the expected value.
     */
    public function testAlbListenersContributeOnlyVerifiedOccupancy(): void
    {
        $blocks = [self::FIRST => ['members' => [self::USED => false, self::UNUSED => false]]];
        $albs = [['listener_public' => true, 'listener_ips' => [self::USED]]];
        $complete = Ipv4Reservations::WithNetworkUsage($blocks, [], [], [], [], $albs);
        self::assertSame([self::USED => true, self::UNUSED => false], $complete[self::FIRST]['members']);

        $albs[] = ['listener_public' => true, 'listener_ips' => [], 'address_errors' => ['listener_ips' => 'missing']];
        $partial = Ipv4Reservations::WithNetworkUsage($blocks, [], [], [], [], $albs);
        self::assertSame([self::USED => true, self::UNUSED => null], $partial[self::FIRST]['members']);
    }

    /**
     * Losing a page may preserve consumption but can never prove a member is unused.
     *
     * @throws \BR\IonosCloud\Collector\InventoryError If inventory retrieval fails.
     * @throws \PHPUnit\Framework\ExpectationFailedException If the result differs from the expected value.
     * @throws \RuntimeException If the fixture is invalid.
     */
    public function testIncompleteTraversalRetainsOnlyPositiveUsage(): void
    {
        $report = $this->Snapshot([
            ['id' => self::FIRST, 'properties' => ['ips' => [self::USED, self::UNUSED], 'ipConsumers' => [
                ['ip' => self::USED, 'k8sNodePoolUuid' => self::NIC],
            ]]],
            null,
        ]);
        self::assertFalse($report['complete']);
        $block = Ipv4Reservations::Blocks($report)[self::FIRST];
        self::assertFalse($block['complete']);
        self::assertSame([self::USED => true, self::UNUSED => null], $block['members']);
    }

    /**
     * Missing and ambiguous consumer evidence never proves availability.
     *
     * @throws \BR\IonosCloud\Collector\InventoryError If inventory retrieval fails.
     * @throws \PHPUnit\Framework\ExpectationFailedException If the result differs from the expected value.
     * @throws \RuntimeException If the fixture is invalid.
     */
    public function testUnknownConsumerRecordsPreserveStatus(): void
    {
        foreach (
            [[], ['ipConsumers' => null], ['ipConsumers' => 'invalid'], ['ipConsumers' => [['ip' => self::USED]]],
            ['ipConsumers' => [['ip' => self::USED, 'nicId' => 'invalid']]],
            ['ipConsumers' => [['ip' => '198.51.100.9', 'serverId' => self::NIC]]]] as $attributes
        ) {
            $report = $this->Snapshot([['id' => self::FIRST, 'properties' => ['ips' => [self::USED]] + $attributes]]);
            $block = Ipv4Reservations::Blocks($report)[self::FIRST];
            self::assertTrue($block['complete']);
            self::assertSame([self::USED => null], $block['members']);
        }
    }

    /**
     * Membership must contain only distinct individual IPv4 addresses and agree with the reported size.
     *
     * @throws \BR\IonosCloud\Collector\InventoryError If inventory retrieval fails.
     * @throws \PHPUnit\Framework\ExpectationFailedException If the result differs from the expected value.
     * @throws \RuntimeException If the fixture is invalid.
     */
    public function testDamagedMembershipCannotSetUnused(): void
    {
        foreach (
            [['ips' => [self::USED, '2001:db8::1']], ['ips' => [self::USED, '203.0.113.0/24']],
            ['ips' => [self::USED, self::USED]], ['ips' => [self::USED], 'size' => 2]] as $properties
        ) {
            $report = $this->Snapshot([['id' => self::FIRST, 'properties' => $properties + ['ipConsumers' => []]]]);
            $block = Ipv4Reservations::Blocks($report)[self::FIRST];
            self::assertFalse($block['complete']);
            self::assertSame([self::USED => null], $block['members']);
        }
    }

    /**
     * Conflicting reservation identities cannot publish contradictory block/address associations.
     *
     * @throws \BR\IonosCloud\Collector\InventoryError If inventory retrieval fails.
     * @throws \RuntimeException If the fixture is invalid.
     */
    public function testRejectsDuplicateReservationIdentity(): void
    {
        $this->expectException(InventoryError::class);
        $this->expectExceptionMessage('ambiguous_ip_block_identity');
        Ipv4Reservations::Blocks($this->Snapshot([['id' => self::FIRST], ['id' => strtoupper(self::FIRST)]]));
    }

    /**
     * A single member cannot simultaneously belong to two independent provider reservations.
     *
     * @throws \BR\IonosCloud\Collector\InventoryError If inventory retrieval fails.
     * @throws \RuntimeException If the fixture is invalid.
     */
    public function testRejectsConflictingReservationMembership(): void
    {
        $this->expectException(InventoryError::class);
        $this->expectExceptionMessage('ambiguous_ip_block_membership');
        $properties = ['ips' => [self::USED], 'ipConsumers' => []];
        Ipv4Reservations::Blocks($this->Snapshot([
            ['id' => self::FIRST, 'properties' => $properties], ['id' => self::SECOND, 'properties' => $properties],
        ]));
    }

    /**
     * Standalone collection includes reservations while synchronization only fetches them when enabled.
     *
     * @throws \BR\IonosCloud\Collector\InventoryError If inventory retrieval fails.
     * @throws \JsonException If JSON processing fails.
     * @throws \PHPUnit\Framework\Exception If a test assertion cannot be evaluated.
     * @throws \RuntimeException If the fixture is invalid.
     */
    public function testReservationsFollowSynchronizationPhaseSelection(): void
    {
        $products = Run::SelectedProducts(['ionos_products' => 'compute']);
        self::assertArrayHasKey('/ipblocks', $products['compute']['resources']);
        self::assertArrayNotHasKey('/ipblocks', Run::SyncProducts($products, false)['compute']['resources']);
        self::assertArrayHasKey('/ipblocks', Run::SyncProducts($products, false, true)['compute']['resources']);
    }

    /**
     * Fetch synthetic items one page at a time; a null item simulates a failed request.
     *
     * @param array<array-key,mixed> $aItems
     * @return array<array-key,mixed>
     * @throws \BR\IonosCloud\Collector\InventoryError If inventory retrieval fails.
     * @throws \RuntimeException If the fixture is invalid.
     */
    private function Snapshot(array $aItems): array
    {
        $get = static function (string $base, string $path, array $query) use ($aItems): array {
            self::assertSame('/ipblocks', $path);
            $offset = $query['offset'];
            $item = $aItems[$offset] ?? null;
            if ($item === null) {
                throw new InventoryError('forbidden', 403);
            }
            return ['items' => [$item], 'totalCount' => count($aItems), 'offset' => $offset];
        };
        $plan = [
            'bases' => ['https://example.invalid'],
            'resources' => ['/ipblocks' => ['depth' => 1, 'offset' => true]]
        ];
        return (new Inventory($get, 1))->Collect(['compute' => $plan]);
    }
}
