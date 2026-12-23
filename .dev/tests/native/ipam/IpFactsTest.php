<?php

/**
 * Verify address roles and normalization when projecting inventory properties.
 *
 * @copyright   Copyright (C) 2026 Björn Rudner
 * @license     https://www.gnu.org/licenses/gpl-3.0.en.html
 */

declare(strict_types=1);

namespace BR\IonosCloud\Collector\Tests\Unit\Ipam;

use BR\IonosCloud\Collector\IpFacts;
use PHPUnit\Framework\TestCase;

require_once __DIR__.'/../../../../collectors/src/IpFacts.php';

/**
 * Verify address roles and normalization when projecting inventory properties.
 *
 * @since 0.3.0
 */
final class IpFactsTest extends TestCase
{
    /**
     * Address observations preserve their family, normalized address, prefix and role.
     *
     * @throws \PHPUnit\Framework\ExpectationFailedException If the result differs from the expected value.
     */
    public function testIpFactsNormalizeAddressesAndSkipInvalidValues(): void
    {
        $facts = IpFacts::FromAttributes([
            'ips' => ['10.0.0.5', '2001:0db8::1', 'not-an-address'],
            'sourceSubnet' => '10.0.0.0/24',
            'lans' => [['gatewayIps' => ['192.0.2.1/28', '2001:db8::/129']]],
        ]);

        self::assertSame([
            ['field' => 'ips', 'address' => '10.0.0.5', 'family' => 4, 'prefix' => null],
            ['field' => 'ips', 'address' => '2001:db8::1', 'family' => 6, 'prefix' => null],
            ['field' => 'sourceSubnet', 'address' => '10.0.0.0', 'family' => 4, 'prefix' => 24],
            ['field' => 'lans.gatewayIps', 'address' => '192.0.2.1', 'family' => 4, 'prefix' => 28],
        ], $facts);
    }
}
