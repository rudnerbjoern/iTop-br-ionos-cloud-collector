<?php

/**
 * Bind the NFS snapshots to the address model installed in iTop.
 *
 * @copyright   Copyright (C) 2026 Björn Rudner
 * @license     https://www.gnu.org/licenses/gpl-3.0.en.html
 */

declare(strict_types=1);

namespace BR\IonosCloud\Collector {
    require_once __DIR__.'/CloudChildCollector.php';
    require_once __DIR__.'/ParentScopedCollector.php';
    require_once __DIR__.'/NetworkIpSources.php';
    require_once __DIR__.'/NicSync.php';
    require_once __DIR__.'/VmInventory.php';

    /**
     * Source configuration for managed file storage clusters and shares.
     *
     * Responsibilities:
     *  - Bind verified cluster and share lists and select the appropriate service address field.
     *
     * Notes:
     *  - Bridge placement checks the address family and organization before passing the endpoint.
     *
     * @since 0.3.0
     */
    final class NfsSources
    {
        /**
         * Bind the cluster and per-cluster share sources using the installed service address model.
         *
         * @param list<array<string,mixed>> $aClusters Validated NFS cluster observations.
         * @param array<string,list<array<array-key, mixed>>> $aSharesByCluster Complete share lists for observed
         * clusters only.
         * @param string $sScope Organization and provider scope appended to native source names.
         * @param int $iOrg Native organization ID of the customer that owns the cloud resources.
         * @param int $iProvider Native organization ID of the IONOS provider.
         * @param bool $bBridge Whether the installed storage bridge uses a TeemIP service address.
         * @param bool $bIpv6 Whether the target can synchronize IPv6 address objects.
         * @param int $iIpOrg Native organization ID that owns the TeemIP addresses.
         * @param bool $bIpv4 Whether the target can synchronize IPv4 address objects.
         * @return void
         * @throws \RuntimeException If a source name or inventory snapshot is invalid.
         */
        public static function SetContext(
            array $aClusters,
            array $aSharesByCluster,
            string $sScope,
            int $iOrg,
            int $iProvider,
            bool $bBridge,
            bool $bIpv6,
            int $iIpOrg,
            bool $bIpv4 = true
        ): void {
            foreach ($aClusters as &$row) {
                unset($row['base']);
                $row['org_id'] = $iOrg;
                if ($bBridge) {
                    $host = $row['address'];
                    if ($host !== null && ($iOrg !== $iIpOrg || !(str_contains($host, ':') ? $bIpv6 : $bIpv4))) {
                        Diagnostics::Warning(
                            "NFS cluster {$row['primary_key']}: its service address cannot be assigned"
                                ." in this IPAM configuration."
                        );
                        $host = null;
                    }
                    $row['ipaddress_id'] = $host;
                    unset($row['address']);
                }
            }
            unset($row);
            \BRIonosNfsClusterCollector::UseBridge($bBridge);
            \BRIonosNfsClusterCollector::SetContext(
                $aClusters,
                "IONOS NFS clusters - $sScope",
                /**
                 * Resolve a storage cluster's parent VDC in the configured customer and provider.
                 *
                 * @param string $uuid Provider VDC UUID.
                 * @return int Native Cloud ID.
                 * @throws \RuntimeException If the UUID is invalid or the lookup has no unique result.
                 */
                static fn(string $uuid): int => NetworkLookup::Cloud($iOrg, $iProvider, $uuid)
            );
            \BRIonosNfsShareCollector::SetClusters($aSharesByCluster, $sScope);
        }
    }
}

namespace {
    use BR\IonosCloud\Collector\Diagnostics;
    use BR\IonosCloud\Collector\CloudChildCollector;
    use BR\IonosCloud\Collector\ParentScopedCollector;
    use BR\IonosCloud\Collector\NetworkIpSources;
    use BR\IonosCloud\Collector\NetworkLookup;
    use BR\IonosCloud\Collector\NicSync;
    use BR\IonosCloud\Collector\TeemIpHostQueries;
    use BR\IonosCloud\Collector\VmInventory;

    /**
     * Import the cluster using its UUID and the LAN scoped to its owning virtual datacenter.
     *
     * Responsibilities:
     *  - Stage file storage clusters and resolve each LAN in the cluster's VDC.
     *
     * Notes:
     *  - An unreported capacity stays unknown. The cluster UUID identifies the replica.
     *
     * @since 0.3.0
     */
    final class BRIonosNfsClusterCollector extends CloudChildCollector
    {
        protected const COMPLETE_FULL_LOAD = true;
        private static bool $bBridge = false;
        /** @var array<string,int> */
        private array $aColumns = [];
        /** @var array<array-key, mixed> */
        private array $aLans = [];

        /**
         * Select the optional storage bridge independently of other IPAM integrations.
         *
         * @param bool $bBridge Whether the installed storage bridge uses a TeemIP service address.
         * @return void
         */
        public static function UseBridge(bool $bBridge): void
        {
            self::$bBridge = $bBridge;
        }

        /**
         * The provider cluster UUID identifies the native replica.
         *
         * @param array<string,mixed> $aRow Source column values indexed by attribute code.
         * @return string|null Canonical cluster UUID, or null when either the cluster or its VDC has an invalid ID.
         */
        protected function ReplicaKey(array $aRow): ?string
        {
            return self::IsVdcId($aRow['cloud_id']) ? VmInventory::Uuid($aRow['provider_resource_id']) : null;
        }

        /**
         * Use Base's null marker for omitted capacity, version or service address.
         *
         * @param string $sAttCode Native synchronization attribute code to inspect.
         * @return bool Whether Base should emit its null marker for this attribute.
         */
        public function AttributeIsNullified($sAttCode): bool
        {
            return in_array($sAttCode, ['capacity_gib', 'nfs_min_version', 'address', 'ipaddress_id'], true)
                || parent::AttributeIsNullified($sAttCode);
        }

        /**
         * Resolve required parents before upload. iTop reconciles a verified service address by friendly name.
         *
         * @param array<int,mixed> $aLineData Ordered Base CSV header or data cells, updated in place.
         * @param int $iLineIndex CSV row index. Zero identifies the header.
         * @return void
         * @throws \RuntimeException If the required Cloud or LAN cannot be resolved.
         */
        protected function ProcessLineBeforeSynchro(&$aLineData, $iLineIndex): void
        {
            if ($iLineIndex === 0) {
                parent::ProcessLineBeforeSynchro($aLineData, $iLineIndex);
                $this->aColumns = array_flip($aLineData);
                return;
            }
            $columns = $this->aColumns;
            $vdc = $aLineData[$columns['cloud_id']];
            parent::ProcessLineBeforeSynchro($aLineData, $iLineIndex);
            $cloud = $aLineData[$columns['cloud_id']];
            $org = (int) $aLineData[$columns['org_id']];
            $lan = $aLineData[$columns['cloud_lan_id']];
            if (!preg_match('/^[1-9][0-9]*$/D', $lan)) {
                throw new RuntimeException('Invalid LAN identifier in the NFS cluster inventory.');
            }
            $aLineData[$columns['cloud_lan_id']] = $this->aLans["$cloud/$lan"] ??= NetworkLookup::Id(
                "SELECT CloudLan WHERE cloud_id = $cloud AND org_id = $org AND provider_resource_id = '$lan'"
            );
            if (!self::$bBridge || $aLineData[$columns['ipaddress_id']] === NULL_VALUE) {
                return;
            }
            $host = NicSync::HostText($aLineData[$columns['ipaddress_id']]);
            try {
                NetworkIpSources::AssertServiceHostScope($vdc, $host);
                [$query] = TeemIpHostQueries::ForHost($org, $cloud, $host, true);
                if (
                    NetworkLookup::Value("$query AND a.friendlyname = '$host'", 'org_id') !== $org
                    || NetworkLookup::Value("SELECT IPAddress WHERE friendlyname = '$host'", 'org_id') !== $org
                ) {
                    throw new RuntimeException('No unique service address.');
                }
                $aLineData[$columns['ipaddress_id']] = $host;
            } catch (Exception) {
                Diagnostics::Warning(
                    "NFS cluster {$aLineData[$columns['primary_key']]}: cannot uniquely resolve service address $host."
                );
                $aLineData[$columns['ipaddress_id']] = NULL_VALUE;
            }
        }

        /**
         * Return the source definition for the installed endpoint representation.
         *
         * @return string Path to the packaged native source definition.
         */
        public function GetSynchroDataSourceDefinitionFile(): string
        {
            return dirname(__DIR__).'/json/NfsClusterCollector'.(self::$bBridge ? 'TeemIp' : '').'.json';
        }
    }

    /**
     * Dispatch a separate native share source for each observed cluster with a complete share list.
     *
     * Responsibilities:
     *  - Run a native share source for each cluster with verified share coverage.
     *
     * Notes:
     *  - A confirmed empty list can expire shares for that cluster independently of other clusters.
     *
     * @since 0.3.0
     */
    final class BRIonosNfsShareCollector extends ParentScopedCollector
    {
        protected const SOURCE_LABEL = 'IONOS NFS shares';
        protected const DATA_DIRECTORY = 'nfs-shares';

        /**
         * Bind the verified lists. A present cluster with no shares is an authoritative empty snapshot.
         *
         * @param array<string,list<array<array-key, mixed>>> $aGroups Verified share rows grouped by provider cluster
         *     UUID.
         * @param string $sScope Organization and provider scope appended to native source names.
         * @return void
         */
        public static function SetClusters(array $aGroups, string $sScope): void
        {
            parent::BindParents($aGroups, $sScope);
        }

        /**
         * Require every share to name the UUID of this particular parent source.
         *
         * @param array<string,mixed> $aRow Source column values indexed by attribute code.
         * @return string|null Canonical share UUID, or null when the UUID is invalid or the share belongs to another
         *     cluster.
         */
        protected function ReplicaKey(array $aRow): ?string
        {
            return $aRow['nas_id'] === $this->sParentId ? VmInventory::Uuid($aRow['provider_resource_id']) : null;
        }

        /**
         * Keep an unknown quota distinct from an explicitly disabled quota of zero.
         *
         * @param string $sAttCode Native synchronization attribute code to inspect.
         * @return bool Whether Base should emit its null marker for this attribute.
         */
        public function AttributeIsNullified($sAttCode): bool
        {
            return in_array($sAttCode, ['quota_mib', 'export_path'], true) || parent::AttributeIsNullified($sAttCode);
        }

        /**
         * Each native NASFileSystem source uses the same definition with its own immutable name.
         *
         * @return string Path to the packaged native source definition.
         */
        public function GetSynchroDataSourceDefinitionFile(): string
        {
            return dirname(__DIR__).'/json/NfsShareCollector.json';
        }
    }
}
