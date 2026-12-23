<?php

/**
 * Test real rule projection and immutable target membership keys before native reconciliation.
 *
 * @copyright   Copyright (C) 2026 Björn Rudner
 * @license     https://www.gnu.org/licenses/gpl-3.0.en.html
 */

declare(strict_types=1);

namespace BR\IonosCloud\Collector\Tests\Unit\LoadBalancing;

use BR\IonosCloud\Collector\Inventory;
use BR\IonosCloud\Collector\NlbForwardingInventory;
use BR\IonosCloud\Collector\Run;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

require_once __DIR__.'/../../../../collectors/src/Run.php';

/**
 * Test real rule projection and immutable target membership keys before native reconciliation.
 *
 * @since 0.3.0
 */
final class NlbForwardingInventoryTest extends TestCase
{
    private const VDC = 'aaaaaaaa-aaaa-4aaa-aaaa-aaaaaaaaaaaa';
    private const NLB = 'bbbbbbbb-bbbb-4bbb-bbbb-bbbbbbbbbbbb';
    private const RULE = 'cccccccc-cccc-4ccc-accc-cccccccccccc';
    private const TARGET = ['ip' => '2001:0db8:0:0::2', 'port' => 8443, 'weight' => 0];

    /**
     * Exercise both API envelope projection and the expected parent-path checks.
     *
     * @param array<string,mixed> $aProperties
     * @param array<array-key,mixed> $aResponse
     * @return list<array<mixed>>
     * @throws \BR\IonosCloud\Collector\InventoryError If inventory retrieval fails.
     * @throws \RuntimeException If the fixture is invalid.
     */
    private static function Rules(array $aProperties, array $aResponse = []): array
    {
        $resource = NlbForwardingInventory::RULES;
        $get = static fn (string $base, string $path): array => match (true) {
            $path === '/datacenters' => ['items' => [['id' => self::VDC]]],
            str_ends_with($path, '/networkloadbalancers') => ['items' => [['id' => self::NLB]]],
            str_ends_with($path, '/forwardingrules') => $aResponse + [
                'items' => [['id' => self::RULE, 'properties' => $aProperties + [
                    'name' => 'HTTPS',
                    'listenerIp' => '203.0.113.11',
                    'listenerPort' => 443,
                    'protocol' => 'TCP',
                    'algorithm' => 'SOURCE_IP',
                ]]]
            ],
            default => self::fail('Unexpected fixture request.'),
        };
        $report = (new Inventory($get))->Collect(['compute' => ['bases' => ['https://example.invalid'], 'resources' => [
            '/datacenters' => ['offset' => false],
            '/datacenters/{datacenterId}/networkloadbalancers' => ['offset' => false],
            $resource => ['offset' => false, 'nlbRuleSync' => true],
        ]]]);
        return NlbForwardingInventory::Rules(
            $report,
            [['cloud_resource_id' => self::VDC, 'provider_resource_id' => self::NLB,
                'listener_ips' => ['203.0.113.11']]]
        );
    }

    /**
     * The endpoint remains optional in custom launch sequences.
     *
     * @throws \BR\IonosCloud\Collector\InventoryError If inventory retrieval fails.
     * @throws \JsonException If JSON processing fails.
     * @throws \PHPUnit\Framework\Exception If a test assertion cannot be evaluated.
     * @throws \RuntimeException If the fixture is invalid.
     */
    public function testReadPlan(): void
    {
        $products = Run::SelectedProducts(['ionos_products' => 'compute']);
        $path = NlbForwardingInventory::RULES;
        self::assertArrayNotHasKey($path, Run::SyncProducts($products, false)['compute']['resources']);
        self::assertTrue(
            Run::SyncProducts($products, false, bIncludeNlbRules: true)['compute']['resources'][$path]['nlbRuleSync']
        );
    }

    /**
     * Both profiles use identical replica identity while each exposes exactly one target address field.
     *
     * @throws \PHPUnit\Framework\ExpectationFailedException If the result differs from the expected value.
     * @throws \RuntimeException If the fixture is invalid.
     */
    public function testRuleAndTargetKeys(): void
    {
        $rules = self::Rules(['targets' => [self::TARGET, array_replace(self::TARGET, ['port' => 8444])]]);
        $rule = $rules[0];
        $id = self::VDC.'/'.self::NLB.'/'.self::RULE;
        self::assertSame($id, $rule['primary_key']);
        self::assertSame('203.0.113.11', $rule['listener_address_id']);
        self::assertSame('source_ip', $rule['algorithm']);
        foreach ([false => 'address', true => 'ipaddress_id'] as $ipam => $field) {
            [$first, $second] = NlbForwardingInventory::Targets($rules, (bool) $ipam, true);
            self::assertSame("$id/2001:db8::2/8443", $first['primary_key']);
            self::assertSame("$id/2001:db8::2/8444", $second['primary_key']);
            self::assertSame('2001:db8::2', $first[$field]);
            self::assertSame(0, $first['weight']);
        }
    }

    /**
     * Project both IONOS protocol values onto the corresponding iTop enum values.
     *
     * @throws \PHPUnit\Framework\ExpectationFailedException If the result differs from the expected value.
     * @throws \RuntimeException If the fixture is invalid.
     */
    public function testSupportedProtocols(): void
    {
        foreach (['TCP' => 'tcp', 'HTTP' => 'http'] as $protocol => $expected) {
            self::assertSame($expected, self::Rules(['protocol' => $protocol])[0]['protocol']);
        }
    }

    /**
     * Unknown protocols invalidate the rule inventory before it can age existing rules.
     *
     * @throws \RuntimeException If the fixture is invalid.
     */
    public function testUnsupportedProtocol(): void
    {
        $this->expectException(RuntimeException::class);
        self::Rules(['protocol' => 'UDP']);
    }

    /**
     * Only an explicit empty list authorizes complete target withdrawal.
     *
     * @throws \PHPUnit\Framework\ExpectationFailedException If the result differs from the expected value.
     * @throws \RuntimeException If the fixture is invalid.
     */
    public function testAuthoritativeEmptyList(): void
    {
        self::assertSame([], NlbForwardingInventory::Targets(self::Rules(['targets' => []]), false, false));
    }

    /**
     * Malformed rows and duplicate endpoints cannot age any existing targets in a destructive source.
     *
     * @return iterable<array<mixed>>
     */
    public static function InvalidTargetLists(): iterable
    {
        yield 'absent' => [[]];
        yield 'null' => [['targets' => null]];
        yield 'non-list' => [['targets' => ['invalid' => self::TARGET]]];
        yield 'string entry' => [['targets' => ['invalid']]];
        yield 'invalid port' => [['targets' => [array_replace(self::TARGET, ['port' => 0])]]];
        yield 'missing weight' => [['targets' => [['ip' => '10.0.0.4', 'port' => 443]]]];
        yield 'invalid weight' => [['targets' => [array_replace(self::TARGET, ['weight' => 257])]]];
        yield 'duplicate canonical address and port' => [
            ['targets' => [self::TARGET, array_replace(self::TARGET, ['ip' => '2001:db8::2'])]]
        ];
    }

    /**
     * Incomplete target data preserves known rule properties as a separately configured source.
     *
     * @param array<string,mixed> $aProperties
     * @throws \PHPUnit\Framework\Exception If a test assertion cannot be evaluated.
     * @throws \RuntimeException If the fixture is invalid.
     */
    #[DataProvider('invalidTargetLists')]
    public function testIncompleteTargets(array $aProperties): void
    {
        $rules = self::Rules($aProperties);
        self::assertCount(1, $rules);
        $this->expectException(RuntimeException::class);
        NlbForwardingInventory::Targets($rules, false, false);
    }

    /**
     * Without IPv6 management only the dependent target source rejects these endpoint rows.
     *
     * @throws \RuntimeException If the fixture is invalid.
     */
    public function testIpv6TargetRequiresManagedFamilyOnBridge(): void
    {
        $this->expectExceptionMessage('IPv6 management is required');
        NlbForwardingInventory::Targets(self::Rules(['targets' => [self::TARGET]]), true, false);
    }

    /**
     * A rule must use an existing listener assignment under the same balancer.
     *
     * @throws \RuntimeException If the fixture is invalid.
     */
    public function testUnassignedListener(): void
    {
        $this->expectExceptionMessage('unassigned listener');
        self::Rules(['listenerIp' => '203.0.113.12']);
    }

    /**
     * Continuation on this non-offset endpoint invalidates full-load coverage.
     *
     * @throws \RuntimeException If the fixture is invalid.
     */
    public function testIncompletePage(): void
    {
        $this->expectExceptionMessage('unresolved_continuation');
        self::Rules([], ['totalCount' => 2]);
    }
}
