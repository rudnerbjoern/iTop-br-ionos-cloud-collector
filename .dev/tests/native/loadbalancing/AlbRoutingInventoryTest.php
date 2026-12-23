<?php

/**
 * Test listener coverage, immutable action and member identity, and scoped IPAM placement.
 *
 * @copyright   Copyright (C) 2026 Björn Rudner
 * @license     https://www.gnu.org/licenses/gpl-3.0.en.html
 */

declare(strict_types=1);

namespace BR\IonosCloud\Collector\Tests\Unit\LoadBalancing;

use BR\IonosCloud\Collector\AlbRoutingInventory;
use BR\IonosCloud\Collector\Inventory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

require_once __DIR__.'/../../../../collectors/src/IonosApi.php';
require_once __DIR__.'/../../../../collectors/src/Inventory.php';
require_once __DIR__.'/../../../../collectors/src/AlbRoutingInventory.php';

/**
 * Test listener coverage, immutable action and member identity, and scoped IPAM placement.
 *
 * @since 0.3.0
 */
final class AlbRoutingInventoryTest extends TestCase
{
    private const VDC = 'aaaaaaaa-aaaa-4aaa-aaaa-aaaaaaaaaaaa';
    private const ALB = 'bbbbbbbb-bbbb-4bbb-abbb-bbbbbbbbbbbb';
    private const RULE = 'cccccccc-cccc-4ccc-accc-cccccccccccc';
    private const GROUP = 'dddddddd-dddd-4ddd-addd-dddddddddddd';
    private const IP = '203.0.113.11';
    private const TARGET = ['ip' => 'fd00:0:0:0::1', 'port' => 80, 'weight' => 0];

    /**
     * Return the ALB columns shared with the listener and backend address sources.
     *
     * @return array<array-key,mixed>
     */
    private static function Balancer(): array
    {
        return ['cloud_resource_id' => self::VDC, 'provider_resource_id' => self::ALB,
            'listener_ips' => [self::IP], 'backend_lan' => '3'];
    }

    /**
     * Exercise the API projection and scoped coverage guard using one synthetic Compute response per path.
     *
     * @param array<string,mixed> $aProperties
     * @param array<array-key,mixed> $aResponse
     * @return list<array<mixed>>
     * @throws \BR\IonosCloud\Collector\InventoryError If inventory retrieval fails.
     * @throws \RuntimeException If the fixture is invalid.
     */
    private static function Rules(array $aProperties, array $aResponse = []): array
    {
        $get = static fn (string $base, string $path): array => match (true) {
            $path === '/datacenters' => ['items' => [['id' => self::VDC]]],
            str_ends_with($path, '/applicationloadbalancers') => ['items' => [['id' => self::ALB]]],
            str_ends_with($path, '/forwardingrules') => $aResponse + [
                'items' => [['id' => self::RULE, 'properties' => $aProperties + [
                    'name' => 'Listener', 'listenerIp' => self::IP, 'listenerPort' => 443, 'protocol' => 'HTTPS',
                ]]]
            ],
            default => self::fail('Unexpected fixture request.'),
        };
        $report = (new Inventory($get))->Collect(['compute' => ['bases' => ['https://example.invalid'], 'resources' => [
            '/datacenters' => ['offset' => false],
            '/datacenters/{datacenterId}/applicationloadbalancers' => ['offset' => false],
            AlbRoutingInventory::RULES => ['offset' => false, 'albRuleSync' => true],
        ]]]);
        return AlbRoutingInventory::Rules($report, [self::Balancer()]);
    }

    /**
     * Test one independent target group and its reported members.
     *
     * @param array<array-key,mixed> $aTargets
     * @return array<array-key,mixed>
     */
    private static function Group(array $aTargets): array
    {
        return ['provider_resource_id' => self::GROUP, 'targets' => $aTargets];
    }

    /**
     * A named action retains its identity when reordered and only whitelisted operands enter the CMDB.
     *
     * @throws \JsonException If JSON processing fails.
     * @throws \PHPUnit\Framework\Exception If a test assertion cannot be evaluated.
     * @throws \RuntimeException If the fixture is invalid.
     */
    public function testActionOrderAndProjection(): void
    {
        $forward = [
            'type' => 'FORWARD',
            'name' => 'app',
            'targetGroup' => self::GROUP,
            'conditions' => [
                [
                    'type' => 'PATH',
                    'condition' => 'STARTS_WITH',
                    'value' => '/app',
                    'negate' => false,
                    'ignored' => 'test'
                ]
            ]
        ];
        $redirect = [
            'name' => 'redirect',
            'type' => 'REDIRECT',
            'location' => 'https://example.invalid/',
            'conditions' => []
        ];
        $static = ['name' => 'fallback', 'type' => 'STATIC', 'responseMessage' => 'excluded fixture content'];
        $rules = self::Rules(['httpRules' => [$forward, $redirect, $static]]);
        self::assertSame('https', $rules[0]['protocol']);
        self::assertArrayNotHasKey('responseMessage', $rules[0]['httpRules'][2]);
        self::assertArrayNotHasKey('ignored', $rules[0]['httpRules'][0]['conditions'][0]);
        $groups = [self::Group([])];
        [$app, $location, $fallback] = AlbRoutingInventory::HttpRules($rules, $groups);
        self::assertSame(self::GROUP, $app['target_group_id']);
        self::assertSame(1, $app['position']);
        self::assertSame(
            $forward['conditions'][0]['negate'],
            json_decode($app['conditions'], true, flags: JSON_THROW_ON_ERROR)['negate']
        );
        self::assertNull($app['status_code']);
        self::assertNull($location['target_group_id']);
        self::assertSame(301, $location['status_code']);
        self::assertSame('', $location['conditions']);
        self::assertNull($fallback['conditions']);
        self::assertSame(503, $fallback['status_code']);
        $reordered = AlbRoutingInventory::HttpRules(
            self::Rules(['httpRules' => [$static, $redirect, $forward]]),
            $groups
        );
        self::assertSame($app['primary_key'], $reordered[2]['primary_key']);
        self::assertSame(3, $reordered[2]['position']);
    }

    /**
     * Only an explicit empty collection establishes absence.
     *
     * @throws \PHPUnit\Framework\ExpectationFailedException If the result differs from the expected value.
     * @throws \RuntimeException If the fixture is invalid.
     * @throws \JsonException If JSON processing fails.
     */
    public function testEmptyListsAndMissingPage(): void
    {
        self::assertSame([], AlbRoutingInventory::HttpRules(self::Rules(['httpRules' => []]), []));
        self::assertSame([], AlbRoutingInventory::Members([self::Group([])], [], [], true, true));
        $this->expectExceptionMessage('unresolved_continuation');
        self::Rules([], ['totalCount' => 2]);
    }

    /**
     * Fail closed on ambiguous names, malformed lists or unknown action references.
     *
     * @return iterable<array<mixed>>
     */
    public static function InvalidRules(): iterable
    {
        $rule = ['name' => 'Default', 'type' => 'STATIC'];
        yield 'missing list' => [[]];
        yield 'missing name' => [['httpRules' => [['type' => 'STATIC']]]];
        yield 'duplicate names' => [['httpRules' => [$rule, array_replace($rule, ['name' => 'default'])]]];
        yield 'reserved string' => [['httpRules' => [array_replace($rule, ['name' => '<NULL>'])]]];
        yield 'unknown group' => [
            ['httpRules' => [['type' => 'FORWARD', 'name' => 'app', 'targetGroup' => self::GROUP]]]
        ];
        yield 'missing URL' => [['httpRules' => [['type' => 'REDIRECT', 'name' => 'app']]]];
        yield 'invalid code' => [['httpRules' => [array_replace($rule, ['statusCode' => 777])]]];
        yield 'explicit null conditions' => [['httpRules' => [$rule + ['conditions' => null]]]];
        yield 'missing condition type' => [['httpRules' => [$rule + ['conditions' => [[]]]]]];
        yield 'invalid negate' => [
            ['httpRules' => [$rule + ['conditions' => [['type' => 'PATH', 'negate' => 'false']]]]]
        ];
    }

    /**
     * An invalid embedded rule never yields a partial native expiry dataset.
     *
     * @param array<string,mixed> $aProperties
     * @throws \PHPUnit\Framework\Exception If a test assertion cannot be evaluated.
     * @throws \RuntimeException If the fixture is invalid.
     * @throws \JsonException If JSON processing fails.
     */
    #[DataProvider('invalidRules')]
    public function testInvalidHttpRules(array $aProperties): void
    {
        $rules = self::Rules($aProperties);
        self::assertCount(1, $rules);
        $this->expectException(RuntimeException::class);
        AlbRoutingInventory::HttpRules($rules, []);
    }

    /**
     * Different ports identify independent members; IP spelling, weight and maintenance do not.
     *
     * @throws \PHPUnit\Framework\ExpectationFailedException If the result differs from the expected value.
     * @throws \RuntimeException If the fixture is invalid.
     */
    public function testMemberIdentityAndMaintenance(): void
    {
        $targets = [self::TARGET, array_replace(self::TARGET, ['port' => 443, 'maintenanceEnabled' => false])];
        $initial = AlbRoutingInventory::Members([self::Group($targets)], [], [], false, false);
        self::assertSame(self::GROUP.'/fd00::1/80', $initial[0]['primary_key']);
        self::assertSame('fd00::1', $initial[0]['address']);
        self::assertSame(0, $initial[0]['weight']);
        self::assertNull($initial[0]['maintenance_enabled']);
        self::assertSame('disabled', $initial[1]['maintenance_enabled']);
        $targets[0] = ['ip' => 'fd00::1', 'port' => 80, 'weight' => 256, 'maintenanceEnabled' => true];
        $updated = AlbRoutingInventory::Members([self::Group($targets)], [], [], false, false);
        self::assertSame($initial[0]['primary_key'], $updated[0]['primary_key']);
        self::assertSame('enabled', $updated[0]['maintenance_enabled']);
    }

    /**
     * A shared address may be created only once in a verified VDC, irrespective of the number of ports.
     *
     * @throws \PHPUnit\Framework\ExpectationFailedException If the result differs from the expected value.
     * @throws \RuntimeException If the fixture is invalid.
     * @throws \JsonException If JSON processing fails.
     */
    public function testPrivateAddressScope(): void
    {
        $group = self::Group([self::TARGET, array_replace(self::TARGET, ['port' => 443])]);
        $rules = self::Rules(['httpRules' => [['name' => 'app', 'type' => 'FORWARD', 'targetGroup' => self::GROUP]]]);
        $actions = AlbRoutingInventory::HttpRules($rules, [$group]);
        $balancers = [self::Balancer()];
        $members = AlbRoutingInventory::Members([$group], $actions, $balancers, true, true);
        self::assertSame([['scope' => self::VDC, 'ip' => 'fd00::1']], AlbRoutingInventory::MemberHosts($members));
        self::assertSame(self::VDC.'/3', $members[0]['network']);
        $disabled = AlbRoutingInventory::Members([$group], $actions, $balancers, true, false);
        self::assertNotNull($disabled[0]['warning']);
        self::assertSame([], AlbRoutingInventory::MemberHosts($disabled));
        $second = self::Balancer();
        $second['cloud_resource_id'] = self::RULE;
        $balancers[] = $second;
        $otherAction = $actions[0];
        $otherAction['forwarding_rule_id'] = self::RULE.'/'.self::ALB.'/'.self::RULE;
        $actions[] = $otherAction;
        $ambiguous = AlbRoutingInventory::Members([$group], $actions, $balancers, true, true);
        self::assertStringContainsString('found 2', $ambiguous[0]['warning']);
        self::assertSame([], AlbRoutingInventory::MemberHosts($ambiguous));
    }

    /**
     * Separate ALBs sharing a backend LAN provide one context, while an unused private group provides none.
     *
     * @throws \PHPUnit\Framework\ExpectationFailedException If the result differs from the expected value.
     * @throws \RuntimeException If the fixture is invalid.
     * @throws \JsonException If JSON processing fails.
     */
    public function testSharedBackendAndUnusedPrivateGroup(): void
    {
        $group = self::Group([self::TARGET]);
        $actions = AlbRoutingInventory::HttpRules(self::Rules(['httpRules' => [
            ['type' => 'FORWARD', 'name' => 'shared', 'targetGroup' => self::GROUP],
        ]]), [$group]);
        $second = self::Balancer();
        $second['provider_resource_id'] = self::GROUP;
        $reference = $actions[0];
        $reference['forwarding_rule_id'] = self::VDC.'/'.self::GROUP.'/'.self::RULE;
        $actions[] = $reference;
        $balancers = [self::Balancer(), $second];
        $members = AlbRoutingInventory::Members([$group], $actions, $balancers, true, true);
        self::assertNull($members[0]['warning']);
        self::assertSame(self::VDC.'/3', $members[0]['network']);
        $unused = AlbRoutingInventory::Members([$group], [], $balancers, true, true);
        self::assertStringContainsString('found 0', $unused[0]['warning']);
        self::assertSame([], AlbRoutingInventory::MemberHosts($unused));
    }

    /**
     * Incomplete target data cannot authorize expiry of any member.
     *
     * @return iterable<array<mixed>>
     */
    public static function InvalidTargets(): iterable
    {
        yield 'missing targets' => [['provider_resource_id' => self::GROUP]];
        yield 'missing weight' => [self::Group([['ip' => '10.0.0.1', 'port' => 80]])];
        yield 'duplicate canonical key' => [
            self::Group([self::TARGET, array_replace(self::TARGET, ['ip' => 'fd00::1'])])
        ];
        yield 'port not a scalar' => [self::Group([array_replace(self::TARGET, ['port' => []])])];
        yield 'too large weight' => [self::Group([array_replace(self::TARGET, ['weight' => 257])])];
        yield 'maintenance not bool' => [self::Group([self::TARGET + ['maintenanceEnabled' => 0]])];
        yield 'subnet' => [self::Group([array_replace(self::TARGET, ['ip' => '10.1.1.1/24'])])];
    }

    /**
     * Malformed target lists must stop the dependent source without touching independent imports.
     *
     * @param array<string,mixed> $aGroup
     * @throws \RuntimeException If the fixture is invalid.
     */
    #[DataProvider('invalidTargets')]
    public function testInvalidMemberLists(array $aGroup): void
    {
        $this->expectException(RuntimeException::class);
        AlbRoutingInventory::Members([$aGroup], [], [], false, false);
    }
}
