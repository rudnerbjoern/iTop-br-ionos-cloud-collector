<?php

/**
 * Verify classic load balancer inventory and native synchronization definitions.
 *
 * @copyright   Copyright (C) 2026 Björn Rudner
 * @license     https://www.gnu.org/licenses/gpl-3.0.en.html
 */

declare(strict_types=1);

namespace BR\IonosCloud\Collector\Tests\Unit\LoadBalancing;

use BR\IonosCloud\Collector\ClassicLoadBalancerInventory;
use BR\IonosCloud\Collector\Inventory;
use BR\IonosCloud\Collector\InventoryError;
use BR\IonosCloud\Collector\Run;
use PHPUnit\Framework\TestCase;
use RuntimeException;

require_once __DIR__.'/../../../../collectors/src/Run.php';

/**
 * Test classic load balancers through the deployed read plan and native source definitions.
 *
 * @since 0.3.0
 */
final class ClassicLoadBalancerInventoryTest extends TestCase
{
    private const CLOUD = '173f083f-4944-46da-a896-e7b9b1003f01';
    private const A = '173f083f-4944-46da-a896-e7b9b1003f02';
    private const B = '173f083f-4944-46da-a896-e7b9b1003f03';
    private const NIC = '173f083f-4944-46da-a896-e7b9b1003f04';
    private const SPARE = '173f083f-4944-46da-a896-e7b9b1003f05';
    private const VDCS = [['provider_resource_id' => self::CLOUD, 'org_id' => 17]];
    private const NICS = [self::NIC => ['cloud' => self::CLOUD], self::SPARE => ['cloud' => self::CLOUD]];

    /**
     * Read one row per page, with membership continuation supplied explicitly by the API.
     *
     * @param array<array-key,mixed> $aMemberSets
     * @param array<array-key,mixed> $aRequests
     * @return array<array-key,mixed>
     * @throws \BR\IonosCloud\Collector\InventoryError If inventory retrieval fails.
     * @throws \JsonException If JSON processing fails.
     * @throws \PHPUnit\Framework\Exception If a test assertion cannot be evaluated.
     * @throws \RuntimeException If the fixture is invalid.
     */
    private function Inventory(array $aMemberSets, array &$aRequests, ?string $fail = null, ?string $next = null): array
    {
        $path = '/datacenters/'.self::CLOUD.'/loadbalancers';
        $members = '/datacenters/{datacenterId}/loadbalancers/{loadbalancerId}/balancednics';
        $records = ['/datacenters' => [['id' => self::CLOUD]], $path => []];
        foreach ([self::A, self::B] as $i => $uuid) {
            $records[$path][] = ['id' => $uuid, 'properties' => [
                'name' => 'Classic '.$i, 'ip' => '192.0.2.'.(20 + $i), 'dhcp' => (bool) $i]];
            $records["$path/$uuid/balancednics"] = array_map(
                static fn ($id) => ['id' => $id],
                $aMemberSets[$uuid] ?? []
            );
        }
        $plan = Run::SyncProducts(
            Run::SelectedProducts(['ionos_products' => 'compute']),
            false,
            bIncludeClassicBalancers: true,
            bIncludeClassicMemberships: true
        );
        $compute = $plan['compute'] ?? self::fail('Missing Compute plan.');
        $plan['compute'] = $compute;
        $plan['compute']['resources'] = array_intersect_key($compute['resources'], array_flip([
            '/datacenters', '/datacenters/{datacenterId}/loadbalancers', $members,
        ]));
        self::assertCount(3, $plan['compute']['resources']);
        $get = static function ($base, $path, $query) use ($records, &$aRequests, $fail, $next): array {
            $offset = $query['offset'] ?? 0;
            $aRequests[$path][] = $query;
            if ($path === $fail && $offset === 1) {
                throw new InventoryError('forbidden');
            }
            $rows = $records[$path];
            $page = ['totalCount' => count($rows), 'items' => array_slice($rows, $offset, 1)];
            if (str_ends_with($path, '/balancednics') && $offset === 0 && count($rows) > 1) {
                $page['_links']['next']['href'] = $next ?? '?offset=1&limit=1';
            }
            return $page;
        };
        return (new Inventory($get, 1))->Collect($plan);
    }

    /**
     * Source keys identify CIs and endpoint pairs, including one NIC reported by two balancers.
     *
     * @throws \PHPUnit\Framework\Exception If a test assertion cannot be evaluated.
     * @throws \RuntimeException If the fixture is invalid.
     * @throws \JsonException If JSON processing fails.
     */
    public function testMapsObservedPairsAndFollowsTheAdvertisedMemberPage(): void
    {
        $calls = [];
        $report = $this->Inventory([self::A => [self::NIC, self::SPARE], self::B => [self::NIC]], $calls);
        $rows = ClassicLoadBalancerInventory::Balancers($report, self::VDCS);
        self::assertSame([self::A, self::B], array_column($rows, 'primary_key'));
        self::assertSame([self::A, self::B], array_column($rows, 'provider_resource_id'));
        self::assertSame([self::CLOUD, self::CLOUD], array_column($rows, 'cloud_id'));
        self::assertSame(['Classic 0', 'Classic 1'], array_column($rows, 'name'));
        self::assertSame(['192.0.2.20', '192.0.2.21'], array_column($rows, 'ip_address'));
        self::assertSame(['0', '1'], array_column($rows, 'dhcp'));
        self::assertSame(['production', 'production'], array_column($rows, 'status'));

        $links = ClassicLoadBalancerInventory::Memberships($report, $rows, self::NICS);
        self::assertCount(3, $links);
        $expected = [self::A => [self::NIC, self::SPARE], self::B => [self::NIC]];
        $keys = [];
        foreach ($expected as $owner => $interfaces) {
            foreach ($interfaces as $id) {
                $key = "$owner/$id";
                $keys[$key] = ['primary_key' => $key, 'load_balancer_id' => $owner, 'logicalinterface_id' => $id];
            }
        }
        self::assertEquals($keys, array_column($links, null, 'primary_key'));
        $path = '/datacenters/'.self::CLOUD.'/loadbalancers/'.self::A.'/balancednics';
        self::assertCount(2, $calls[$path]);
        self::assertArrayNotHasKey('offset', $calls[$path][0]);
        self::assertSame(1, (int) $calls[$path][1]['offset']);
    }

    /**
     * Unnamed resources retain their UUID across the locally displayed fallback and a later rename.
     *
     * @throws \PHPUnit\Framework\ExpectationFailedException If the result differs from the expected value.
     * @throws \RuntimeException If the fixture is invalid.
     */
    public function testMissingBalancerNameFallsBackToTheStableUuid(): void
    {
        $path = '/datacenters/'.self::CLOUD.'/loadbalancers';
        $scope = ['product' => 'compute', 'template' => ClassicLoadBalancerInventory::BALANCERS,
            'path' => $path, 'complete' => true, 'status' => 'present'];
        foreach ([[], ['name' => ''], ['name' => '   '], ['name' => 'Renamed balancer']] as $fields) {
            $scope['items'] = [['id' => self::A, 'attributes' => $fields]];
            $rows = ClassicLoadBalancerInventory::Balancers(['scopes' => [$scope]], self::VDCS);
            self::assertSame(self::A, $rows[0]['primary_key']);
            self::assertSame(trim($fields['name'] ?? '') ?: 'Classic load balancer '.self::A, $rows[0]['name']);
        }
    }

    /**
     * Membership requires the observed native interface and its owning VDC to agree.
     *
     * @throws \RuntimeException If the fixture is invalid.
     * @throws \JsonException If JSON processing fails.
     */
    public function testMemberFromAnotherVdcCannotReachTheLinkSource(): void
    {
        $calls = [];
        $report = $this->Inventory([self::A => [self::NIC]], $calls);
        $balancers = ClassicLoadBalancerInventory::Balancers($report, self::VDCS);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('/loadbalancers/'.self::A.'/balancednics');
        ClassicLoadBalancerInventory::Memberships($report, $balancers, [self::NIC => ['cloud' => self::B]]);
    }

    /**
     * A failed page of members leaves the independent, complete CI inventory usable.
     *
     * @throws \PHPUnit\Framework\Exception If a test assertion cannot be evaluated.
     * @throws \RuntimeException If the fixture is invalid.
     * @throws \JsonException If JSON processing fails.
     */
    public function testPartialMembersCannotAuthorizeWithdrawal(): void
    {
        $calls = [];
        $path = '/datacenters/'.self::CLOUD.'/loadbalancers/'.self::A.'/balancednics';
        $report = $this->Inventory([self::A => [self::SPARE, self::NIC]], $calls, $path);
        $balancers = ClassicLoadBalancerInventory::Balancers($report, self::VDCS);
        self::assertCount(2, $balancers);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage($path);
        ClassicLoadBalancerInventory::Memberships($report, $balancers, self::NICS);
    }

    /**
     * A server-supplied continuation must stay on the original authenticated resource.
     *
     * @throws \RuntimeException If the fixture is invalid.
     * @throws \JsonException If JSON processing fails.
     */
    public function testForeignContinuationCannotAuthorizeWithdrawal(): void
    {
        $calls = [];
        $report = $this->Inventory(
            [self::A => [self::NIC, self::SPARE]],
            $calls,
            next: 'https://other.example.org/?offset=1&limit=1'
        );
        $balancers = ClassicLoadBalancerInventory::Balancers($report, self::VDCS);
        $this->expectException(RuntimeException::class);
        ClassicLoadBalancerInventory::Memberships($report, $balancers, self::NICS);
    }

    /**
     * A failed parent list cannot authorize CI retirement even when that page returned valid rows.
     *
     * @throws \RuntimeException If the fixture is invalid.
     * @throws \JsonException If JSON processing fails.
     */
    public function testFailedSecondBalancerPageBlocksCiRetirement(): void
    {
        $calls = [];
        $path = '/datacenters/'.self::CLOUD.'/loadbalancers';
        $report = $this->Inventory([], $calls, $path);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage($path);
        ClassicLoadBalancerInventory::Balancers($report, self::VDCS);
    }
}
