<?php

/**
 * Select synchronization capabilities from the installed iTop modules.
 *
 * @copyright   Copyright (C) 2026 Björn Rudner
 * @license     https://www.gnu.org/licenses/gpl-3.0.en.html
 */

declare(strict_types=1);

namespace BR\IonosCloud\Collector\Tests\Unit\Synchronization;

use BR\IonosCloud\Collector\VdcSync;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

require_once __DIR__.'/../../../../collectors/src/VdcSync.php';

/**
 * Select synchronization capabilities from the installed iTop modules.
 *
 * @since 0.3.0
 */
final class TargetModulesTest extends TestCase
{
    private const BASE = 'br-cloud-datamodel';
    private const IONOS = 'br-ionos-cloud-datamodel';
    private const BRIDGE = 'br-cloud-datamodel-bridge-for-teemip';
    private const IPV6 = 'teemip-ipv6-mgmt';

    /** @return array<string,mixed> A single native module installation record. */
    private static function Module(string $sName, ?string $version = null): array
    {
        return ['code' => 0, 'class' => 'ModuleInstallation', 'fields' => [
            'name' => $sName, 'version' => $version ?? '0.4.0',
            'installed' => '2026-11-26 07:15:00',
        ]];
    }

    /**
     * Supply a valid current installation and the given module lookup reply.
     * @param array<string,mixed> $aReply Response for the list of installed target modules.
     */
    private static function ModuleLookup(array $aReply): callable
    {
        return static fn ($class, $query) => is_array($query)
            ? ['code' => 0, 'objects' => [self::Module('datamodel')]] : $aReply;
    }

    /** @return iterable<string,array{list<array>,bool}> Combinations of optional target modules. */
    public static function OptionalModules(): iterable
    {
        $bridge = self::Module(self::BRIDGE);
        $ipv6 = self::Module(self::IPV6, '3.3.1');
        yield 'neither installed' => [[], false];
        yield 'only bridge' => [[$bridge], false];
        yield 'only IPv6' => [[$ipv6], false];
        yield 'both installed' => [[$bridge, $ipv6], true];
    }

    /**
     * @param list<array> $aExtra Optional module installations alongside the required modules.
     * @throws \PHPUnit\Framework\ExpectationFailedException If the result differs from the expected value.
     * @throws \RuntimeException If the fixture is invalid.
     */
    #[DataProvider('optionalModules')]
    public function testIpv6LinkSupportRequiresBridgeAndIpv6Module(array $aExtra, bool $bSupported): void
    {
        $lookup = self::ModuleLookup(
            ['code' => 0, 'objects' => [self::Module(self::BASE), self::Module(self::IONOS), ...$aExtra]]
        );
        self::assertSame($bSupported, VdcSync::CanSyncIpv6Links($lookup));
    }

    /**
     * The NFS writer uses the optional storage modules installed on the current target.
     *
     * @throws \PHPUnit\Framework\ExpectationFailedException If the result differs from the expected value.
     * @throws \RuntimeException If the fixture is invalid.
     */
    public function testStorageModuleSelectsTheNfsAddressRepresentation(): void
    {
        $modules = [self::Module(self::BASE), self::Module(self::IONOS)];
        foreach (
            [[], [self::Module('br-cloud-datamodel-storage')], [
            self::Module('br-cloud-datamodel-storage'), self::Module('br-cloud-datamodel-storage-bridge-for-teemip'),
            self::Module(self::BRIDGE),
            ]] as $optional
        ) {
            $caps = VdcSync::TargetCapabilities(
                self::ModuleLookup(['code' => 0, 'objects' => [...$modules, ...$optional]])
            );
            self::assertSame($optional !== [], $caps['storage']);
            self::assertSame(count($optional) === 3, $caps['storageBridge']);
        }
    }

    /**
     * @return iterable<string,array{array<mixed>}> Incomplete, ambiguous or incompatible installation results.
     */
    public static function InvalidModuleReplies(): iterable
    {
        $base = self::Module(self::BASE);
        $ionos = self::Module(self::IONOS);
        $bridge = self::Module(self::BRIDGE);
        yield 'failed request' => [['code' => 1]];
        yield 'only bridge installed' => [['code' => 0, 'objects' => [$bridge]]];
        yield 'missing provider module' => [['code' => 0, 'objects' => [$base, $bridge]]];
        yield 'obsolete provider module' => [['code' => 0, 'objects' => [$base, self::Module(self::IONOS, '0.1.0')]]];
        yield 'obsolete base module' => [['code' => 0, 'objects' => [self::Module(self::BASE, '0.3.0'), $ionos]]];
        yield 'obsolete bridge' => [['code' => 0, 'objects' => [$base, $ionos, self::Module(self::BRIDGE, '0.3.0')]]];
        yield 'missing base module' => [['code' => 0, 'objects' => [$ionos]]];
        yield 'duplicate base module' => [['code' => 0, 'objects' => [$base, $base, $ionos]]];
    }

    /**
     * @param array<string,mixed> $aReply Unusable target module reply.
     * @throws \RuntimeException If the fixture is invalid.
     */
    #[DataProvider('invalidModuleReplies')]
    public function testRejectsInvalidTargetInstallations(array $aReply): void
    {
        $this->expectException(RuntimeException::class);
        VdcSync::CanSyncIpv6Links(self::ModuleLookup($aReply));
    }
}
