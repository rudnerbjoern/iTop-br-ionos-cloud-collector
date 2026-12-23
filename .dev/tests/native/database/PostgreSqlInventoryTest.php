<?php

/**
 * Exercise the regional v2 cluster list through the normal read plan and inventory mapper.
 *
 * @copyright   Copyright (C) 2026 Björn Rudner
 * @license     https://www.gnu.org/licenses/gpl-3.0.en.html
 */

declare(strict_types=1);

namespace BR\IonosCloud\Collector\Tests\Unit\Database;

use BR\IonosCloud\Collector\Inventory;
use BR\IonosCloud\Collector\InventoryError;
use BR\IonosCloud\Collector\PostgreSqlInventory;
use BR\IonosCloud\Collector\Run;
use PHPUnit\Framework\TestCase;

require_once __DIR__.'/../../../../collectors/src/Run.php';

/**
 * Exercise the regional v2 cluster list through the normal read plan and inventory mapper.
 *
 * @since 0.3.0
 */
final class PostgreSqlInventoryTest extends TestCase
{
    private const ONE = '170c5497-04ee-47b6-b974-28395fb00711';
    private const TWO = '1ca2c8e8-356d-467a-9bd0-1f39f4f12d39';
    private const THREE = '61fc0206-aa8c-4893-9d0b-6058dca44aec';

    /**
     * Publish two pages in Berlin and one in Frankfurt. Each response contains only cluster fields.
     *
     * @return array<array-key,mixed>
     * @throws \BR\IonosCloud\Collector\InventoryError If inventory retrieval fails.
     * @throws \JsonException If JSON processing fails.
     * @throws \RuntimeException If the fixture is invalid.
     */
    private static function Report(bool $bFailSecondPage = false): array
    {
        $plans = Run::SelectedProducts(
            [
                'ionos_products' => 'compute,dbaas/psql',
                'ionos_api_bases' => 'https://api.ionos.com/cloudapi/v6,'
                    .'https://postgresql.de-txl.ionos.com/v2,'
                    .'https://postgresql.de-fra.ionos.com/v2'
            ]
        );
        $plans = Run::SyncProducts($plans, false, bIncludePostgreSql: true);
        unset($plans['compute']);
        $reader = new Inventory(static function ($base, $path, $query) use ($bFailSecondPage): array {
            self::assertSame('/clusters', $path);
            $offset = $query['offset'];
            $berlin = str_contains($base, 'de-txl');
            $ids = $berlin ? [self::ONE, self::TWO] : [self::THREE];
            if ($berlin && $offset === 1 && $bFailSecondPage) {
                throw new InventoryError('forbidden', 403);
            }
            $id = $ids[$offset];
            $properties = ['name' => 'Orders', 'version' => '17', 'instances' => ['count' => 3],
                'connection' => ['datacenterId' => '7d9debc3-ca55-4a2d-b23f-89f0203ba513',
                    'lanId' => '7', 'primaryInstanceAddress' => '192.0.2.72/24']];
            if ($id !== self::TWO) {
                $properties['backup'] = ['location' => 'eu-central-2', 'retentionDays' => 14];
                $properties['credentials'] = [
                    'database' => 'erp',
                    'username' => 'exclude-user',
                    'password' => 'exclude-secret'
                ];
            }
            return [
                'items' => [
                    ['id' => $id, 'properties' => $properties, 'metadata' => ['dnsName' => 'orders.example.org']]
                ],
                '_links' => $offset + 1 < count($ids) ? ['next' => $base.$path.'?offset=1'] : []
            ];
        }, 1);
        return $reader->Collect($plans);
    }

    /**
     * Collect diagnostics alongside the service rows indexed by immutable cluster identity.
     *
     * @param array<array-key,mixed> $aErrors
     * @param array<string,mixed> $aReport
     * @return array<array-key,mixed>
     * @throws \RuntimeException If the fixture is invalid.
     */
    private static function Snapshot(array $aReport, array &$aErrors): array
    {
        return array_column(
            PostgreSqlInventory::Snapshot($aReport, static function (string $error) use (&$aErrors): void {
                $aErrors[] = $error;
            }, static function (string $warning): void {
                self::fail($warning);
            }),
            null,
            'provider_resource_id'
        );
    }

    /**
     * Both regions supply cluster topology and only explicitly reported database names.
     *
     * @throws \JsonException If JSON processing fails.
     * @throws \PHPUnit\Framework\Exception If a test assertion cannot be evaluated.
     * @throws \BR\IonosCloud\Collector\InventoryError If inventory retrieval fails.
     * @throws \RuntimeException If the fixture is invalid.
     */
    public function testRegionalClustersAndReportedDatabaseNames(): void
    {
        $report = self::Report();
        self::assertTrue($report['complete']);
        $pages = array_column($report['scopes'], 'pages');
        sort($pages);
        self::assertSame([1, 2], $pages);
        $json = json_encode($report, JSON_THROW_ON_ERROR);
        self::assertStringNotContainsString('exclude-secret', $json);
        self::assertStringNotContainsString('exclude-user', $json);
        $errors = [];
        $services = self::Snapshot($report, $errors);
        self::assertSame([], $errors);
        self::assertCount(3, $services);
        $regional = $services[self::ONE];
        self::assertSame(
            ['Orders', 'PostgreSQL', 'de/txl', '17', 3, 'orders.example.org'],
            [
                $regional['name'],
                $regional['engine'],
                $regional['location'],
                $regional['version'],
                $regional['instances'],
                $regional['dns_name']
            ]
        );
        self::assertSame('192.0.2.72', $regional['connection']['address']);
        self::assertSame('de/fra', $services[self::THREE]['location']);
        self::assertSame('eu-central-2', $regional['backup_location']);
        self::assertSame(14, $regional['backup_retention_days']);
        self::assertNull($services[self::TWO]['backup_retention_days']);
        self::assertSame([['id' => 'erp', 'name' => 'erp']], $regional['databases']);
        self::assertSame([], $services[self::TWO]['databases']);
        self::assertSame($regional['databases'], $services[self::THREE]['databases']);
    }

    /**
     * A selected region missing from the report cannot authorize an empty full load.
     *
     * @throws \BR\IonosCloud\Collector\InventoryError If inventory retrieval fails.
     * @throws \JsonException If JSON processing fails.
     * @throws \RuntimeException If the fixture is invalid.
     */
    public function testSelectedRegionWithoutAnyClusterList(): void
    {
        $report = self::Report();
        $bases = array_column($report['scopes'], 'base');
        $report['apiBases'] = ['dbaas/psql' => $bases];
        array_pop($report['scopes']);
        $errors = [];
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Missing a selected regional PostgreSQL cluster inventory');
        self::Snapshot($report, $errors);
    }

    /**
     * A failed page must stop collection before the native service source can run.
     *
     * @throws \PHPUnit\Framework\ExpectationFailedException If the result differs from the expected value.
     * @throws \BR\IonosCloud\Collector\InventoryError If inventory retrieval fails.
     * @throws \JsonException If JSON processing fails.
     * @throws \RuntimeException If the fixture is invalid.
     */
    public function testIncompleteRegionalClusterList(): void
    {
        $report = self::Report(true);
        self::assertFalse($report['complete']);
        $errors = [];
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('de/txl');
        self::Snapshot($report, $errors);
    }

    /**
     * PostgreSQL reads its regional cluster list when the PostgreSQL source is enabled.
     *
     * @throws \BR\IonosCloud\Collector\InventoryError If inventory retrieval fails.
     * @throws \JsonException If JSON processing fails.
     * @throws \PHPUnit\Framework\Exception If a test assertion cannot be evaluated.
     * @throws \RuntimeException If the fixture is invalid.
     */
    public function testSyncPlanReadsOnlyTheRequestedDatabaseProducts(): void
    {
        $plans = Run::SelectedProducts(['ionos_products' => 'compute,dbaas/psql,mariadb-v1']);
        $enabled = Run::SyncProducts($plans, false, bIncludePostgreSql: true);
        self::assertSame(['/clusters'], array_keys($enabled['dbaas/psql']['resources']));
        self::assertArrayNotHasKey('mariadb-v1', $enabled);
        $disabled = Run::SyncProducts($plans, false, bIncludeMariaDb: true);
        self::assertArrayNotHasKey('dbaas/psql', $disabled);
    }
}
