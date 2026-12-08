<?php

/**
 * Protect the native identities, expiry policies and model-specific NFS service address.
 *
 * @copyright   Copyright (C) 2026 Björn Rudner
 * @license     https://www.gnu.org/licenses/gpl-3.0.en.html
 */

declare(strict_types=1);

namespace BR\IonosCloud\Collector\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Protect the native identities, expiry policies and model-specific NFS service address. */
final class NfsSourceDefinitionTest extends TestCase
{
    /** Source definitions for both installation profiles and the native share. */
    public static function definitions(): array
    {
        return [
            'bare' => ['NfsClusterCollector', 'CloudNAS', 'address'],
            'storage bridge' => ['NfsClusterCollectorTeemIp', 'CloudNAS', 'ipaddress_id'],
            'share' => ['NfsShareCollector', 'NASFileSystem', null],
        ];
    }

    /** A rename can only update the existing UUID's CI within its native data source. */
    #[DataProvider('definitions')]
    public function testNativeSource(string $file, string $target, ?string $address): void
    {
        $definition = json_decode(file_get_contents(__DIR__ . '/../../collectors/json/' . $file . '.json'),
            true, flags: JSON_THROW_ON_ERROR);
        self::assertSame($target, $definition['scope_class']);
        self::assertSame('$full_load_interval$', $definition['full_load_periodicity']);
        self::assertSame('use_attributes', $definition['reconciliation_policy']);
        $fields = array_column($definition['attribute_list'], null, 'attcode');
        $keys = array_keys(array_filter($fields, static fn(array $field): bool => $field['reconcile'] === '1'));
        self::assertSame(['provider_resource_id'], $keys);
        foreach ($fields as $field) {
            self::assertSame('1', $field['update']);
            self::assertSame('master_locked', $field['update_policy']);
        }

        if ($target === 'NASFileSystem') {
            self::assertSame('delete', $definition['delete_policy']);
            self::assertSame('provider_resource_id', $fields['nas_id']['reconciliation_attcode']);
            self::assertEqualsCanonicalizing(['provider_resource_id', 'nas_id', 'name', 'export_path', 'quota_mib'], array_keys($fields));
            return;
        }

        self::assertSame('update', $definition['delete_policy']);
        self::assertSame('status:obsolete', $definition['delete_policy_update']);
        self::assertEqualsCanonicalizing(['provider_resource_id', 'cloud_id', 'cloud_lan_id', 'org_id', 'name', 'status',
            'capacity_gib', 'nfs_min_version', $address], array_keys($fields));
        self::assertSame('SynchroAttExtKey', $fields['cloud_lan_id']['finalclass']);
        if ($address === 'ipaddress_id') {
            self::assertSame('friendlyname', $fields[$address]['reconciliation_attcode']);
        }
    }
}
