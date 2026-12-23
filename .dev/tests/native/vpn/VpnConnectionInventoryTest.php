<?php

/**
 * Verify WireGuard peer and IPsec tunnel projection and per-gateway coverage.
 *
 * @copyright   Copyright (C) 2026 Björn Rudner
 * @license     https://www.gnu.org/licenses/gpl-3.0.en.html
 */

declare(strict_types=1);

namespace BR\IonosCloud\Collector\Tests\Unit\Vpn;

use BR\IonosCloud\Collector\Inventory;
use BR\IonosCloud\Collector\InventoryError;
use BR\IonosCloud\Collector\VpnConnectionInventory;
use BR\IonosCloud\Collector\VpnInventory;
use PHPUnit\Framework\Attributes\DataProvider;
use BR\IonosCloud\Collector\Run;
use PHPUnit\Framework\TestCase;

require_once __DIR__.'/../../../../collectors/src/Run.php';
require_once __DIR__.'/../../../../collectors/src/IonosApi.php';
require_once __DIR__.'/../../../../collectors/src/Inventory.php';
require_once __DIR__.'/../../../../collectors/src/VpnInventory.php';

/**
 * Verify WireGuard peer and IPsec tunnel projection and per-gateway coverage.
 *
 * @since 0.3.0
 */
final class VpnConnectionInventoryTest extends TestCase
{
    private const VDC = 'c379f8e1-f471-46a1-99ef-ae581f0b52ed';
    private const WG = '8061a3da-4a2d-4002-8909-85fcde3b50b1';
    private const IPSEC = '4c680898-ef0e-4435-b475-686e14b2e3bf';
    private const SECOND = '6193dc41-b0f6-4b79-8f68-17932cffcb88';
    private const CHILD = 'ac128642-0002-4939-a030-744827cfe743';

    /**
     * Return a gateway attached to the LAN used for both protocol fixtures.
     *
     * @return array<string,mixed>
     */
    private static function Parent(string $sId): array
    {
        return ['id' => $sId, 'properties' => ['name' => 'VPN fixture', 'gatewayIP' => '203.0.113.12',
            'connections' => [['datacenterId' => self::VDC, 'lanId' => '2']]]];
    }

    /**
     * Read gateway and child connection endpoints from the same regional inventory.
     *
     * @return array<string,array{bases:list<string>,resources:array<string,array<mixed>>}>
     */
    private static function Plan(): array
    {
        $paths = array_merge(array_keys(VpnInventory::PROTOCOLS), array_values(VpnConnectionInventory::TEMPLATES));
        return [
            'vpn' => [
                'bases' => ['https://vpn.de-fra.ionos.com'],
                'resources' => array_fill_keys($paths, ['offset' => true])
            ]
        ];
    }

    /**
     * Validate each gateway before deriving its connection rows and coverage.
     *
     * @param array<string,mixed> $aReport
     * @return array<array-key,mixed>
     */
    private static function ConnectionScopes(array $aReport, callable $error): array
    {
        $gateways = VpnInventory::Snapshot(
            $aReport,
            [['provider_resource_id' => self::VDC]],
            [['cloud_id' => self::VDC, 'provider_resource_id' => 2]],
            self::fail(...),
            self::fail(...)
        );
        return VpnConnectionInventory::Snapshot($aReport, $gateways, ['ipsec', 'wireguard'], $error);
    }

    /**
     * @throws \BR\IonosCloud\Collector\InventoryError If inventory retrieval fails.
     * @throws \JsonException If JSON processing fails.
     * @throws \PHPUnit\Framework\Exception If a test assertion cannot be evaluated.
     * @throws \RuntimeException If the fixture is invalid.
     */
    public function testBothProtocolsProjectOnlyInventoryAndNormalizeOverlappingNetworks(): void
    {
        $read = static function (string $base, string $path): array {
            $items = match ($path) {
                '/wireguardgateways' => [self::Parent(self::WG)],
                '/ipsecgateways' => [self::Parent(self::IPSEC)],
                '/wireguardgateways/'.self::WG.'/peers' => [['id' => self::CHILD, 'properties' => [
                    'name' => 'Branch peer', 'allowedIPs' => ['2001:DB8::7/64', '192.0.2.128/25', '2001:db8::/64'],
                    'endpoint' => ['host' => 'vpn.example.org', 'port' => 51820, 'key' => 'discarded'],
                    'publicKey' => 'discarded', 'configuration' => 'discarded']]],
                '/ipsecgateways/'.self::IPSEC.'/tunnels' => [['id' => self::CHILD, 'properties' => [
                    'name' => 'Branch tunnel', 'description' => 'Branch routing', 'remoteHost' => '203.0.113.88',
                    'cloudNetworkCIDRs' => ['2001:db8:20::2/65'], 'peerNetworkCIDRs' => ['192.0.2.129/25'],
                    'auth' => ['psk' => ['key' => 'discarded']], 'ike' => ['encryptionAlgorithm' => 'discarded']]]],
                default => self::fail('Unexpected fixture request.'),
            };
            return ['items' => $items, 'totalCount' => count($items)];
        };
        $report = (new Inventory($read))->Collect(self::Plan());
        self::assertTrue($report['complete']);
        self::assertStringNotContainsString('discarded', json_encode($report, JSON_THROW_ON_ERROR));
        $groups = array_column(self::ConnectionScopes($report, self::fail(...)), 'rows');
        self::assertCount(2, $groups);
        $rows = array_column([...$groups[0], ...$groups[1]], null, 'vpn_gateway_id');
        self::assertSame(self::WG.'/'.self::CHILD, $rows[self::WG]['primary_key']);
        self::assertSame('vpn.example.org', $rows[self::WG]['endpoint_host']);
        self::assertSame(51820, $rows[self::WG]['endpoint_port']);
        self::assertSame("192.0.2.128/25\n2001:db8::/64", $rows[self::WG]['remote_cidrs']);
        self::assertSame(self::IPSEC.'/'.self::CHILD, $rows[self::IPSEC]['primary_key']);
        self::assertSame('203.0.113.88', $rows[self::IPSEC]['endpoint_host']);
        self::assertSame('Branch routing', $rows[self::IPSEC]['description']);
        self::assertSame('192.0.2.128/25', $rows[self::IPSEC]['remote_cidrs']);
        self::assertSame('2001:db8:20::/65', $rows[self::IPSEC]['local_cidrs']);
        self::assertArrayNotHasKey('endpoint_port', $rows[self::IPSEC]);
        self::assertArrayNotHasKey('local_cidrs', $rows[self::WG]);
    }

    /**
     * @throws \BR\IonosCloud\Collector\InventoryError If inventory retrieval fails.
     * @throws \PHPUnit\Framework\Exception If a test assertion cannot be evaluated.
     * @throws \RuntimeException If the fixture is invalid.
     */
    public function testFailedLaterPageWithholdsOnlyThatGatewayWhileConfirmedEmptyGroupIsReturned(): void
    {
        $read = static function (string $base, string $path, array $query): array {
            if ($path === '/wireguardgateways') {
                return ['totalCount' => 2, 'items' => [self::Parent($query['offset'] === 0 ? self::WG : self::SECOND)]];
            }
            if ($path !== '/wireguardgateways/'.self::WG.'/peers') {
                return ['items' => [], 'totalCount' => 0];
            }
            if ($query['offset'] > 0) {
                throw new InventoryError('forbidden', 403);
            }
            return ['totalCount' => 2, 'items' => [['id' => self::CHILD, 'properties' => [
                'name' => 'Peer without endpoint', 'allowedIPs' => ['::/0']]]]];
        };
        $report = (new Inventory($read, 1))->Collect(self::Plan());
        self::assertFalse($report['complete']);
        $errors = [];
        $groups = self::ConnectionScopes($report, static function (string $message) use (&$errors): void {
            $errors[] = $message;
        });
        self::assertCount(1, $errors);
        self::assertStringContainsString(self::WG, $errors[0]);
        self::assertStringContainsString('forbidden, 1 pages read', $errors[0]);
        self::assertCount(1, $groups);
        self::assertSame(self::SECOND, $groups[0]['gateway']['id']);
        self::assertSame([], $groups[0]['rows']);
    }

    /**
     * @throws \BR\IonosCloud\Collector\InventoryError If inventory retrieval fails.
     * @throws \PHPUnit\Framework\ExpectationFailedException If the result differs from the expected value.
     * @throws \RuntimeException If the fixture is invalid.
     */
    public function testAbsentWireGuardEndpointAndDefaultRoutesAreRepresentable(): void
    {
        $row = VpnConnectionInventory::Project(
            self::CHILD,
            ['name' => 'Peer', 'allowedIPs' => ['::/0', '0.0.0.0/0']],
            'wireguard'
        );
        self::assertNull($row['attributes']['endpoint_host']);
        self::assertNull($row['attributes']['endpoint_port']);
        self::assertSame("0.0.0.0/0\n::/0", $row['attributes']['remote_cidrs']);
        self::assertSame([], $row['ipFacts']);
    }

    /**
     * @throws \PHPUnit\Framework\Exception If a test assertion cannot be evaluated.
     */
    public function testMalformedAndMissingListsCannotAuthorizeAnEmptyLoad(): void
    {
        $gateways = [];
        foreach ([self::WG, self::SECOND] as $id) {
            $gateways[] = ['id' => $id, 'scope' => 'de-fra/wireguard', 'protocol' => 'wireguard'];
        }
        $scope = ['product' => 'vpn', 'template' => VpnConnectionInventory::TEMPLATES['wireguard'],
            'base' => 'https://vpn.de-fra.ionos.com', 'path' => '/wireguardgateways/'.self::WG.'/peers',
            'complete' => true, 'status' => 'present', 'pages' => 1, 'items' => []];
        $errors = [];
        $groups = VpnConnectionInventory::Snapshot(
            ['scopes' => [$scope]],
            $gateways,
            ['wireguard'],
            static function (string $message) use (&$errors): void {
                $errors[] = $message;
            }
        );
        self::assertSame([], $groups);
        self::assertCount(2, $errors);
        self::assertStringContainsString(self::WG, $errors[0]);
        self::assertStringContainsString(self::SECOND, $errors[1]);
    }

    /**
     * @return iterable<array<mixed>>
     */
    public static function Malformed(): iterable
    {
        yield 'missing peer prefixes' => ['wireguard', []];
        yield 'malformed CIDR' => ['wireguard', ['allowedIPs' => ['203.0.113.1']]];
        yield 'endpoint missing its host' => ['wireguard', ['allowedIPs' => [], 'endpoint' => ['port' => 51820]]];
        yield 'invalid endpoint port' => [
            'wireguard',
            ['allowedIPs' => [], 'endpoint' => ['host' => 'vpn.example.org', 'port' => 65536]]
        ];
        yield 'URL as tunnel host' => [
            'ipsec',
            ['remoteHost' => 'https://vpn.example.org', 'cloudNetworkCIDRs' => [], 'peerNetworkCIDRs' => []]
        ];
        yield 'missing local selectors' => ['ipsec', ['remoteHost' => 'vpn.example.org', 'peerNetworkCIDRs' => []]];
        yield 'nested remote selectors' => [
            'ipsec',
            [
                'remoteHost' => 'vpn.example.org',
                'cloudNetworkCIDRs' => [],
                'peerNetworkCIDRs' => [['extra' => 'discarded']]
            ]
        ];
    }

    /**
     * @param array<string,mixed> $aFields
     * @throws \BR\IonosCloud\Collector\InventoryError If inventory retrieval fails.
     * @throws \RuntimeException If the fixture is invalid.
     */
    #[DataProvider('malformed')]
    public function testMalformedProjectionStopsItsList(string $sProtocol, array $aFields): void
    {
        $this->expectException(InventoryError::class);
        VpnConnectionInventory::Project(self::CHILD, ['name' => 'Fixture'] + $aFields, $sProtocol);
    }

    /**
     * Read a gateway's children only when that protocol's connection source is enabled.
     *
     * @throws \BR\IonosCloud\Collector\InventoryError If inventory retrieval fails.
     * @throws \JsonException If JSON processing fails.
     * @throws \PHPUnit\Framework\ExpectationFailedException If the result differs from the expected value.
     * @throws \RuntimeException If the fixture is invalid.
     */
    public function testVpnConnectionReadPlanFollowsEnabledProtocols(): void
    {
        $products = Run::SelectedProducts(['ionos_products' => 'compute,vpn']);
        $roots = ['/ipsecgateways', '/wireguardgateways'];
        $tunnels = '/ipsecgateways/{gatewayId}/tunnels';
        $peers = '/wireguardgateways/{gatewayId}/peers';
        foreach (
            [
            [[], $roots],
            [['ipsec'], [...$roots, $tunnels]],
            [['wireguard'], [...$roots, $peers]],
            [['wireguard', 'ipsec'], [...$roots, $tunnels, $peers]],
            ] as [$enabled, $expected]
        ) {
            $plan = Run::SyncProducts($products, false, aVpnConnectionProtocols: $enabled);
            self::assertSame($expected, array_keys($plan['vpn']['resources']));
        }
    }
}
