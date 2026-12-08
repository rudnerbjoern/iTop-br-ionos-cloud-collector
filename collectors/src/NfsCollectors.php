<?php

/**
 * Bind the NFS snapshots to the address model installed in iTop.
 *
 * @copyright   Copyright (C) 2026 Björn Rudner
 * @license     https://www.gnu.org/licenses/gpl-3.0.en.html
 */

declare(strict_types=1);

namespace BR\IonosCloud\Collector {
    use Closure;
    use Utils;

    require_once __DIR__ . '/CloudChildCollector.php';
    require_once __DIR__ . '/NetworkIpSources.php';
    require_once __DIR__ . '/NicSync.php';
    require_once __DIR__ . '/VmInventory.php';

    /**
     * Source configuration for managed file storage clusters and shares.
     *
     * Responsibilities:
     *  - Bind verified cluster and share lists and select the appropriate service address field.
     *
     * Notes:
     *  - Bridge placement checks the address family and organization before passing the endpoint.
     */
    final class NfsSources
    {
        /**
         * Bind the cluster and per-cluster share sources using the installed service address model.
         *
         * @param array $clusters Validated NFS cluster observations.
         * @param array<string,list<array>> $sharesByCluster Complete share lists for observed clusters only.
         * @param string $scope Organization and provider scope appended to native source names.
         * @param int $org Native organization ID of the customer that owns the cloud resources.
         * @param int $provider Native organization ID of the IONOS provider.
         * @param bool $bridge Whether the installed storage bridge uses a TeemIP service address.
         * @param bool $ipv6 Whether the target can synchronize IPv6 address objects.
         * @param int $ipOrg Native organization ID that owns the TeemIP addresses.
         * @param bool $ipv4 Whether the target can synchronize IPv4 address objects.
         * @return void
         */
        public static function setContext(array $clusters, array $sharesByCluster, string $scope, int $org, int $provider,
            bool $bridge, bool $ipv6, int $ipOrg, bool $ipv4 = true): void
        {
            foreach ($clusters as &$row) {
                unset($row['base']);
                $row['org_id'] = $org;
                if ($bridge) {
                    $host = $row['address'];
                    if ($host !== null && ($org !== $ipOrg || !(str_contains($host, ':') ? $ipv6 : $ipv4))) {
                        Utils::Log(LOG_WARNING, "NFS cluster {$row['primary_key']}: its service address cannot be assigned in this IPAM configuration.");
                        $host = null;
                    }
                    $row['ipaddress_id'] = $host;
                    unset($row['address']);
                }
            }
            unset($row);
            \BRIonosNfsClusterCollector::useBridge($bridge);
            \BRIonosNfsClusterCollector::setContext($clusters, "IONOS NFS clusters - $scope",
                /**
                 * Resolve a storage cluster's parent VDC in the configured customer and provider.
                 *
                 * @param string $uuid Provider VDC UUID.
                 * @return int Native Cloud ID.
                 * @throws \RuntimeException If the UUID is invalid or the lookup has no unique result.
                 */
                static fn(string $uuid): int => NetworkLookup::cloud($org, $provider, $uuid));
            \BRIonosNfsShareCollector::setClusters($sharesByCluster, $scope);
        }
    }

    /**
     * Per-cluster CSV storage for native share synchronization.
     *
     * Responsibilities:
     *  - Isolate a cluster's share CSV chunks while Combodo Base processes its source.
     *
     * Notes:
     *  - The original data directory is restored after the operation.
     */
    final class NfsShareFiles extends Utils
    {
        /**
         * Scope the synchronous Base operation and always restore the preceding data directory.
         *
         * @param string $uuid Provider resource UUID.
         * @param Closure():bool $operation Native Base operation to run in the cluster's data directory.
         * @return bool Result of the supplied operation.
         * @throws \Throwable If the supplied operation throws. The original Base data directory is restored.
         */
        public static function forCluster(string $uuid, Closure $operation): bool
        {
            $directory = dirname(parent::GetDataFilePath('BRIonosNfsShareCollector'));
            $original = self::$oConfig->Get('data_path', '%APPROOT%/data/');
            self::$oConfig->Set('data_path', "$directory/nfs-shares/$uuid");
            try {
                return $operation();
            } finally {
                self::$oConfig->Set('data_path', $original);
            }
        }
    }
}

namespace {
    use BR\IonosCloud\Collector\CloudChildCollector;
    use BR\IonosCloud\Collector\InventorySyncCollector;
    use BR\IonosCloud\Collector\NetworkIpSources;
    use BR\IonosCloud\Collector\NetworkLookup;
    use BR\IonosCloud\Collector\NfsShareFiles;
    use BR\IonosCloud\Collector\NicSync;
    use BR\IonosCloud\Collector\SourceDefinitions;
    use BR\IonosCloud\Collector\SourceFailures;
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
     */
    final class BRIonosNfsClusterCollector extends CloudChildCollector
    {
        protected const COMPLETE_FULL_LOAD = true;
        private static bool $bridge = false;
        private array $columns = [];
        private array $lans = [];

        /**
         * Select the optional storage bridge independently of other IPAM integrations.
         *
         * @param bool $bridge Whether the installed storage bridge uses a TeemIP service address.
         * @return void
         */
        public static function useBridge(bool $bridge): void
        {
            self::$bridge = $bridge;
        }

        /**
         * The provider cluster UUID identifies the native replica.
         *
         * @param array<string,mixed> $row Source column values indexed by attribute code.
         * @return string|null Canonical cluster UUID, or null when either the cluster or its VDC has an invalid ID.
         */
        protected function replicaKey(array $row): ?string
        {
            return self::isVdcId($row['cloud_id']) ? VmInventory::uuid($row['provider_resource_id']) : null;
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
         * @param list<mixed> $aLineData Ordered Base CSV header or data cells, updated in place.
         * @param int $iLineIndex CSV row index. Zero identifies the header.
         * @return void
         * @throws \RuntimeException If the required Cloud or LAN cannot be resolved.
         */
        protected function ProcessLineBeforeSynchro(&$aLineData, $iLineIndex): void
        {
            if ($iLineIndex === 0) {
                parent::ProcessLineBeforeSynchro($aLineData, $iLineIndex);
                $this->columns = array_flip($aLineData);
                return;
            }
            $columns = $this->columns;
            $vdc = $aLineData[$columns['cloud_id']];
            parent::ProcessLineBeforeSynchro($aLineData, $iLineIndex);
            $cloud = $aLineData[$columns['cloud_id']];
            $org = (int) $aLineData[$columns['org_id']];
            $lan = $aLineData[$columns['cloud_lan_id']];
            if (!preg_match('/^[1-9][0-9]*$/D', $lan)) {
                throw new RuntimeException('Invalid LAN identifier in the NFS cluster inventory.');
            }
            $aLineData[$columns['cloud_lan_id']] = $this->lans["$cloud/$lan"] ??= NetworkLookup::id(
                "SELECT CloudLan WHERE cloud_id = $cloud AND org_id = $org AND provider_resource_id = '$lan'"
            );
            if (!self::$bridge || $aLineData[$columns['ipaddress_id']] === NULL_VALUE) {
                return;
            }
            $host = NicSync::hostText($aLineData[$columns['ipaddress_id']]);
            try {
                NetworkIpSources::assertServiceHostScope($vdc, $host);
                [$query] = TeemIpHostQueries::forHost($org, $cloud, $host, true);
                if (NetworkLookup::value("$query AND a.friendlyname = '$host'", 'org_id') !== $org
                    || NetworkLookup::value("SELECT IPAddress WHERE friendlyname = '$host'", 'org_id') !== $org) {
                    throw new RuntimeException('No unique service address.');
                }
                $aLineData[$columns['ipaddress_id']] = $host;
            } catch (Exception) {
                Utils::Log(LOG_WARNING, "NFS cluster {$aLineData[$columns['primary_key']]}: cannot uniquely resolve service address $host.");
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
            return dirname(__DIR__) . '/json/NfsClusterCollector' . (self::$bridge ? 'TeemIp' : '') . '.json';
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
     */
    final class BRIonosNfsShareCollector extends InventorySyncCollector
    {
        protected const COMPLETE_FULL_LOAD = true;
        private static array $groups = [];
        private static string $scope;
        /** @var array<string,self> Independent Base source IDs, import files and collection state. */
        private array $workers = [];
        private string $cluster;

        /**
         * Bind the verified lists. A present cluster with no shares is an authoritative empty snapshot.
         *
         * @param array<string,list<array>> $groups Verified share rows grouped by provider cluster UUID.
         * @param string $scope Organization and provider scope appended to native source names.
         * @return void
         */
        public static function setClusters(array $groups, string $scope): void
        {
            self::$groups = $groups;
            self::$scope = $scope;
        }

        /**
         * Require every share to name the UUID of this particular parent source.
         *
         * @param array<string,mixed> $row Source column values indexed by attribute code.
         * @return string|null Canonical share UUID, or null when the UUID is invalid or the share belongs to another cluster.
         */
        protected function replicaKey(array $row): ?string
        {
            return $row['nas_id'] === $this->cluster ? VmInventory::uuid($row['provider_resource_id']) : null;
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
            return dirname(__DIR__) . '/json/NfsShareCollector.json';
        }

        /**
         * Retain one Base collector instance per eligible cluster across the four native passes.
         *
         * @return void
         * @throws \RuntimeException If the per-cluster source name contains an invalid cluster UUID.
         */
        protected function initializeSource(): void
        {
            $clusters = Utils::ReadBooleanParameter('configure_only', false)
                ? SourceDefinitions::parentIds('IONOS NFS shares - ', ' - ' . self::$scope)
                : array_keys(self::$groups);
            foreach ($clusters as $uuid) {
                if (!is_string($uuid) || VmInventory::uuid($uuid) !== $uuid) {
                    throw new RuntimeException('Invalid NFS share source cluster UUID.');
                }
                $this->workers[$uuid] = new self();
                $this->workers[$uuid]->cluster = $uuid;
            }
            $this->eachCluster('initialization');
        }

        /**
         * Configure each eligible native data source using the Base placeholders.
         *
         * @param array<string,mixed> $placeholders Configured Base substitutions for the native source definition.
         * @return bool True after processing the eligible clusters. Worker failures are recorded separately.
         */
        protected function configureDataSource($placeholders): bool
        {
            return $this->eachCluster('configuration', $placeholders);
        }

        /**
         * Collect complete child snapshots into separate Base CSV directories.
         *
         * @param int $iMaxChunkSize Maximum number of rows per Base chunk, or zero for the Base default.
         * @return bool True after processing the eligible clusters. Worker failures are recorded separately.
         */
        protected function collectSource($iMaxChunkSize = 0): bool
        {
            return $this->eachCluster('collection', $iMaxChunkSize);
        }

        /**
         * Synchronize eligible sources after their owning clusters have succeeded.
         *
         * @param int $iMaxChunkSize Maximum number of rows per Base chunk, or zero for the Base default.
         * @return bool True after processing the eligible clusters. Worker failures are recorded separately.
         */
        protected function synchronizeSource($iMaxChunkSize = 0): bool
        {
            return $this->eachCluster('synchronization', $iMaxChunkSize);
        }

        /**
         * A failed scope never executes its following phases or prevents another scope from running.
         *
         * @param string $phase Native phase: initialization, configuration, collection or synchronization.
         * @param mixed $argument Placeholders for configuration, chunk size for collection or synchronization, or null for initialization.
         * @return bool True after running eligible workers. Individual cluster failures are reported through SourceFailures.
         */
        private function eachCluster(string $phase, mixed $argument = null): bool
        {
            foreach ($this->workers as $uuid => $worker) {
                try {
                    if (!$worker->nativePhase($phase, $argument)) {
                        throw new RuntimeException('Native operation failed.');
                    }
                } catch (Throwable $error) {
                    unset($this->workers[$uuid]);
                    SourceFailures::report("NFS shares $uuid $phase: " . $error->getMessage());
                }
            }
            return true;
        }

        /**
         * Bind this instance's snapshot before each native pass, including authoritative empty loads.
         *
         * @param string $phase Native phase: initialization, configuration, collection or synchronization.
         * @param mixed $argument Placeholders for configuration, chunk size for collection or synchronization, or null for initialization.
         * @return bool Result of the selected native phase, or true after initialization.
         */
        private function nativePhase(string $phase, mixed $argument): bool
        {
            $uuid = $this->cluster;
            self::setSnapshot(self::$groups[$uuid] ?? [], "IONOS NFS shares - $uuid - " . self::$scope);
            if ($phase === 'initialization') {
                parent::initializeSource();
                return true;
            }
            if ($phase === 'configuration') {
                return parent::configureDataSource($argument);
            }
            return NfsShareFiles::forCluster(
                $uuid,
                /**
                 * Run the selected share phase in the cluster-specific CSV directory.
                 *
                 * @return bool Result of native share collection or synchronization.
                 */
                fn(): bool => $phase === 'collection'
                    ? parent::collectSource($argument) : parent::synchronizeSource($argument)
            );
        }
    }
}
