<?php

/**
 * Check the native identities and ownership boundaries of the managed database sources.
 *
 * @copyright   Copyright (C) 2026 Björn Rudner
 * @license     https://www.gnu.org/licenses/gpl-3.0.en.html
 */

declare(strict_types=1);

namespace BR\IonosCloud\Collector\Tests\Unit\Database;

use BR\IonosCloud\Collector\Tests\Support\CollectorFiles;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

require_once __DIR__.'/../../support/CollectorFiles.php';

/**
 * Check the native identities and ownership boundaries of the managed database sources.
 *
 * @since 0.3.0
 */
final class ManagedDatabaseSourceDefinitionTest extends TestCase
{
    /** @return array<string,array{string,string,list<string>}> Filename, target and native reconciliation keys. */
    public static function Sources(): array
    {
        return [
            'MariaDB initial database' => [
                'MariaDbSchemaCollector',
                'DatabaseSchema',
                ['org_id', 'dbserver_id', 'name']
            ],
            'PostgreSQL reported database' => [
                'PostgreSqlSchemaCollector',
                'DatabaseSchema',
                ['org_id', 'dbserver_id', 'name']
            ],
            'MongoDB reported database' => [
                'MongoDbSchemaCollector',
                'DatabaseSchema',
                ['org_id', 'dbserver_id', 'name']
            ],
            'bare service' => [
                'ManagedDatabaseServiceCollector',
                'CloudDatabaseService',
                ['org_id', 'provider_id', 'engine', 'provider_resource_id']
            ],
            'TeemIP service' => [
                'ManagedDatabaseServiceCollectorTeemIp',
                'CloudDatabaseService',
                ['org_id', 'provider_id', 'engine', 'provider_resource_id']
            ],
            'catalog' => ['DatabaseSoftwareCollector', 'Software', ['name', 'version', 'vendor', 'type']],
            'engine' => ['ManagedDatabaseServerCollector', 'DBServer', ['org_id', 'system_id']],
        ];
    }

    /**
     * A version from one engine cannot establish a shared source while another engine's cluster list is incomplete.
     *
     * @throws \PHPUnit\Framework\ExpectationFailedException If the result differs from the expected value.
     * @throws \RuntimeException If the fixture is invalid.
     */
    #[RunInSeparateProcess]
    public function testFirstSoftwareSourceRequiresCompleteEngineCoverage(): void
    {
        require_once __DIR__.'/../../support/CollectorBaseStubs.php';
        require_once __DIR__.'/../../../../collectors/src/ManagedDatabaseCollectors.php';

        $collector = new \BRIonosDatabaseSoftwareCollector();
        $services = [['engine' => 'MariaDB', 'version' => '10.11']];
        $vendor = static fn (string $engine): string => 'Example publisher';
        $canCreate = new \ReflectionMethod($collector, 'canCreateSource');
        foreach ([false, true] as $complete) {
            $collector::SetContext($services, $vendor, 'IONOS database software - org 2 - provider 3', $complete);
            self::assertSame($complete, $canCreate->invoke($collector));
        }
    }

    /**
     * Missing database names and changing connection addresses retain their native destinations.
     *
     * @param list<string> $aKeys
     * @throws \PHPUnit\Framework\Exception If a test assertion cannot be evaluated.
     * @throws \JsonException If JSON processing fails.
     * @throws \RuntimeException If the fixture is invalid.
     */
    #[DataProvider('sources')]
    public function testNativeSource(string $sFile, string $sTarget, array $aKeys): void
    {
        $definition = CollectorFiles::Source($sFile);
        self::assertSame($sTarget, $definition['scope_class']);
        self::assertSame('use_attributes', $definition['reconciliation_policy']);
        self::assertSame($sTarget === 'CloudDatabaseService' ? 'update' : 'ignore', $definition['delete_policy']);
        self::assertSame('error', $definition['action_on_multiple']);
        $fields = array_column($definition['attribute_list'], null, 'attcode');
        self::assertSame(
            $aKeys,
            array_keys(array_filter($fields, static fn (array $attr): bool => $attr['reconcile'] === '1'))
        );
        self::assertArrayNotHasKey('dbschema_list', $fields);
        if ($sTarget === 'CloudDatabaseService') {
            self::assertSame('status:obsolete', $definition['delete_policy_update']);
            $ipam = str_ends_with($sFile, 'TeemIp');
            self::assertArrayNotHasKey($ipam ? 'address' : 'ipaddress_id', $fields);
            if ($ipam) {
                self::assertSame('friendlyname', $fields['ipaddress_id']['reconciliation_attcode']);
            }
            foreach (
                [
                    'status',
                    'cloud_lan_id',
                    $ipam ? 'ipaddress_id' : 'address',
                    'dns_name',
                    'ionos_database_version',
                    'ionos_instance_count',
                    'backup_location',
                    'backup_retention_days',
                    'snapshot_hours_utc'
                ] as $field
            ) {
                self::assertSame('master_locked', $fields[$field]['update_policy']);
                self::assertSame('1', $fields[$field]['update']);
            }
        }
        if ($sTarget === 'Software') {
            self::assertArrayNotHasKey('end_of_support', $fields);
            foreach ($aKeys as $field) {
                self::assertSame('master_locked', $fields[$field]['update_policy']);
            }
        }
        if ($sTarget === 'DBServer') {
            self::assertSame('master_locked', $fields['software_id']['update_policy']);
            self::assertSame('1', $fields['software_id']['update']);
            self::assertSame('write_if_empty', $fields['status']['update_policy']);
            self::assertSame('1', $fields['status']['update']);
        }
        if ($sTarget === 'DatabaseSchema') {
            self::assertSame('master_locked', $fields['dbserver_id']['update_policy']);
            self::assertSame(
                $sFile === 'MariaDbSchemaCollector' ? 'write_if_empty' : 'master_locked',
                $fields['name']['update_policy']
            );
        }
    }
}
