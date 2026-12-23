<?php

/**
 * Import the LANs belonging to each IONOS virtual datacenter.
 *
 * @copyright   Copyright (C) 2026 Björn Rudner
 * @license     https://www.gnu.org/licenses/gpl-3.0.en.html
 */

declare(strict_types=1);

namespace BR\IonosCloud\Collector {
    require_once __DIR__.'/CloudChildCollector.php';

    /**
     * Reconcile each LAN on its parent Cloud and VDC-local LAN ID.
     *
     * Responsibilities:
     *  - Stage LAN rows and select the applicable private cross-connect attributes.
     *
     * Notes:
     *  - The owning VDC UUID disambiguates LAN numbers reused in other VDCs.
     *
     * @since 0.1.0
     */
    abstract class LanCollectorBase extends CloudChildCollector
    {
        /**
         * Use the VDC UUID and local LAN ID together for the replica identity.
         *
         * @param array<array-key, mixed> $aRow Cloud LAN row with its VDC UUID and local LAN number.
         * @return string|null VDC UUID and local LAN number, or null for invalid identity.
         */
        protected function ReplicaKey(array $aRow): ?string
        {
            $cloud = $aRow['cloud_id'];
            $lan = $aRow['provider_resource_id'];
            if (!self::IsVdcId($cloud) || !is_string($lan) || $lan === '') {
                return null;
            }
            return $cloud.'/'.$lan;
        }

        /**
         * Preserve uncertain LAN memberships with the native Base null marker.
         *
         * @param string $sAttCode Native attribute code being written to staging.
         * @return bool True for cross-connect membership and attributes handled by the parent.
         */
        public function AttributeIsNullified($sAttCode): bool
        {
            return $sAttCode === 'cross_connect_id' || parent::AttributeIsNullified($sAttCode);
        }

        /**
         * A sequence without a PCC source leaves LAN membership outside its managed attributes.
         *
         * @param array<array-key, mixed> $aPlaceHolders Configured replacements for native source definition
         * placeholders.
         * @return string Source definition JSON for the active LAN synchronization attributes.
         * @throws \JsonException If the native source definition cannot be decoded or encoded.
         * @throws \RuntimeException If the collection plan cannot be loaded.
         */
        public function GetSynchroDataSourceDefinition($aPlaceHolders = []): string
        {
            $json = parent::GetSynchroDataSourceDefinition($aPlaceHolders);
            if (IonosCollectionPlan::GetPlan()->bHasCrossConnects) {
                return $json;
            }
            $definition = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
            $definition['attribute_list'] = array_values(array_filter(
                $definition['attribute_list'],
                /**
                 * Exclude cross-connect membership from the native LAN attributes.
                 *
                 * @param array<array-key, mixed> $attr Attribute entry in the native source definition.
                 * @return bool True for an attribute that remains managed when PCC synchronization is disabled.
                 */
                static fn (array $attr): bool => $attr['attcode'] !== 'cross_connect_id'
            ));
            return json_encode($definition, JSON_THROW_ON_ERROR);
        }

        /**
         * Locate the source template independently of the PHP namespace.
         *
         * @return string Path to the LAN source definition.
         */
        public function GetSynchroDataSourceDefinitionFile(): string
        {
            return dirname(__DIR__).'/json/LanCollector.json';
        }
    }
}

namespace {
    /**
     * Combodo Base entry point for Cloud LANs.
     *
     * Responsibilities:
     *  - Expose the LAN synchronization implementation under the configured launch name.
     *
     * Notes:
     *  - Combodo Base uses this global class name when naming CSV files.
     *
     * @since 0.1.0
     */
    final class BRIonosLanCollector extends \BR\IonosCloud\Collector\LanCollectorBase
    {
    }

    class_alias(BRIonosLanCollector::class, 'BR\IonosCloud\Collector\LanCollector');
}
