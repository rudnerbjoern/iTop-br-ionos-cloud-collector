<?php

/**
 * Verify the regional product selection and fields supplied to the native Valkey sources.
 *
 * @copyright   Copyright (C) 2026 Björn Rudner
 * @license     https://www.gnu.org/licenses/gpl-3.0.en.html
 */

declare(strict_types=1);

namespace BR\IonosCloud\Collector\Tests\Unit\Database;

use BR\IonosCloud\Collector\Inventory;
use BR\IonosCloud\Collector\Run;
use BR\IonosCloud\Collector\ValkeyInventory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__.'/../../../../collectors/src/Run.php';

/**
 * Verify the regional product selection and fields supplied to the native Valkey sources.
 *
 * @since 0.3.0
 */
final class ValkeyInventoryTest extends TestCase
{
    /**
     * A normal sync reads only clusters; snapshots and supported versions stay available in inventory reports.
     *
     * @throws \BR\IonosCloud\Collector\InventoryError If inventory retrieval fails.
     * @throws \JsonException If JSON processing fails.
     * @throws \PHPUnit\Framework\Exception If a test assertion cannot be evaluated.
     * @throws \RuntimeException If the fixture is invalid.
     */
    public function testSelectsClusterListForValkey(): void
    {
        $products = Run::SelectedProducts(['ionos_products' => 'all']);
        self::assertArrayHasKey('/snapshots', $products['dbaas/inmemorydb']['resources']);
        self::assertArrayNotHasKey('dbaas/inmemorydb', Run::SyncProducts($products, false, bIncludeMongoDb: true));
        $selected = Run::SyncProducts($products, false, bIncludeValkey: true);
        self::assertSame(['/clusters'], array_keys($selected['dbaas/inmemorydb']['resources']));
        self::assertSame($products['dbaas/inmemorydb']['bases'], $selected['dbaas/inmemorydb']['bases']);
        self::assertArrayNotHasKey('dbaas/mongo', $selected);
    }

    /**
     * @return array<string,array{array<mixed>,?string,int}> Snapshot options, expected display and diagnostic count.
     */
    public static function Schedules(): array
    {
        return [
            'omitted' => [[], null, 0],
            'null' => [['snapshotHours' => null], null, 0],
            'confirmed empty' => [['snapshotHours' => []], 'No hours scheduled', 0],
            'unordered duplicates and midnight' => [['snapshotHours' => [23, 8, 0, 8]], '00:00, 08:00, 23:00', 0],
            'outside UTC day' => [['snapshotHours' => [3, 24]], null, 1],
            'malformed hour' => [['snapshotHours' => [3, 'discard-value']], null, 1],
        ];
    }

    /**
     * Format only confirmed schedules and keep the other valid backup settings even if an hour is invalid.
     *
     * @param array<string,mixed> $aOptions
     * @throws \JsonException If JSON processing fails.
     * @throws \PHPUnit\Framework\Exception If a test assertion cannot be evaluated.
     * @throws \RuntimeException If the fixture is invalid.
     */
    #[DataProvider('schedules')]
    public function testBackupConfiguration(array $aOptions, ?string $expected, int $iDiagnostics): void
    {
        $row = ValkeyInventory::Project(
            '039ed501-dede-44a5-b76d-6d3e607bfa9f',
            ['name' => 'Sessions', 'snapshot' => $aOptions + ['location' => 'eu-central-2', 'retentionDays' => 30,
            'irrelevant' => 'discard-value']],
            [],
            2
        );
        self::assertStringNotContainsString('discard-value', json_encode($row, JSON_THROW_ON_ERROR));
        $report = ['scopes' => [['product' => 'dbaas/inmemorydb', 'base' => 'https://in-memory-db.es-vit.ionos.com/v2',
            'template' => '/clusters', 'complete' => true, 'items' => [$row]]]];
        $errors = [];
        [$service] = ValkeyInventory::Snapshot($report, static function (string $message) use (&$errors): void {
            $errors[] = $message;
        }, static fn (string $message) => self::fail($message));
        self::assertSame('eu-central-2', $service['backup_location']);
        self::assertSame(30, $service['backup_retention_days']);
        self::assertSame($expected, $service['snapshot_hours_utc']);
        self::assertCount($iDiagnostics, $errors);
    }

    /**
     * The engine name differs from the endpoint prefix. Only the primary node supplies the service endpoint.
     *
     * @throws \BR\IonosCloud\Collector\InventoryError If inventory retrieval fails.
     * @throws \JsonException If JSON processing fails.
     * @throws \PHPUnit\Framework\ExpectationFailedException If the result differs from the expected value.
     * @throws \RuntimeException If the fixture is invalid.
     */
    public function testRegionalFieldsAndCredentialExclusion(): void
    {
        $base = 'https://in-memory-db.es-vit.ionos.com/v2';
        $id = '039ed501-dede-44a5-b76d-6d3e607bfa9f';
        $dc = 'f7a94af5-b274-46c8-a037-74e52fede6fa';
        $reader = new Inventory(static function ($endpoint, $path) use ($id, $dc, $base): array {
            self::assertSame([$base, '/clusters'], [$endpoint, $path]);
            return ['items' => [['id' => $id,
                'metadata' => ['dnsName' => 'sessions.example.org'],
                'properties' => ['name' => 'Sessions', 'version' => '9', 'instances' => ['count' => 5],
                    'connection' => [
                        'datacenterId' => $dc,
                        'lanId' => '7',
                        'primaryInstanceAddress' => '192.0.2.34/24'
                    ],
                    'credentials' => ['username' => 'discard-user', 'database' => 'discard_database',
                        'password' => ['algorithm' => 'discard-algorithm', 'hash' => 'discard-hash']]]]],
                'total' => 1, 'offset' => 0, 'limit' => 1, '_links' => []];
        }, 1);
        $report = $reader->Collect(
            ['dbaas/inmemorydb' => ['bases' => [$base], 'resources' => ['/clusters' => ['offset' => true]]]]
        );
        self::assertTrue($report['complete']);
        self::assertStringNotContainsString('discard', json_encode($report, JSON_THROW_ON_ERROR));
        $fail = static fn (string $message) => self::fail($message);
        [$service] = ValkeyInventory::Snapshot($report, $fail, $fail);
        self::assertSame(
            [$id, 'Valkey', 'es/vit', '9', 5, 'sessions.example.org', []],
            [$service['provider_resource_id'], $service['engine'], $service['location'], $service['version'],
            $service['instances'],
            $service['dns_name'],
            $service['databases']]
        );
        self::assertSame(['cloud_id' => $dc, 'lan_id' => '7', 'address' => '192.0.2.34'], $service['connection']);
    }
}
