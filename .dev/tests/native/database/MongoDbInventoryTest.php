<?php

/**
 * Test MongoDB-specific field selection through the regional cluster read plan.
 *
 * @copyright   Copyright (C) 2026 Björn Rudner
 * @license     https://www.gnu.org/licenses/gpl-3.0.en.html
 */

declare(strict_types=1);

namespace BR\IonosCloud\Collector\Tests\Unit\Database;

use BR\IonosCloud\Collector\Inventory;
use BR\IonosCloud\Collector\MongoDbInventory;
use BR\IonosCloud\Collector\Run;
use PHPUnit\Framework\TestCase;

require_once __DIR__.'/../../../../collectors/src/Run.php';

/**
 * Test MongoDB-specific field selection through the regional cluster read plan.
 *
 * @since 0.3.0
 */
final class MongoDbInventoryTest extends TestCase
{
    /**
     * A normal sync selects only clusters and persists an allowlist of fields.
     *
     * @throws \BR\IonosCloud\Collector\InventoryError If inventory retrieval fails.
     * @throws \JsonException If JSON processing fails.
     * @throws \PHPUnit\Framework\Exception If a test assertion cannot be evaluated.
     * @throws \RuntimeException If the fixture is invalid.
     */
    public function testClusterReadPlanAndRedaction(): void
    {
        $base = 'https://mongodb.de-fra.ionos.com/v2';
        $products = Run::SelectedProducts(['ionos_products' => 'compute,dbaas/mongo',
            'ionos_api_bases' => "https://api.ionos.com/cloudapi/v6,$base"]);
        self::assertArrayNotHasKey('dbaas/mongo', Run::SyncProducts($products, false));
        $plans = Run::SyncProducts($products, false, bIncludeMongoDb: true);
        self::assertSame(['/clusters'], array_keys($plans['dbaas/mongo']['resources']));
        $id = '42645a89-70cf-4e74-9c2a-fc99c5aed173';
        $reader = new Inventory(static function ($endpoint, $path) use ($base, $id): array {
            self::assertSame($base, $endpoint);
            self::assertSame('/clusters', $path);
            return ['items' => [['id' => $id,
                'metadata' => [
                    'connectionUri' =>
                        'mongodb+srv://discard-user:discard-pass@cluster.example.org/discard-path?token=discard-query'
                ],
                'properties' => ['name' => 'Catalog', 'version' => '8.0', 'edition' => 'BUSINESS', 'instanceCount' => 1,
                    'snapshot' => ['location' => 'eu-central-2', 'retentionDays' => 7, 'snapshotHours' => [3]],
                    'credentials' => [
                        'database' => 'catalog',
                        'username' => 'discard-user',
                        'password' => 'discard-pass'
                    ],
                    'connection' => ['datacenterId' => 'dccf5c46-d897-4878-96f3-f3bed8ac7663', 'lanId' => '1',
                        'instanceAddresses' => ['2001:db8:1::19/64']]]]], '_links' => []];
        }, 1);
        $report = $reader->Collect(['dbaas/mongo' => $plans['dbaas/mongo']]);
        self::assertTrue($report['complete']);
        self::assertStringNotContainsString('discard-', json_encode($report, JSON_THROW_ON_ERROR));
        $fail = static fn (string $message) => self::fail($message);
        [$service] = MongoDbInventory::Snapshot($report, $fail, $fail);
        self::assertSame('eu-central-2', $service['backup_location']);
        self::assertSame(7, $service['backup_retention_days']);
        self::assertNull($service['snapshot_hours_utc']);
        self::assertSame(
            [$id, 'MongoDB', 'de/fra', 1, 'cluster.example.org', '2001:db8:1::19', 'catalog'],
            [$service['provider_resource_id'], $service['engine'], $service['location'], $service['instances'],
            $service['dns_name'],
            $service['connection']['address'] ?? null,
            $service['databases'][0]['name']]
        );
    }

    /**
     * Instance and DNS seed lists do not identify a unique endpoint for the service.
     *
     * @throws \PHPUnit\Framework\Exception If a test assertion cannot be evaluated.
     */
    public function testShardedTopologyAndAmbiguousEndpoints(): void
    {
        $properties = ['edition' => 'ENTERPRISE', 'instances' => ['count' => 9],
            'sharding' => ['enabled' => true, 'shards' => 5], 'connection' => [
                'datacenterId' => 'example',
                'lanId' => '3',
                'instanceAddresses' => ['192.0.2.11/24', '192.0.2.12/24']
            ]];
        foreach (
            ['mongodb://host1.example.org:27017,host2.example.org:27017/', 'mongodb://192.0.2.12/',
            'mongodb://[2001:db8::1]/', 'https://cluster.example.org/'] as $uri
        ) {
            $row = MongoDbInventory::Project('example', $properties, ['connectionUri' => $uri], 2);
            self::assertSame(45, $row['attributes']['instances']['count']);
            self::assertArrayNotHasKey('dnsName', $row['attributes']);
            self::assertSame(['datacenterId' => 'example', 'lanId' => '3'], $row['attributes']['connection']);
            self::assertSame(['192.0.2.11', '192.0.2.12'], array_column($row['ipFacts'], 'address'));
        }
        $properties['connection']['instanceAddresses'] = ['192.0.2.11/24'];
        $row = MongoDbInventory::Project('example', $properties, [], 2);
        self::assertArrayNotHasKey('serviceAddress', $row['attributes']['connection']);
        unset($properties['sharding']['shards']);
        $row = MongoDbInventory::Project('example', $properties, [], 2);
        self::assertNull($row['attributes']['instances']['count']);
    }
}
