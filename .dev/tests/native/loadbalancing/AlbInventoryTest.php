<?php

/**
 * Verify independent inventory coverage for application load balancers and target groups.
 *
 * @copyright   Copyright (C) 2026 Björn Rudner
 * @license     https://www.gnu.org/licenses/gpl-3.0.en.html
 */

declare(strict_types=1);

namespace BR\IonosCloud\Collector\Tests\Unit\LoadBalancing;

use BR\IonosCloud\Collector\AlbInventory;
use BR\IonosCloud\Collector\ManagedLoadBalancerInventory;
use BR\IonosCloud\Collector\Tests\Support\CollectorFiles;
use PHPUnit\Framework\TestCase;
use RuntimeException;

require_once __DIR__.'/../../../../collectors/src/AlbInventory.php';
require_once __DIR__.'/../../support/CollectorFiles.php';

/**
 * Test that each parent source depends only on its own complete inventory.
 *
 * @since 0.3.0
 */
final class AlbInventoryTest extends TestCase
{
    private const VDC = 'b06c3a86-18e9-4506-8d15-c4b76b9ddc9e';
    private const ALB = '6918cf43-98bd-4ed1-acea-2d6539802f1e';
    private const GROUP = 'e364e538-cc62-4ca2-81be-007c8ea0ab21';

    /**
     * Build the per-template observations emitted by the paginated compute inventory.
     *
     * @param array<array-key,mixed> $aItems
     * @return array<array-key,mixed>
     */
    private static function Scope(string $sTemplate, string $sPath, array $aItems): array
    {
        return ['product' => 'compute', 'template' => $sTemplate, 'path' => $sPath,
            'complete' => true, 'status' => $aItems === [] ? 'empty' : 'present', 'items' => $aItems];
    }

    /**
     * Project both LANs of the Frankfurt fixture with one independent failure outside this source.
     *
     * @param array<string,mixed> $aProperties
     * @return list<array<mixed>>
     * @throws \RuntimeException If the fixture is invalid.
     */
    private static function Balancers(array $aProperties): array
    {
        $base = '/datacenters/'.self::VDC;
        $lans = array_map(static fn ($n) => ['cloud_id' => self::VDC, 'provider_resource_id' => (string) $n,
            'public' => $n === 1 ? '1' : '0'], [1, 2]);
        $report = ['complete' => false, 'scopes' => [
            self::Scope('/datacenters', '/datacenters', [['id' => self::VDC]]),
            self::Scope('/datacenters/{datacenterId}/lans', "$base/lans", $lans),
            self::Scope(
                AlbInventory::BALANCERS,
                "$base/applicationloadbalancers",
                [['id' => self::ALB, 'attributes' => $aProperties]]
            ),
            ['product' => 'other', 'template' => '/failed', 'complete' => false],
        ]];
        return AlbInventory::LoadBalancers($report, [['provider_resource_id' => self::VDC, 'org_id' => 17]], $lans);
    }

    /**
     * Keep frontend and backend roles separate in both installed profiles.
     *
     * @throws \PHPUnit\Framework\ExpectationFailedException If the result differs from the expected value.
     * @throws \RuntimeException If the fixture is invalid.
     */
    public function testBareAndBridgeAssignments(): void
    {
        $balancers = self::Balancers(['name' => 'Orders', 'listenerLan' => 1, 'targetLan' => 2,
            'ips' => ['203.0.113.66'], 'lbPrivateIps' => ['2001:0db8::24/64']]);
        foreach ([false => 'address', true => 'ipaddress_id'] as $profile => $field) {
            [$parents, $listeners, $backends] = ManagedLoadBalancerInventory::SourceRows($balancers, (bool) $profile);
            self::assertSame(['1', '2'], [$parents[0]['listener_lan_id'], $parents[0]['backend_lan_id']]);
            self::assertSame('203.0.113.66', $listeners[0][$field]);
            self::assertSame('2001:db8::24', $backends[0][$field]);
            self::assertSame(self::VDC.'/'.self::ALB.($profile ? '/public' : ''), $listeners[0]['load_balancer_id']);
        }
    }

    /**
     * Missing and confirmed-empty address lists must result in different synchronization outcomes.
     *
     * @throws \PHPUnit\Framework\Exception If a test assertion cannot be evaluated.
     * @throws \RuntimeException If the fixture is invalid.
     */
    public function testMissingListenerListPreservesOnlyListenerRole(): void
    {
        [$balancer] = self::Balancers(['name' => 'Orders', 'listenerLan' => 1, 'targetLan' => 2, 'lbPrivateIps' => []]);
        self::assertSame(self::ALB, $balancer['provider_resource_id']);
        self::assertArrayHasKey('listener_ips', $balancer['address_errors']);
        self::assertArrayNotHasKey('backend_ips', $balancer['address_errors']);
        self::assertSame([], $balancer['backend_ips']);
    }

    /**
     * An unused group does not depend on VDC or routing evidence. A missing member list remains unknown.
     *
     * @throws \PHPUnit\Framework\ExpectationFailedException If the result differs from the expected value.
     * @throws \RuntimeException If the fixture is invalid.
     */
    public function testGroupWithoutMemberListSurvivesUnrelatedFailure(): void
    {
        $group = [
            'id' => self::GROUP,
            'attributes' => ['name' => 'Pool', 'algorithm' => 'LEAST_CONNECTION', 'protocol' => 'HTTP']
        ];
        $report = ['complete' => false, 'scopes' => [self::Scope('/targetgroups', '/targetgroups', [$group]),
            ['product' => 'compute', 'template' => AlbInventory::BALANCERS, 'complete' => false]]];
        [$row] = AlbInventory::TargetGroups($report, 17);
        self::assertSame(self::GROUP, $row['primary_key']);
        self::assertSame('production', $row['status']);
        self::assertSame('least_connection', $row['algorithm']);
        self::assertSame(17, $row['org_id']);
        self::assertNull($row['protocol_version']);
        self::assertNull($row['targets']);
        $report['scopes'][0]['items'][0]['attributes']['targets'] = [];
        self::assertSame([], AlbInventory::TargetGroups($report, 17)[0]['targets']);
    }

    /**
     * Incomplete and duplicate scopes cannot expire any group.
     *
     * @throws \RuntimeException If the fixture is invalid.
     */
    public function testRejectsDuplicateGroupScope(): void
    {
        $scope = self::Scope('/targetgroups', '/targetgroups', []);
        $this->expectException(RuntimeException::class);
        AlbInventory::TargetGroups(['scopes' => [$scope, $scope]], 17);
    }

    /**
     * Keep the lifecycle of the two CIs and the shared native address objects explicit.
     *
     * @throws \PHPUnit\Framework\ExpectationFailedException If the result differs from the expected value.
     * @throws \JsonException If JSON processing fails.
     * @throws \RuntimeException If the fixture is invalid.
     */
    public function testNativeSourcePolicies(): void
    {
        foreach (
            ['AlbCollector', 'AlbTargetGroupCollector', 'AlbListenerAddressCollector', 'AlbBackendAddressCollector',
            'AlbListenerAddressCollectorTeemIp', 'AlbBackendAddressCollectorTeemIp'] as $source
        ) {
            $definition = CollectorFiles::Source($source);
            self::assertSame(
                ['master_locked'],
                array_values(array_unique(array_column($definition['attribute_list'], 'update_policy')))
            );
            if (str_contains($source, 'Address')) {
                self::assertSame('ignore', $definition['delete_policy']);
            } else {
                self::assertSame('update', $definition['delete_policy']);
                self::assertSame('status:obsolete', $definition['delete_policy_update']);
            }
        }
    }
}
