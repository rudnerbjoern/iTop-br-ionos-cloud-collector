<?php

/**
 * Test that only unambiguous OS classifications reach the native sources.
 *
 * @copyright   Copyright (C) 2026 Björn Rudner
 * @license     https://www.gnu.org/licenses/gpl-3.0.en.html
 */

declare(strict_types=1);

namespace BR\IonosCloud\Collector\Tests\Unit\Compute;

use BR\IonosCloud\Collector\Run;
use BR\IonosCloud\Collector\VmBootImages;
use BR\IonosCloud\Collector\VmOperatingSystems;
use PHPUnit\Framework\TestCase;

require_once __DIR__.'/../../../../collectors/src/Run.php';
require_once __DIR__.'/../../../../collectors/src/VmInventory.php';
require_once __DIR__.'/../../../../collectors/src/VmOperatingSystems.php';

/**
 * Test that only unambiguous OS classifications reach the native sources.
 *
 * @since 0.3.0
 */
final class VmOperatingSystemsTest extends TestCase
{
    /**
     * Disabling the OS catalog skips both auxiliary endpoints in a synchronization run.
     *
     * @throws \BR\IonosCloud\Collector\InventoryError If inventory retrieval fails.
     * @throws \JsonException If JSON processing fails.
     * @throws \PHPUnit\Framework\ExpectationFailedException If the result differs from the expected value.
     * @throws \RuntimeException If the fixture is invalid.
     */
    public function testDisabledCatalogDoesNotRequestImagesOrVolumes(): void
    {
        $products = Run::SelectedProducts(['ionos_products' => 'compute']);
        $withOs = Run::SyncProducts($products, true)['compute']['resources'];
        $withoutOs = Run::SyncProducts($products, false)['compute']['resources'];
        self::assertEqualsCanonicalizing(
            [VmBootImages::IMAGES, VmBootImages::VOLUMES],
            array_keys(array_diff_key($withOs, $withoutOs))
        );
        self::assertSame($withoutOs, array_intersect_key($withOs, $withoutOs));
    }

    /**
     * Multiple VMs reuse a catalog row; conflicting evidence and absent images preserve empty references.
     *
     * @throws \PHPUnit\Framework\ExpectationFailedException If the result differs from the expected value.
     */
    public function testCatalogsReflectOnlyConsistentEvidence(): void
    {
        $base = ['name' => 'ubuntu-server-release', 'imageAliases' => ['ubuntu:stable'], 'licenceType' => 'LINUX'];
        $images = ['vdc' => [
            'first' => $base,
            'second' => $base,
            'rolling' => ['name' => 'ubuntu:stable', 'licenceType' => 'LINUX'],
            'conflicting-version' => array_replace($base, ['imageAliases' => ['older']]),
            'conflicting-family' => array_replace($base, ['licenceType' => 'WINDOWS']),
            'generic-license' => ['licenceType' => 'LINUX'],
        ]];
        $servers = [];
        foreach ([...array_keys($images['vdc']), 'missing'] as $id) {
            $servers[] = ['virtualhost_id' => 'vdc', 'provider_resource_id' => $id];
        }
        $os = VmOperatingSystems::Prepare(
            $servers,
            $images,
            static fn (string $value): ?string => match ($value) {
                'ubuntu-server-release', 'older' => 'Ubuntu server', 'ubuntu:stable' => 'Ubuntu',
                'WINDOWS' => 'Windows', default => null,
            },
            static fn (string $value): ?string => match ($value) {
                'ubuntu-server-release' => '24.04 LTS', 'older' => '22.04 LTS', default => null,
            }
        );
        self::assertSame(
            ['Ubuntu server', 'Ubuntu server', 'Ubuntu', 'Ubuntu server', null, null, null],
            array_column($os['servers'], 'osfamily_id')
        );
        self::assertSame(
            ['24.04 LTS', '24.04 LTS', null, null, null, null, null],
            array_column($os['servers'], 'osversion_id')
        );
        self::assertSame([
            ['primary_key' => 'Ubuntu server', 'name' => 'Ubuntu server'],
            ['primary_key' => 'Ubuntu', 'name' => 'Ubuntu'],
        ], $os['families']);
        self::assertSame(
            [['primary_key' => 'Ubuntu server_24.04 LTS', 'name' => '24.04 LTS', 'osfamily_id' => 'Ubuntu server']],
            $os['versions']
        );
    }
}
