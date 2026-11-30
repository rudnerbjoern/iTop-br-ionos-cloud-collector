<?php

declare(strict_types=1);

namespace BR\IonosCloud\Collector\Tests\Unit;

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

require_once __DIR__ . '/../Support/RestResponse.php';

/** Network host snapshot tests without a live Base installation. */
final class NicSharedHostsTest extends TestCase
{
    private static function loadRuntime(): void
    {
        class_alias(BaseCollectorStub::class, 'Collector');
        class_alias(BaseLookupTableStub::class, 'LookupTable');
        class_alias(BaseLoggerStub::class, 'Utils');
        require_once __DIR__ . '/../../collectors/src/NatInventory.php';
        require_once __DIR__ . '/../../collectors/src/NicInventory.php';
        require_once __DIR__ . '/../../collectors/src/NicSync.php';
        require_once __DIR__ . '/../../collectors/src/NetworkIpSources.php';
    }

    #[RunInSeparateProcess]
    public function testNicHostsJoinTheExistingFlatFamilySnapshot(): void
    {
        self::loadRuntime();

        $cloud = 'a8fc2ba3-9eb3-4f90-b2d8-d6fa52760001';
        $server = 'a8fc2ba3-9eb3-4f90-b2d8-d6fa52760002';
        $nic = 'a8fc2ba3-9eb3-4f90-b2d8-d6fa52760003';
        $read = new CheckedTargetRead(static function (string $class): array {
            return match ($class) {
                'Cloud' => RestResponse::one($class, 11),
                'VirtualMachine' => RestResponse::one($class, 12),
                'CloudLan' => RestResponse::one($class, 13),
                'LogicalInterface' => RestResponse::one($class, 14, ['virtualmachine_id' => '12', 'cloud_lan_id' => '13']),
                'IPv4Address' => RestResponse::one($class, 15, ['subnet_id' => '16']),
                'SynchroReplica' => ['code' => 0, 'message' => 'Found: 0', 'objects' => null],
            } + ['message' => 'Found: 1'];
        });
        $sync = new NicSync($read, [
            $nic => ['cloud' => $cloud, 'server' => $server, 'lan' => '1', 'public' => false, 'name' => 'Network interface',
                'mac' => null, 'hosts' => [4 => ['10.0.0.1' => 24], 6 => []]],
        ], null, 29, 30, [4 => true, 6 => false]);
        self::assertCount(1, $sync->placementRows(4));
        NetworkIpSources::setContext([], [], 'test scope', 29, 30, false, [], [], $sync);
        $key = "$cloud/10.0.0.1";
        $other = ['primary_key' => 'public/203.0.113.11', 'org_id' => 29,
            'subnet_id' => 'public', 'ip' => '203.0.113.11', 'status' => 'allocated'];
        $hosts = [$other['primary_key'] => $other];
        self::assertSame([$key => 16], NetworkIpSources::includeNicHosts(4, $hosts));
        self::assertSame([
            $other['primary_key'] => $other,
            $key => ['primary_key' => $key, 'org_id' => 29, 'subnet_id' => $cloud, 'ip' => '10.0.0.1', 'status' => 'allocated'],
        ], $hosts);
        $hosts[$key]['status'] = 'reserved';
        $existing = $hosts;
        self::assertSame([$key => 16], NetworkIpSources::includeNicHosts(4, $hosts));
        self::assertSame($existing, $hosts, 'An exact shared request must preserve the original source row.');
        self::assertSame(array_keys($hosts), array_column($hosts, 'primary_key'));
    }

    #[RunInSeparateProcess]
    public function testEquivalentIpv6ObservationsAndSparseCompetingRequests(): void
    {
        self::loadRuntime();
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
                'lan' => 1, 'ips' => [], 'ipv6Ips' => ['2001:0DB8:0018:0004:0000:0000:0000:0011/64', $host],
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
        $observations = NicInventory::observations($report, $parents, $lans);
        $publicSubnet = 16;
        $read = new CheckedTargetRead(static function (string $class, string $query) use (&$publicSubnet): array {
            return match ($class) {
                'Cloud' => RestResponse::one($class, 11),
                'VirtualMachine' => RestResponse::one($class, 12),
                'CloudLan' => RestResponse::one($class, 13),
                'LogicalInterface' => RestResponse::one($class, 14, ['virtualmachine_id' => '12', 'cloud_lan_id' => '13']),
                'IPv6Subnet' => RestResponse::one($class, str_contains($query, 'lnkCloudToIPObject') ? 16 : $publicSubnet),
                'IPv6Address', 'SynchroReplica', 'lnkIPInterfaceToIPAddress' => ['code' => 0, 'message' => 'Found: 0', 'objects' => null],
            } + ['message' => 'Found: 1'];
        });
        $sync = new NicSync($read, $observations, null, 29, 30, [4 => false, 6 => true]);
        $sync->setLinkSourceId(6, 5);
        self::assertCount(1, $sync->placementRows(4));
        $networkReport = $report;
        $networkReport['scopes'] = array_values(array_filter($report['scopes'],
            static fn (array $scope): bool => !in_array($scope['template'], [VmInventory::TEMPLATE, NicInventory::TEMPLATE], true)));
        NetworkIpSources::setContext(NatInventory::gateways($networkReport, $parents), [], 'test scope', 29, 30, true, [], [], $sync);
        $input = new ReflectionProperty(NetworkIpCollector::class, 'input');
        $hosts = $input->getValue()[6];
        $key = "$cloud/$host";
        self::assertSame([$key], array_keys($hosts));
        $expected = $hosts;
        self::assertSame([$key => 16], NetworkIpSources::includeNicHosts(6, $hosts));
        self::assertSame($expected, $hosts, 'The same case-normalized IPv6 assignment must use the existing flat row.');
        $sparse = array_filter([$key, "public/$host"], static fn (string $request): bool => str_starts_with($request, 'public/'));
        self::assertSame([$key => 16], $sync->hostRows(6, $sparse), 'A filtered request for the same subnet must share the canonical host.');
        $publicSubnet = 19;
        self::assertSame([], $sync->hostRows(6, $sparse));
        $literals = $sync->literalRows(6);
        self::assertCount(1, $literals);
        self::assertSame(['primary_key' => "14/ipv6/$host", 'interface_id' => 14, 'family' => 'ipv6',
            'address' => $host, 'prefix_length' => '64'], $literals[0]);
    }
}

abstract class BaseCollectorStub
{
}

class BaseLookupTableStub
{
}

final class BaseLoggerStub
{
    public static function Log(int $level, string $message): void
    {
    }
}
