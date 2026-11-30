<?php

declare(strict_types=1);

namespace BR\IonosCloud\Collector\Tests\Unit;

use BR\IonosCloud\Collector\CheckedTargetRead;
use BR\IonosCloud\Collector\NetworkIpSources;
use BR\IonosCloud\Collector\NicSync;
use BR\IonosCloud\Collector\Tests\Support\RestResponse;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../Support/RestResponse.php';

/** Network host snapshot tests without a live Base installation. */
final class NicSharedHostsTest extends TestCase
{
    #[RunInSeparateProcess]
    public function testNicHostsJoinTheExistingFlatFamilySnapshot(): void
    {
        class_alias(BaseCollectorStub::class, 'Collector');
        class_alias(BaseLookupTableStub::class, 'LookupTable');
        require_once __DIR__ . '/../../collectors/src/NicSync.php';
        require_once __DIR__ . '/../../collectors/src/NetworkIpSources.php';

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
}

abstract class BaseCollectorStub
{
}

class BaseLookupTableStub
{
}
