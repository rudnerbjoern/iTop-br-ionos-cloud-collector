<?php

/**
 * Verify explicit security group assignments and owner-scoped firewall rules against synthetic IONOS pages.
 *
 * @copyright   Copyright (C) 2026 Björn Rudner
 * @license     https://www.gnu.org/licenses/gpl-3.0.en.html
 */

declare(strict_types=1);

namespace BR\IonosCloud\Collector\Tests\Unit\Network;

use BR\IonosCloud\Collector\Inventory;
use BR\IonosCloud\Collector\IonosApi;
use BR\IonosCloud\Collector\InventoryError;
use BR\IonosCloud\Collector\NicInventory;
use BR\IonosCloud\Collector\Run;
use BR\IonosCloud\Collector\SecurityGroupInventory;
use BR\IonosCloud\Collector\VmInventory;
use PHPUnit\Framework\TestCase;
use RuntimeException;

require_once __DIR__.'/../../../../collectors/src/Run.php';

/**
 * Verify explicit security group assignments and owner-scoped firewall rules against synthetic IONOS pages.
 *
 * @since 0.3.0
 */
final class SecurityGroupInventoryTest extends TestCase
{
    private const CLOUD = 'c3e3b227-70ef-4544-a834-126f70473534';
    private const VM = '66378ac1-4f4a-4a59-af48-c57678043418';
    private const NIC1 = 'c2bf0116-c947-4d7b-bf9e-69b1161cecde';
    private const NIC2 = '59f327ab-95c3-4f06-ba13-dc0d118a673e';
    private const A = '563634ed-e8e5-4cf5-9a9b-0bc4d813ea80';
    private const B = '673cf1de-36bc-45a1-8c43-82764fc896d2';
    private const RULE1 = '0f536d10-0bc9-4027-8d18-fcc4be7179ad';
    private const RULE2 = '1c69d229-a961-442a-859f-934ef32be364';
    private const VDCS = [['provider_resource_id' => self::CLOUD, 'org_id' => 17]];
    private const NICS = [self::NIC1 => ['cloud' => self::CLOUD, 'server' => self::VM],
        self::NIC2 => ['cloud' => self::CLOUD, 'server' => self::VM]];

    /**
     * @throws \BR\IonosCloud\Collector\InventoryError If inventory retrieval fails.
     * @throws \JsonException If JSON processing fails.
     * @throws \PHPUnit\Framework\Exception If a test assertion cannot be evaluated.
     * @throws \RuntimeException If the fixture is invalid.
     */
    public function testReadsOnlyEnabledSecurityRoutesAndDepths(): void
    {
        $products = Run::SelectedProducts(['ionos_products' => 'compute']);
        $plain = Run::SyncProducts($products, false)['compute']['resources'];
        self::assertArrayNotHasKey(SecurityGroupInventory::GROUPS, $plain);
        self::assertSame(1, $plain[VmInventory::TEMPLATE]['depth']);
        self::assertSame(1, $plain[NicInventory::TEMPLATE]['depth']);
        $nic = Run::SyncProducts($products, false, aSecuritySources: ['nicMemberships'])['compute']['resources'];
        self::assertArrayHasKey(SecurityGroupInventory::GROUPS, $nic);
        self::assertArrayNotHasKey(SecurityGroupInventory::NIC_RULES, $nic);
        self::assertArrayNotHasKey(SecurityGroupInventory::GROUP_RULES, $nic);
        self::assertSame(1, $nic[VmInventory::TEMPLATE]['depth']);
        self::assertSame(3, $nic[NicInventory::TEMPLATE]['depth']);
    }

    /**
     * Build two group rule scopes, a server and its NICs to distinguish explicit membership from inherited
     * reachability.
     *
     * @param array<array-key,mixed>|null $nicMembership
     * @return array<array-key,mixed>
     * @throws \BR\IonosCloud\Collector\InventoryError If inventory retrieval fails.
     * @throws \JsonException If JSON processing fails.
     * @throws \RuntimeException If the fixture is invalid.
     */
    private function Inventory(?array $nicMembership = ['items' => []], bool $bFailRulePage = false): array
    {
        $root = '/datacenters/'.self::CLOUD;
        $server = "$root/servers/".self::VM;
        $groupA = "$root/securitygroups/".self::A;
        $groupB = "$root/securitygroups/".self::B;
        $records = [
            '/datacenters' => [['id' => self::CLOUD]],
            "$root/servers" => [
                ['id' => self::VM, 'entities' => ['securitygroups' => ['items' => [['id' => self::A]]]]]
            ],
            "$root/securitygroups" => [
                ['id' => self::A, 'properties' => ['name' => 'Group A', 'description' => 'Group for the VM']],
                ['id' => self::B, 'properties' => ['name' => 'Group B']]
            ],
            "$server/nics" => [
                ['id' => self::NIC1, 'entities' => ['securitygroups' => ['items' => [['id' => self::B]]]]],
                ['id' => self::NIC2, 'entities' => ['securitygroups' => $nicMembership]]],
            "$groupA/rules" => [
                [
                    'id' => self::RULE1,
                    'properties' => [
                        'name' => 'Allow HTTPS',
                        'type' => 'INGRESS',
                        'sourceIp' => '198.51.100.0/24',
                        'protocol' => 'TCP',
                        'portRangeStart' => 443,
                        'portRangeEnd' => 443
                    ]
                ],
                ['id' => self::RULE2, 'properties' => ['protocol' => 'ANY']]],
            "$groupB/rules" => [],
            "$server/nics/".self::NIC1.'/firewallrules' => [
                [
                    'id' => self::RULE1,
                    'properties' => ['protocol' => 'ICMPv6', 'ipVersion' => 'IPv6', 'icmpCode' => 0]
                ]],
            "$server/nics/".self::NIC2.'/firewallrules' => [
                [
                    'id' => self::RULE2,
                    'properties' => ['type' => 'EGRESS', 'protocol' => 'UDP', 'targetIp' => '192.0.2.11']
                ]],
        ];
        $plan = Run::SyncProducts(
            Run::SelectedProducts(['ionos_products' => 'compute']),
            false,
            aSecuritySources: ['groups', 'vmMemberships', 'nicMemberships', 'groupRules', 'nicRules']
        );
        $compute = $plan['compute'] ?? self::fail('Missing Compute plan.');
        $plan['compute'] = $compute;
        $plan['compute']['resources'] = array_intersect_key($compute['resources'], array_flip(['/datacenters',
            VmInventory::TEMPLATE, NicInventory::TEMPLATE, SecurityGroupInventory::GROUPS,
            SecurityGroupInventory::GROUP_RULES, SecurityGroupInventory::NIC_RULES]));
        $get = static function (
            string $base,
            string $path,
            array $query
        ) use (
            $records,
            $groupA,
            $bFailRulePage
): array {
            $offset = $query['offset'];
            if ($bFailRulePage && $path === "$groupA/rules" && $offset === 1) {
                throw new InventoryError('forbidden');
            }
            return ['totalCount' => count($records[$path]), 'items' => array_slice($records[$path], $offset, 1)];
        };
        return (new Inventory($get, 1))->Collect($plan);
    }

    /**
     * @throws \PHPUnit\Framework\ExpectationFailedException If the result differs from the expected value.
     * @throws \RuntimeException If the fixture is invalid.
     * @throws \JsonException If JSON processing fails.
     */
    public function testDoesNotPropagateVmMembershipOntoEitherNic(): void
    {
        $report = $this->Inventory();
        $groups = SecurityGroupInventory::Groups($report, self::VDCS);
        self::assertSame([self::A, self::B], array_column($groups, 'primary_key'));
        self::assertSame('Group for the VM', $groups[0]['description']);
        self::assertSame([['primary_key' => self::A.'/'.self::VM, 'security_group_id' => self::A,
            'virtualmachine_id' => self::VM]], SecurityGroupInventory::Memberships($report, self::VDCS, $groups, 'vm'));
        self::assertSame(
            [['primary_key' => self::B.'/'.self::NIC1, 'security_group_id' => self::B,
                'logicalinterface_id' => self::NIC1]],
            SecurityGroupInventory::Memberships($report, self::VDCS, $groups, 'nic')
        );
    }

    /**
     * @throws \PHPUnit\Framework\ExpectationFailedException If the result differs from the expected value.
     * @throws \RuntimeException If the fixture is invalid.
     * @throws \JsonException If JSON processing fails.
     */
    public function testExplicitGroupAtBothLevelsProducesBothLinks(): void
    {
        $report = $this->Inventory(['items' => [['id' => self::A]]]);
        $groups = SecurityGroupInventory::Groups($report, self::VDCS);
        self::assertSame(
            [self::A],
            array_column(SecurityGroupInventory::Memberships($report, self::VDCS, $groups, 'vm'), 'security_group_id')
        );
        self::assertSame(
            [self::B, self::A],
            array_column(SecurityGroupInventory::Memberships($report, self::VDCS, $groups, 'nic'), 'security_group_id')
        );
    }

    /**
     * @throws \PHPUnit\Framework\Exception If a test assertion cannot be evaluated.
     * @throws \RuntimeException If the fixture is invalid.
     * @throws \JsonException If JSON processing fails.
     */
    public function testRuleOwnersAndNullableFiltersArePreserved(): void
    {
        $report = $this->Inventory();
        $groups = SecurityGroupInventory::Groups($report, self::VDCS);
        $group = SecurityGroupInventory::GroupRules($report, $groups);
        self::assertSame([self::A, self::A], array_column($group, 'security_group_id'));
        self::assertArrayNotHasKey('logicalinterface_id', $group[0]);
        self::assertSame('198.51.100.0/24', $group[0]['source_ip']);
        self::assertSame('443', $group[0]['port_range_start']);
        $nic = SecurityGroupInventory::NicRules($report, self::NICS);
        self::assertSame([self::NIC1, self::NIC2], array_column($nic, 'logicalinterface_id'));
        self::assertArrayNotHasKey('security_group_id', $nic[0]);
        self::assertNotSame($group[0]['primary_key'], $nic[0]['primary_key']);
        self::assertSame('icmpv6', $nic[0]['protocol']);
        self::assertSame('ipv6', $nic[0]['ip_version']);
        self::assertSame('0', $nic[0]['icmp_code']);
        self::assertNull($nic[0]['port_range_start']);
        self::assertSame('egress', $nic[1]['direction']);
        self::assertSame('192.0.2.11', $nic[1]['target_ip']);
    }

    /**
     * @throws \PHPUnit\Framework\Exception If a test assertion cannot be evaluated.
     * @throws \RuntimeException If the fixture is invalid.
     * @throws \JsonException If JSON processing fails.
     */
    public function testMissingMembershipDoesNotBlockVmMembershipOrGroupInventory(): void
    {
        $report = $this->Inventory(null);
        $groups = SecurityGroupInventory::Groups($report, self::VDCS);
        self::assertCount(1, SecurityGroupInventory::Memberships($report, self::VDCS, $groups, 'vm'));
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Incomplete or invalid security group membership for nic');
        SecurityGroupInventory::Memberships($report, self::VDCS, $groups, 'nic');
    }

    /**
     * @throws \BR\IonosCloud\Collector\InventoryError If inventory retrieval fails.
     * @throws \PHPUnit\Framework\ExpectationFailedException If the result differs from the expected value.
     */
    public function testJsonObjectCannotAuthorizeWithdrawalOfAssignments(): void
    {
        $base = '/datacenters/'.self::CLOUD.'/servers';
        foreach ([$base, $base.'/'.self::VM.'/nics'] as $path) {
            foreach (
                [['{}', null], ['{"0":{"id":"'.self::A.'"}}', null],
                ['[]', []], ['[{"id":"'.self::A.'"}]', [self::A]]] as [$members, $expected]
            ) {
                $body = '{"items":[{"id":"'.self::VM.'","properties":{"name":"Example"},'
                    .'"entities":{"securitygroups":{"items":'.$members.'}}}]}';
                $item = IonosApi::DecodeResponse($body, $path)['items'][0];
                self::assertSame($expected, SecurityGroupInventory::GroupReferences($item));
                self::assertSame('Example', $item['properties']['name']);
            }
        }
    }

    /**
     * @throws \PHPUnit\Framework\ExpectationFailedException If the result differs from the expected value.
     * @throws \RuntimeException If the fixture is invalid.
     * @throws \JsonException If JSON processing fails.
     */
    public function testRejectsIncompleteDuplicateAndOutOfScopeMemberships(): void
    {
        foreach (
            [['items' => [], '_links' => ['next' => '?offset=1']], ['items' => [], 'totalCount' => 1],
            ['items' => [['id' => self::A], ['id' => self::A]]], ['items' => [['id' => 'invalid']]]] as $collection
        ) {
            self::assertNull(
                SecurityGroupInventory::GroupReferences(['entities' => ['securitygroups' => $collection]])
            );
        }
        $report = $this->Inventory(['items' => [['id' => self::RULE2]]]);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Unknown security group');
        SecurityGroupInventory::Memberships(
            $report,
            self::VDCS,
            SecurityGroupInventory::Groups($report, self::VDCS),
            'nic'
        );
    }

    /**
     * @throws \PHPUnit\Framework\Exception If a test assertion cannot be evaluated.
     * @throws \RuntimeException If the fixture is invalid.
     * @throws \JsonException If JSON processing fails.
     */
    public function testFailedGroupRulePageDoesNotBlockOtherSources(): void
    {
        $report = $this->Inventory(bFailRulePage: true);
        $groups = SecurityGroupInventory::Groups($report, self::VDCS);
        self::assertCount(2, SecurityGroupInventory::NicRules($report, self::NICS));
        self::assertCount(1, SecurityGroupInventory::Memberships($report, self::VDCS, $groups, 'vm'));
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Incomplete IONOS firewall rule');
        SecurityGroupInventory::GroupRules($report, $groups);
    }
}
