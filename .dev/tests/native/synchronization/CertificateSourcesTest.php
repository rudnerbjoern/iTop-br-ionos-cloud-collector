<?php

/**
 * Verify the native certificate sources manage independent issuances and their references.
 *
 * @copyright   Copyright (C) 2026 Björn Rudner
 * @license     https://www.gnu.org/licenses/gpl-3.0.en.html
 */

declare(strict_types=1);

namespace BR\IonosCloud\Collector\Tests\Unit\Synchronization;

use BR\IonosCloud\Collector\CertificateInventory;
use BR\IonosCloud\Collector\Run;
use BR\IonosCloud\Collector\Tests\Support\CollectorFiles;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__.'/../../support/CollectorFiles.php';
require_once __DIR__.'/../../../../collectors/src/Run.php';

/**
 * Keep issuer, automation and certificate identities separate across owners and cloud providers.
 *
 * @since 0.3.0
 */
final class CertificateSourcesTest extends TestCase
{
    /**
     * The three native sources import providers, configurations and their certificates in dependency order.
     *
     * @return array<array-key,mixed>
     */
    public static function Sources(): array
    {
        return [
            ['CertificateProviderCollector', 'CloudCertificateProvider', null],
            ['CertificateAutomationCollector', 'CloudCertificateAutomation', 'certificate_provider_id'],
            ['CertificateCollector', 'CloudCertificate', 'automation_id'],
        ];
    }

    /**
     * Check reconciliation columns, FK resolution and lifecycle ownership in the packaged definitions.
     *
     * @throws \PHPUnit\Framework\ExpectationFailedException If the result differs from the expected value.
     * @throws \JsonException If JSON processing fails.
     * @throws \RuntimeException If the fixture is invalid.
     */
    #[DataProvider('sources')]
    public function testNativeSource(string $sSource, string $sClass, ?string $reference): void
    {
        $definition = CollectorFiles::Source($sSource);
        $fields = array_column($definition['attribute_list'], null, 'attcode');
        $keys = array_keys(array_filter($fields, static fn (array $field): bool => $field['reconcile'] === '1'));
        self::assertEqualsCanonicalizing(['org_id', 'provider_id', 'provider_resource_id'], $keys);
        self::assertSame($sClass, $definition['scope_class']);
        self::assertSame('error', $definition['action_on_multiple']);
        if ($reference !== null) {
            self::assertSame('provider_resource_id', $fields[$reference]['reconciliation_attcode']);
            self::assertSame('master_locked', $fields[$reference]['update_policy']);
        }
        self::assertSame('create', $definition['action_on_zero']);
        self::assertSame('update', $definition['delete_policy']);
        self::assertSame('status:obsolete', $definition['delete_policy_update']);
    }

    /**
     * Selecting certificate synchronization adds precisely its three mandatory collections to the shared run.
     *
     * @throws \BR\IonosCloud\Collector\InventoryError If inventory retrieval fails.
     * @throws \JsonException If JSON processing fails.
     * @throws \PHPUnit\Framework\Exception If a test assertion cannot be evaluated.
     * @throws \RuntimeException If the fixture is invalid.
     */
    public function testReadPlan(): void
    {
        $products = Run::SelectedProducts(['ionos_products' => 'compute,cert']);
        self::assertArrayNotHasKey('cert', Run::SyncProducts($products, false));
        $plan = Run::SyncProducts($products, false, bIncludeCertificates: true);
        self::assertEqualsCanonicalizing(CertificateInventory::PATHS, array_keys($plan['cert']['resources']));
    }
}
