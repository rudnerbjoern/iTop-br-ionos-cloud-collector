<?php

/**
 * Check the native identities and ownership boundaries of the managed database sources.
 *
 * @copyright   Copyright (C) 2026 Björn Rudner
 * @license     https://www.gnu.org/licenses/gpl-3.0.en.html
 */

declare(strict_types=1);

namespace BR\IonosCloud\Collector\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

/** Check the native identities and ownership boundaries of the managed database sources. */
final class ManagedDatabaseSourceDefinitionTest extends TestCase
{
    /** @return array<string,array{string,string,list<string>}> Filename, target and native reconciliation keys. */
    public static function sources(): array
    {
        return [
            'MariaDB initial database' => ['MariaDbSchemaCollector', 'DatabaseSchema', ['org_id', 'dbserver_id', 'name']],
            'PostgreSQL reported database' => ['PostgreSqlSchemaCollector', 'DatabaseSchema', ['org_id', 'dbserver_id', 'name']],
            'MongoDB reported database' => ['MongoDbSchemaCollector', 'DatabaseSchema', ['org_id', 'dbserver_id', 'name']],
            'bare service' => ['ManagedDatabaseServiceCollector', 'CloudDatabaseService', ['org_id', 'provider_id', 'engine', 'provider_resource_id']],
            'TeemIP service' => ['ManagedDatabaseServiceCollectorTeemIp', 'CloudDatabaseService', ['org_id', 'provider_id', 'engine', 'provider_resource_id']],
            'catalog' => ['DatabaseSoftwareCollector', 'Software', ['name', 'version', 'vendor', 'type']],
            'engine' => ['ManagedDatabaseServerCollector', 'DBServer', ['org_id', 'system_id']],
        ];
    }

    /** A version from one engine cannot establish a shared source while another engine's cluster list is incomplete. */
    #[RunInSeparateProcess]
    public function testFirstSoftwareSourceRequiresCompleteEngineCoverage(): void
    {
        $baseStub = new class {};
        class_alias($baseStub::class, 'Collector');
        class_alias($baseStub::class, 'LookupTable');
        require_once __DIR__ . '/../../collectors/src/ManagedDatabaseCollectors.php';

        $collector = new \BRIonosDatabaseSoftwareCollector();
        $services = [['engine' => 'MariaDB', 'version' => '10.11']];
        $vendor = static fn (string $engine): string => 'Example publisher';
        $canCreate = new \ReflectionMethod($collector, 'canCreateSource');
        foreach ([false, true] as $complete) {
            $collector::setContext($services, $vendor, 'IONOS database software - org 2 - provider 3', $complete);
            self::assertSame($complete, $canCreate->invoke($collector));
        }
    }

    /** Missing database names and changing connection addresses retain their native destinations. */
    #[DataProvider('sources')]
    public function testNativeSource(string $file, string $target, array $keys): void
    {
        $definition = json_decode(file_get_contents(__DIR__ . '/../../collectors/json/' . $file . '.json'),
            true, flags: JSON_THROW_ON_ERROR);
        self::assertSame($target, $definition['scope_class']);
        self::assertSame('use_attributes', $definition['reconciliation_policy']);
        self::assertSame($target === 'CloudDatabaseService' ? 'update' : 'ignore', $definition['delete_policy']);
        self::assertSame('error', $definition['action_on_multiple']);
        $fields = array_column($definition['attribute_list'], null, 'attcode');
        self::assertSame($keys, array_keys(array_filter($fields, static fn (array $attr): bool => $attr['reconcile'] === '1')));
        self::assertArrayNotHasKey('dbschema_list', $fields);
        if ($target === 'CloudDatabaseService') {
            self::assertSame('status:obsolete', $definition['delete_policy_update']);
            self::assertSame('$full_load_interval$', $definition['full_load_periodicity']);
            $ipam = str_ends_with($file, 'TeemIp');
            self::assertArrayNotHasKey($ipam ? 'address' : 'ipaddress_id', $fields);
            if ($ipam) {
                self::assertSame('friendlyname', $fields['ipaddress_id']['reconciliation_attcode']);
            }
            foreach (['status', 'cloud_lan_id', $ipam ? 'ipaddress_id' : 'address', 'dns_name', 'ionos_database_version', 'ionos_instance_count',
                'backup_location', 'backup_retention_days', 'snapshot_hours_utc'] as $field) {
                self::assertSame('master_locked', $fields[$field]['update_policy']);
                self::assertSame('1', $fields[$field]['update']);
            }
        }
        if ($target === 'Software') {
            self::assertArrayNotHasKey('end_of_support', $fields);
            foreach ($keys as $field) {
                self::assertSame('master_locked', $fields[$field]['update_policy']);
            }
        }
        if ($target === 'DBServer') {
            self::assertSame('master_locked', $fields['software_id']['update_policy']);
            self::assertSame('1', $fields['software_id']['update']);
            self::assertSame('write_if_empty', $fields['status']['update_policy']);
            self::assertSame('1', $fields['status']['update']);
        }
        if ($target === 'DatabaseSchema') {
            self::assertSame('master_locked', $fields['dbserver_id']['update_policy']);
            self::assertSame($file === 'MariaDbSchemaCollector' ? 'write_if_empty' : 'master_locked', $fields['name']['update_policy']);
        }
    }
}
