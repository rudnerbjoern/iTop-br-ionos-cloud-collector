<?php

/**
 * Exercise the precedence of independent public IPv4 usage observations.
 *
 * @copyright   Copyright (C) 2026 Björn Rudner
 * @license     https://www.gnu.org/licenses/gpl-3.0.en.html
 */

declare(strict_types=1);

namespace BR\IonosCloud\Collector\Tests\Unit\Ipam;

use BR\IonosCloud\Collector\Ipv4Reservations;
use PHPUnit\Framework\TestCase;

require_once __DIR__.'/../../../../collectors/src/Ipv4Reservations.php';

/**
 * Exercise the precedence of independent public IPv4 usage observations.
 *
 * @since 0.3.0
 */
final class ReservedIpv4UsageTest extends TestCase
{
    /**
     * A resource can confirm occupation even when the reservation's consumer field is unavailable.
     *
     * @throws \PHPUnit\Framework\ExpectationFailedException If the result differs from the expected value.
     */
    public function testPublicConsumersAndPrivateAddressSpaces(): void
    {
        $reserved = array_fill_keys(['192.0.2.1', '192.0.2.2', '192.0.2.3', '192.0.2.4', '192.0.2.5'], false);
        $blocks = ['pool' => ['members' => $reserved + ['192.0.2.6' => null, '192.0.2.7' => true]]];
        $nics = [
            ['public' => true, 'hosts' => [4 => ['192.0.2.1' => null]]],
            ['public' => false, 'hosts' => [4 => ['192.0.2.5' => null]]],
        ];
        $gateways = [['public_ips' => ['192.0.2.2']]];
        $balancers = [
            ['listener_public' => true, 'listener_ips' => ['192.0.2.3']],
            ['listener_public' => false, 'listener_ips' => ['192.0.2.5']],
        ];
        $vpn = [['product' => 'vpn', 'template' => '/ipsecgateways', 'complete' => true,
            'items' => [['attributes' => ['gatewayIP' => '192.0.2.4']]]]];
        $result = Ipv4Reservations::WithNetworkUsage($blocks, $nics, $gateways, $balancers, $vpn);
        self::assertSame([true, true, true, true, false, null, true], array_values($result['pool']['members']));
    }

    /**
     * An incomplete balancer page or missing IP cannot prove that a reservation is unused.
     *
     * @throws \PHPUnit\Framework\ExpectationFailedException If the result differs from the expected value.
     */
    public function testClassicBalancerEndpointEvidence(): void
    {
        $blocks = ['pool' => ['members' => ['192.0.2.1' => false, '192.0.2.2' => false]]];
        $scope = ['product' => 'compute', 'template' => '/datacenters/{datacenterId}/loadbalancers',
            'complete' => true, 'items' => [['attributes' => ['ip' => '192.0.2.1']]]];
        foreach (
            [[true, ['ip' => null], false], [true, ['ip' => '2001:db8::1'], null],
            [true, [], null], [false, ['ip' => null], null]] as [$complete, $attributes, $unused]
        ) {
            $observed = $scope;
            $observed['complete'] = $complete;
            $observed['items'][] = ['attributes' => $attributes];
            $result = Ipv4Reservations::WithNetworkUsage($blocks, [], [], [], [$observed]);
            self::assertSame(['192.0.2.1' => true, '192.0.2.2' => $unused], $result['pool']['members']);
        }
    }

    /**
     * Incomplete supporting inventories preserve uncertainty while retaining positive evidence.
     *
     * @throws \PHPUnit\Framework\ExpectationFailedException If the result differs from the expected value.
     */
    public function testPartialUsageEvidence(): void
    {
        $blocks = ['pool' => ['members' => ['192.0.2.1' => false, '192.0.2.2' => true]]];
        $expected = ['192.0.2.1' => null, '192.0.2.2' => true];
        foreach (
            [
            [null, []],
            [[['public' => true, 'hosts' => [4 => null]]], []],
            [[], [['product' => 'vpn', 'template' => '/wireguardgateways', 'complete' => false, 'items' => []]]],
            ] as [$nics, $vpn]
        ) {
            $result = Ipv4Reservations::WithNetworkUsage($blocks, $nics, [], [], $vpn);
            self::assertSame($expected, $result['pool']['members']);
        }
    }
}
