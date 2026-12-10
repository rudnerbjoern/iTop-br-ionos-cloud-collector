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

require_once __DIR__ . '/../../Support/CollectorFiles.php';
require_once __DIR__ . '/../../../collectors/src/Run.php';

/** Keep issuer, automation and certificate identities separate across owners and cloud providers. */
final class CertificateSourcesTest extends TestCase
{
    /** The three native sources import providers, configurations and their certificates in dependency order. */
    public static function sources(): array
    {
        return [
            ['CertificateProviderCollector', 'CloudCertificateProvider', null],
            ['CertificateAutomationCollector', 'CloudCertificateAutomation', 'certificate_provider_id'],
            ['CertificateCollector', 'CloudCertificate', 'automation_id'],
        ];
    }

    /** Check reconciliation columns, FK resolution and lifecycle ownership in the packaged definitions. */
    #[DataProvider('sources')]
    public function testNativeSource(string $source, string $class, ?string $reference): void
    {
        $definition = CollectorFiles::source($source);
        $fields = array_column($definition['attribute_list'], null, 'attcode');
        $keys = array_keys(array_filter($fields, static fn (array $field): bool => $field['reconcile'] === '1'));
        self::assertEqualsCanonicalizing(['org_id', 'provider_id', 'provider_resource_id'], $keys);
        self::assertSame($class, $definition['scope_class']);
        self::assertSame('error', $definition['action_on_multiple']);
        if ($reference !== null) {
            self::assertSame('provider_resource_id', $fields[$reference]['reconciliation_attcode']);
            self::assertSame('master_locked', $fields[$reference]['update_policy']);
        }
        self::assertSame('create', $definition['action_on_zero']);
        self::assertSame('update', $definition['delete_policy']);
        self::assertSame('status:obsolete', $definition['delete_policy_update']);
    }

    /** Selecting certificate synchronization adds precisely its three mandatory collections to the shared run. */
    public function testReadPlan(): void
    {
        $products = Run::selectedProducts(['ionos_products' => 'compute,cert']);
        self::assertArrayNotHasKey('cert', Run::syncProducts($products, false));
        $plan = Run::syncProducts($products, false, includeCertificates: true);
        self::assertEqualsCanonicalizing(CertificateInventory::PATHS, array_keys($plan['cert']['resources']));
    }
}
