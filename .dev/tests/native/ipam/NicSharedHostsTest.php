<?php

/**
 * Network host snapshot tests without a live Base installation.
 *
 * @copyright   Copyright (C) 2026 Björn Rudner
 * @license     https://www.gnu.org/licenses/gpl-3.0.en.html
 */

declare(strict_types=1);

namespace BR\IonosCloud\Collector\Tests\Unit\Ipam;

use BR\IonosCloud\Collector\CheckedTargetRead;
use BR\IonosCloud\Collector\NatInventory;
use BR\IonosCloud\Collector\NetworkIpCollector;
use BR\IonosCloud\Collector\NetworkIpSources;
use BR\IonosCloud\Collector\NicInventory;
use BR\IonosCloud\Collector\NicSync;
use BR\IonosCloud\Collector\Tests\Support\RestResponse;
use BR\IonosCloud\Collector\VmInventory;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

require_once __DIR__.'/../../support/RestResponse.php';

/**
 * Network host snapshot tests without a live Base installation.
 *
 * @since 0.3.0
 */
final class NicSharedHostsTest extends TestCase
{
    /** Load the host collectors against the Base stubs only inside the isolated test process. */
    private static function LoadRuntime(): void
    {
        require_once __DIR__.'/../../support/CollectorBaseStubs.php';
        require_once __DIR__.'/../../../../collectors/src/NatInventory.php';
        require_once __DIR__.'/../../../../collectors/src/NicInventory.php';
        require_once __DIR__.'/../../../../collectors/src/NicSync.php';
        require_once __DIR__.'/../../../../collectors/src/NetworkIpSources.php';
    }

    /**
     * Independent family and protocol coverage governs empty shared sources.
     *
     * @throws \PHPUnit\Framework\ExpectationFailedException If the result differs from the expected value.
     * @throws \RuntimeException If the fixture is invalid.
     */
    #[RunInSeparateProcess]
    public function testIncompleteConsumersDoNotAuthorizeAnEmptyHostSource(): void
    {
        self::LoadRuntime();
        $sync = new NicSync(new CheckedTargetRead(static function (): never {
            self::fail('An empty inventory should not resolve any host.');
        }), [], null, 29, 30, 29, [4 => false, 6 => false]);
        NetworkIpSources::SetContext(
            [],
            [],
            'test scope',
            29,
            30,
            29,
            'IP owner',
            true,
            [],
            [],
            $sync,
            aComplete: [4 => false, 6 => true]
        );
        self::assertFalse(NetworkIpSources::Complete(4));
        self::assertTrue(NetworkIpSources::Complete(6));
        \BR\IonosCloud\Collector\VpnTargetScopes::Configure([], 29, 30, true, true, [], ['wireguard' => true]);
        self::assertTrue(\BR\IonosCloud\Collector\VpnTargetScopes::Complete('ipsec'));
        self::assertFalse(\BR\IonosCloud\Collector\VpnTargetScopes::Complete('wireguard'));
        self::assertFalse(NetworkIpSources::Complete(6));
    }

    /**
     * A NAS host inherits its VDC address space even when its address also occurs on a public network.
     *
     * @throws \PHPUnit\Framework\ExpectationFailedException If the result differs from the expected value.
     * @throws \RuntimeException If the fixture is invalid.
     */
    #[RunInSeparateProcess]
    public function testNfsHostPlacementUsesItsConnectedVdcForBothFamilies(): void
    {
        self::LoadRuntime();
        $sync = new NicSync(new CheckedTargetRead(static function (): never {
            self::fail('Collecting NAS hosts must use the provider snapshot.');
        }), [], null, 29, 30, 29, [4 => false, 6 => false]);
        $vdc = '6b3f113e-ddd8-468b-ab41-ab8db927bb2d';
        $peer = '2310520d-a068-45e6-b8b5-796198dbddb3';
        $ipv4 = '192.0.2.18';
        $ipv6 = '2001:db8::18';
        $cluster = ['cloud_id' => $vdc, 'address' => $ipv6];
        $clusters = [['cloud_id' => $vdc, 'address' => $ipv4],
            $cluster, $cluster, ['cloud_id' => $peer, 'address' => $ipv6]];
        $blocks = ['6ed9702e-6a65-45aa-9ed5-00813e81eb2e' => ['members' => [$ipv4 => false]]];
        NetworkIpSources::SetContext(
            [],
            [],
            'test scope',
            29,
            30,
            29,
            'IP owner',
            true,
            [],
            [],
            $sync,
            aReservations: $blocks,
            aNfsClusters: $clusters
        );
        $hosts = (new ReflectionProperty(NetworkIpCollector::class, 'aInput'))->getValue(null);
        self::assertSame([$vdc, 'public'], array_column($hosts[4], 'subnet_id'));
        self::assertSame(["$vdc/$ipv6", "$peer/$ipv6"], array_keys($hosts[6]));
        NetworkIpSources::IncludeNicHosts(4, $hosts[4]);
        self::assertSame(["public/$ipv4"], array_keys($hosts[4]));
        self::assertFalse(NetworkIpSources::Complete(4));
        self::assertTrue(NetworkIpSources::Complete(6));
        $this->expectException(\RuntimeException::class);
        NetworkIpSources::AssertServiceHostScope($vdc, $ipv4);
    }

    /**
     * A reservation initializes a host, then only known occupancy updates a successfully placed member.
     *
     * @throws \PHPUnit\Framework\ExpectationFailedException If the result differs from the expected value.
     * @throws \RuntimeException If the fixture is invalid.
     */
    #[RunInSeparateProcess]
    public function testReservedIpv4HostAndStatusSources(): void
    {
        self::LoadRuntime();
        $sync = new NicSync(new CheckedTargetRead(static function (): never {
            self::fail('Reservation occupancy must use the provider snapshot.');
        }), [], null, 29, 30, 47, [4 => false, 6 => false]);
        $uuid = '9606feee-b705-4b13-bdf5-8a07227ada8a';
        $blocks = [
            $uuid => [
                'members' => ['192.0.2.1' => false, '192.0.2.3' => true, '192.0.2.5' => null, '192.0.2.7' => true]
            ]
        ];
        NetworkIpSources::SetContext([], [], 'test scope', 29, 30, 47, 'IP owner', false, [], [], $sync, $blocks);

        $hosts = (new ReflectionProperty(NetworkIpCollector::class, 'aInput'))->getValue(null)[4];
        self::assertSame([47], array_values(array_unique(array_column($hosts, 'org_id'))));
        self::assertSame(['reserved', 'allocated', 'unassigned', 'allocated'], array_column($hosts, 'status'));
        self::assertSame($uuid, NetworkIpSources::Reservation('public', '192.0.2.3'));
        self::assertNull(NetworkIpSources::Reservation('private', '192.0.2.3'));
        foreach (['192.0.2.1', '192.0.2.3', '192.0.2.5'] as $ip) {
            \BRIonosReservedIpv4StatusCollector::Placed($ip);
        }
        self::assertSame([
            ['primary_key' => '47/192.0.2.1', 'org_id' => 'IP owner', 'ip' => '192.0.2.1', 'status' => 'reserved'],
            ['primary_key' => '47/192.0.2.3', 'org_id' => 'IP owner', 'ip' => '192.0.2.3', 'status' => 'allocated'],
        ], \BRIonosReservedIpv4StatusCollector::Rows());
        $blocks[$uuid]['members']['192.0.2.3'] = null;
        NetworkIpSources::SetContext([], [], 'test scope', 29, 30, 47, 'IP owner', false, [], [], $sync, $blocks);
        \BRIonosReservedIpv4StatusCollector::Placed('192.0.2.3');
        self::assertSame([], \BRIonosReservedIpv4StatusCollector::Rows());
    }

    /**
     * @throws \PHPUnit\Framework\Exception If a test assertion cannot be evaluated.
     * @throws \RuntimeException If the fixture is invalid.
     */
    #[RunInSeparateProcess]
    public function testNicHostsJoinTheExistingFlatFamilySnapshot(): void
    {
        self::LoadRuntime();

        $cloud = 'a8fc2ba3-9eb3-4f90-b2d8-d6fa52760001';
        $server = 'a8fc2ba3-9eb3-4f90-b2d8-d6fa52760002';
        $nic = 'a8fc2ba3-9eb3-4f90-b2d8-d6fa52760003';
        $read = new CheckedTargetRead(static function (string $class): array {
            return match ($class) {
                'Cloud' => RestResponse::One($class, 11),
                'VirtualMachine' => RestResponse::One($class, 12),
                'CloudLan' => RestResponse::One($class, 13),
                'LogicalInterface' => RestResponse::One(
                    $class,
                    14,
                    ['virtualmachine_id' => '12', 'cloud_lan_id' => '13']
                ),
                'IPv4Address' => RestResponse::One($class, 15, ['subnet_id' => '16']),
                'SynchroReplica' => ['code' => 0, 'message' => 'Found: 0', 'objects' => null],
                default => self::fail('Unexpected target class.'),
            } + ['message' => 'Found: 1'];
        });
        $sync = new NicSync($read, [
            $nic => [
                'cloud' => $cloud,
                'server' => $server,
                'lan' => '1',
                'public' => false,
                'name' => 'Network interface',
                'mac' => null,
                'hosts' => [4 => ['10.0.0.1' => 24], 6 => []]
            ],
        ], null, 29, 30, 29, [4 => true, 6 => false]);
        $placements = $sync->PlacementRows(4, true);
        self::assertNotNull($placements);
        self::assertCount(1, $placements);
        self::assertArrayNotHasKey('ipaddress', $placements[0]);
        NetworkIpSources::SetContext([], [], 'test scope', 29, 30, 29, 'IP owner', false, [], [], $sync);
        $key = "$cloud/10.0.0.1";
        $other = ['primary_key' => 'public/203.0.113.11', 'org_id' => 29,
            'subnet_id' => 'public', 'ip' => '203.0.113.11', 'status' => 'allocated'];
        $hosts = [$other['primary_key'] => $other];
        self::assertSame([$key => 16], NetworkIpSources::IncludeNicHosts(4, $hosts));
        self::assertSame([
            $other['primary_key'] => $other,
            $key => [
                'primary_key' => $key,
                'org_id' => 29,
                'subnet_id' => $cloud,
                'ip' => '10.0.0.1',
                'status' => 'allocated'
            ],
        ], $hosts);
        $hosts[$key]['status'] = 'reserved';
        $existing = $hosts;
        self::assertSame([$key => 16], NetworkIpSources::IncludeNicHosts(4, $hosts));
        self::assertSame($existing, $hosts, 'An exact shared request must preserve the original source row.');
        self::assertSame(array_keys($hosts), array_column($hosts, 'primary_key'));
    }

    /**
     * The link phase must consume provider values without resolving either endpoint in iTop.
     *
     * @throws \PHPUnit\Framework\Exception If a test assertion cannot be evaluated.
     * @throws \RuntimeException If the fixture is invalid.
     */
    #[RunInSeparateProcess]
    public function testLinksUseInventoryValuesWithoutTargetReads(): void
    {
        self::LoadRuntime();
        $nic = 'a8fc2ba3-9eb3-4f90-b2d8-d6fa52760003';
        $mac = '02:00:5e:10:21:62';
        $ipv4 = '192.0.2.18';
        $ipv6 = '2001:db8::18';
        $mayReadTarget = null;
        $reads = new CheckedTargetRead(static function (string $class) use (&$mayReadTarget): array {
            self::assertTrue($mayReadTarget, "Unexpected iTop read in link preparation: $class.");
            return match ($class) {
                'Cloud' => RestResponse::One($class, 11),
                'VirtualMachine' => RestResponse::One($class, 12),
                'CloudLan' => RestResponse::One($class, 13),
                'IPv4Address', 'IPv6Address' => RestResponse::One($class, 15, ['subnet_id' => '16']),
                'SynchroReplica', 'LogicalInterface' => ['code' => 0, 'message' => 'Found: 0', 'objects' => null],
                default => self::fail('Unexpected target class.'),
            } + ['message' => 'Found: 1'];
        });
        $observation = [
            'cloud' => 'a8fc2ba3-9eb3-4f90-b2d8-d6fa52760001', 'server' => 'a8fc2ba3-9eb3-4f90-b2d8-d6fa52760002',
            'lan' => '1', 'public' => false, 'name' => 'Synthetic application NIC', 'mac' => $mac,
            'hosts' => [4 => [$ipv4 => 24], 6 => [$ipv6 => 64]],
        ];
        foreach ([$mac, null] as $observedMac) {
            $observation['mac'] = $observedMac;
            $sync = new NicSync($reads, [$nic => $observation], null, 29, 30, 29, [4 => true, 6 => true]);
            $mayReadTarget = true;
            self::assertCount(1, $sync->PlacementRows(4, true) ?? self::fail('Missing placements.'));
            foreach ([4, 6] as $family) {
                self::assertCount(1, $sync->HostRows($family, []));
            }
            $mayReadTarget = false;
            foreach ([4 => $ipv4, 6 => $ipv6] as $family => $host) {
                if ($observedMac === null) {
                    self::assertNull(
                        $sync->LinkRows($family),
                        'Missing MAC must withhold the link load without an ID fallback.'
                    );
                } else {
                    self::assertSame([
                        ['primary_key' => "$nic/$host", 'ipinterface_id' => $mac, 'ipaddress_id' => $host],
                    ], $sync->LinkRows($family));
                }
            }
        }
    }

    /**
     * TeemIP names IPv6 objects with compressed hexadecimal groups, including embedded IPv4.
     *
     * @throws \PHPUnit\Framework\ExpectationFailedException If the result differs from the expected value.
     * @throws \RuntimeException If the fixture is invalid.
     */
    public function testTeemIpHostTextMatchesItsFriendlyName(): void
    {
        require_once __DIR__.'/../../../../collectors/src/NicSync.php';
        self::assertSame('::ffff:c000:201', NicSync::HostText('::ffff:192.0.2.1'));
        self::assertSame('2001::1:0:0:1:2', NicSync::HostText('2001::1:0:0:1:2'));
    }

    /**
     * Bare takes the first provider IPv4 and preserves the distinction between an empty and an unknown list.
     *
     * @throws \PHPUnit\Framework\Exception If a test assertion cannot be evaluated.
     */
    #[RunInSeparateProcess]
    public function testBareInterfacesUseTheNativeScalarIpv4(): void
    {
        self::LoadRuntime();
        $cloud = 'a8fc2ba3-9eb3-4f90-b2d8-d6fa52760001';
        $vm = 'a8fc2ba3-9eb3-4f90-b2d8-d6fa52760002';
        $ids = [
            'a8fc2ba3-9eb3-4f90-b2d8-d6fa52760003',
            'a8fc2ba3-9eb3-4f90-b2d8-d6fa52760004',
            'a8fc2ba3-9eb3-4f90-b2d8-d6fa52760005',
        ];
        $observations = [];
        foreach ([['10.0.0.9' => 24, '10.0.0.1' => null], [], null] as $i => $hosts) {
            $observations[$ids[$i]] = ['cloud' => $cloud, 'server' => $vm, 'lan' => '1', 'public' => false,
                'name' => 'NIC '.$ids[$i], 'mac' => null, 'hosts' => [4 => $hosts, 6 => ['2001:db8::1' => 64]]];
        }
        $read = new CheckedTargetRead(static function (string $class): array {
            return match ($class) {
                'Cloud' => RestResponse::One($class, 11),
                'VirtualMachine' => RestResponse::One($class, 12),
                'CloudLan' => RestResponse::One($class, 13),
                'SynchroReplica', 'LogicalInterface' => ['code' => 0, 'message' => 'Found: 0', 'objects' => null],
                default => self::fail('Unexpected target class.'),
            } + ['message' => 'Found: 1'];
        });
        $sync = new NicSync($read, $observations, null, 29, 30, 29, [4 => false, 6 => false]);
        $rows = $sync->PlacementRows(4, false);
        self::assertNotNull($rows);
        self::assertSame($ids, array_column($rows, 'primary_key'));
        self::assertSame(['10.0.0.9', '', null], array_column($rows, 'ipaddress'));
        foreach ($rows as $row) {
            self::assertArrayNotHasKey('ip_list', $row);
        }
    }

    /**
     * Different textual forms of one IPv6 host must share placement until two eligible subnets disagree.
     *
     * @throws \PHPUnit\Framework\Exception If a test assertion cannot be evaluated.
     * @throws \RuntimeException If the fixture is invalid.
     */
    #[RunInSeparateProcess]
    public function testEquivalentIpv6ObservationsAndSparseCompetingRequests(): void
    {
        self::LoadRuntime();
        $cloud = 'a8fc2ba3-9eb3-4f90-b2d8-d6fa52760001';
        $reportedCloud = strtoupper($cloud);
        $server = 'a8fc2ba3-9eb3-4f90-b2d8-d6fa52760002';
        $nic = 'a8fc2ba3-9eb3-4f90-b2d8-d6fa52760003';
        $nat = 'a8fc2ba3-9eb3-4f90-b2d8-d6fa52760004';
        $host = '2001:db8:18:4::11';
        $vdcPath = "/datacenters/$reportedCloud";
        $scopes = [
            ['/datacenters', '/datacenters', [['id' => $reportedCloud]]],
            [VmInventory::TEMPLATE, "$vdcPath/servers", [['id' => $server]]],
            [NicInventory::TEMPLATE, "$vdcPath/servers/$server/nics", [['id' => $nic, 'attributes' => [
                'lan' => 1, 'mac' => '02:00:5e:10:21:62', 'ips' => [], 'ipv6Ips' => [
                    '2001:0DB8:0018:0004:0000:0000:0000:0011/64',
                    $host
                ],
            ]]]],
            ['/datacenters/{datacenterId}/lans', "$vdcPath/lans", [['id' => '1', 'attributes' => ['public' => false]]]],
            ['/datacenters/{datacenterId}/natgateways', "$vdcPath/natgateways", [['id' => $nat, 'attributes' => [
                'name' => 'Shared gateway', 'publicIps' => [], 'lans' => [['id' => 1, 'gatewayIps' => ["$host/64"]]],
            ]]]],
        ];
        $report = ['complete' => true, 'scopes' => array_map(static fn (array $scope): array => [
            'template' => $scope[0], 'path' => $scope[1], 'items' => $scope[2], 'product' => 'compute',
            'complete' => true, 'status' => 'present',
        ], $scopes)];
        $parents = [['provider_resource_id' => $reportedCloud, 'org_id' => 29]];
        $lans = [['cloud_id' => $reportedCloud, 'provider_resource_id' => '1', 'public' => '0']];
        $observations = NicInventory::Observations($report, $parents, $lans);
        $publicSubnet = 16;
        $read = new CheckedTargetRead(static function (string $class, string $query) use (&$publicSubnet): array {
            if ($class === 'IPv6Address' || $class === 'IPv6Subnet') {
                self::assertStringContainsString('org_id = 47', $query);
            } elseif ($class === 'Cloud') {
                self::assertStringContainsString('org_id = 29', $query);
            }
            return match ($class) {
                'Cloud' => RestResponse::One($class, 11),
                'VirtualMachine' => RestResponse::One($class, 12),
                'CloudLan' => RestResponse::One($class, 13),
                'LogicalInterface' => RestResponse::One(
                    $class,
                    14,
                    ['virtualmachine_id' => '12', 'cloud_lan_id' => '13']
                ),
                'IPv6Subnet' => RestResponse::One(
                    $class,
                    str_contains($query, 'lnkCloudToIPObject') ? 16 : $publicSubnet
                ),
                'IPv6Address', 'SynchroReplica', 'lnkIPInterfaceToIPAddress' => [
                    'code' => 0,
                    'message' => 'Found: 0',
                    'objects' => null
                ],
                default => self::fail('Unexpected target class.'),
            } + ['message' => 'Found: 1'];
        });
        $sync = new NicSync($read, $observations, null, 29, 30, 47, [4 => false, 6 => true]);
        $sync->SetLinkSourceId(6, 5);
        $placements = $sync->PlacementRows(4, true);
        self::assertNotNull($placements);
        self::assertCount(1, $placements);
        self::assertArrayNotHasKey('ipaddress', $placements[0]);
        $networkReport = $report;
        $networkReport['scopes'] = array_values(array_filter(
            $report['scopes'],
            static fn (array $scope): bool => !in_array(
                $scope['template'],
                [VmInventory::TEMPLATE, NicInventory::TEMPLATE],
                true
            )
        ));
        NetworkIpSources::SetContext(
            NatInventory::Gateways($networkReport, $parents),
            [],
            'test scope',
            29,
            30,
            47,
            'IP owner',
            true,
            [],
            [],
            $sync
        );
        $input = new ReflectionProperty(NetworkIpCollector::class, 'aInput');
        $hosts = $input->getValue()[6];
        $key = "$cloud/$host";
        self::assertSame([$key], array_keys($hosts));
        $expected = $hosts;
        self::assertSame([$key => 16], NetworkIpSources::IncludeNicHosts(6, $hosts));
        self::assertSame($expected, $hosts, 'The same case-normalized IPv6 assignment must use the existing flat row.');
        $sparse = array_filter(
            [$key, "public/$host"],
            static fn (string $request): bool => str_starts_with($request, 'public/')
        );
        self::assertSame(
            [$key => 16],
            $sync->HostRows(6, $sparse),
            'A filtered request for the same subnet must share the canonical host.'
        );
        $publicSubnet = 19;
        self::assertSame([], $sync->HostRows(6, $sparse));
        self::assertSame(
            [],
            $sync->LinkRows(6),
            'A host with competing subnets must not appear in the native IP list.'
        );
    }
}
