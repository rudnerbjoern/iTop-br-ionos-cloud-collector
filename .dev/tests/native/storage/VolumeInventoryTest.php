<?php

/**
 * Verify block volume inventory, VM attachment mapping and synchronization sources.
 *
 * @copyright   Copyright (C) 2026 Björn Rudner
 * @license     https://www.gnu.org/licenses/gpl-3.0.en.html
 */

declare(strict_types=1);

namespace BR\IonosCloud\Collector\Tests\Unit\Storage;

use BR\IonosCloud\Collector\Inventory;
use BR\IonosCloud\Collector\InventoryError;
use BR\IonosCloud\Collector\Run;
use BR\IonosCloud\Collector\Tests\Support\CollectorFiles;
use BR\IonosCloud\Collector\VmBootImages;
use BR\IonosCloud\Collector\VmInventory;
use BR\IonosCloud\Collector\VolumeInventory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

require_once __DIR__.'/../../../../collectors/src/Run.php';
require_once __DIR__.'/../../support/CollectorFiles.php';

/**
 * Test block volumes and VM attachments using paginated provider responses and the deployed source definitions.
 *
 * @since 0.3.0
 */
final class VolumeInventoryTest extends TestCase
{
    private const CLOUD = 'c0d8e17a-117c-46c1-8c09-32aab3a40401';
    private const A = 'c0d8e17a-117c-46c1-8c09-32aab3a40402';
    private const B = 'c0d8e17a-117c-46c1-8c09-32aab3a40403';
    private const DISK = 'c0d8e17a-117c-46c1-8c09-32aab3a40404';
    private const DETACHED = 'c0d8e17a-117c-46c1-8c09-32aab3a40405';
    private const VDCS = [['provider_resource_id' => self::CLOUD, 'org_id' => 17]];
    private const SERVERS = [
        ['provider_resource_id' => self::A, 'virtualhost_id' => self::CLOUD],
        ['provider_resource_id' => self::B, 'virtualhost_id' => self::CLOUD],
    ];

    /**
     * Read actual selected volume routes, one row per page, and record provider calls by offset.
     *
     * @param array<array-key,mixed> $aAttached
     * @param array<array-key,mixed> $aCalls
     * @return array<array-key,mixed>
     * @throws \BR\IonosCloud\Collector\InventoryError If inventory retrieval fails.
     * @throws \JsonException If JSON processing fails.
     * @throws \RuntimeException If the fixture is invalid.
     */
    private static function Observe(
        array $aAttached,
        array &$aCalls,
        bool $bOs = false,
        ?string $failPath = null,
        string $sStorageClass = 'SSD Standard'
    ): array {
        $base = '/datacenters/'.self::CLOUD;
        $records = [
            '/datacenters' => [['id' => self::CLOUD]],
            "$base/servers" => [['id' => self::A], ['id' => self::B]],
            "$base/volumes" => [
                [
                    'id' => self::DISK,
                    'type' => 'volume',
                    'properties' => ['size' => 12.5, 'name' => 'Data', 'type' => $sStorageClass]
                ],
                ['id' => self::DETACHED, 'type' => 'volume', 'properties' => ['size' => 2]],
            ],
            '/images' => [],
        ];
        foreach ([self::A, self::B] as $server) {
            $records["$base/servers/$server/volumes"] = array_map(
                static fn ($id) => ['id' => $id],
                $aAttached[$server] ?? []
            );
        }
        $get = static function ($origin, $path, $query) use ($records, &$aCalls, $failPath): array {
            $offset = $query['offset'] ?? 0;
            $aCalls[$path][] = $offset;
            if ($failPath === $path && $offset === 1) {
                throw new InventoryError('forbidden');
            }
            return ['totalCount' => count($records[$path]), 'items' => array_slice($records[$path], $offset, 1)];
        };
        $plan = Run::SyncProducts(
            Run::SelectedProducts(['ionos_products' => 'compute']),
            $bOs,
            bIncludeVolumes: true,
            bIncludeAttachments: true
        );
        $routes = [
            '/datacenters',
            VmInventory::TEMPLATE,
            VmBootImages::VOLUMES,
            VolumeInventory::ATTACHMENTS,
            VmBootImages::IMAGES
        ];
        $compute = $plan['compute'] ?? self::fail('Missing Compute plan.');
        $plan['compute'] = $compute;
        $plan['compute']['resources'] = array_intersect_key($compute['resources'], array_flip($routes));
        return (new Inventory($get, 1))->Collect($plan);
    }

    /**
     * A single allowlisted contract read supplies unit CIs and the external provisioning key.
     *
     * @throws \BR\IonosCloud\Collector\InventoryError If inventory retrieval fails.
     * @throws \JsonException If JSON processing fails.
     * @throws \PHPUnit\Framework\Exception If a test assertion cannot be evaluated.
     * @throws \RuntimeException If the fixture is invalid.
     */
    public function testBackupUnitProjectionAndVolumeAssignments(): void
    {
        $base = '/datacenters/'.self::CLOUD;
        $calls = [];
        $data = [
            '/datacenters' => [['id' => self::CLOUD]],
            '/backupunits' => [
                ['id' => self::A, 'properties' => ['name' => 'Primary', 'email' => 'ops@example.org',
                    'password' => 'excluded fixture value', 'state' => 'BUSY'], 'metadata' => ['state' => 'AVAILABLE']],
                ['id' => self::B, 'properties' => ['name' => 'Unused']],
            ],
            "$base/volumes" => [
                ['id' => self::DISK, 'properties' => ['backupunitId' => strtoupper(self::A)]],
                ['id' => self::DETACHED, 'properties' => ['backupunitId' => self::CLOUD, 'size' => 100]],
            ],
        ];
        $get = static function ($origin, $path) use (&$calls, $data): array {
            $calls[] = $path;
            return ['items' => $data[$path], 'totalCount' => count($data[$path])];
        };
        $plan = Run::SyncProducts(
            Run::SelectedProducts(['ionos_products' => 'compute']),
            false,
            bIncludeVolumes: true,
            bIncludeBackupUnits: true
        );
        $routes = ['/datacenters', '/backupunits', VmBootImages::VOLUMES];
        $compute = $plan['compute'] ?? self::fail('Missing Compute plan.');
        $plan['compute'] = $compute;
        $plan['compute']['resources'] = array_intersect_key($compute['resources'], array_flip($routes));
        $report = (new Inventory($get, 100))->Collect($plan);
        self::assertEqualsCanonicalizing(['/backupunits', '/datacenters', "$base/volumes"], $calls);
        self::assertStringNotContainsString('excluded fixture value', json_encode($report, JSON_THROW_ON_ERROR));
        $units = VolumeInventory::BackupUnits($report, 17);
        self::assertSame(['primary_key' => self::A, 'provider_resource_id' => self::A, 'org_id' => 17,
            'name' => 'Primary', 'email' => 'ops@example.org', 'status' => 'production'], $units[self::A]);
        self::assertNull($units[self::B]['email']);
        $warnings = [];
        $volumes = VolumeInventory::Volumes(
            $report,
            self::VDCS,
            $units,
            static function ($warning) use (&$warnings): void {
                $warnings[] = $warning;
            }
        );
        self::assertSame([self::A, null], array_column($volumes, 'backup_unit_id'));
        self::assertSame('100', $volumes[1]['capacity_gb']);
        self::assertCount(1, $warnings);
        self::assertStringContainsString(self::DETACHED, $warnings[0]);
        self::assertStringContainsString(self::CLOUD, $warnings[0]);
        self::assertSame([null, null], array_column(VolumeInventory::Volumes($report, self::VDCS), 'backup_unit_id'));
    }

    /**
     * Incomplete coverage cannot masquerade as an authoritative empty unit inventory.
     *
     * @throws \RuntimeException If the fixture is invalid.
     */
    public function testIncompleteBackupUnitsCannotRetireCis(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Incomplete IONOS backup unit inventory at /backupunits');
        VolumeInventory::BackupUnits(['scopes' => [['product' => 'compute', 'template' => '/backupunits',
            'path' => '/backupunits', 'complete' => false, 'status' => 'forbidden', 'items' => []]]], 17);
    }

    /**
     * Boot detection consumes the same VDC listing while detached disks have no fabricated link or storage class.
     *
     * @throws \PHPUnit\Framework\ExpectationFailedException If the result differs from the expected value.
     * @throws \RuntimeException If the fixture is invalid.
     * @throws \JsonException If JSON processing fails.
     */
    public function testBothPhasesUseOneInventoryWithAndWithoutOsDetection(): void
    {
        foreach ([false, true] as $os) {
            $calls = [];
            $storageClass = $os ? 'SSD Premium' : 'SSD Standard';
            $report = self::Observe([self::A => [self::DISK]], $calls, $os, sStorageClass: $storageClass);
            $volumes = VolumeInventory::Volumes($report, self::VDCS);
            $rows = VolumeInventory::Attachments($report, self::SERVERS, $volumes);
            if ($os) {
                VmBootImages::ByServer($report);
            }
            self::assertSame($os, isset($calls['/images']));
            self::assertSame([0, 1], $calls['/datacenters/'.self::CLOUD.'/volumes']);
            self::assertSame([self::DISK, self::DETACHED], array_column($volumes, 'primary_key'));
            self::assertSame(['12.5', '2'], array_column($volumes, 'capacity_gb'));
            self::assertSame([$storageClass, null], array_column($volumes, 'storage_class'));
            self::assertSame(['production', 'production'], array_column($volumes, 'status'));
            self::assertSame([['primary_key' => self::DISK.'/'.self::A, 'volume_id' => self::DISK,
                'virtualmachine_id' => self::A]], $rows);
        }
    }

    /**
     * A disk move changes only the endpoint pair and a fully detached server set produces an authoritative empty
     * source.
     *
     * @throws \PHPUnit\Framework\ExpectationFailedException If the result differs from the expected value.
     * @throws \RuntimeException If the fixture is invalid.
     * @throws \JsonException If JSON processing fails.
     */
    public function testDetachAndMoveKeepTheVolumeReplica(): void
    {
        foreach ([self::A, self::B, null] as $server) {
            $calls = [];
            $report = self::Observe($server === null ? [] : [$server => [self::DISK]], $calls);
            $volumes = VolumeInventory::Volumes($report, self::VDCS);
            self::assertSame(self::DISK, $volumes[0]['primary_key']);
            $rows = VolumeInventory::Attachments($report, self::SERVERS, $volumes);
            self::assertSame($server === null ? [] : [self::DISK.'/'.$server], array_column($rows, 'primary_key'));
        }
    }

    /**
     * A partial volume list cannot authorize expiry, even if the first page contains valid volumes.
     *
     * @throws \PHPUnit\Framework\ExpectationFailedException If the result differs from the expected value.
     * @throws \RuntimeException If the fixture is invalid.
     * @throws \JsonException If JSON processing fails.
     */
    public function testFailedSecondVdcPageBlocksVolumeSource(): void
    {
        $calls = [];
        $path = '/datacenters/'.self::CLOUD.'/volumes';
        $report = self::Observe([], $calls, failPath: $path);
        self::assertSame([0, 1], $calls[$path]);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage($path.' (forbidden)');
        VolumeInventory::Volumes($report, self::VDCS);
    }

    /**
     * Partial membership pages and contradictory owners fail the link source while the volume CI source stays complete.
     *
     * @param array<array-key,mixed> $aMembership
     * @throws \PHPUnit\Framework\Exception If a test assertion cannot be evaluated.
     * @throws \RuntimeException If the fixture is invalid.
     * @throws \JsonException If JSON processing fails.
     */
    #[DataProvider('unsafeMemberships')]
    public function testUnsafeMembershipsBlockTheFullAttachmentLoad(
        array $aMembership,
        ?string $failed,
        string $sReason
    ): void {
        $calls = [];
        $report = self::Observe($aMembership, $calls, failPath: $failed);
        $volumes = VolumeInventory::Volumes($report, self::VDCS);
        self::assertCount(2, $volumes);
        if ($failed !== null) {
            self::assertSame([0, 1], $calls[$failed]);
        }
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage($sReason);
        VolumeInventory::Attachments($report, self::SERVERS, $volumes);
    }

    /**
     * Provider evidence that cannot establish a single consistent set of attachments.
     *
     * @return iterable<array<mixed>>
     */
    public static function UnsafeMemberships(): iterable
    {
        $path = '/datacenters/'.self::CLOUD.'/servers/'.self::A.'/volumes';
        yield 'failed second server-volume page' => [
            [self::A => [self::DISK, self::DETACHED]],
            $path,
            "$path (forbidden)"
        ];
        yield 'two servers list one disk' => [
            [self::A => [self::DISK], self::B => [self::DISK]],
            null,
            'Conflicting attachment'
        ];
        yield 'volume outside VDC inventory' => [[self::B => [self::CLOUD]], null, 'Unknown IONOS volume'];
    }

    /**
     * Inspect the native keys, update rules and disappearance policies alongside the emitted replica keys.
     *
     * @throws \PHPUnit\Framework\ExpectationFailedException If the result differs from the expected value.
     * @throws \JsonException If JSON processing fails.
     * @throws \RuntimeException If the fixture is invalid.
     */
    public function testNativeSourceDefinitions(): void
    {
        $volume = CollectorFiles::Source('BlockVolumeCollector');
        $link = CollectorFiles::Source('VolumeAttachmentCollector');
        $unit = CollectorFiles::Source('BackupUnitCollector');
        self::assertSame('CloudBackupUnit', $unit['scope_class']);
        self::assertSame(['update', 'status:obsolete'], [$unit['delete_policy'], $unit['delete_policy_update']]);
        $unitAttributes = array_column($unit['attribute_list'], null, 'attcode');
        self::assertSame(['provider_resource_id', 'name', 'org_id', 'status', 'email'], array_keys($unitAttributes));
        self::assertSame(['master_locked'], array_values(array_unique(array_column($unitAttributes, 'update_policy'))));
        self::assertSame('1', $unitAttributes['provider_resource_id']['reconcile']);
        $assignment = array_column($volume['attribute_list'], null, 'attcode')['backup_unit_id'];
        self::assertSame('provider_resource_id', $assignment['reconciliation_attcode']);
        self::assertSame('master_locked', $assignment['update_policy']);
        self::assertSame('update', $volume['delete_policy']);
        self::assertSame('status:obsolete', $volume['delete_policy_update']);
        self::assertSame(
            'master_locked',
            array_column($volume['attribute_list'], 'update_policy', 'attcode')['provider_resource_id']
        );
        self::assertSame('delete', $link['delete_policy']);
        self::assertSame(
            ['volume_id' => 'provider_resource_id', 'virtualmachine_id' => 'provider_resource_id'],
            array_column($link['attribute_list'], 'reconciliation_attcode', 'attcode')
        );
    }
}
