<?php

/**
 * Import native VirtualMachine objects through Combodo Data Collector Base.
 *
 * @copyright   Copyright (C) 2026 Björn Rudner
 * @license     https://www.gnu.org/licenses/gpl-3.0.en.html
 */

declare(strict_types=1);

namespace BR\IonosCloud\Collector {
    use LookupTable;
    use RuntimeException;

    require_once __DIR__.'/InventorySyncCollector.php';

    /**
     * Stage provider rows and resolve their parent after the Cloud source has synchronized.
     *
     * Responsibilities:
     *  - Stage VM rows and resolve each owning Cloud after VDC synchronization.
     *
     * Notes:
     *  - The replica key includes the provider VDC identity.
     *
     * @since 0.3.0
     */
    abstract class VmCollectorBase extends InventorySyncCollector
    {
        /** @var list<string> Errors that make the shared VM snapshot incomplete. */
        private static array $aInventoryErrors;
        private static int $iOrganizationId;
        private static int $iProviderId;
        private LookupTable $clouds;

        /** @var LookupTable|null Native OS versions indexed by family name and version name. */
        private ?LookupTable $osVersions;

        /** @var int Position of the version in the current Base CSV chunk. */
        private int $iVersionColumn;

        /** @var bool Whether any incoming VM has version evidence. */
        private static bool $bHasOsVersions;

        /**
         * Supply the current snapshot and the organization scope for the Base parent lookup.
         *
         * @param list<array<array-key, mixed>> $aRows Native VM import rows.
         * @param list<string> $aErrors Incomplete or ambiguous provider scopes.
         * @param string $sSource Full native VM synchronization source name.
         * @param int $iOrg Customer organization ID used to scope the Cloud lookup.
         * @param int $iProvider Provider organization ID used to scope the Cloud lookup.
         * @return void
         * @throws \RuntimeException If the supplied snapshot rows or source name are invalid.
         */
        public static function SetContext(
            array $aRows,
            array $aErrors,
            string $sSource,
            int $iOrg,
            int $iProvider
        ): void {
            parent::SetSnapshot($aErrors === [] ? $aRows : [], $sSource);
            self::$bHasOsVersions = $aErrors === [] && array_filter(
                array_column($aRows, 'osversion_id'),
                'is_string'
            ) !== [];
            self::$aInventoryErrors = $aErrors;
            self::$iOrganizationId = $iOrg;
            self::$iProviderId = $iProvider;
        }

        /**
         * Locate the managed attribute and reconciliation policies.
         *
         * @return string Absolute path to the native VirtualMachine source definition.
         */
        public function GetSynchroDataSourceDefinitionFile(): string
        {
            return dirname(__DIR__).'/json/VmCollector.json';
        }

        /**
         * A server's stable key includes its provider VDC identity.
         *
         * @param array<array-key, mixed> $aRow VM row with the provider UUIDs of its VDC and server.
         * @return string|null VDC and server UUIDs joined by a slash, or null if either UUID is invalid.
         */
        protected function ReplicaKey(array $aRow): ?string
        {
            return self::IsVdcId($aRow['virtualhost_id']) && self::IsVdcId($aRow['provider_resource_id'])
                ? $aRow['virtualhost_id'].'/'.$aRow['provider_resource_id'] : null;
        }

        /**
         * SQL NULL preserves unreported hostnames and measurements, and unresolved boot-image observations.
         *
         * @param string $sAttCode Native VM attribute code being staged.
         * @return bool True for nullable VM observations or attributes nullified by the Base.
         */
        public function AttributeIsNullified($sAttCode): bool
        {
            return in_array(
                $sAttCode,
                ['hostname', 'cpu', 'ram', 'osfamily_id', 'osversion_id'],
                true
            ) || parent::AttributeIsNullified($sAttCode);
        }

        /**
         * Resolve parent references in the Base preprocessing pass.
         *
         * @return bool True so the Base resolves VM references before upload.
         */
        protected function MustProcessBeforeSynchro(): bool
        {
            return true;
        }

        /**
         * Limit visible parents to this source's provider and customer.
         *
         * @return void
         */
        protected function InitProcessBeforeSynchro(): void
        {
            $query = sprintf(
                'SELECT Cloud WHERE provider_id = %d AND org_id = %d',
                self::$iProviderId,
                self::$iOrganizationId
            );
            $this->clouds = new LookupTable($query, ['provider_resource_id'], false);
            $this->osVersions = self::$bHasOsVersions
                ? new LookupTable('SELECT OSVersion', ['osfamily_id_friendlyname', 'name'])
                : null;
        }

        /**
         * Resolve the parent Cloud and the family-qualified OS version as in the vSphere VM source.
         *
         * @param array<array-key, mixed> $aLineData CSV header or data cells updated in place by the Base lookups.
         * @param int $iLineIndex Zero for the header, otherwise the data row index.
         * @return void
         * @throws RuntimeException If the Cloud cannot be resolved or an expected OS version column is missing.
         */
        protected function ProcessLineBeforeSynchro(&$aLineData, $iLineIndex): void
        {
            if (!$this->clouds->Lookup($aLineData, ['virtualhost_id'], 'virtualhost_id', $iLineIndex)) {
                throw new RuntimeException(
                    'Cannot resolve the VM parent Cloud in the configured provider and organization.'
                );
            }
            if ($this->osVersions === null) {
                return;
            }
            if ($iLineIndex === 0) {
                $column = array_search('osversion_id', $aLineData, true);
                if ($column === false) {
                    throw new RuntimeException('Missing OS version column in the VM source.');
                }
                $this->iVersionColumn = $column;
            } elseif ($aLineData[$this->iVersionColumn] === NULL_VALUE) {
                return;
            }
            if (!$this->osVersions->Lookup($aLineData, ['osfamily_id', 'osversion_id'], 'osversion_id', $iLineIndex)) {
                $aLineData[$this->iVersionColumn] = NULL_VALUE;
            }
        }

        /**
         * A source-wide execution can process pending replicas. Only execute with complete input.
         *
         * @param int $iMaxChunkSize Chunk limit passed to the native VM synchronization.
         * @return bool Result of native synchronization for a complete VM snapshot.
         * @throws RuntimeException If one or more VM scopes were incomplete or ambiguous.
         */
        protected function SynchronizeSource($iMaxChunkSize = 0): bool
        {
            if (self::$aInventoryErrors !== []) {
                throw new RuntimeException(implode("\n", self::$aInventoryErrors));
            }
            return parent::SynchronizeSource($iMaxChunkSize);
        }
    }
}

namespace {
    /**
     * Combodo Base entry point for virtual machines.
     *
     * Responsibilities:
     *  - Expose native VM synchronization under its configured launch name.
     *
     * Notes:
     *  - The global class name keeps the Base CSV filenames stable.
     *
     * @since 0.3.0
     */
    final class BRIonosVmCollector extends \BR\IonosCloud\Collector\VmCollectorBase
    {
    }

    class_alias(BRIonosVmCollector::class, 'BR\IonosCloud\Collector\VmCollector');
}
