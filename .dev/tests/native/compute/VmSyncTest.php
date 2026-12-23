<?php

/**
 * Verify virtual machine collection and synchronization from IONOS server inventory.
 *
 * @copyright   Copyright (C) 2026 Björn Rudner
 * @license     https://www.gnu.org/licenses/gpl-3.0.en.html
 */

declare(strict_types=1);

namespace BR\IonosCloud\Collector\Tests\Unit\Compute;

use BR\IonosCloud\Collector\Inventory;
use BR\IonosCloud\Collector\InventoryError;
use BR\IonosCloud\Collector\Tests\Support\CollectorFiles;
use BR\IonosCloud\Collector\VmInventory;
use PHPUnit\Framework\TestCase;

require_once __DIR__.'/../../../../collectors/src/Run.php';
require_once __DIR__.'/../../support/CollectorFiles.php';

/**
 * Verify virtual machine collection and synchronization from IONOS server inventory.
 *
 * @since 0.3.0
 */
final class VmSyncTest extends TestCase
{
    private const VDC = '75e9542b-a995-4e65-afad-27cd64ba18da';
    private const OTHER = '54a4aa66-9a8e-4bd9-8086-678e4247a80e';
    private const SERVER = '7dafe90e-5696-4bfb-bddf-69923e126a79';
    private const PATH = '/datacenters/'.self::VDC.'/servers';

    /**
     * Complete server properties are staged independently of pagination failures in another VDC.
     *
     * @throws \BR\IonosCloud\Collector\InventoryError If inventory retrieval fails.
     * @throws \PHPUnit\Framework\Exception If a test assertion cannot be evaluated.
     * @throws \RuntimeException If the fixture is invalid.
     */
    public function testInventoryReadsAuthoritativeServerPropertiesAndIsolatesIncompletePage(): void
    {
        $options = ['offset' => true, 'serverSync' => true];
        $get = static function ($base, $path, $query): array {
            if ($path === '/datacenters') {
                return ['items' => [['id' => self::VDC], ['id' => self::OTHER]]];
            }
            if ($path === self::PATH && $query['offset'] === 1) {
                throw new InventoryError('synthetic_page_failure');
            }
            return ['items' => [['id' => self::SERVER, 'type' => 'server', 'ram' => 4096,
                'properties' => ['type' => 'CUBE', 'name' => 'Fixture server', 'cores' => 4]]],
                'totalCount' => $path === self::PATH ? 2 : 1];
        };
        $inventory = new Inventory($get, 1);
        $report = $inventory->Collect(['compute' => ['bases' => ['https://api.example.test'],
            'resources' => ['/datacenters' => ['offset' => false], VmInventory::TEMPLATE => $options]]]);
        $errors = [];
        $rows = VmInventory::Rows(
            $report,
            [
                ['provider_resource_id' => self::VDC, 'org_id' => 5],
                ['provider_resource_id' => self::OTHER, 'org_id' => 5]
            ],
            static function ($error) use (&$errors): void {
                $errors[] = $error;
            }
        );
        self::assertStringContainsString('synthetic_page_failure', $errors[0]);
        self::assertCount(1, $rows);
        $vm = $rows[0];
        self::assertSame(self::OTHER.'/'.self::SERVER, $vm['primary_key']);
        self::assertSame(self::OTHER, $vm['virtualhost_id']);
        self::assertSame(self::SERVER, $vm['provider_resource_id']);
        self::assertSame('production', $vm['status']);
        self::assertSame('CUBE', $vm['ionos_server_type']);
        self::assertSame('4', $vm['cpu']);
        self::assertNull($vm['ram']);
    }

    /**
     * Both inventory modes read the optional provider hostname separately from the display name.
     *
     * @throws \BR\IonosCloud\Collector\InventoryError If inventory retrieval fails.
     * @throws \PHPUnit\Framework\ExpectationFailedException If the result differs from the expected value.
     * @throws \RuntimeException If the fixture is invalid.
     */
    public function testServerHostnameUsesOnlyTheReportedProperty(): void
    {
        foreach ([true, false] as $sync) {
            foreach ([['hostname' => 'guest-01'], ['hostname' => null], ['hostname' => ''], []] as $properties) {
                $get = static fn ($base, $path, $query): array => ['items' => $path === '/datacenters'
                    ? [['id' => self::VDC]]
                    : [['id' => self::SERVER, 'hostname' => 'outside-properties',
                        'properties' => $properties + ['name' => 'VM display name', 'type' => 'VCPU']]]];
                $report = (new Inventory($get))->Collect(['compute' => ['bases' => ['https://api.example.test'],
                    'resources' => ['/datacenters' => ['offset' => false],
                        VmInventory::TEMPLATE => ['offset' => false, 'serverSync' => $sync]]]]);
                $expected = ($properties['hostname'] ?? '') === '' ? null : $properties['hostname'];
                self::assertSame($expected, $report['scopes'][1]['items'][0]['attributes']['hostname'] ?? null);
                $rows = VmInventory::Rows(
                    $report,
                    [['provider_resource_id' => self::VDC, 'org_id' => 5]],
                    static function (string $error): void {
                        self::fail($error);
                    }
                );
                self::assertSame($expected, $rows[0]['hostname']);
                self::assertSame('VM display name', $rows[0]['name']);
            }
        }
    }

    /**
     * The source can only distinguish incoming names within the same host and customer.
     *
     * @throws \PHPUnit\Framework\Exception If a test assertion cannot be evaluated.
     */
    public function testTwoDifferentServersCannotClaimOneNameInTheSameCloud(): void
    {
        $scope = ['product' => 'compute', 'template' => VmInventory::TEMPLATE,
            'path' => self::PATH, 'complete' => true, 'items' => [
                ['id' => self::SERVER, 'attributes' => ['name' => 'Reserved VM', 'type' => 'ENTERPRISE']],
                ['id' => self::OTHER, 'attributes' => ['name' => 'reserved vm', 'type' => 'ENTERPRISE']],
            ]];
        $errors = [];
        $rows = VmInventory::Rows(
            ['scopes' => [$scope]],
            [['provider_resource_id' => self::VDC, 'org_id' => 5]],
            static function (string $error) use (&$errors): void {
                $errors[] = $error;
            }
        );
        self::assertSame([], $rows);
        self::assertCount(1, $errors);
        self::assertStringContainsString('same name in this VDC', $errors[0]);
    }

    /**
     * The source definition leaves matching, creation and field updates to iTop.
     *
     * @throws \PHPUnit\Framework\ExpectationFailedException If the result differs from the expected value.
     * @throws \JsonException If JSON processing fails.
     * @throws \RuntimeException If the fixture is invalid.
     */
    public function testNativeVmSourcePolicy(): void
    {
        $source = CollectorFiles::Source('VmCollector');
        self::assertSame('VirtualMachine', $source['scope_class']);
        self::assertSame('use_attributes', $source['reconciliation_policy']);
        self::assertSame('create', $source['action_on_zero']);
        self::assertSame('update', $source['action_on_one']);
        self::assertSame('error', $source['action_on_multiple']);
        self::assertSame('update', $source['delete_policy']);
        self::assertSame('status:obsolete', $source['delete_policy_update']);
        $attributes = array_column($source['attribute_list'], null, 'attcode');
        foreach (
            [
            'provider_resource_id',
            'ionos_server_type',
            'virtualhost_id',
            'org_id',
            'cpu',
            'ram',
            'name',
            'status'
            ] as $code
        ) {
            self::assertSame('1', $attributes[$code]['update'], $code);
            self::assertSame('master_locked', $attributes[$code]['update_policy'], $code);
        }
        self::assertSame('1', $attributes['hostname']['update']);
        self::assertSame('0', $attributes['hostname']['reconcile']);
        self::assertSame('master_locked', $attributes['hostname']['update_policy']);
        foreach (['osfamily_id' => 'name', 'osversion_id' => ''] as $code => $reconciliationAttribute) {
            self::assertSame('1', $attributes[$code]['update']);
            self::assertSame('0', $attributes[$code]['reconcile']);
            self::assertSame('write_if_empty', $attributes[$code]['update_policy']);
            self::assertSame($reconciliationAttribute, $attributes[$code]['reconciliation_attcode']);
        }
        $matches = array_filter(
            $source['attribute_list'],
            static fn (array $field): bool => $field['reconcile'] === '1'
        );
        self::assertEqualsCanonicalizing(['virtualhost_id', 'org_id', 'name'], array_column($matches, 'attcode'));
    }
}
