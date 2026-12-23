<?php

/**
 * Verify regional IPsec and WireGuard gateway inventory and completeness checks.
 *
 * @copyright   Copyright (C) 2026 Björn Rudner
 * @license     https://www.gnu.org/licenses/gpl-3.0.en.html
 */

declare(strict_types=1);

namespace BR\IonosCloud\Collector\Tests\Unit\Vpn;

use BR\IonosCloud\Collector\Inventory;
use BR\IonosCloud\Collector\InventoryError;
use BR\IonosCloud\Collector\VpnInventory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

require_once __DIR__.'/../../../../collectors/src/IonosApi.php';
require_once __DIR__.'/../../../../collectors/src/Inventory.php';
require_once __DIR__.'/../../../../collectors/src/VpnInventory.php';

/**
 * Verify regional IPsec and WireGuard gateway inventory and completeness checks.
 *
 * @since 0.3.0
 */
final class VpnInventoryTest extends TestCase
{
    private const BASE = 'https://vpn.de-txl.ionos.com';
    private const VDC = 'aaaa0000-0000-4000-8000-123456789abc';
    private const OTHER = 'bbbb0000-0000-4000-8000-123456789abc';

    /**
     * One regional gateway with LAN connections, a public endpoint and interface addresses.
     *
     * @return array<array-key,mixed>
     */
    private static function WireGuard(): array
    {
        return ['id' => 'gateway-1', 'metadata' => ['status' => 'AVAILABLE', 'publicKey' => 'discarded'],
            'properties' => ['name' => 'WireGuard fixture', 'gatewayIP' => '203.0.113.11', 'listenPort' => 51820,
                'interfaceIPv4CIDR' => '172.16.0.1/30', 'interfaceIPv6CIDR' => '2001:DB8::6/64',
                'connections' => [['datacenterId' => self::VDC, 'lanId' => '2', 'ipv4CIDR' => '10.20.0.8/24',
                    'ipv6CIDR' => '2001:db8:20::8/64', 'privateKey' => 'discarded']],
                'peers' => ['discarded']]];
    }

    /**
     * Return an IPsec gateway from the fixture VDC with its own resource ID and IKE version.
     *
     * @return array<array-key,mixed>
     */
    private static function Ipsec(): array
    {
        return ['id' => 'ipsec-2', 'properties' => [
            'name' => 'IPsec fixture', 'gatewayIP' => '203.0.113.12', 'version' => 'IKEv2',
            'connections' => [['datacenterId' => self::VDC, 'lanId' => '2', 'ipv4CIDR' => '10.20.0.9/24']],
        ]];
    }

    /**
     * Read the two protocol-specific resource lists as independent provider observations.
     *
     * @return array<array-key,mixed>
     * @throws \BR\IonosCloud\Collector\InventoryError If inventory retrieval fails.
     * @throws \RuntimeException If the fixture is invalid.
     */
    private static function GatewayReport(): array
    {
        return (new Inventory(static fn (string $base, string $path) =>
            ['totalCount' => 1, 'items' => [$path === '/ipsecgateways' ? self::Ipsec() : self::WireGuard()]]))
            ->Collect(self::Plan('/ipsecgateways', '/wireguardgateways'));
    }

    /**
     * A complete empty protocol and a failed protocol produce the same rows but different source coverage.
     *
     * @throws \PHPUnit\Framework\Exception If a test assertion cannot be evaluated.
     * @throws \BR\IonosCloud\Collector\InventoryError If inventory retrieval fails.
     * @throws \RuntimeException If the fixture is invalid.
     */
    public function testEmptyAndFailedProtocolsRemainDistinct(): void
    {
        $report = self::GatewayReport();
        foreach ($report['scopes'] as &$scope) {
            $scope['items'] = [];
            $scope['status'] = 'empty';
        }
        unset($scope);
        $report['scopes'][0]['complete'] = false;
        $report['scopes'][0]['status'] = 'forbidden';
        $errors = [];
        $incomplete = [];
        $rows = VpnInventory::Snapshot($report, [], [], static function (string $message) use (&$errors): void {
            $errors[] = $message;
        }, self::fail(...), ['ipsec', 'wireguard'], $incomplete);
        self::assertSame([], $rows);
        self::assertSame(['ipsec' => true], $incomplete);
        self::assertCount(1, $errors);

        $report['scopes'][0]['complete'] = true;
        $report['scopes'][0]['status'] = 'empty';
        self::assertSame(
            [],
            VpnInventory::Snapshot(
                $report,
                [],
                [],
                self::fail(...),
                self::fail(...),
                ['ipsec', 'wireguard'],
                $incomplete
            )
        );
        self::assertSame([], $incomplete);

        array_pop($report['scopes']);
        $errors = [];
        VpnInventory::Snapshot($report, [], [], static function (string $message) use (&$errors): void {
            $errors[] = $message;
        }, self::fail(...), ['ipsec', 'wireguard'], $incomplete);
        self::assertSame(['wireguard' => true], $incomplete);
        self::assertSame(['Missing IONOS VPN wireguard inventory.'], $errors);
    }

    /**
     * Losing sight of one VDC must not suppress a peer gateway from the same regional list.
     *
     * @throws \PHPUnit\Framework\Exception If a test assertion cannot be evaluated.
     * @throws \BR\IonosCloud\Collector\InventoryError If inventory retrieval fails.
     * @throws \RuntimeException If the fixture is invalid.
     */
    public function testMissingVdcWarnsOnceAndKeepsSameScopePeer(): void
    {
        $report = self::GatewayReport();
        foreach ($report['scopes'] as $index => $scope) {
            $hidden = $scope['items'][0];
            $hidden['id'] = 'hidden-'.$hidden['id'];
            $hidden['attributes']['connections'][0]['datacenterId'] = self::OTHER;
            $hidden['attributes']['connections'][] = array_replace(
                $hidden['attributes']['connections'][0],
                ['lanId' => '3']
            );
            array_unshift($report['scopes'][$index]['items'], $hidden);
        }
        $warnings = [];
        $rows = VpnInventory::Snapshot(
            $report,
            [['provider_resource_id' => self::VDC]],
            [['cloud_id' => self::VDC, 'provider_resource_id' => 2]],
            self::fail(...),
            static function (string $message) use (&$warnings): void {
                $warnings[] = $message;
            }
        );
        self::assertSame(['ipsec-2', 'gateway-1'], array_column($rows, 'id'));
        self::assertCount(2, $warnings);
        foreach (
            [
            'de-txl/ipsec: Skipping gateway hidden-ipsec-2',
            'de-txl/wireguard: Skipping gateway hidden-gateway-1'
            ] as $i => $expected
        ) {
            self::assertStringContainsString($expected, $warnings[$i]);
            self::assertStringContainsString(self::OTHER, $warnings[$i]);
        }
    }

    /**
     * Use the supplied gateway paths in one regional VPN read plan.
     *
     * @return array<string,array{bases:list<string>,resources:array<string,array<mixed>>}>
     */
    private static function Plan(string ...$sPaths): array
    {
        return ['vpn' => ['bases' => [self::BASE], 'resources' => array_fill_keys($sPaths, ['offset' => true])]];
    }

    /**
     * Route each gateway to its concrete type while keeping its VDC-scoped identity.
     *
     * @throws \PHPUnit\Framework\Exception If a test assertion cannot be evaluated.
     * @throws \BR\IonosCloud\Collector\InventoryError If inventory retrieval fails.
     * @throws \RuntimeException If the fixture is invalid.
     */
    public function testSnapshotUsesVdcAndGatewayIdAndRejectsDuplicateScopes(): void
    {
        $report = self::GatewayReport();
        $vdcs = [['provider_resource_id' => self::VDC]];
        $lans = [['cloud_id' => self::VDC, 'provider_resource_id' => 2]];
        $errors = [];
        $error = static function (string $message) use (&$errors): void {
            $errors[] = $message;
        };
        $rows = VpnInventory::Snapshot($report, $vdcs, $lans, $error, self::fail(...));
        self::assertSame([], $errors);
        self::assertSame(['ipsec', 'wireguard'], array_column($rows, 'protocol'));
        self::assertSame('IKEv2', $rows[0]['fields']['ike_version']);
        self::assertEqualsCanonicalizing(
            ['name', 'description', 'ionos_tier', 'ike_version'],
            array_keys($rows[0]['fields'])
        );
        self::assertEqualsCanonicalizing(
            ['name', 'description', 'ionos_tier', 'listen_port'],
            array_keys($rows[1]['fields'])
        );
        self::assertSame([self::VDC.'/ipsec-2', self::VDC.'/gateway-1'], array_column($rows, 'key'));
        self::assertSame(['de-txl/ipsec', 'de-txl/wireguard'], array_column($rows, 'scope'));
        $report['scopes'][] = $report['scopes'][0];
        $rows = VpnInventory::Snapshot($report, $vdcs, $lans, $error, self::fail(...));
        self::assertSame([self::VDC.'/gateway-1'], array_column($rows, 'key'));
        self::assertCount(1, $errors);
        self::assertStringContainsString('de-txl/ipsec: Duplicate VPN collection', implode(' ', $errors));
    }

    /**
     * The same gateway ID in two clouds denotes two CIs. A conflicting observation of one CI is ambiguous.
     *
     * @throws \PHPUnit\Framework\ExpectationFailedException If the result differs from the expected value.
     * @throws \PHPUnit\Framework\GeneratorNotSupportedException If the assertion receives a generator.
     * @throws \BR\IonosCloud\Collector\InventoryError If inventory retrieval fails.
     * @throws \RuntimeException If the fixture is invalid.
     */
    public function testRegionalReadsRespectVdcIdentity(): void
    {
        $report = self::GatewayReport();
        $frankfurt = $report['scopes'][0];
        $frankfurt['base'] = 'https://vpn.de-fra.ionos.com';
        $frankfurt['items'][0]['attributes']['connections'][0]['datacenterId'] = self::OTHER;
        $report['scopes'][] = $frankfurt;
        $vdcs = [['provider_resource_id' => self::VDC], ['provider_resource_id' => self::OTHER]];
        $lans = [
            ['cloud_id' => self::VDC, 'provider_resource_id' => 2],
            ['cloud_id' => self::OTHER, 'provider_resource_id' => 2]
        ];
        $errors = [];
        $error = static function (string $message) use (&$errors): void {
            $errors[] = $message;
        };

        $rows = VpnInventory::Snapshot($report, $vdcs, $lans, $error, self::fail(...));
        self::assertSame([], $errors);
        self::assertEqualsCanonicalizing([
            self::VDC.'/ipsec-2', self::VDC.'/gateway-1', self::OTHER.'/ipsec-2',
        ], array_column($rows, 'key'));

        // Simulate a contradictory response: Berlin's IPsec and WireGuard endpoints report the same CI.
        $conflicting = $report;
        $conflicting['scopes'][1]['items'][0]['id'] = 'ipsec-2';
        self::assertSame(
            [self::OTHER.'/ipsec-2'],
            array_column(VpnInventory::Snapshot($conflicting, $vdcs, $lans, $error, self::fail(...)), 'key')
        );
        self::assertNotEmpty($errors);
        $errors = [];

        $report['scopes'][2]['items'][0]['attributes']['connections'][0]['datacenterId'] = self::VDC;
        $rows = VpnInventory::Snapshot($report, $vdcs, $lans, $error, self::fail(...));
        self::assertNotEmpty($errors);
        self::assertSame([self::VDC.'/gateway-1'], array_column($rows, 'key'));
    }

    /**
     * A disabled gateway source contributes neither rows nor errors for its regional request.
     *
     * @throws \PHPUnit\Framework\ExpectationFailedException If the result differs from the expected value.
     * @throws \BR\IonosCloud\Collector\InventoryError If inventory retrieval fails.
     * @throws \RuntimeException If the fixture is invalid.
     */
    public function testDisabledGatewayTypeIsSkipped(): void
    {
        $report = self::GatewayReport();
        $report['scopes'][0]['complete'] = false;
        $errors = [];
        $rows = VpnInventory::Snapshot(
            $report,
            [['provider_resource_id' => self::VDC]],
            [['cloud_id' => self::VDC, 'provider_resource_id' => 2]],
            static function (string $message) use (&$errors): void {
                $errors[] = $message;
            },
            self::fail(...),
            ['wireguard']
        );
        self::assertSame([], $errors);
        self::assertSame([self::VDC.'/gateway-1'], array_column($rows, 'key'));
    }

    /**
     * The provider LAN list cannot authorize arbitrary strings as numeric VPN attachment IDs.
     *
     * @throws \BR\IonosCloud\Collector\InventoryError If inventory retrieval fails.
     * @throws \RuntimeException If the fixture is invalid.
     */
    public function testRejectsANonnumericLanEvenWhenPresentInTheInventory(): void
    {
        $item = self::WireGuard();
        $item['properties']['connections'][0]['lanId'] = 'synthetic-lan';
        $report = (new Inventory(static fn () => ['totalCount' => 1, 'items' => [$item]]))
            ->Collect(self::Plan('/wireguardgateways'));
        $this->expectExceptionMessage('unresolved or duplicate LAN connection');
        VpnInventory::Gateways($report['scopes'][0], [self::VDC => true], [self::VDC => ['synthetic-lan' => true]]);
    }

    /**
     * @throws \BR\IonosCloud\Collector\InventoryError If inventory retrieval fails.
     * @throws \JsonException If JSON processing fails.
     * @throws \PHPUnit\Framework\Exception If a test assertion cannot be evaluated.
     * @throws \RuntimeException If the fixture is invalid.
     */
    public function testProjectsOnlyGatewayFieldsAndKeepsAddressRoles(): void
    {
        $report = (new Inventory(static fn () => ['totalCount' => 1, 'items' => [self::WireGuard()]]))
            ->Collect(self::Plan('/wireguardgateways'));
        self::assertTrue($report['complete']);
        self::assertStringNotContainsString('discarded', json_encode($report, JSON_THROW_ON_ERROR));
        $rows = VpnInventory::Gateways(
            $report['scopes'][0],
            [self::VDC => true, self::OTHER => true],
            [self::VDC => [2 => true], self::OTHER => [2 => true]]
        );
        self::assertCount(1, $rows);
        self::assertSame(self::VDC, $rows[0]['cloud']);
        self::assertSame('203.0.113.11', $rows[0]['endpoint']);
        self::assertSame(['172.16.0.1', '2001:db8::6'], $rows[0]['interface']);
        self::assertSame([2 => ['10.20.0.8', '2001:db8:20::8']], $rows[0]['attachments']);
        self::assertSame('AVAILABLE', $report['scopes'][0]['items'][0]['attributes']['providerStatus']);
        self::assertSame(51820, $rows[0]['fields']['listen_port']);
    }

    /**
     * @throws \BR\IonosCloud\Collector\InventoryError If inventory retrieval fails.
     * @throws \PHPUnit\Framework\ExpectationFailedException If the result differs from the expected value.
     * @throws \RuntimeException If the fixture is invalid.
     */
    public function testFailedSecondPageRetainsIndependentScopeAndPartialEvidence(): void
    {
        $requests = [];
        $read = static function (string $base, string $path, array $query) use (&$requests): array {
            self::assertSame(self::BASE, $base);
            $requests[] = [$path, $query['offset']];
            if ($path === '/ipsecgateways' && $query['offset'] === 1) {
                throw new InventoryError('forbidden', 403);
            }
            return ['totalCount' => $path === '/ipsecgateways' ? 2 : 1, 'items' => [self::WireGuard()]];
        };
        $report = (new Inventory($read, 1))->Collect(self::Plan('/ipsecgateways', '/wireguardgateways'));
        self::assertFalse($report['complete']);
        self::assertSame([['/ipsecgateways', 0], ['/ipsecgateways', 1], ['/wireguardgateways', 0]], $requests);
        self::assertSame([false, true], array_column($report['scopes'], 'complete'));
        self::assertSame(['forbidden', 'present'], array_column($report['scopes'], 'status'));
        self::assertSame([1, 1], array_column($report['scopes'], 'pages'));
    }

    /**
     * @return iterable<array<mixed>>
     */
    public static function InvalidAttachments(): iterable
    {
        yield 'missing' => [[], 'missing or invalid LAN connections'];
        yield 'missing VDC' => [[['lanId' => '2']], 'without a datacenterId'];
        yield 'invalid VDC' => [[['datacenterId' => 'unknown', 'lanId' => '2']], 'invalid datacenterId'];
        yield 'unobserved and observed VDCs' => [
            [['datacenterId' => 'cccc0000-0000-4000-8000-123456789abc', 'lanId' => '2'],
                ['datacenterId' => self::VDC, 'lanId' => '2']],
            'connections to multiple VDCs'
        ];
        yield 'duplicate LAN outside Compute' => [array_fill(
            0,
            2,
            ['datacenterId' => 'cccc0000-0000-4000-8000-123456789abc', 'lanId' => '2']
        ), 'duplicate LAN connection'];
        yield 'wrong VDC' => [
            [['datacenterId' => self::OTHER, 'lanId' => '3']],
            'unresolved or duplicate LAN connection'
        ];
        yield 'mixed VDCs' => [[['datacenterId' => self::VDC, 'lanId' => '2'],
            ['datacenterId' => self::OTHER, 'lanId' => '2']], 'connections to multiple VDCs'];
        yield 'wrong address family' => [[['datacenterId' => self::VDC, 'lanId' => '2',
            'ipv4CIDR' => '2001:db8::1/64']], 'invalid ipv4CIDR'];
        yield 'network prefix missing' => [[['datacenterId' => self::VDC, 'lanId' => '2',
            'ipv6CIDR' => '2001:db8::1']], 'invalid ipv6CIDR'];
    }

    /**
     * @param array<array-key,mixed> $aConnections
     * @throws \BR\IonosCloud\Collector\InventoryError If inventory retrieval fails.
     * @throws \RuntimeException If the fixture is invalid.
     */
    #[DataProvider('invalidAttachments')]
    public function testInvalidConnectionsIdentifyTheAffectedGateway(array $aConnections, string $sReason): void
    {
        $wireguard = self::WireGuard();
        $wireguard['properties']['connections'] = $aConnections;
        $report = (new Inventory(static fn () => ['totalCount' => 1, 'items' => [$wireguard]]))
            ->Collect(self::Plan('/wireguardgateways'));
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageMatches('/Gateway gateway-1 .*'.preg_quote($sReason, '/').'/');
        VpnInventory::Gateways(
            $report['scopes'][0],
            [self::VDC => true, self::OTHER => true],
            [self::VDC => [2 => true, 3 => true], self::OTHER => [2 => true]]
        );
    }
}
