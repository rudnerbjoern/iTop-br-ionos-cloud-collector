<?php

/** Import the LANs belonging to each IONOS virtual datacenter. */

declare(strict_types=1);

namespace BR\IonosCloud\Collector {
    require_once __DIR__ . '/CloudChildCollector.php';

    /** Reconcile each LAN on its parent Cloud and VDC-local LAN ID. */
    abstract class LanCollectorBase extends CloudChildCollector
    {
        /** Use the VDC UUID and local LAN ID together for the replica identity. */
        protected function replicaKey(array $row): ?string
        {
            $cloud = $row['cloud_id'];
            $lan = $row['provider_resource_id'];
            if (!self::isVdcId($cloud) || !is_string($lan) || $lan === '') {
                return null;
            }
            return $cloud . '/' . $lan;
        }

        /** Preserve uncertain LAN memberships with the native Base null marker. */
        public function AttributeIsNullified($sAttCode): bool
        {
            return $sAttCode === 'cross_connect_id' || parent::AttributeIsNullified($sAttCode);
        }

        /** A sequence without a PCC source leaves LAN membership outside its managed attributes. */
        public function GetSynchroDataSourceDefinition($aPlaceHolders = []): string
        {
            $json = parent::GetSynchroDataSourceDefinition($aPlaceHolders);
            if (IonosCollectionPlan::GetPlan()->hasCrossConnects) {
                return $json;
            }
            $definition = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
            $definition['attribute_list'] = array_values(array_filter($definition['attribute_list'],
                static fn (array $attr): bool => $attr['attcode'] !== 'cross_connect_id'));
            return json_encode($definition, JSON_THROW_ON_ERROR);
        }

        /** Locate the source template independently of the PHP namespace. */
        public function GetSynchroDataSourceDefinitionFile(): string
        {
            return dirname(__DIR__) . '/json/LanCollector.json';
        }
    }
}

namespace {
    /** Base 1.5.1 uses get_class() literally for native CSV file names and glob patterns. */
    final class BRIonosLanCollector extends \BR\IonosCloud\Collector\LanCollectorBase
    {
    }

    class_alias(BRIonosLanCollector::class, 'BR\IonosCloud\Collector\LanCollector');
}
