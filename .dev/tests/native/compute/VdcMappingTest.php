<?php

/**
 * Map observed datacenters to Cloud rows within their customer and provider scope.
 *
 * @copyright   Copyright (C) 2026 Björn Rudner
 * @license     https://www.gnu.org/licenses/gpl-3.0.en.html
 */

declare(strict_types=1);

namespace BR\IonosCloud\Collector\Tests\Unit\Compute;

use BR\IonosCloud\Collector\Tests\Support\RestResponse;
use BR\IonosCloud\Collector\VdcResolver;
use BR\IonosCloud\Collector\VdcSync;
use PHPUnit\Framework\TestCase;
use RuntimeException;

require_once __DIR__.'/../../../../collectors/src/VdcSync.php';
require_once __DIR__.'/../../support/RestResponse.php';

/**
 * Map observed datacenters to Cloud rows within their customer and provider scope.
 *
 * @since 0.3.0
 */
final class VdcMappingTest extends TestCase
{
    private const UUID = '1b376ba8-5f5d-40bf-a82b-dfb9eefa0561';
    private const ITEM = ['id' => self::UUID, 'attributes' => ['name' => 'VDC', 'location' => 'de/txl']];
    private const VDC_SCOPE = [
        'product' => 'compute',
        'template' => '/datacenters',
        'complete' => true,
        'items' => [self::ITEM]
    ];

    /** Provide only the organization and location of the test provider. */
    private static function ProviderResolver(): VdcResolver
    {
        return new VdcResolver(static fn ($class) => $class === 'Organization'
            ? RestResponse::One($class, 18) : RestResponse::One('Location', 10, ['org_id' => 18, 'name' => 'de/txl']));
    }

    /**
     * The Cloud row carries the provider identity, its owner and the resolved provider location.
     *
     * @throws \PHPUnit\Framework\ExpectationFailedException If the result differs from the expected value.
     * @throws \RuntimeException If the fixture is invalid.
     */
    public function testCloudRowMapsTheOwnedProviderResource(): void
    {
        $rows = VdcSync::Rows(['complete' => true, 'scopes' => [self::VDC_SCOPE]], self::ProviderResolver(), 27, 18);
        self::assertSame([[
            'primary_key' => self::UUID, 'provider_resource_id' => self::UUID, 'name' => 'VDC',
            'org_id' => 27, 'provider_id' => 18, 'location_id' => 10, 'ionos_sec_auth_protection' => 'unknown',
        ]], $rows);
    }

    /**
     * An incomplete inventory must stop VDC row generation.
     *
     * @throws \RuntimeException If the fixture is invalid.
     */
    public function testIncompleteInventoryIsRejected(): void
    {
        $this->expectException(RuntimeException::class);
        VdcSync::Rows(['complete' => false, 'scopes' => [self::VDC_SCOPE]], self::ProviderResolver(), 27, 18);
    }
}
