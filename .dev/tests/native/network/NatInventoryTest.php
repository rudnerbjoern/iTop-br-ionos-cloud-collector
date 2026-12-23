<?php

/**
 * Exercise the real inventory projection and NAT mapping with synthetic per-VDC responses.
 *
 * @copyright   Copyright (C) 2026 Björn Rudner
 * @license     https://www.gnu.org/licenses/gpl-3.0.en.html
 */

declare(strict_types=1);

namespace BR\IonosCloud\Collector\Tests\Unit\Network;

use BR\IonosCloud\Collector\Inventory;
use BR\IonosCloud\Collector\NatInventory;
use BR\IonosCloud\Collector\Run;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

require_once __DIR__.'/../../../../collectors/src/NatInventory.php';
require_once __DIR__.'/../../../../collectors/src/Run.php';
require_once __DIR__.'/../../../../collectors/src/Inventory.php';
require_once __DIR__.'/../../../../collectors/src/IonosApi.php';

/**
 * Exercise the real inventory projection and NAT mapping with synthetic per-VDC responses.
 *
 * @since 0.3.0
 */
final class NatInventoryTest extends TestCase
{
    private const CLOUD = 'aaaaaaaa-aaaa-4aaa-aaaa-aaaaaaaaaaaa';
    private const OTHER = 'bbbbbbbb-bbbb-4bbb-bbbb-bbbbbbbbbbbb';
    private const GATEWAY = 'cccccccc-cccc-4ccc-accc-cccccccccccc';
    private const PROPERTIES = ['name' => 'Edge', 'publicIps' => ['203.0.113.7'],
        'lans' => [['id' => 7, 'gatewayIps' => ['10.20.0.7/24', '2001:0DB8:0:0:0:0:0:7/64']]]];

    /**
     * Supply a private LAN 7 in each VDC and read both parent and child scopes using the real collection code.
     * @param array<string,list<array>> $aGateways Raw gateway items keyed by VDC UUID.
     * @param array<string,array<mixed>>|null $rulePages Rule responses keyed by the full gateway path.
     * @return array{array<mixed>,list<array<mixed>>} Inventory and its matching VDC rows.
     * @throws \BR\IonosCloud\Collector\InventoryError If inventory retrieval fails.
     * @throws \RuntimeException If the fixture is invalid.
     */
    private static function Snapshot(array $aGateways, ?array $rulePages = null): array
    {
        $dcIds = array_keys($aGateways);
        $get = static function (string $base, string $path) use ($aGateways, $dcIds, $rulePages): array {
            if (str_ends_with($path, '/rules')) {
                return $rulePages[$path] ?? self::fail('Unexpected rule request.');
            }
            if ($path === '/datacenters') {
                return ['items' => array_map(static fn ($id) => ['id' => $id], $dcIds)];
            }
            [, , $id, $child] = explode('/', $path);
            $lans = [['id' => 7, 'properties' => ['public' => false]], ['id' => 8, 'properties' => ['public' => true]]];
            if ($id === self::OTHER) {
                $lans[] = ['id' => 9, 'properties' => ['public' => false]];
            }
            return ['items' => $child === 'lans' ? $lans : $aGateways[$id]];
        };
        $paths = ['/datacenters', '/datacenters/{datacenterId}/lans', '/datacenters/{datacenterId}/natgateways'];
        $resources = array_fill_keys($paths, ['offset' => false]);
        if ($rulePages !== null) {
            $resources[NatInventory::RULES] = ['offset' => false, 'natRuleSync' => true];
        }
        $report = (new Inventory($get))->Collect(['compute' => ['bases' => ['https://example.invalid'],
            'resources' => $resources]]);
        $parents = array_map(static fn ($id) => ['provider_resource_id' => $id, 'org_id' => 5], $dcIds);
        return [$report, $parents];
    }

    /**
     * The normal synchronization plan selects the nested endpoint only with its rule source.
     *
     * @throws \BR\IonosCloud\Collector\InventoryError If inventory retrieval fails.
     * @throws \JsonException If JSON processing fails.
     * @throws \PHPUnit\Framework\Exception If a test assertion cannot be evaluated.
     * @throws \RuntimeException If the fixture is invalid.
     */
    public function testRuleReadPlan(): void
    {
        $products = Run::SelectedProducts(['ionos_products' => 'compute']);
        self::assertArrayNotHasKey(NatInventory::RULES, Run::SyncProducts($products, false)['compute']['resources']);
        $plan = Run::SyncProducts($products, false, bIncludeNatRules: true)['compute']['resources'];
        self::assertFalse($plan[NatInventory::RULES]['offset']);
        self::assertTrue($plan[NatInventory::RULES]['natRuleSync']);
    }

    /**
     * Return provider-observed rows ready for the native rule source.
     *
     * @param array<string,mixed> $aPatch
     * @return array<array-key,mixed>
     * @throws \RuntimeException If the fixture is invalid.
     */
    private static function RuleRows(array $aPatch = [], ?int $reportedTotal = null): array
    {
        $scope = '/datacenters/'.self::CLOUD.'/natgateways/'.self::GATEWAY.'/rules';
        $rule = ['id' => '9836474c-ebd1-438b-be7c-c40fff853d35', 'type' => 'natgateway-rule',
            'properties' => array_replace(['name' => 'External network', 'type' => 'SNAT', 'protocol' => 'UDP',
                'publicIp' => '203.0.113.7', 'sourceSubnet' => '10.20.0.0/24', 'targetSubnet' => '198.51.100.0/24',
                'targetPortRange' => ['start' => 0, 'end' => 65535]], $aPatch)];
        $page = ['items' => [$rule], 'totalCount' => $reportedTotal ?? 1];
        [$report] = self::Snapshot(
            [self::CLOUD => [['id' => self::GATEWAY, 'properties' => self::PROPERTIES]]],
            [$scope => $page]
        );
        return NatInventory::Rules(
            $report,
            [['cloud_resource_id' => self::CLOUD, 'provider_resource_id' => self::GATEWAY,
                'public_ips' => self::PROPERTIES['publicIps']]]
        );
    }

    /**
     * The raw native source receives natural gateway and address values and a gateway-scoped rule UUID.
     *
     * @throws \PHPUnit\Framework\Exception If a test assertion cannot be evaluated.
     * @throws \RuntimeException If the fixture is invalid.
     */
    public function testRuleRowsFromProviderProperties(): void
    {
        $rows = self::RuleRows();
        self::assertCount(1, $rows);
        $row = $rows[0];
        $id = '9836474c-ebd1-438b-be7c-c40fff853d35';
        $gateway = self::CLOUD.'/'.self::GATEWAY;
        self::assertSame("$gateway/$id", $row['primary_key']);
        self::assertSame($gateway, $row['nat_gateway_id']);
        self::assertSame($id, $row['provider_resource_id']);
        self::assertSame('203.0.113.7', $row['public_address_id']);
        self::assertSame('snat', $row['rule_type']);
        self::assertSame('udp', $row['protocol']);
        self::assertSame('198.51.100.0/24', $row['destination_cidr']);
        self::assertSame(0, $row['destination_port_start']);
        self::assertSame(65535, $row['destination_port_end']);
    }

    /**
     * An empty CIDR clears the destination and an absent port range skips both integer fields.
     *
     * @throws \PHPUnit\Framework\ExpectationFailedException If the result differs from the expected value.
     * @throws \RuntimeException If the fixture is invalid.
     */
    public function testExplicitAnyDestinationAndAnyPort(): void
    {
        [$row] = self::RuleRows(['targetSubnet' => '', 'targetPortRange' => null]);
        self::assertSame('', $row['destination_cidr']);
        self::assertNull($row['destination_port_start']);
        self::assertNull($row['destination_port_end']);
        [$row] = self::RuleRows(['targetPortRange' => ['end' => 0]]);
        self::assertNull($row['destination_port_start']);
        self::assertSame(0, $row['destination_port_end']);
    }

    /**
     * @return array<string,array{array<mixed>}> Invalid fields which must prevent rule synchronization.
     */
    public static function InvalidRules(): array
    {
        return [
            'address outside gateway' => [['publicIp' => '203.0.113.8']],
            'unsupported type' => [['type' => 'DNAT']],
            'unsupported protocol' => [['protocol' => 'GRE']],
            'invalid source CIDR' => [['sourceSubnet' => '10.0.0.0/33']],
            'invalid destination CIDR' => [['targetSubnet' => 'not-a-cidr']],
            'negative start' => [['targetPortRange' => ['start' => -1]]],
            'text port' => [['targetPortRange' => ['start' => 'https']]],
            'fractional port' => [['targetPortRange' => ['end' => 1.5]]],
            'exponential text port' => [['targetPortRange' => ['start' => '1e3']]],
            'descending range' => [['targetPortRange' => ['start' => 100, 'end' => 10]]],
            'out of range' => [['targetPortRange' => ['end' => 65536]]],
            'ICMP with ports' => [['protocol' => 'ICMP']],
        ];
    }

    /**
     * An invalid rule must not partially replace the previous authoritative rule settings.
     *
     * @param array<string,mixed> $aPatch
     * @throws \RuntimeException If the fixture is invalid.
     */
    #[DataProvider('invalidRules')]
    public function testInvalidRulesAreRejected(array $aPatch): void
    {
        $this->expectException(RuntimeException::class);
        self::RuleRows($aPatch);
    }

    /**
     * The NAT rule endpoint has no offset pagination, so an uncovered continuation must fail closed.
     *
     * @throws \RuntimeException If the fixture is invalid.
     */
    public function testUnresolvedRuleContinuation(): void
    {
        $this->expectException(RuntimeException::class);
        self::RuleRows(reportedTotal: 2);
    }

    /**
     * Check the gateway, private LAN, host bits, address normalization and unrelated empty VDC together.
     *
     * @throws \PHPUnit\Framework\ExpectationFailedException If the result differs from the expected value.
     * @throws \RuntimeException If the fixture is invalid.
     */
    public function testCanonicalGatewayAndScopedPrivateAddresses(): void
    {
        $snapshot = self::Snapshot(
            [self::CLOUD => [['id' => self::GATEWAY, 'properties' => self::PROPERTIES]], self::OTHER => []]
        );
        self::assertSame([[
            'cloud_resource_id' => self::CLOUD, 'org_id' => 5, 'provider_resource_id' => self::GATEWAY,
            'name' => 'Edge', 'public_ips' => ['203.0.113.7'], 'lans' => [['provider_resource_id' => '7',
                'addresses' => ['10.20.0.7', '2001:db8::7']]],
        ]], NatInventory::Gateways(...$snapshot));
    }

    /**
     * Explicit empty lists survive the inventory projection and are authoritative for their own scope.
     *
     * @throws \PHPUnit\Framework\ExpectationFailedException If the result differs from the expected value.
     * @throws \RuntimeException If the fixture is invalid.
     */
    public function testEmptyCollections(): void
    {
        self::assertSame([], NatInventory::Gateways(...self::Snapshot([])));
        self::assertSame([], NatInventory::Gateways(...self::Snapshot([self::CLOUD => []])));
        $gateway = ['id' => self::GATEWAY, 'properties' => ['name' => 'Empty', 'lans' => [], 'publicIps' => []]];
        $result = NatInventory::Gateways(...self::Snapshot([self::CLOUD => [$gateway]]));
        self::assertSame([], $result[0]['lans']);
        self::assertSame([], $result[0]['public_ips']);
        $gateway['properties']['lans'] = [['id' => '7', 'gatewayIps' => []]];
        $result = NatInventory::Gateways(...self::Snapshot([self::CLOUD => [$gateway]]));
        self::assertSame([['provider_resource_id' => '7', 'addresses' => []]], $result[0]['lans']);
    }

    /**
     * @return iterable<string,array{array<mixed>}> Missing, malformed, duplicate and out-of-scope observations.
     */
    public static function InvalidProperties(): iterable
    {
        $properties = self::PROPERTIES;
        foreach (['lans', 'publicIps', 'name'] as $field) {
            $missing = $properties;
            unset($missing[$field]);
            yield "missing $field" => [$missing];
        }
        foreach (
            [
            'missing private host list' => [['id' => 7]],
            'malformed entry alongside valid LAN' => [$properties['lans'][0], null],
            'malformed private address list' => [['id' => 7, 'gatewayIps' => null]],
            'private host missing prefix' => [['id' => 7, 'gatewayIps' => ['10.20.0.7']]],
            'IPv4 prefix beyond 32' => [['id' => 7, 'gatewayIps' => ['10.20.0.7/33']]],
            'IPv6 prefix beyond 128' => [['id' => 7, 'gatewayIps' => ['2001:db8::7/129']]],
            'same host with two prefixes' => [['id' => 7, 'gatewayIps' => ['10.20.0.7/24', '10.20.0.7/30']]],
            'public LAN' => [['id' => 8, 'gatewayIps' => []]],
            'LAN exists only in another VDC' => [['id' => 9, 'gatewayIps' => []]],
            'duplicate attachment' => [$properties['lans'][0], $properties['lans'][0]],
            ] as $name => $lans
        ) {
            yield $name => [array_replace($properties, ['lans' => $lans])];
        }
        yield 'public address with mask' => [array_replace($properties, ['publicIps' => ['203.0.113.7/32']])];
        yield 'duplicate canonical public IPv6' => [
            array_replace($properties, ['publicIps' => ['2001:db8::1', '2001:0db8::1']])
        ];
    }

    /**
     * @param array<string,mixed> $aProperties Raw properties of an invalid gateway.
     * @throws \RuntimeException If the fixture is invalid.
     */
    #[DataProvider('invalidProperties')]
    public function testRejectsInvalidGateway(array $aProperties): void
    {
        $this->expectException(RuntimeException::class);
        NatInventory::Gateways(
            ...self::Snapshot(
                [self::CLOUD => [['id' => self::GATEWAY, 'properties' => $aProperties]], self::OTHER => []]
            )
        );
    }

    /**
     * A top-level field cannot stand in for a missing provider property and release public addresses.
     *
     * @throws \RuntimeException If the fixture is invalid.
     */
    public function testOnlyProviderPropertiesAuthorizeAnEmptyList(): void
    {
        $gateway = ['id' => self::GATEWAY, 'publicIps' => [], 'properties' => ['name' => 'Edge', 'lans' => []]];
        $this->expectException(RuntimeException::class);
        NatInventory::Gateways(...self::Snapshot([self::CLOUD => [$gateway]]));
    }

    /**
     * A missing child collection cannot retire the unseen VDC's NAT objects.
     *
     * @throws \RuntimeException If the fixture is invalid.
     */
    public function testMissingNatScopeForSecondVdc(): void
    {
        [$report, $parents] = self::Snapshot([self::CLOUD => [], self::OTHER => []]);
        array_pop($report['scopes']);
        $this->expectException(RuntimeException::class);
        NatInventory::Gateways($report, $parents);
    }

    /**
     * Gateway UUIDs must also be unique across alternate spellings within their VDC.
     *
     * @throws \RuntimeException If the fixture is invalid.
     */
    public function testRepeatedGateway(): void
    {
        $gateway = ['id' => self::GATEWAY, 'properties' => self::PROPERTIES];
        $this->expectException(RuntimeException::class);
        NatInventory::Gateways(
            ...self::Snapshot([self::CLOUD => [$gateway, array_replace($gateway, ['id' => strtoupper(self::GATEWAY)])]])
        );
    }
}
