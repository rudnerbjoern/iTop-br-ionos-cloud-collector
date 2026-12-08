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
    use BR\IonosCloud\Collector\VmInventory;

    require_once __DIR__ . '/CloudChildCollector.php';
    require_once __DIR__ . '/VolumeInventory.php';

    /**
     * Native lifecycle source for block volume CIs.
     *
     * Responsibilities:
     *  - Stage block volume CIs and apply native expiry to a complete inventory.
     *
     * Notes:
     *  - Disk identity is independent of its attachment. Missing capacity stays unknown.
     */
    final class BRIonosBlockVolumeCollector extends CloudChildCollector
    {
        protected const COMPLETE_FULL_LOAD = true;

        /**
         * Identify an individual disk independently of its attachment.
         *
         * @param array $row Volume row containing its owning VDC UUID and disk UUID.
         * @return string|null Normalized disk UUID, or null for an invalid parent or disk identity.
         */
        protected function replicaKey(array $row): ?string
        {
            return self::isVdcId($row['cloud_id']) ? VmInventory::uuid($row['provider_resource_id']) : null;
        }

        /**
         * An unreported numeric size stays unknown on creation and preserves a previously observed capacity.
         *
         * @param string $sAttCode Native block volume attribute code being staged.
         * @return bool True for the capacity_gb field or any attribute nullified by the Base.
         */
        public function AttributeIsNullified($sAttCode): bool
        {
            return $sAttCode === 'capacity_gb' || parent::AttributeIsNullified($sAttCode);
        }

        /**
         * Locate the neutral CloudBlockVolume source definition.
         *
         * @return string Absolute path to the block volume source definition.
         */
        public function GetSynchroDataSourceDefinitionFile(): string
        {
            return dirname(__DIR__) . '/json/BlockVolumeCollector.json';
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
     */
    final class BRIonosVolumeAttachmentCollector extends InventorySyncCollector
    {
        protected const COMPLETE_FULL_LOAD = true;

        /**
         * Bind the fully validated attachment rows or the failed coverage check.
         *
         * @param list<array> $rows Validated volume and VM endpoint pairs.
         * @param string $name Full native attachment source name.
         * @param string|null $error Reason to withhold the snapshot, or null for verified coverage.
         * @return void
         * @throws \RuntimeException If the supplied snapshot rows or source name are invalid.
         */
        public static function setContext(array $rows, string $name, ?string $error): void
        {
            parent::setSnapshot($rows, $name, $error);
        }

        /**
         * Both endpoint UUIDs identify an attachment replica.
         *
         * @param array $row Attachment row with the volume and virtual machine provider IDs.
         * @return string|null Normalized volume and server UUID pair, or null if either endpoint is invalid.
         */
        protected function replicaKey(array $row): ?string
        {
            $volume = VmInventory::uuid($row['volume_id']);
            $server = VmInventory::uuid($row['virtualmachine_id']);
            return $volume === null || $server === null ? null : "$volume/$server";
        }

        /**
         * Locate the native relationship source definition.
         *
         * @return string Absolute path to the volume attachment source definition.
         */
        public function GetSynchroDataSourceDefinitionFile(): string
        {
            return dirname(__DIR__) . '/json/VolumeAttachmentCollector.json';
        }
    }
}
