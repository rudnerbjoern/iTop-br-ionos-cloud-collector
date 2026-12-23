<?php

/**
 * Synchronize IONOS virtual datacenters with iTop Cloud objects.
 *
 * @copyright   Copyright (C) 2026 Björn Rudner
 * @license     https://www.gnu.org/licenses/gpl-3.0.en.html
 */

declare(strict_types=1);

namespace BR\IonosCloud\Collector {
    require_once __DIR__.'/InventorySyncCollector.php';

    /**
     * Supply a VDC snapshot with the attributes installed on the target.
     *
     * Responsibilities:
     *  - Bind the verified VDC rows and select the native Cloud source definition.
     *
     * Notes:
     *  - The provider VDC UUID identifies the replica across changes to its display name.
     *
     * @since 0.1.0
     */
    abstract class VdcCollectorBase extends InventorySyncCollector
    {
        /**
         * Accept a fully validated VDC snapshot or a configuration-only context.
         *
         * @param list<array<string,string|int|null>> $aRows Resolved rows for the selected VDCs.
         * @param string $sSourceName Full native Cloud synchronization source name.
         * @return void
         * @throws \RuntimeException If the supplied snapshot rows or source name are invalid.
         */
        public static function SetContext(array $aRows, string $sSourceName): void
        {
            parent::SetSnapshot($aRows, $sSourceName);
        }

        /**
         * Use the stable VDC UUID as its replica identity.
         *
         * @param array<array-key, mixed> $aRow Cloud row containing the provider resource ID.
         * @return string|null VDC UUID, or null when the provider identity is invalid.
         */
        protected function ReplicaKey(array $aRow): ?string
        {
            return self::IsVdcId($aRow['provider_resource_id']) ? $aRow['provider_resource_id'] : null;
        }

        /**
         * Locate the source template independently of the PHP namespace.
         *
         * @return string Absolute path to the VDC source definition.
         */
        public function GetSynchroDataSourceDefinitionFile(): string
        {
            return dirname(__DIR__).'/json/VdcCollector.json';
        }
    }
}

namespace {
    /**
     * Combodo Base entry point for virtual datacenters.
     *
     * Responsibilities:
     *  - Expose VDC synchronization under the name configured in the Base launch sequence.
     *
     * Notes:
     *  - Combodo Base uses this global class name for CSV filenames.
     *
     * @since 0.1.0
     */
    final class BRIonosVdcCollector extends \BR\IonosCloud\Collector\VdcCollectorBase
    {
    }

    class_alias(BRIonosVdcCollector::class, 'BR\IonosCloud\Collector\VdcCollector');
}
