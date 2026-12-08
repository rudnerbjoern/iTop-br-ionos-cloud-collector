<?php

/**
 * Verify the regional product selection and fields supplied to the native Valkey sources.
 *
 * @copyright   Copyright (C) 2026 Björn Rudner
 * @license     https://www.gnu.org/licenses/gpl-3.0.en.html
 */

declare(strict_types=1);

namespace BR\IonosCloud\Collector\Tests\Unit;

use BR\IonosCloud\Collector\Inventory;
use BR\IonosCloud\Collector\Run;
use BR\IonosCloud\Collector\ValkeyInventory;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../collectors/src/Run.php';

/** Verify the regional product selection and fields supplied to the native Valkey sources. */
final class ValkeyInventoryTest extends TestCase
{
    /** A normal sync reads only clusters; snapshots and supported versions stay available in inventory reports. */
    public function testSelectsClusterListForValkey(): void
    {
        $products = Run::selectedProducts(['ionos_products' => 'all']);
        self::assertArrayHasKey('/snapshots', $products['dbaas/inmemorydb']['resources']);
        self::assertArrayNotHasKey('dbaas/inmemorydb', Run::syncProducts($products, false, includeMongoDb: true));
        $selected = Run::syncProducts($products, false, includeValkey: true);
        self::assertSame(['/clusters'], array_keys($selected['dbaas/inmemorydb']['resources']));
        self::assertSame($products['dbaas/inmemorydb']['bases'], $selected['dbaas/inmemorydb']['bases']);
        self::assertArrayNotHasKey('dbaas/mongo', $selected);
    }

    /** The engine name differs from the endpoint prefix. Only the primary node supplies the service endpoint. */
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
                    'connection' => ['datacenterId' => $dc, 'lanId' => '7', 'primaryInstanceAddress' => '192.0.2.34/24'],
                    'credentials' => ['username' => 'discard-user', 'database' => 'discard_database',
                        'password' => ['algorithm' => 'discard-algorithm', 'hash' => 'discard-hash']]]]],
                'total' => 1, 'offset' => 0, 'limit' => 1, '_links' => []];
        }, 1);
        $report = $reader->collect(['dbaas/inmemorydb' => ['bases' => [$base], 'resources' => ['/clusters' => ['offset' => true]]]]);
        self::assertTrue($report['complete']);
        self::assertStringNotContainsString('discard', json_encode($report, JSON_THROW_ON_ERROR));
        $fail = static fn (string $message) => self::fail($message);
        [$service] = ValkeyInventory::snapshot($report, $fail, $fail);
        self::assertSame([$id, 'Valkey', 'es/vit', '9', 5, 'sessions.example.org', []],
            [$service['provider_resource_id'], $service['engine'], $service['location'], $service['version'],
                $service['instances'], $service['dns_name'], $service['databases']]);
        self::assertSame(['cloud_id' => $dc, 'lan_id' => '7', 'address' => '192.0.2.34'], $service['connection']);
    }
}
