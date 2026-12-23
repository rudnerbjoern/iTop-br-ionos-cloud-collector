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

require_once __DIR__.'/../../../../collectors/src/Run.php';
require_once __DIR__.'/../../support/CollectorFiles.php';

/**
 * Verify boot image evidence within the same VDC and the same provider snapshot.
 *
 * @since 0.3.0
 */
final class VmBootImagesTest extends TestCase
{
    private const VDC = 'cbfc8d30-edf9-4807-9273-6cd61d0b767d';
    private const VM = '2a1b1ff5-bae6-4623-8e04-7000de5e347f';
    private const SECOND_VM = '8e499359-cfd9-4c16-b652-2aac1e276e01';
    private const VOLUME = '99843977-4c0a-42f3-aa3c-d7e297002f85';
    private const SECOND_VOLUME = 'fe816091-315c-4190-b420-231200f1c84e';
    private const IMAGE = '0f22fdef-0347-4566-ae8a-80c075bebb93';
    private const DC_PATH = '/datacenters/'.self::VDC;

    /**
     * Missing OS evidence on a present VM is distinct from a complete inventory without servers.
     *
     * @throws \PHPUnit\Framework\ExpectationFailedException If the result differs from the expected value.
     * @throws \BR\IonosCloud\Collector\InventoryError If inventory retrieval fails.
     * @throws \JsonException If JSON processing fails.
     * @throws \RuntimeException If the fixture is invalid.
     */
    public function testServerEvidenceForEmptyCatalogLoads(): void
    {
        $calls = [];
        $report = $this->Snapshot($calls);
        self::assertSame(['complete' => true, 'noServers' => false], VmBootImages::CatalogCoverage($report));
        $calls = [];
        $partial = $this->Snapshot($calls, true);
        self::assertSame(['complete' => false, 'noServers' => false], VmBootImages::CatalogCoverage($partial));

        $datacenters = ['product' => 'compute', 'template' => '/datacenters', 'complete' => true, 'items' => []];
        $servers = array_replace($datacenters, ['template' => VmInventory::TEMPLATE]);
        self::assertSame(
            ['complete' => true, 'noServers' => true],
            VmBootImages::CatalogCoverage(['scopes' => [$datacenters, $servers]])
        );
        self::assertSame(
            ['complete' => false, 'noServers' => false],
            VmBootImages::CatalogCoverage(['scopes' => [$datacenters]])
        );
    }

    /**
     * Two distinct boot volumes can point to the same image in a single catalog read.
     *
     * @throws \JsonException If JSON processing fails.
     * @throws \PHPUnit\Framework\ExpectationFailedException If the result differs from the expected value.
     * @throws \BR\IonosCloud\Collector\InventoryError If inventory retrieval fails.
     * @throws \RuntimeException If the fixture is invalid.
     */
    public function testServerUsesOnlyTheDeclaredBootVolumeAndImageProperties(): void
    {
        $calls = [];
        $report = $this->Snapshot($calls);
        $expected = ['name' => 'Ubuntu 24.04', 'imageAliases' => ['ubuntu:24.04'], 'licenceType' => 'LINUX'];
        self::assertSame(
            [self::VDC => [self::VM => $expected, self::SECOND_VM => $expected]],
            VmBootImages::ByServer($report)
        );
        self::assertSame(1, $calls['/images']);
        self::assertSame(1, $calls[self::DC_PATH.'/volumes']);
        self::assertStringNotContainsString('secret-marker', json_encode($report, JSON_THROW_ON_ERROR));
    }

    /**
     * Incomplete image coverage leaves boot OS evidence unresolved while servers are still available.
     *
     * @throws \PHPUnit\Framework\Exception If a test assertion cannot be evaluated.
     * @throws \BR\IonosCloud\Collector\InventoryError If inventory retrieval fails.
     * @throws \JsonException If JSON processing fails.
     * @throws \RuntimeException If the fixture is invalid.
     */
    public function testCatalogFailureDoesNotDiscardServerObservations(): void
    {
        $calls = [];
        $report = $this->Snapshot($calls, true, 'WINDOWS2025');
        self::assertFalse($report['complete']);
        self::assertSame([], VmBootImages::ByServer($report));
        $rows = VmInventory::Rows(
            $report,
            [['provider_resource_id' => self::VDC, 'org_id' => 1]],
            static fn ($error) => self::fail($error)
        );
        self::assertCount(2, $rows);
    }

    /**
     * Unknown snapshots, mounted media, data volumes and another VDC cannot provide guest OS evidence.
     *
     * @throws \PHPUnit\Framework\ExpectationFailedException If the result differs from the expected value.
     * @throws \BR\IonosCloud\Collector\InventoryError If inventory retrieval fails.
     * @throws \JsonException If JSON processing fails.
     * @throws \RuntimeException If the fixture is invalid.
     */
    public function testImageEvidenceCannotBeBorrowedFromAnotherResource(): void
    {
        $calls = [];
        $report = $this->Snapshot($calls);
        $byTemplate = array_column($report['scopes'], null, 'template');
        $volumes = &$byTemplate[VmBootImages::VOLUMES];
        $volumes['items'][0]['attributes']['image'] = self::VDC; // A snapshot absent from the image catalog.
        unset($byTemplate[VmInventory::TEMPLATE]['items'][1]['attributes']['bootVolumeId']);
        $report['scopes'] = array_values($byTemplate);
        self::assertSame([], VmBootImages::ByServer($report));

        $volumes['items'][0]['attributes']['image'] = self::IMAGE;
        $volumes['path'] = '/datacenters/'.self::VM.'/volumes';
        $report['scopes'] = array_values($byTemplate);
        self::assertSame([], VmBootImages::ByServer($report));

        $volumes['path'] = self::DC_PATH.'/volumes';
        $byTemplate[VmBootImages::IMAGES]['items'][0]['attributes']['imageType'] = 'CDROM';
        $report['scopes'] = array_values($byTemplate);
        self::assertSame([], VmBootImages::ByServer($report));
    }

    /**
     * A specific boot-volume licence is eligible only when its original image is absent.
     *
     * @throws \PHPUnit\Framework\ExpectationFailedException If the result differs from the expected value.
     * @throws \BR\IonosCloud\Collector\InventoryError If inventory retrieval fails.
     * @throws \JsonException If JSON processing fails.
     * @throws \RuntimeException If the fixture is invalid.
     */
    public function testVolumeLicenceFallbackRequiresAnUnambiguousBootVolumeAndCompleteCatalog(): void
    {
        $calls = [];
        $report = $this->Snapshot($calls, sVolumeLicence: 'WINDOWS2025');
        $scopes = array_column($report['scopes'], null, 'template');
        $evidence = static fn (array $scopes): array => VmBootImages::ByServer(['scopes' => array_values($scopes)]);
        self::assertSame('Ubuntu 24.04', $evidence($scopes)[self::VDC][self::VM]['name'] ?? null);
        $image = $scopes[VmBootImages::IMAGES]['items'][0];
        $scopes[VmBootImages::IMAGES]['items'][] = $image;
        self::assertSame([], $evidence($scopes));
        $scopes[VmBootImages::IMAGES]['items'] = [];
        self::assertSame([self::VDC => [self::VM => ['bootVolumeLicenceType' => 'WINDOWS2025']]], $evidence($scopes));
        $scopes[VmBootImages::VOLUMES]['items'][] = $scopes[VmBootImages::VOLUMES]['items'][0];
        self::assertSame([], $evidence($scopes));
    }

    /**
     * Build the real reader's projected snapshot from synthetic Cloud API responses.
     *
     * @param array<array-key,mixed> $aCalls
     * @return array<array-key,mixed>
     * @throws \BR\IonosCloud\Collector\InventoryError If inventory retrieval fails.
     * @throws \JsonException If JSON processing fails.
     * @throws \RuntimeException If the fixture is invalid.
     */
    private function Snapshot(array &$aCalls, bool $bIncomplete = false, string $sVolumeLicence = 'LINUX'): array
    {
        $get = static function (string $base, string $path) use (&$aCalls, $bIncomplete, $sVolumeLicence): array {
            $aCalls[$path] = ($aCalls[$path] ?? 0) + 1;
            $items = match ($path) {
                '/datacenters' => [['id' => self::VDC]],
                '/images' => $bIncomplete ? throw new InventoryError('forbidden', 403) : [
                    ['id' => self::IMAGE, 'properties' => [
                        'name' => 'Ubuntu 24.04', 'imageAliases' => ['ubuntu:24.04'], 'licenceType' => 'LINUX',
                        'imageType' => 'HDD', 'description' => 'secret-marker',
                    ]],
                ],
                self::DC_PATH.'/servers' => [
                    ['id' => self::VM, 'properties' => [
                        'name' => 'One', 'type' => 'ENTERPRISE', 'bootVolume' => [
                            'id' => self::VOLUME,
                            'href' => 'secret-marker'
                        ],
                    ]],
                    ['id' => self::SECOND_VM, 'properties' => [
                        'name' => 'Two', 'type' => 'ENTERPRISE', 'bootVolume' => ['id' => self::SECOND_VOLUME],
                    ]],
                ],
                self::DC_PATH.'/volumes' => [
                    [
                        'id' => self::VOLUME,
                        'properties' => [
                            'image' => self::IMAGE,
                            'licenceType' => $sVolumeLicence,
                            'imagePassword' => 'secret-marker'
                        ]
                    ],
                    ['id' => self::SECOND_VOLUME, 'properties' => ['image' => self::IMAGE]],
                ],
                default => self::fail("Unexpected request $path"),
            };
            return ['items' => $items, 'totalCount' => count($items)];
        };
        $plan = CollectorFiles::Resources()['compute'];
        $plan['resources'] = array_intersect_key($plan['resources'], array_flip([
            '/datacenters', VmBootImages::IMAGES, VmInventory::TEMPLATE, VmBootImages::VOLUMES,
        ]));
        $plan['resources'][VmInventory::TEMPLATE]['serverSync'] = true;
        return (new Inventory($get))->Collect(['compute' => $plan]);
    }
}
