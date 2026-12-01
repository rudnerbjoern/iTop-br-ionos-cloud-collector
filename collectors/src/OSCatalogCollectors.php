<?php

declare(strict_types=1);

namespace BR\IonosCloud\Collector {
    require_once __DIR__ . '/InventorySyncCollector.php';

    /** Publish the distinct OS classifications observed in the VM snapshot. */
    abstract class OSCatalogCollector extends InventorySyncCollector
    {
        /** Base 1.5.1 locates the source through its packaged JSON filename. */
        public function GetSynchroDataSourceDefinitionFile(): string
        {
            return dirname(__DIR__) . '/json/' . static::DEFINITION . '.json';
        }

        /** Supply native catalog rows with the same replica keys as the vSphere reference. */
        public static function setContext(array $rows, string $sourceName): void
        {
            parent::setSnapshot($rows, $sourceName);
        }
    }
}

namespace {
    use BR\IonosCloud\Collector\OSCatalogCollector;

    /** Collect native OSFamily objects by their unique family name. */
    final class BRIonosOSFamilyCollector extends OSCatalogCollector
    {
        protected const DEFINITION = 'OSFamilyCollector';

        /** The OS family name is both the replica key and the reconciliation attribute. */
        protected function replicaKey(array $row): ?string
        {
            return $row['name'];
        }
    }

    /** Collect native OSVersion objects by parent OS family and version name. */
    final class BRIonosOSVersionCollector extends OSCatalogCollector
    {
        protected const DEFINITION = 'OSVersionCollector';

        /** Use the vSphere family and version composite primary key. */
        protected function replicaKey(array $row): ?string
        {
            return $row['osfamily_id'] . '_' . $row['name'];
        }
    }
}
