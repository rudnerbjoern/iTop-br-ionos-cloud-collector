<?php

/**
 * Verify the native GPU source reconciles card instances under their virtual machine.
 *
 * @copyright   Copyright (C) 2026 Björn Rudner
 * @license     https://www.gnu.org/licenses/gpl-3.0.en.html
 */

declare(strict_types=1);

namespace BR\IonosCloud\Collector\Tests\Unit\Synchronization;

use BR\IonosCloud\Collector\Tests\Support\CollectorFiles;
use PHPUnit\Framework\TestCase;

require_once __DIR__.'/../../support/CollectorFiles.php';

/**
 * Verify the native GPU source reconciles card instances under their virtual machine.
 *
 * @since 0.3.0
 */
final class GpuSourceTest extends TestCase
{
    /**
     * A reported VM UUID resolves natively and two cards of the same model remain distinct.
     *
     * @throws \PHPUnit\Framework\ExpectationFailedException If the result differs from the expected value.
     * @throws \JsonException If JSON processing fails.
     * @throws \RuntimeException If the fixture is invalid.
     */
    public function testNativeIdentityAndLifecycle(): void
    {
        $definition = CollectorFiles::Source('GpuCollector');
        $fields = array_column($definition['attribute_list'], null, 'attcode');
        $keys = array_keys(array_filter($fields, static fn (array $field): bool => $field['reconcile'] === '1'));

        self::assertSame('CloudGpu', $definition['scope_class']);
        self::assertEqualsCanonicalizing(['virtualmachine_id', 'provider_resource_id'], $keys);
        self::assertSame('SynchroAttExtKey', $fields['virtualmachine_id']['finalclass']);
        self::assertSame('provider_resource_id', $fields['virtualmachine_id']['reconciliation_attcode']);
        self::assertSame(['master_locked'], array_values(array_unique(array_column($fields, 'update_policy'))));
        self::assertSame('error', $definition['action_on_multiple']);
        self::assertSame('update', $definition['delete_policy']);
        self::assertSame('status:obsolete', $definition['delete_policy_update']);
        self::assertSame('$full_load_interval$', $definition['full_load_periodicity']);
    }
}
