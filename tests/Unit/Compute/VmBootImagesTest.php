<?php

/**
 * Verify boot image evidence within the same VDC and the same provider snapshot.
 *
 * @copyright   Copyright (C) 2026 Björn Rudner
 * @license     https://www.gnu.org/licenses/gpl-3.0.en.html
 */

declare(strict_types=1);

namespace BR\IonosCloud\Collector\Tests\Unit\Compute;

use BR\IonosCloud\Collector\Inventory;
use BR\IonosCloud\Collector\InventoryError;
use BR\IonosCloud\Collector\Tests\Support\CollectorFiles;
use BR\IonosCloud\Collector\VmBootImages;
use BR\IonosCloud\Collector\VmInventory;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../../collectors/src/Run.php';
require_once __DIR__ . '/../../Support/CollectorFiles.php';

/** Verify boot image evidence within the same VDC and the same provider snapshot. */
final class VmBootImagesTest extends TestCase
{
    private const VDC = 'cbfc8d30-edf9-4807-9273-6cd61d0b767d';
    private const VM = '2a1b1ff5-bae6-4623-8e04-7000de5e347f';
    private const SECOND_VM = '8e499359-cfd9-4c16-b652-2aac1e276e01';
    private const VOLUME = '99843977-4c0a-42f3-aa3c-d7e297002f85';
    private const SECOND_VOLUME = 'fe816091-315c-4190-b420-231200f1c84e';
    private const IMAGE = '0f22fdef-0347-4566-ae8a-80c075bebb93';
    private const DC_PATH = '/datacenters/' . self::VDC;

    /** Missing OS evidence on a present VM is distinct from a complete inventory without servers. */
    public function testServerEvidenceForEmptyCatalogLoads(): void
    {
        $calls = [];
        $report = $this->snapshot($calls);
        self::assertSame(['complete' => true, 'noServers' => false], VmBootImages::catalogCoverage($report));
        $calls = [];
        $partial = $this->snapshot($calls, true);
        self::assertSame(['complete' => false, 'noServers' => false], VmBootImages::catalogCoverage($partial));

        $datacenters = ['product' => 'compute', 'template' => '/datacenters', 'complete' => true, 'items' => []];
        $servers = array_replace($datacenters, ['template' => VmInventory::TEMPLATE]);
        self::assertSame(['complete' => true, 'noServers' => true], VmBootImages::catalogCoverage(['scopes' => [$datacenters, $servers]]));
        self::assertSame(['complete' => false, 'noServers' => false], VmBootImages::catalogCoverage(['scopes' => [$datacenters]]));
    }

    /** Two distinct boot volumes can point to the same image in a single catalog read. */
    public function testServerUsesOnlyTheDeclaredBootVolumeAndImageProperties(): void
    {
        $calls = [];
        $report = $this->snapshot($calls);
        $expected = ['name' => 'Ubuntu 24.04', 'imageAliases' => ['ubuntu:24.04'], 'licenceType' => 'LINUX'];
        self::assertSame([self::VDC => [self::VM => $expected, self::SECOND_VM => $expected]], VmBootImages::byServer($report));
        self::assertSame(1, $calls['/images']);
        self::assertSame(1, $calls[self::DC_PATH . '/volumes']);
        self::assertStringNotContainsString('secret-marker', json_encode($report, JSON_THROW_ON_ERROR));
    }

    /** Incomplete image coverage leaves boot OS evidence unresolved while servers are still available. */
    public function testCatalogFailureDoesNotDiscardServerObservations(): void
    {
        $calls = [];
        $report = $this->snapshot($calls, true, 'WINDOWS2025');
        self::assertFalse($report['complete']);
        self::assertSame([], VmBootImages::byServer($report));
        $rows = VmInventory::rows($report, [['provider_resource_id' => self::VDC, 'org_id' => 1]],
            static fn ($error) => self::fail($error));
        self::assertCount(2, $rows);
    }

    /** Unknown snapshots, mounted media, data volumes and another VDC cannot provide guest OS evidence. */
    public function testImageEvidenceCannotBeBorrowedFromAnotherResource(): void
    {
        $calls = [];
        $report = $this->snapshot($calls);
        $byTemplate = array_column($report['scopes'], null, 'template');
        $volumes = &$byTemplate[VmBootImages::VOLUMES];
        $volumes['items'][0]['attributes']['image'] = self::VDC; // A snapshot absent from the image catalog.
        unset($byTemplate[VmInventory::TEMPLATE]['items'][1]['attributes']['bootVolumeId']);
        $report['scopes'] = array_values($byTemplate);
        self::assertSame([], VmBootImages::byServer($report));

        $volumes['items'][0]['attributes']['image'] = self::IMAGE;
        $volumes['path'] = '/datacenters/' . self::VM . '/volumes';
        $report['scopes'] = array_values($byTemplate);
        self::assertSame([], VmBootImages::byServer($report));

        $volumes['path'] = self::DC_PATH . '/volumes';
        $byTemplate[VmBootImages::IMAGES]['items'][0]['attributes']['imageType'] = 'CDROM';
        $report['scopes'] = array_values($byTemplate);
        self::assertSame([], VmBootImages::byServer($report));
    }

    /** A specific boot-volume licence is eligible only when its original image is absent. */
    public function testVolumeLicenceFallbackRequiresAnUnambiguousBootVolumeAndCompleteCatalog(): void
    {
        $calls = [];
        $report = $this->snapshot($calls, volumeLicence: 'WINDOWS2025');
        $scopes = array_column($report['scopes'], null, 'template');
        $evidence = static fn (array $scopes): array => VmBootImages::byServer(['scopes' => array_values($scopes)]);
        self::assertSame('Ubuntu 24.04', $evidence($scopes)[self::VDC][self::VM]['name']);
        $image = $scopes[VmBootImages::IMAGES]['items'][0];
        $scopes[VmBootImages::IMAGES]['items'][] = $image;
        self::assertSame([], $evidence($scopes));
        $scopes[VmBootImages::IMAGES]['items'] = [];
        self::assertSame([self::VDC => [self::VM => ['bootVolumeLicenceType' => 'WINDOWS2025']]], $evidence($scopes));
        $scopes[VmBootImages::VOLUMES]['items'][] = $scopes[VmBootImages::VOLUMES]['items'][0];
        self::assertSame([], $evidence($scopes));
    }

    /** Build the real reader's projected snapshot from synthetic Cloud API responses. */
    private function snapshot(array &$calls, bool $incomplete = false, string $volumeLicence = 'LINUX'): array
    {
        $get = static function (string $base, string $path) use (&$calls, $incomplete, $volumeLicence): array {
            $calls[$path] = ($calls[$path] ?? 0) + 1;
            $items = match ($path) {
                '/datacenters' => [['id' => self::VDC]],
                '/images' => $incomplete ? throw new InventoryError('forbidden', 403) : [
                    ['id' => self::IMAGE, 'properties' => [
                        'name' => 'Ubuntu 24.04', 'imageAliases' => ['ubuntu:24.04'], 'licenceType' => 'LINUX',
                        'imageType' => 'HDD', 'description' => 'secret-marker',
                    ]],
                ],
                self::DC_PATH . '/servers' => [
                    ['id' => self::VM, 'properties' => [
                        'name' => 'One', 'type' => 'ENTERPRISE', 'bootVolume' => ['id' => self::VOLUME, 'href' => 'secret-marker'],
                    ]],
                    ['id' => self::SECOND_VM, 'properties' => [
                        'name' => 'Two', 'type' => 'ENTERPRISE', 'bootVolume' => ['id' => self::SECOND_VOLUME],
                    ]],
                ],
                self::DC_PATH . '/volumes' => [
                    ['id' => self::VOLUME, 'properties' => ['image' => self::IMAGE, 'licenceType' => $volumeLicence, 'imagePassword' => 'secret-marker']],
                    ['id' => self::SECOND_VOLUME, 'properties' => ['image' => self::IMAGE]],
                ],
                default => self::fail("Unexpected request $path"),
            };
            return ['items' => $items, 'totalCount' => count($items)];
        };
        $plan = CollectorFiles::resources()['compute'];
        $plan['resources'] = array_intersect_key($plan['resources'], array_flip([
            '/datacenters', VmBootImages::IMAGES, VmInventory::TEMPLATE, VmBootImages::VOLUMES,
        ]));
        $plan['resources'][VmInventory::TEMPLATE]['serverSync'] = true;
        return (new Inventory($get))->collect(['compute' => $plan]);
    }
}
