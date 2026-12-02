<?php

declare(strict_types=1);

namespace {
    use BR\IonosCloud\Collector\CloudChildCollector;
    use BR\IonosCloud\Collector\InventorySyncCollector;
    use BR\IonosCloud\Collector\VmInventory;

    require_once __DIR__ . '/CloudChildCollector.php';
    require_once __DIR__ . '/VolumeInventory.php';

    /** Synchronize active IONOS volumes and apply native expiry to the complete VDC inventory. */
    final class BRIonosBlockVolumeCollector extends CloudChildCollector
    {
        protected const COMPLETE_FULL_LOAD = true;

        /** Identify an individual disk independently of its attachment. */
        protected function replicaKey(array $row): ?string
        {
            return self::isVdcId($row['cloud_id']) ? VmInventory::uuid($row['provider_resource_id']) : null;
        }

        /** An unreported numeric size stays unknown on creation and preserves a previously observed capacity. */
        public function AttributeIsNullified($sAttCode): bool
        {
            return $sAttCode === 'capacity_gb' || parent::AttributeIsNullified($sAttCode);
        }

        /** Locate the neutral CloudBlockVolume source definition. */
        public function GetSynchroDataSourceDefinitionFile(): string
        {
            return dirname(__DIR__) . '/json/BlockVolumeCollector.json';
        }
    }

    /** Submit provider UUIDs for native iTop reconciliation of the two attachment endpoints. */
    final class BRIonosVolumeAttachmentCollector extends InventorySyncCollector
    {
        protected const COMPLETE_FULL_LOAD = true;

        /** Bind the fully validated attachment rows or the failed coverage check. */
        public static function setContext(array $rows, string $name, ?string $error): void
        {
            parent::setSnapshot($rows, $name, $error);
        }

        /** Both endpoint UUIDs identify an attachment replica. */
        protected function replicaKey(array $row): ?string
        {
            $volume = VmInventory::uuid($row['volume_id']);
            $server = VmInventory::uuid($row['virtualmachine_id']);
            return $volume === null || $server === null ? null : "$volume/$server";
        }

        /** Locate the native relationship source definition. */
        public function GetSynchroDataSourceDefinitionFile(): string
        {
            return dirname(__DIR__) . '/json/VolumeAttachmentCollector.json';
        }
    }
}
