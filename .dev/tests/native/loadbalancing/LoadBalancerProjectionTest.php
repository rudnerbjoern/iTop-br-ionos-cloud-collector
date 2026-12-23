<?php

/**
 * Verify routing fields, HTTP actions and continuation links in the shared inventory.
 *
 * @copyright   Copyright (C) 2026 Björn Rudner
 * @license     https://www.gnu.org/licenses/gpl-3.0.en.html
 */

declare(strict_types=1);

namespace BR\IonosCloud\Collector\Tests\Unit\LoadBalancing;

use BR\IonosCloud\Collector\AlbInventory;
use BR\IonosCloud\Collector\AlbRoutingInventory;
use BR\IonosCloud\Collector\Inventory;
use BR\IonosCloud\Collector\Run;
use BR\IonosCloud\Collector\Tests\Support\InventoryFixture;
use PHPUnit\Framework\TestCase;

require_once __DIR__.'/../../../../collectors/src/Run.php';
require_once __DIR__.'/../../support/InventoryFixture.php';

/**
 * Verify routing fields, HTTP actions and continuation links in the shared inventory.
 *
 * @since 0.3.0
 */
final class LoadBalancerProjectionTest extends TestCase
{
    /**
     * Routing rules retain inventory attributes, linked targets and IP observations.
     *
     * @throws \PHPUnit\Framework\ExpectationFailedException If the result differs from the expected value.
     * @throws \BR\IonosCloud\Collector\InventoryError If inventory retrieval fails.
     * @throws \RuntimeException If the fixture is invalid.
     */
    public function testRoutingProjectionKeepsPortRangesTargetsAndPrivateAddresses(): void
    {
        $properties = [
            'lbPrivateIps' => ['192.0.2.3'],
            'targetPortRange' => ['start' => 443, 'end' => 443],
            'httpRules' => [['type' => 'FORWARD', 'targetGroup' => 'group', 'responseMessage' => 'private text']],
        ];
        $scope = InventoryFixture::CollectScope(
            static fn () => ['items' => [['id' => 'rule', 'properties' => $properties]]],
            ['offset' => false]
        );
        $rule = $scope['items'][0];

        self::assertSame(['start' => 443, 'end' => 443], $rule['attributes']['targetPortRange']);
        self::assertSame([['type' => 'FORWARD', 'targetGroup' => 'group']], $rule['attributes']['httpRules']);
        self::assertSame('lbPrivateIps', $rule['ipFacts'][0]['field']);
    }

    /**
     * Projection retains named actions in order and excludes unrequested provider payloads.
     *
     * @throws \PHPUnit\Framework\ExpectationFailedException If the result differs from the expected value.
     * @throws \BR\IonosCloud\Collector\InventoryError If inventory retrieval fails.
     * @throws \RuntimeException If the fixture is invalid.
     */
    public function testAlbHttpRuleProjectionPreservesConditionsAndCoverage(): void
    {
        $condition = ['type' => 'PATH', 'condition' => 'STARTS_WITH', 'value' => '/checkout', 'negate' => false];
        $properties = ['httpRules' => [
            ['name' => 'route', 'type' => 'FORWARD', 'targetGroup' => 'group',
                'conditions' => [$condition + ['unrequested' => 42]]],
            ['name' => 'maintenance', 'type' => 'STATIC', 'statusCode' => 503,
                'conditions' => [], 'responseMessage' => 'private HTML'],
        ], 'serverCertificates' => ['private']];
        $scope = InventoryFixture::CollectScope(static fn () => ['items' => [
            ['id' => 'populated', 'properties' => $properties],
            ['id' => 'empty', 'properties' => ['httpRules' => []]],
            ['id' => 'unknown', 'properties' => []],
        ]], ['offset' => false, 'albRuleSync' => true]);
        self::assertTrue($scope['complete']);
        self::assertSame(['httpRules' => [
            ['name' => 'route', 'type' => 'FORWARD', 'targetGroup' => 'group', 'conditions' => [$condition]],
            ['name' => 'maintenance', 'type' => 'STATIC', 'statusCode' => 503, 'conditions' => []],
        ]], $scope['items'][0]['attributes']);
        self::assertSame([], $scope['items'][1]['attributes']['httpRules']);
        self::assertNull($scope['items'][2]['attributes']['httpRules']);
    }

    /**
     * The deployed rule path follows the provider's page link without rereading its ALB.
     *
     * @throws \BR\IonosCloud\Collector\InventoryError If inventory retrieval fails.
     * @throws \JsonException If JSON processing fails.
     * @throws \PHPUnit\Framework\Exception If a test assertion cannot be evaluated.
     * @throws \RuntimeException If the fixture is invalid.
     */
    public function testAlbSyncPlanFollowsRuleContinuationFromOneBalancerInventory(): void
    {
        $basePlan = Run::SelectedProducts(['ionos_products' => 'compute']);
        $plan = Run::SyncProducts($basePlan, false, bIncludeAlbRules: true, bIncludeTargetGroups: true);
        $paths = ['/datacenters', AlbInventory::BALANCERS, AlbInventory::GROUPS, AlbRoutingInventory::RULES];
        $compute = $plan['compute'] ?? self::fail('Missing Compute plan.');
        $plan['compute'] = $compute;
        $plan['compute']['resources'] = array_intersect_key($compute['resources'], array_flip($paths));
        self::assertCount(4, $plan['compute']['resources']);
        $calls = [];
        $get = static function (string $base, string $path, array $query) use (&$calls): array {
            $offset = $query['offset'] ?? 0;
            $calls[$path][] = $offset;
            return match ($path) {
                '/targetgroups' => ['totalCount' => 0, 'items' => []],
                '/datacenters' => ['totalCount' => 1, 'items' => [['id' => 'vdc']]],
                '/datacenters/vdc/applicationloadbalancers' => ['totalCount' => 1, 'items' => [['id' => 'alb']]],
                '/datacenters/vdc/applicationloadbalancers/alb/forwardingrules' => [
                    'totalCount' => 2, 'items' => [['id' => "rule-$offset"]],
                    '_links' => ['next' => $offset === 0 ? ['href' => '?offset=1&limit=1'] : null],
                ],
                default => self::fail('Unexpected fixture request.'),
            };
        };
        $report = (new Inventory($get, 1))->Collect($plan);
        self::assertTrue($report['complete']);
        self::assertSame([0], $calls['/datacenters/vdc/applicationloadbalancers']);
        self::assertSame([0, 1], $calls['/datacenters/vdc/applicationloadbalancers/alb/forwardingrules']);
    }

    /**
     * Target-group completeness and membership completeness are independent.
     *
     * @throws \PHPUnit\Framework\ExpectationFailedException If the result differs from the expected value.
     * @throws \BR\IonosCloud\Collector\InventoryError If inventory retrieval fails.
     * @throws \RuntimeException If the fixture is invalid.
     */
    public function testAlbTargetProjectionDistinguishesEmptyMissingAndInvalidTargets(): void
    {
        $target = ['ip' => '10.90.4.8', 'port' => 443, 'weight' => 0, 'maintenanceEnabled' => false];
        $scope = InventoryFixture::CollectScope(static fn () => ['items' => [
            ['id' => 'one', 'properties' => ['targets' => [$target + ['private' => 'omit']]]],
            ['id' => 'empty', 'properties' => ['targets' => []]],
            ['id' => 'absent', 'properties' => []],
            ['id' => 'invalid', 'properties' => ['targets' => ['unexpected' => 'shape']]],
        ]], ['offset' => false, 'targetGroupSync' => true]);
        self::assertTrue($scope['complete']);
        $attributes = array_column($scope['items'], 'attributes');
        self::assertSame([[$target], [], null, null], array_column($attributes, 'targets'));
    }
}
