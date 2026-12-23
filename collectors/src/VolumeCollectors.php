<?php

/**
 * Synchronize IONOS block volumes and their virtual machine attachments.
 *
 * @copyright   Copyright (C) 2026 Björn Rudner
 * @license     https://www.gnu.org/licenses/gpl-3.0.en.html
 */

declare(strict_types=1);

namespace {
    use BR\IonosCloud\Collector\CloudChildCollector;
    use BR\IonosCloud\Collector\InventorySyncCollector;
    use BR\IonosCloud\Collector\SourceFailures;
    use BR\IonosCloud\Collector\VmInventory;

    require_once __DIR__.'/CloudChildCollector.php';
    require_once __DIR__.'/VolumeInventory.php';

    /**
     * Synchronize contract-level backup units independently of virtual datacenters.
     *
     * Responsibilities:
     *  - Stage provider-owned unit attributes and apply the native full-load lifecycle.
     *
     * Notes:
     *  - Unit identity survives renames, disuse and later reappearance.
     *
     * @since 0.3.0
     */
    final class BRIonosBackupUnitCollector extends InventorySyncCollector
    {
        protected const COMPLETE_FULL_LOAD = true;

        /**
         * Bind the contract inventory or an empty configuration-only context.
         *
         * @param list<array<array-key, mixed>> $aRows Verified unit rows from the shared compute snapshot.
         * @param string $sSourceName Scoped native synchronization source name.
         * @return void
         * @throws \RuntimeException If a source name or inventory snapshot is invalid.
         */
        public static function SetContext(array $aRows, string $sSourceName): void
        {
            parent::SetSnapshot($aRows, $sSourceName);
        }

        /**
         * Identify each backup unit independently of its email address and volume assignments.
         *
         * @param array<array-key, mixed> $aRow Native source row containing its IONOS UUID.
         * @return string|null Canonical UUID, or null for an invalid identity.
         */
        protected function ReplicaKey(array $aRow): ?string
        {
            return VmInventory::Uuid($aRow['provider_resource_id']);
        }

        /**
         * Preserve the registered address when the API omits it.
         *
         * @param string $sAttCode Native source attribute.
         * @return bool Whether a missing value must be staged as SQL NULL.
         */
        public function AttributeIsNullified($sAttCode): bool
        {
            return $sAttCode === 'email' || parent::AttributeIsNullified($sAttCode);
        }

        /**
         * Locate the backup unit source shared by both installation profiles.
         *
         * @return string Absolute path to the native source definition.
         */
        public function GetSynchroDataSourceDefinitionFile(): string
        {
            return dirname(__DIR__).'/json/BackupUnitCollector.json';
        }
    }

    /**
     * Native lifecycle source for block volume CIs.
     *
     * Responsibilities:
     *  - Stage block volume CIs and apply native expiry to a complete inventory.
     *
     * Notes:
     *  - Disk identity is independent of its attachment. Missing capacity stays unknown.
     *
     * @since 0.3.0
     */
    final class BRIonosBlockVolumeCollector extends CloudChildCollector
    {
        protected const COMPLETE_FULL_LOAD = true;

        /** @var int Column holding the optional backup unit reference in this CSV chunk. */
        private int $iUnitColumn;

        /**
         * Identify an individual disk independently of its attachment.
         *
         * @param array<array-key, mixed> $aRow Volume row containing its owning VDC UUID and disk UUID.
         * @return string|null Normalized disk UUID, or null for an invalid parent or disk identity.
         */
        protected function ReplicaKey(array $aRow): ?string
        {
            return self::IsVdcId($aRow['cloud_id']) ? VmInventory::Uuid($aRow['provider_resource_id']) : null;
        }

        /**
         * Preserve measurements and provisioning assignments for which the provider supplies no evidence.
         *
         * @param string $sAttCode Native block volume attribute code being staged.
         * @return bool Whether a missing value must be staged as SQL NULL.
         */
        public function AttributeIsNullified($sAttCode): bool
        {
            return in_array(
                $sAttCode,
                ['capacity_gb', 'backup_unit_id'],
                true
            ) || parent::AttributeIsNullified($sAttCode);
        }

        /**
         * Withhold provisioning references if the preceding unit source failed on the target.
         *
         * @param array<array-key, mixed> $aLineData Raw CSV cells passed by the native Base.
         * @param int $iLineIndex Zero for the header of each chunk.
         * @return void
         * @throws \RuntimeException If the parent Cloud or the expected CSV columns cannot be resolved.
         */
        protected function ProcessLineBeforeSynchro(&$aLineData, $iLineIndex): void
        {
            parent::ProcessLineBeforeSynchro($aLineData, $iLineIndex);
            if ($iLineIndex === 0) {
                $column = array_search('backup_unit_id', $aLineData, true);
                if (!is_int($column)) {
                    throw new \RuntimeException('The volume import is missing its backup unit column.');
                }
                $this->iUnitColumn = $column;
            } elseif (SourceFailures::IsBlocked(BRIonosBackupUnitCollector::class)) {
                $aLineData[$this->iUnitColumn] = NULL_VALUE;
            }
        }

        /**
         * Locate the neutral CloudBlockVolume source definition.
         *
         * @return string Absolute path to the block volume source definition.
         */
        public function GetSynchroDataSourceDefinitionFile(): string
        {
            return dirname(__DIR__).'/json/BlockVolumeCollector.json';
        }
    }

    /**
     * Native relationship source for VM block volume attachments.
     *
     * Responsibilities:
     *  - Stage the volume and server UUIDs as external keys for native iTop reconciliation.
     *
     * Notes:
     *  - Both UUIDs identify the attachment replica, so moving a disk changes the link identity.
     *
     * @since 0.3.0
     */
    final class BRIonosVolumeAttachmentCollector extends InventorySyncCollector
    {
        protected const COMPLETE_FULL_LOAD = true;

        /**
         * Bind the fully validated attachment rows or the failed coverage check.
         *
         * @param list<array<array-key, mixed>> $aRows Validated volume and VM endpoint pairs.
         * @param string $sName Full native attachment source name.
         * @param string|null $error Reason to withhold the snapshot, or null for verified coverage.
         * @return void
         * @throws \RuntimeException If the supplied snapshot rows or source name are invalid.
         */
        public static function SetContext(array $aRows, string $sName, ?string $error): void
        {
            parent::SetSnapshot($aRows, $sName, $error);
        }

        /**
         * Both endpoint UUIDs identify an attachment replica.
         *
         * @param array<array-key, mixed> $aRow Attachment row with the volume and virtual machine provider IDs.
         * @return string|null Normalized volume and server UUID pair, or null if either endpoint is invalid.
         */
        protected function ReplicaKey(array $aRow): ?string
        {
            $volume = VmInventory::Uuid($aRow['volume_id']);
            $server = VmInventory::Uuid($aRow['virtualmachine_id']);
            return $volume === null || $server === null ? null : "$volume/$server";
        }

        /**
         * Locate the native relationship source definition.
         *
         * @return string Absolute path to the volume attachment source definition.
         */
        public function GetSynchroDataSourceDefinitionFile(): string
        {
            return dirname(__DIR__).'/json/VolumeAttachmentCollector.json';
        }
    }
}
