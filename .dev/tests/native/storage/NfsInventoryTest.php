<?php

/**
 * Verify NFS rows and native expiry boundaries with paginated, synthetic regional API responses.
 *
 * @copyright   Copyright (C) 2026 Björn Rudner
 * @license     https://www.gnu.org/licenses/gpl-3.0.en.html
 */

declare(strict_types=1);

namespace BR\IonosCloud\Collector\Tests\Unit\Storage;

use BR\IonosCloud\Collector\Inventory;
use BR\IonosCloud\Collector\InventoryError;
use BR\IonosCloud\Collector\NfsInventory;
use BR\IonosCloud\Collector\Run;
use BR\IonosCloud\Collector\Tests\Support\CollectorFiles;
use PHPUnit\Framework\TestCase;
use RuntimeException;

require_once __DIR__.'/../../../../collectors/src/Run.php';
require_once __DIR__.'/../../support/CollectorFiles.php';

/**
 * Verify NFS rows and native expiry boundaries with paginated, synthetic regional API responses.
 *
 * @since 0.3.0
 */
final class NfsInventoryTest extends TestCase
{
    private const BASE = 'https://nfs.de-fra.localhost';
    private const CLOUD = '36ccddb7-494d-4559-9466-065cebb85c56';
    private const PEER = '224060f3-5456-4944-89bb-138ace11c986';
    private const A = '11042a0d-f653-42c7-aec6-408b5f5792c2';
    private const B = 'e7857596-af4c-4c08-9fa2-43a8e21122f9';
    private const EXPORT_A = '7327a71b-fd9c-4624-9527-5e8a935d5d84';
    private const EXPORT_B = '15dcdea8-00bc-41e9-86f3-f20d6e0c3f86';
    private const LANS = [['cloud_id' => self::CLOUD, 'provider_resource_id' => '1'],
        ['cloud_id' => self::PEER, 'provider_resource_id' => '1']];

    /**
     * Exercise the production reader and template selection over a single region.
     *
     * @return array<array-key,mixed>
     * @throws \BR\IonosCloud\Collector\InventoryError If inventory retrieval fails.
     * @throws \JsonException If JSON processing fails.
     * @throws \RuntimeException If the fixture is invalid.
     */
    private static function Read(callable $get): array
    {
        $product = CollectorFiles::Resources()['nfs'];
        $product['bases'] = [self::BASE];
        return (new Inventory($get(...), 1))->Collect(['nfs' => $product]);
    }

    /**
     * Return a cluster in the documented IONOS response shape.
     *
     * @param array<array-key,mixed> $aSize
     * @return array<string,mixed>
     */
    private static function Cluster(string $sId, string $sCloud, string $sCidr, array $aSize): array
    {
        return ['id' => $sId, 'metadata' => ['used' => 999], 'properties' => $aSize + [
            'name' => 'archive', 'nfs' => ['minVersion' => '4.2'],
            'connections' => [['datacenterId' => $sCloud, 'lan' => '1', 'ipAddress' => $sCidr]],
        ]];
    }

    /**
     * Return a share whose client access policy and usage must stay out of inventory.
     *
     * @param array<array-key,mixed> $aQuota
     * @return array<array-key,mixed>
     */
    private static function Share(string $sId, array $aQuota = []): array
    {
        return ['id' => $sId, 'metadata' => ['nfsPath' => "/$sId", 'used' => 600],
            'properties' => ['name' => 'orders-archive', 'clientGroups' => [['hosts' => ['192.0.2.200']]]] + $aQuota];
    }

    /**
     * Build the two independent VDCs and their same-name exports, optionally losing page two of the first share list.
     *
     * @return array<array-key,mixed>
     * @throws \BR\IonosCloud\Collector\InventoryError If inventory retrieval fails.
     * @throws \JsonException If JSON processing fails.
     * @throws \RuntimeException If the fixture is invalid.
     */
    private static function Report(bool $bFail = false): array
    {
        $paths = [NfsInventory::CLUSTERS => [
            self::Cluster(self::A, self::CLOUD, '192.0.2.81/24', ['size' => 4, 'sizeUnit' => 'TiB']),
            self::Cluster(self::B, self::PEER, '2001:0db8::51/64', ['size' => 4096, 'sizeUnit' => 'GiB']),
        ], '/clusters/'.self::A.'/shares' => [self::Share(self::EXPORT_A, ['quota' => 0])],
            '/clusters/'.self::B.'/shares' => [self::Share(self::EXPORT_B)]];
        return self::read(static function ($base, $path, $query) use ($paths, $bFail): array {
            if ($bFail && $path === '/clusters/'.self::A.'/shares' && $query['offset'] === 1) {
                throw new InventoryError('forbidden', 403);
            }
            return ['items' => array_slice($paths[$path], $query['offset'], $query['limit'])];
        });
    }

    /**
     * Equal LAN numbers and share names are scoped; capacity, addresses, quota and export path retain their meaning.
     *
     * @throws \JsonException If JSON processing fails.
     * @throws \PHPUnit\Framework\Exception If a test assertion cannot be evaluated.
     * @throws \RuntimeException If the fixture is invalid.
     */
    public function testNativeRowsFromPaginatedRegionalInventory(): void
    {
        $report = self::Report();
        self::assertTrue($report['complete']);
        self::assertSame([3, 2, 2], array_column($report['scopes'], 'pages'));
        self::assertStringNotContainsString('192.0.2.200', json_encode($report, JSON_THROW_ON_ERROR));
        self::assertArrayNotHasKey('used', $report['scopes'][0]['items'][0]['attributes']);
        [$a, $b] = NfsInventory::Clusters($report, self::LANS);
        self::assertSame([self::CLOUD, self::PEER], [$a['cloud_id'], $b['cloud_id']]);
        self::assertSame(['1', '1'], [$a['cloud_lan_id'], $b['cloud_lan_id']]);
        self::assertSame([4096, 4096], [$a['capacity_gib'], $b['capacity_gib']]);
        self::assertSame(['192.0.2.81', '2001:db8::51'], [$a['address'], $b['address']]);
        self::assertSame('4.2', $a['nfs_min_version']);
        self::assertSame('production', $b['status']);
        $first = NfsInventory::Shares($report, $a)[0];
        $second = NfsInventory::Shares($report, $b)[0];
        self::assertSame($first['name'], $second['name']);
        self::assertSame([self::EXPORT_A, self::EXPORT_B], [$first['primary_key'], $second['primary_key']]);
        self::assertSame([self::A, self::B], [$first['nas_id'], $second['nas_id']]);
        self::assertSame('/'.self::EXPORT_A, $first['export_path']);
        self::assertSame(0, $first['quota_mib']);
        self::assertNull($second['quota_mib']);
    }

    /**
     * An unreadable share page holds only its cluster's source.
     *
     * @throws \PHPUnit\Framework\ExpectationFailedException If the result differs from the expected value.
     * @throws \RuntimeException If the fixture is invalid.
     * @throws \JsonException If JSON processing fails.
     */
    public function testIncompleteChildScopeNeverWithdrawsItsShares(): void
    {
        $report = self::Report(true);
        self::assertFalse($report['complete']);
        [$a, $b] = NfsInventory::Clusters($report, self::LANS);
        self::assertSame(self::EXPORT_B, NfsInventory::Shares($report, $b)[0]['primary_key']);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Incomplete NFS inventory');
        NfsInventory::Shares($report, $a);
    }

    /**
     * A denied cluster inventory cannot produce a complete empty snapshot.
     *
     * @throws \RuntimeException If the fixture is invalid.
     * @throws \JsonException If JSON processing fails.
     */
    public function testIncompleteRegionalClusterListBlocksExpiry(): void
    {
        $report = self::read(static fn () => throw new InventoryError('forbidden', 403));
        $this->expectExceptionMessage('Incomplete NFS inventory');
        NfsInventory::Clusters($report, self::LANS);
    }

    /**
     * SDK lists can omit items on a confirmed terminal empty page.
     *
     * @throws \PHPUnit\Framework\ExpectationFailedException If the result differs from the expected value.
     * @throws \RuntimeException If the fixture is invalid.
     * @throws \JsonException If JSON processing fails.
     */
    public function testConfirmedEmptyCollectionCanOmitItems(): void
    {
        $report = self::read(static fn ($base, $path) => ['id' => self::A, 'href' => $path, 'type' => 'collection',
            'offset' => 0, 'limit' => 1, '_links' => ['self' => "$base$path", 'next' => null]]);
        self::assertTrue($report['complete']);
        self::assertSame([], NfsInventory::Clusters($report, []));
        self::assertSame('no_parents', $report['scopes'][1]['status']);
    }

    /**
     * A synthetic next link on an empty page is accepted only when it advances within the same resource.
     *
     * @throws \PHPUnit\Framework\ExpectationFailedException If the result differs from the expected value.
     * @throws \BR\IonosCloud\Collector\InventoryError If inventory retrieval fails.
     * @throws \JsonException If JSON processing fails.
     * @throws \RuntimeException If the fixture is invalid.
     */
    public function testOmittedEmptyItemsStillRequireVerifiedContinuation(): void
    {
        foreach (
            [
            self::BASE.'/clusters?offset=1&limit=1' => true,
            '/unrelated?offset=1&limit=1' => false
            ] as $link => $complete
        ) {
            $report = self::read(static fn ($base, $path) => ['id' => self::A, 'href' => $base.$path,
                'type' => 'collection', 'offset' => 0, 'limit' => 1, '_links' => ['next' => $link]]);
            self::assertSame($complete, $report['complete']);
        }
    }

    /**
     * Missing or unknown units never imply a zero or guessed capacity.
     *
     * @throws \PHPUnit\Framework\ExpectationFailedException If the result differs from the expected value.
     * @throws \RuntimeException If the fixture is invalid.
     * @throws \JsonException If JSON processing fails.
     */
    public function testMissingOrUnknownCapacity(): void
    {
        $report = self::Report();
        unset($report['scopes'][0]['items'][0]['attributes']['size']);
        $report['scopes'][0]['items'][1]['attributes']['sizeUnit'] = 'future';
        self::assertSame([null, null], array_column(NfsInventory::Clusters($report, self::LANS), 'capacity_gib'));
    }

    /**
     * A LAN with the same number in another VDC cannot satisfy a missing VDC-local reference.
     *
     * @throws \RuntimeException If the fixture is invalid.
     * @throws \JsonException If JSON processing fails.
     */
    public function testRejectsUnobservedLanInOwningCloud(): void
    {
        $this->expectExceptionMessage('Unresolved LAN or virtual datacenter');
        NfsInventory::Clusters(self::Report(), [self::LANS[1]]);
    }

    /**
     * Read one regional cluster list and its child lists only for enabled NFS sources.
     *
     * @throws \BR\IonosCloud\Collector\InventoryError If inventory retrieval fails.
     * @throws \JsonException If JSON processing fails.
     * @throws \PHPUnit\Framework\Exception If a test assertion cannot be evaluated.
     * @throws \RuntimeException If the fixture is invalid.
     */
    public function testNfsReadPlanFollowsEnabledSources(): void
    {
        $base = 'https://nfs.de-fra.ionos.com';
        $products = Run::SelectedProducts(['ionos_products' => 'compute,nfs',
            'ionos_api_bases' => "https://api.ionos.com/cloudapi/v6,$base"]);
        self::assertArrayNotHasKey('nfs', Run::SyncProducts($products, false));
        $clusters = Run::SyncProducts($products, false, bIncludeNfs: true)['nfs'];
        self::assertSame([$base], $clusters['bases']);
        self::assertSame(['/clusters'], array_keys($clusters['resources']));
        $withShares = Run::SyncProducts($products, false, bIncludeNfs: true, bIncludeNfsShares: true)['nfs'];
        self::assertSame(['/clusters', '/clusters/{clusterId}/shares'], array_keys($withShares['resources']));
    }
}
