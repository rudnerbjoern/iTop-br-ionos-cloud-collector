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

        /**
         * Supply the current snapshot and the organization scope for the Base parent lookup.
         *
         * @param list<array> $rows Native VM import rows.
         * @param list<string> $errors Incomplete or ambiguous provider scopes.
         */
        public static function setContext(array $rows, array $errors, string $source, int $org, int $provider): void
        {
            parent::setSnapshot($errors === [] ? $rows : [], $source);
            self::$inventoryErrors = $errors;
            self::$organizationId = $org;
            self::$providerId = $provider;
        }

        /** Locate the managed attribute and reconciliation policies. */
        public function GetSynchroDataSourceDefinitionFile(): string
        {
            return dirname(__DIR__) . '/VmCollector.json';
        }

        /** A server's stable key includes its provider VDC identity. */
        protected function replicaKey(array $row): ?string
        {
            return self::isVdcId($row['virtualhost_id']) && self::isVdcId($row['provider_resource_id'])
                ? $row['virtualhost_id'] . '/' . $row['provider_resource_id'] : null;
        }

        /** SQL NULL in staging tells iTop to leave an unreported metric alone. */
        public function AttributeIsNullified($sAttCode): bool
        {
            return in_array($sAttCode, ['cpu', 'ram'], true) || parent::AttributeIsNullified($sAttCode);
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
        }

        /** Map the provider VDC UUID to the native virtualhost_id for each data row. */
        protected function ProcessLineBeforeSynchro(&$aLineData, $iLineIndex): void
        {
            if (!$this->clouds->Lookup($aLineData, ['virtualhost_id'], 'virtualhost_id', $iLineIndex)) {
                throw new RuntimeException('Cannot resolve the VM parent Cloud in the configured provider and organization.');
            }
        }

        /** A confirmed empty VM inventory must also apply the native disappearance policy. */
        protected function hasRowsToSynchronize(array $rows): bool
        {
            return true;
        }

        /** A source-wide execution can process pending replicas. Only execute with complete input. */
        public function Synchronize($iMaxChunkSize = 0): bool
        {
            if (self::$inventoryErrors !== []) {
                throw new RuntimeException(implode("\n", self::$inventoryErrors));
            }
            return parent::Synchronize($iMaxChunkSize);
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
