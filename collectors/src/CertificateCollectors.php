<?php

/**
 * Synchronize Certificate Manager resources.
 *
 * @copyright   Copyright (C) 2026 Björn Rudner
 * @license     https://www.gnu.org/licenses/gpl-3.0.en.html
 */

declare(strict_types=1);

namespace BR\IonosCloud\Collector {
    require_once __DIR__.'/InventorySyncCollector.php';
    require_once __DIR__.'/VmInventory.php';

    /**
     * Submit a verified Certificate Manager snapshot through native synchronization.
     *
     * Responsibilities:
     *  - Use the provider's immutable UUID to identify each source row.
     *  - Bind the scoped source name and the matching JSON definition.
     *
     * Notes:
     *  - All rows in one snapshot originate from the same complete inventory.
     *
     * @since 0.3.0
     */
    abstract class CertificateResourceCollector extends InventorySyncCollector
    {
        protected const LABEL = '';

        protected const COMPLETE_FULL_LOAD = true;

        /**
         * Supply this source's rows, including a confirmed empty inventory.
         *
         * @param list<array<array-key, mixed>> $aRows Validated native synchronization rows.
         * @param string $sScope Organization and provider qualifier for the source.
         * @return void
         * @throws \RuntimeException If a source name or inventory snapshot is invalid.
         */
        public static function SetContext(array $aRows, string $sScope): void
        {
            parent::SetSnapshot($aRows, 'IONOS '.static::LABEL.' - '.$sScope);
        }

        /**
         * Identify the resource independently of its name or current issuance.
         *
         * @param array<array-key, mixed> $aRow Source row containing the provider UUID.
         * @return string|null Valid UUID or null for an invalid identity.
         */
        protected function ReplicaKey(array $aRow): ?string
        {
            return VmInventory::Uuid($aRow['provider_resource_id']);
        }

        /**
         * Locate the native source definition named for the concrete collector.
         *
         * @return string Absolute path to the packaged JSON definition.
         */
        public function GetSynchroDataSourceDefinitionFile(): string
        {
            return dirname(__DIR__).'/json/'.substr(static::class, strlen('BRIonos')).'.json';
        }
    }
}

namespace {
    use BR\IonosCloud\Collector\CertificateResourceCollector;

    /**
     * Synchronize Certificate Manager issuance providers.
     *
     * Responsibilities:
     *  - Keep the provider UUID and display name on its dedicated CI.
     *
     * Notes:
     *  - The configured IONOS cloud organization is separate from the issuance provider.
     *
     * @since 0.3.0
     */
    final class BRIonosCertificateProviderCollector extends CertificateResourceCollector
    {
        protected const LABEL = 'certificate providers';
    }

    /**
     * Synchronize automatic certificate issuance configurations.
     *
     * Responsibilities:
     *  - Bind each configuration to its issuing provider by UUID.
     *
     * Notes:
     *  - Issued certificates reference the configuration by its provider UUID.
     *
     * @since 0.3.0
     */
    final class BRIonosCertificateAutomationCollector extends CertificateResourceCollector
    {
        protected const LABEL = 'certificate automations';
    }

    /**
     * Synchronize the validity and identity of issued certificates.
     *
     * Responsibilities:
     *  - Retain individual issuances with the same common name.
     *
     * Notes:
     *  - The optional automation reference remains empty for uploaded certificates.
     *
     * @since 0.3.0
     */
    final class BRIonosCertificateCollector extends CertificateResourceCollector
    {
        protected const LABEL = 'certificates';
    }
}
