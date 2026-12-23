<?php

/**
 * Native rows must distinguish an assigned PCC, a confirmed detach and an unknown observation.
 *
 * @copyright   Copyright (C) 2026 Björn Rudner
 * @license     https://www.gnu.org/licenses/gpl-3.0.en.html
 */

declare(strict_types=1);

namespace BR\IonosCloud\Collector\Tests\Unit\Network;

use BR\IonosCloud\Collector\Inventory;
use BR\IonosCloud\Collector\LanSync;
use BR\IonosCloud\Collector\PrivateCrossConnectInventory;
use BR\IonosCloud\Collector\Run;
use BR\IonosCloud\Collector\SourceInventory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

require_once __DIR__.'/../../../../collectors/src/Run.php';
require_once __DIR__.'/../../../../collectors/src/PrivateCrossConnectInventory.php';

/**
 * Native rows must distinguish an assigned PCC, a confirmed detach and an unknown observation.
 *
 * @since 0.3.0
 */
final class PrivateCrossConnectInventoryTest extends TestCase
{
    private const PCC = '7264a3ee-d863-45ce-994a-29418e61ac27';
    private const OTHER = '9c965e55-03ce-46e7-9e2f-d567a84a3ca2';
    private const CLOUD = '92ad9256-c06b-44b2-84d0-eee5dcf4ae6e';

    /**
     * Exercise the API projection and mapping through the regular inventory collection entry point.
     *
     * @param array<array-key,mixed> $aLan
     * @param array<string,mixed> $aProperties
     * @return array<array-key,mixed>
     * @throws \BR\IonosCloud\Collector\InventoryError If inventory retrieval fails.
     * @throws \RuntimeException If the fixture is invalid.
     */
    private static function Collect(array $aProperties, array $aLan): array
    {
        $endpoint = static fn ($base, $path) => ['items' => match ($path) {
            '/pccs' => [['id' => self::PCC, 'properties' => $aProperties + ['name' => 'Private backbone',
                'description' => 'Between private LANs', 'connectableDatacenters' => [['id' => self::CLOUD]]]]],
            '/datacenters' => [['id' => self::CLOUD]],
            default => [['id' => '1', 'properties' => $aLan + ['public' => false]]],
        }];
        $list = ['offset' => false];
        $inventory = new Inventory($endpoint);
        return $inventory->Collect(['compute' => ['bases' => ['https://example.invalid'],
            'resources' => ['/pccs' => $list, '/datacenters' => $list, '/datacenters/{datacenterId}/lans' => $list]]]);
    }

    /**
     * @return iterable<string,array{array<mixed>,array<mixed>,?string}> LAN and PCC evidence and expected CSV value.
     */
    public static function Memberships(): iterable
    {
        $peer = ['datacenterId' => self::CLOUD, 'lanId' => 1];
        yield 'assigned, corroborated' => [['pcc' => strtoupper(self::PCC)], ['peers' => [$peer]], self::PCC];
        yield 'assigned, no peer list returned' => [['pcc' => self::PCC], [], self::PCC];
        yield 'explicit detach' => [['pcc' => null], [], ''];
        yield 'omitted, complete empty peer list' => [[], ['peers' => []], ''];
        yield 'other VDC has LAN 1' => [[], ['peers' => [['datacenterId' => self::OTHER, 'lanId' => '1']]], ''];
        yield 'omitted, unknown peer list' => [[], [], null];
        yield 'peer without LAN confirmation' => [[], ['peers' => [$peer]], null];
        yield 'assigned PCC absent' => [['pcc' => self::OTHER], [], null];
        yield 'assigned PCC explicitly disagrees' => [['pcc' => self::PCC], ['peers' => []], null];
        yield 'detached LAN explicitly disagrees' => [['pcc' => null], ['peers' => [$peer]], null];
        yield 'public LAN cannot join' => [['public' => true, 'pcc' => self::PCC], [], null];
        yield 'malformed observation' => [['pcc' => ['id' => self::PCC]], [], null];
    }

    /**
     * Validate the exact source rows and preserve membership alone when the evidence conflicts.
     *
     * @param array<array-key,mixed> $aLanProperties
     * @param array<array-key,mixed> $aPccProperties
     * @throws \PHPUnit\Framework\Exception If a test assertion cannot be evaluated.
     * @throws \RuntimeException If the fixture is invalid.
     */
    #[DataProvider('memberships')]
    public function testMembership(array $aLanProperties, array $aPccProperties, ?string $expected): void
    {
        $report = self::Collect($aPccProperties, $aLanProperties);
        $connections = PrivateCrossConnectInventory::FromReport($report, 7);
        self::assertSame(
            [['primary_key' => self::PCC, 'provider_resource_id' => self::PCC, 'name' => 'Private backbone',
                'org_id' => 7, 'description' => 'Between private LANs', 'status' => 'production']],
            $connections->aRows
        );
        self::assertArrayNotHasKey('connectableDatacenters', $report['scopes'][0]['items'][0]['attributes']);
        $errors = [];
        $lans = LanSync::Rows(
            SourceInventory::Compute($report, '/datacenters', '/datacenters/{datacenterId}/lans'),
            [['provider_resource_id' => self::CLOUD, 'org_id' => 7]],
            $connections,
            static function (string $message) use (&$errors): void {
                $errors[] = $message;
            }
        );
        self::assertSame(self::CLOUD.'/1', $lans[0]['primary_key']);
        self::assertSame($expected, $lans[0]['cross_connect_id']);
        self::assertCount($expected === null ? 1 : 0, $errors);
    }

    /**
     * Incomplete coverage cannot retire a connection or clear a LAN assignment.
     *
     * @throws \RuntimeException If the fixture is invalid.
     */
    public function testIncompleteListRejected(): void
    {
        $report = self::Collect([], []);
        $report['scopes'][0]['complete'] = false;
        $report['scopes'][0]['status'] = 'forbidden';
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('/pccs (forbidden)');
        PrivateCrossConnectInventory::FromReport($report, 7);
    }

    /**
     * Only an enabled PCC phase requires its collection in the synchronization inventory.
     *
     * @throws \BR\IonosCloud\Collector\InventoryError If inventory retrieval fails.
     * @throws \JsonException If JSON processing fails.
     * @throws \PHPUnit\Framework\Exception If a test assertion cannot be evaluated.
     * @throws \RuntimeException If the fixture is invalid.
     */
    public function testReadPlan(): void
    {
        $products = Run::SelectedProducts(['ionos_products' => 'compute']);
        $with = Run::SyncProducts($products, false, bIncludeCrossConnects: true);
        $without = Run::SyncProducts($products, false);
        self::assertArrayHasKey('/pccs', $with['compute']['resources']);
        self::assertArrayNotHasKey('/pccs', $without['compute']['resources']);
    }
}
