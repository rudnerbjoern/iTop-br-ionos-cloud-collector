<?php

/**
 * Publish the distinct OS classifications observed in the VM snapshot.
 *
 * @copyright   Copyright (C) 2026 Björn Rudner
 * @license     https://www.gnu.org/licenses/gpl-3.0.en.html
 */

declare(strict_types=1);

namespace BR\IonosCloud\Collector {
    require_once __DIR__.'/InventorySyncCollector.php';

    /**
     * Publish the distinct OS classifications observed in the VM snapshot.
     *
     * Responsibilities:
     *  - Bind distinct OS classifications to their packaged native source definitions.
     *
     * Notes:
     *  - Catalog rows use the replica keys expected by the vSphere reference.
     *
     * @since 0.3.0
     */
    abstract class OSCatalogCollector extends InventorySyncCollector
    {
        protected const DEFINITION = '';

        /**
         * Base 1.5.1 locates the source through its packaged JSON filename.
         *
         * @return string Path to the packaged native source definition.
         */
        public function GetSynchroDataSourceDefinitionFile(): string
        {
            return dirname(__DIR__).'/json/'.static::DEFINITION.'.json';
        }

        /**
         * Supply native catalog rows with the same replica keys as the vSphere reference.
         *
         * @param list<array<string,mixed>> $aRows Validated synchronization rows for this source.
         * @param string $sSourceName Scoped native synchronization source name.
         * @return void
         * @throws \RuntimeException If a source name or inventory snapshot is invalid.
         */
        public static function SetContext(array $aRows, string $sSourceName): void
        {
            parent::SetSnapshot($aRows, $sSourceName);
        }
    }
}

namespace {
    use BR\IonosCloud\Collector\OSCatalogCollector;

    /**
     * Collect native OSFamily objects by their unique family name.
     *
     * Responsibilities:
     *  - Stage each distinct OS family name observed through VM boot images.
     *
     * Notes:
     *  - The family name identifies the replica and reconciles the iTop object.
     *
     * @since 0.3.0
     */
    final class BRIonosOSFamilyCollector extends OSCatalogCollector
    {
        protected const DEFINITION = 'OSFamilyCollector';

        /**
         * The OS family name is both the replica key and the reconciliation attribute.
         *
         * @param array<string,mixed> $aRow Source column values indexed by attribute code.
         * @return string|null Native OS family name.
         */
        protected function ReplicaKey(array $aRow): ?string
        {
            return $aRow['name'];
        }
    }

    /**
     * Collect native OSVersion objects by parent OS family and version name.
     *
     * Responsibilities:
     *  - Stage each observed version under its OS family.
     *
     * Notes:
     *  - Family and version together distinguish otherwise identical version names.
     *
     * @since 0.3.0
     */
    final class BRIonosOSVersionCollector extends OSCatalogCollector
    {
        protected const DEFINITION = 'OSVersionCollector';

        /**
         * Use the vSphere family and version composite primary key.
         *
         * @param array<string,mixed> $aRow Source column values indexed by attribute code.
         * @return string Native family reference and version name joined with an underscore.
         */
        protected function ReplicaKey(array $aRow): string
        {
            return $aRow['osfamily_id'].'_'.$aRow['name'];
        }
    }
}
