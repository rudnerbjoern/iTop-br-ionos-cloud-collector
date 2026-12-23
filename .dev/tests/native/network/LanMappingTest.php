<?php

/**
 * Reconcile LAN identity and coverage within its owning virtual datacenter.
 *
 * @copyright   Copyright (C) 2026 Björn Rudner
 * @license     https://www.gnu.org/licenses/gpl-3.0.en.html
 */

declare(strict_types=1);

namespace BR\IonosCloud\Collector\Tests\Unit\Network;

use BR\IonosCloud\Collector\LanSync;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

require_once __DIR__.'/../../../../collectors/src/LanSync.php';

/**
 * Reconcile LAN identity and coverage within its owning virtual datacenter.
 *
 * @since 0.3.0
 */
final class LanMappingTest extends TestCase
{
    private const UUID = '1b376ba8-5f5d-40bf-a82b-dfb9eefa0561';
    private const VDC_SCOPE = ['product' => 'compute', 'template' => '/datacenters', 'complete' => true,
        'items' => [['id' => self::UUID]]];
    private const PARENT = ['provider_resource_id' => self::UUID, 'org_id' => 27];
    private const LAN_SCOPE = [
        'product' => 'compute', 'template' => '/datacenters/{datacenterId}/lans',
        'path' => '/datacenters/'.self::UUID.'/lans', 'status' => 'present',
        'complete' => true, 'items' => [['id' => '1', 'attributes' => ['public' => false]]],
    ];

    /**
     * Scope the LAN primary key to its VDC and supply a fallback name for an unnamed LAN.
     *
     * @throws \PHPUnit\Framework\ExpectationFailedException If the result differs from the expected value.
     * @throws \RuntimeException If the fixture is invalid.
     */
    public function testUnnamedPrivateLanKeepsItsOwnerAndLocalIdentity(): void
    {
        $report = ['complete' => true, 'scopes' => [self::VDC_SCOPE, self::LAN_SCOPE]];
        self::assertSame([[
            'primary_key' => self::UUID.'/1', 'cloud_id' => self::UUID,
            'provider_resource_id' => '1', 'name' => 'LAN 1', 'org_id' => 27, 'public' => '0', 'status' => 'production',
        ]], LanSync::Rows($report, [self::PARENT]));
    }

    /** @return iterable<string,array{list<array>}> Examples of incomplete or inconsistent LAN scopes. */
    public static function InvalidLanScopes(): iterable
    {
        yield 'missing scope' => [[]];
        yield 'duplicate scope' => [[self::LAN_SCOPE, self::LAN_SCOPE]];
        yield 'unknown parent' => [[array_replace(self::LAN_SCOPE, ['path' => '/datacenters/other/lans'])]];
        yield 'incomplete scope' => [[array_replace(self::LAN_SCOPE, ['complete' => false])]];
        yield 'missing public flag' => [
            [array_replace(self::LAN_SCOPE, ['items' => [['id' => '1', 'attributes' => []]]])]
        ];
    }

    /**
     * @param list<array> $aScopes LAN inventory for the observed VDC.
     * @throws \RuntimeException If the fixture is invalid.
     */
    #[DataProvider('invalidLanScopes')]
    public function testRejectsInvalidLanScopes(array $aScopes): void
    {
        $this->expectException(RuntimeException::class);
        LanSync::Rows(['complete' => true, 'scopes' => [self::VDC_SCOPE, ...$aScopes]], [self::PARENT]);
    }
}
