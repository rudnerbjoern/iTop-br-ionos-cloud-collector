<?php

/** Import native VirtualMachine objects through Combodo Data Collector Base. */

declare(strict_types=1);

namespace BR\IonosCloud\Collector {
    use LookupTable;
    use RuntimeException;

    require_once __DIR__ . '/InventorySyncCollector.php';

    /** Stage provider rows and resolve their parent after the Cloud source has synchronized. */
    abstract class VmCollectorBase extends InventorySyncCollector
    {
        /** @var list<string> Errors that make the shared VM snapshot incomplete. */
        private static array $inventoryErrors;
        private static int $organizationId;
        private static int $providerId;
        private LookupTable $clouds;

        /** @var LookupTable|null Native OS versions indexed by family name and version name. */
        private ?LookupTable $osVersions;

        /** @var int Position of the version in the current Base CSV chunk. */
        private int $versionColumn;

        /** @var bool Whether any incoming VM has version evidence. */
        private static bool $hasOsVersions;

        /**
         * Supply the current snapshot and the organization scope for the Base parent lookup.
         *
         * @param list<array> $rows Native VM import rows.
         * @param list<string> $errors Incomplete or ambiguous provider scopes.
         */
        public static function setContext(array $rows, array $errors, string $source, int $org, int $provider): void
        {
            parent::setSnapshot($errors === [] ? $rows : [], $source);
            self::$hasOsVersions = $errors === [] && array_filter(array_column($rows, 'osversion_id'), 'is_string') !== [];
            self::$inventoryErrors = $errors;
            self::$organizationId = $org;
            self::$providerId = $provider;
        }

        /** Locate the managed attribute and reconciliation policies. */
        public function GetSynchroDataSourceDefinitionFile(): string
        {
            return dirname(__DIR__) . '/json/VmCollector.json';
        }

        /** A server's stable key includes its provider VDC identity. */
        protected function replicaKey(array $row): ?string
        {
            return self::isVdcId($row['virtualhost_id']) && self::isVdcId($row['provider_resource_id'])
                ? $row['virtualhost_id'] . '/' . $row['provider_resource_id'] : null;
        }

        /** SQL NULL preserves unreported hostnames and measurements, and unresolved boot-image observations. */
        public function AttributeIsNullified($sAttCode): bool
        {
            return in_array($sAttCode, ['hostname', 'cpu', 'ram', 'osfamily_id', 'osversion_id'], true) || parent::AttributeIsNullified($sAttCode);
        }

        /** Resolve parent references in the Base preprocessing pass. */
        protected function MustProcessBeforeSynchro(): bool
        {
            return true;
        }

        /** Limit visible parents to this source's provider and customer. */
        protected function InitProcessBeforeSynchro(): void
        {
            $query = sprintf('SELECT Cloud WHERE provider_id = %d AND org_id = %d', self::$providerId, self::$organizationId);
            $this->clouds = new LookupTable($query, ['provider_resource_id'], false);
            $this->osVersions = self::$hasOsVersions
                ? new LookupTable('SELECT OSVersion', ['osfamily_id_friendlyname', 'name'])
                : null;
        }

        /** Resolve the parent Cloud and the family-qualified OS version as in the vSphere VM source. */
        protected function ProcessLineBeforeSynchro(&$aLineData, $iLineIndex): void
        {
            if (!$this->clouds->Lookup($aLineData, ['virtualhost_id'], 'virtualhost_id', $iLineIndex)) {
                throw new RuntimeException('Cannot resolve the VM parent Cloud in the configured provider and organization.');
            }
            if ($this->osVersions === null) {
                return;
            }
            if ($iLineIndex === 0) {
                $column = array_search('osversion_id', $aLineData, true);
                if ($column === false) {
                    throw new RuntimeException('Missing OS version column in the VM source.');
                }
                $this->versionColumn = $column;
            } elseif ($aLineData[$this->versionColumn] === NULL_VALUE) {
                return;
            }
            if (!$this->osVersions->Lookup($aLineData, ['osfamily_id', 'osversion_id'], 'osversion_id', $iLineIndex)) {
                $aLineData[$this->versionColumn] = NULL_VALUE;
            }
        }

        /** A confirmed empty VM inventory must also apply the native disappearance policy. */
        protected function hasRowsToSynchronize(array $rows): bool
        {
            return true;
        }

        /** A source-wide execution can process pending replicas. Only execute with complete input. */
        protected function synchronizeSource($iMaxChunkSize = 0): bool
        {
            if (self::$inventoryErrors !== []) {
                throw new RuntimeException(implode("\n", self::$inventoryErrors));
            }
            return parent::synchronizeSource($iMaxChunkSize);
        }
    }
}

namespace {
    /** The Base uses the concrete class name for CSV filenames. */
    final class BRIonosVmCollector extends \BR\IonosCloud\Collector\VmCollectorBase
    {
    }

    class_alias(BRIonosVmCollector::class, 'BR\IonosCloud\Collector\VmCollector');
}
