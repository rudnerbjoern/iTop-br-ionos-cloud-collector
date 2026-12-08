<?php

/**
 * Check target capabilities and mapping from inventory scopes to VDC and LAN rows.
 *
 * @copyright   Copyright (C) 2026 Björn Rudner
 * @license     https://www.gnu.org/licenses/gpl-3.0.en.html
 */

declare(strict_types=1);

namespace BR\IonosCloud\Collector\Tests\Unit;

use BR\IonosCloud\Collector\LanSync;
use BR\IonosCloud\Collector\Tests\Support\RestResponse;
use BR\IonosCloud\Collector\VdcResolver;
use BR\IonosCloud\Collector\VdcSync;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

require_once __DIR__ . '/../../collectors/src/LanSync.php';
require_once __DIR__ . '/../../collectors/src/VdcSync.php';
require_once __DIR__ . '/../Support/RestResponse.php';

/** Check target capabilities and mapping from inventory scopes to VDC and LAN rows. */
final class VdcMappingTest extends TestCase
{
    private const BASE = 'br-cloud-datamodel';
    private const IONOS = 'br-ionos-cloud-datamodel';
    private const BRIDGE = 'br-cloud-datamodel-bridge-for-teemip';
    private const IPV6 = 'teemip-ipv6-mgmt';
    private const UUID = '1b376ba8-5f5d-40bf-a82b-dfb9eefa0561';
    private const ITEM = ['id' => self::UUID, 'attributes' => ['name' => 'VDC', 'location' => 'de/txl']];
    private const VDC_SCOPE = ['product' => 'compute', 'template' => '/datacenters', 'complete' => true, 'items' => [self::ITEM]];
    private const PARENT = ['provider_resource_id' => self::UUID, 'org_id' => 27];
    private const LAN_SCOPE = [
        'product' => 'compute', 'template' => '/datacenters/{datacenterId}/lans',
        'path' => '/datacenters/' . self::UUID . '/lans', 'status' => 'present',
        'complete' => true, 'items' => [['id' => '1', 'attributes' => ['public' => false]]],
    ];

    /** Synthetic iTop 3.3 HTML statistics from a complete allocation import. */
    private const ALLOCATION_SUMMARY = <<<'HTML'
        <div>#Data Source: 42<br/>
          #Data Lines: 1<br/>
          #Issues (before synchro): 0<br/>
          #Replicas touched since last synchro: 1<br/>
          #Objects reconciliation errors: 0<br/>
          #Replica disappeared, no action taken: 0<br/>
        </div>
        HTML;

    /** Read the native count of seen replicas across HTML indentation and line endings. */
    public function testReadIndentedAllocationStatistics(): void
    {
        self::assertSame(1, VdcSync::fullLoadRowsSeen(self::ALLOCATION_SUMMARY, 42, 1));
        $windows = str_replace("\n", "\r\n", self::ALLOCATION_SUMMARY);
        self::assertSame(1, VdcSync::fullLoadRowsSeen($windows, 42, 1));
        $withdrawal = str_replace('Data Lines: 1', 'Data Lines: 0', self::ALLOCATION_SUMMARY);
        self::assertSame(1, VdcSync::fullLoadRowsSeen($withdrawal, 42, 0));
    }

    /** @return iterable<string,array{string,int,int}> Unconfirmed results cannot trigger a successful retirement. */
    public static function unconfirmedAllocationSummaries(): iterable
    {
        yield 'missing response' => ['', 42, 1];
        yield 'wrong source' => [self::ALLOCATION_SUMMARY, 4, 1];
        yield 'wrong row count' => [self::ALLOCATION_SUMMARY, 42, 0];
        yield 'incomplete execution' => [str_replace('#Replica disappeared', '', self::ALLOCATION_SUMMARY), 42, 1];
        yield 'native failure' => [self::ALLOCATION_SUMMARY . '<p>ERROR: synchronization failed</p>', 42, 1];
    }

    /** Reject incomplete or failed results before reporting a VDC's native import as complete. */
    #[DataProvider('unconfirmedAllocationSummaries')]
    public function testRejectUnconfirmedAllocationSummary(string $response, int $source, int $rows): void
    {
        $this->expectException(RuntimeException::class);
        VdcSync::fullLoadRowsSeen($response, $source, $rows);
    }

    /** @return array<string,mixed> A single native module installation record. */
    private static function module(string $name, ?string $version = null): array
    {
        return ['code' => 0, 'class' => 'ModuleInstallation', 'fields' => [
            'name' => $name, 'version' => $version ?? '0.4.0',
            'installed' => '2026-11-26 07:15:00',
        ]];
    }

    /**
     * Supply a valid current installation and the given module lookup reply.
     * @param array<string,mixed> $reply Response for the list of installed target modules.
     */
    private static function moduleLookup(array $reply): callable
    {
        return static fn ($class, $query) => is_array($query)
            ? ['code' => 0, 'objects' => [self::module('datamodel')]] : $reply;
    }

    /** @return iterable<string,array{list<array>,bool}> Combinations of optional target modules. */
    public static function optionalModules(): iterable
    {
        $bridge = self::module(self::BRIDGE);
        $ipv6 = self::module(self::IPV6, '3.3.1');
        yield 'neither installed' => [[], false];
        yield 'only bridge' => [[$bridge], false];
        yield 'only IPv6' => [[$ipv6], false];
        yield 'both installed' => [[$bridge, $ipv6], true];
    }

    /** @param list<array> $extra Optional module installations alongside the required modules. */
    #[DataProvider('optionalModules')]
    public function testIpv6LinkSupportRequiresBridgeAndIpv6Module(array $extra, bool $supported): void
    {
        $lookup = self::moduleLookup(['code' => 0, 'objects' => [self::module(self::BASE), self::module(self::IONOS), ...$extra]]);
        self::assertSame($supported, VdcSync::canSyncIpv6Links($lookup));
    }

    /** The NFS writer uses the optional storage modules installed on the current target. */
    public function testStorageModuleSelectsTheNfsAddressRepresentation(): void
    {
        $modules = [self::module(self::BASE), self::module(self::IONOS)];
        foreach ([[], [self::module('br-cloud-datamodel-storage')], [
            self::module('br-cloud-datamodel-storage'), self::module('br-cloud-datamodel-storage-bridge-for-teemip'),
            self::module(self::BRIDGE),
        ]] as $optional) {
            $caps = VdcSync::targetCapabilities(self::moduleLookup(['code' => 0, 'objects' => [...$modules, ...$optional]]));
            self::assertSame($optional !== [], $caps['storage']);
            self::assertSame(count($optional) === 3, $caps['storageBridge']);
        }
    }

    /** @return iterable<string,array{array}> Incomplete, ambiguous or incompatible installation results. */
    public static function invalidModuleReplies(): iterable
    {
        $base = self::module(self::BASE);
        $ionos = self::module(self::IONOS);
        $bridge = self::module(self::BRIDGE);
        yield 'failed request' => [['code' => 1]];
        yield 'only bridge installed' => [['code' => 0, 'objects' => [$bridge]]];
        yield 'missing provider module' => [['code' => 0, 'objects' => [$base, $bridge]]];
        yield 'obsolete provider module' => [['code' => 0, 'objects' => [$base, self::module(self::IONOS, '0.1.0')]]];
        yield 'obsolete base module' => [['code' => 0, 'objects' => [self::module(self::BASE, '0.3.0'), $ionos]]];
        yield 'obsolete bridge' => [['code' => 0, 'objects' => [$base, $ionos, self::module(self::BRIDGE, '0.3.0')]]];
        yield 'missing base module' => [['code' => 0, 'objects' => [$ionos]]];
        yield 'duplicate base module' => [['code' => 0, 'objects' => [$base, $base, $ionos]]];
    }

    /** @param array<string,mixed> $reply Unusable target module reply. */
    #[DataProvider('invalidModuleReplies')]
    public function testRejectsInvalidTargetInstallations(array $reply): void
    {
        $this->expectException(RuntimeException::class);
        VdcSync::canSyncIpv6Links(self::moduleLookup($reply));
    }

    /** Provide only the organization and location of the test provider. */
    private static function providerResolver(): VdcResolver
    {
        return new VdcResolver(static fn ($class) => $class === 'Organization'
            ? RestResponse::one($class, 18) : RestResponse::one('Location', 10, ['org_id' => 18, 'name' => 'de/txl']));
    }

    /** Cloud rows leave the independently managed list of address associations untouched. */
    public function testCloudRowsOmitIpAssociations(): void
    {
        $rows = VdcSync::rows(['complete' => true, 'scopes' => [self::VDC_SCOPE]], self::providerResolver(), 27, 18);
        self::assertCount(1, $rows);
        self::assertArrayNotHasKey('ip_objects_list', $rows[0]);
        self::assertArrayNotHasKey('ipv6_block_id', $rows[0]);
        self::assertSame('unknown', $rows[0]['ionos_sec_auth_protection']);
    }

    /** iTop reconciles the exact link pair and owns retirement through its native replicas. */
    public function testAllocationSourceReconcilesBothLinkEnds(): void
    {
        $definition = json_decode(file_get_contents(__DIR__ . '/../../collectors/json/VdcIpv6AllocationCollector.json'),
            true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('lnkCloudToIPObject', $definition['scope_class']);
        self::assertSame('use_attributes', $definition['reconciliation_policy']);
        self::assertSame('create', $definition['action_on_zero']);
        self::assertSame('update', $definition['action_on_one']);
        self::assertSame('error', $definition['action_on_multiple']);
        self::assertSame('delete', $definition['delete_policy']);
        self::assertSame('$full_load_interval$', $definition['full_load_periodicity']);
        $fields = array_column($definition['attribute_list'], null, 'attcode');
        self::assertEqualsCanonicalizing(['cloud_id', 'ipobject_id'], array_keys($fields));
        foreach ($fields as $field) {
            self::assertSame('SynchroAttExtKey', $field['finalclass']);
            self::assertSame('1', $field['reconcile']);
            self::assertSame('write_if_empty', $field['update_policy']);
        }
    }

    /** Unobserved IPv6 properties cannot cause an implicit allocation release. */
    public function testMissingPrefixIsRejected(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('omitted its IPv6 allocation');
        VdcSync::ipv6Allocations([self::ITEM]);
    }

    /** Explicit null releases the allocation for this VDC. */
    public function testExplicitNullReleasesTheAllocation(): void
    {
        $item = self::ITEM;
        $item['attributes']['ipv6CidrBlock'] = null;
        self::assertSame([self::UUID => null], VdcSync::ipv6Allocations([$item]));
    }

    /** First imports can stage a canonical prefix before a target block exists. */
    public function testReportedPrefixNeedsNoTargetLookup(): void
    {
        $item = self::ITEM;
        $item['attributes']['ipv6CidrBlock'] = '2001:0DB8:0000::/56';
        self::assertSame([self::UUID => '2001:db8::/56'], VdcSync::ipv6Allocations([$item]));
    }

    /** Reject a misaligned allocation before initializing native sources. */
    public function testRejectsPrefixWithHostBits(): void
    {
        $item = self::ITEM;
        $item['attributes']['ipv6CidrBlock'] = '2001:db8::1/56';
        $this->expectExceptionMessage('contains host bits');
        VdcSync::ipv6Allocations([$item]);
    }

    /** An incomplete inventory must stop VDC row generation. */
    public function testIncompleteInventoryIsRejected(): void
    {
        $this->expectException(RuntimeException::class);
        VdcSync::rows(['complete' => false, 'scopes' => [self::VDC_SCOPE]], self::providerResolver(), 27, 18);
    }

    /** Scope the LAN primary key to its VDC and supply a fallback name for an unnamed LAN. */
    public function testUnnamedPrivateLanKeepsItsOwnerAndLocalIdentity(): void
    {
        $report = ['complete' => true, 'scopes' => [self::VDC_SCOPE, self::LAN_SCOPE]];
        self::assertSame([[
            'primary_key' => self::UUID . '/1', 'cloud_id' => self::UUID,
            'provider_resource_id' => '1', 'name' => 'LAN 1', 'org_id' => 27, 'public' => '0', 'status' => 'production',
        ]], LanSync::rows($report, [self::PARENT]));
    }

    /** @return iterable<string,array{list<array>}> Examples of incomplete or inconsistent LAN scopes. */
    public static function invalidLanScopes(): iterable
    {
        yield 'missing scope' => [[]];
        yield 'duplicate scope' => [[self::LAN_SCOPE, self::LAN_SCOPE]];
        yield 'unknown parent' => [[array_replace(self::LAN_SCOPE, ['path' => '/datacenters/other/lans'])]];
        yield 'incomplete scope' => [[array_replace(self::LAN_SCOPE, ['complete' => false])]];
        yield 'missing public flag' => [[array_replace(self::LAN_SCOPE, ['items' => [['id' => '1', 'attributes' => []]]])]];
    }

    /** @param list<array> $scopes LAN inventory for the observed VDC. */
    #[DataProvider('invalidLanScopes')]
    public function testRejectsInvalidLanScopes(array $scopes): void
    {
        $this->expectException(RuntimeException::class);
        LanSync::rows(['complete' => true, 'scopes' => [self::VDC_SCOPE, ...$scopes]], [self::PARENT]);
    }
}
