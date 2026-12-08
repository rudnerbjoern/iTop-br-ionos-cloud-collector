<?php

/**
 * Import verified links independently per family, after the LAN and subnet phases.
 *
 * @copyright   Copyright (C) 2026 Björn Rudner
 * @license     https://www.gnu.org/licenses/gpl-3.0.en.html
 */

declare(strict_types=1);

namespace BR\IonosCloud\Collector {
    use RuntimeException;
    use Utils;

    require_once __DIR__ . '/LanIpv4SubnetCollector.php';
    require_once __DIR__ . '/LanSubnetLinks.php';

    /**
     * Import verified links independently per family, after the LAN and subnet phases.
     *
     * Responsibilities:
     *  - Stage verified LAN and subnet endpoint pairs for one address family.
     *
     * Notes:
     *  - Each family has its own full load and expiry scope.
     */
    abstract class LanSubnetLinkCollector extends InventorySyncCollector
    {
        protected const COMPLETE_FULL_LOAD = true;
        protected const FAMILY = 0;
        private static array $lans = [];
        private static LanSubnetLinks $links;
        private ?int $chunkSize = null;

        /**
         * Bind both family sources to the same complete provider inventory for this run.
         *
         * @param array $lans Complete provider LAN observations indexed by VDC UUID.
         * @param LanSubnetLinks $links Placement and retention resolver for LAN-to-subnet assignments.
         * @param string $scope Customer and provider scope appended to the native source name.
         * @return void
         */
        public static function setContext(array $lans, LanSubnetLinks $links, string $scope): void
        {
            self::$lans = $lans;
            self::$links = $links;
            parent::setSnapshot([], 'IONOS LAN IPv' . static::FAMILY . " subnet links - $scope");
        }

        /**
         * Both families use the native bridge link class and reconcile its two endpoints.
         *
         * @return string Path to the shared LAN-to-subnet source definition.
         */
        public function GetSynchroDataSourceDefinitionFile(): string
        {
            return dirname(__DIR__) . '/json/LanSubnetLinkCollector.json';
        }

        /**
         * Validate the exact immutable native endpoint pair.
         *
         * @param array $row Link row with resolved Cloud LAN and subnet IDs.
         * @return string Native LAN and subnet ID pair identifying the link replica.
         */
        protected function replicaKey(array $row): string
        {
            return $row['cloudlan_id'] . '/' . $row['ipsubnet_id'];
        }

        /**
         * Postpone target lookups until the prerequisite sources have synchronized.
         *
         * @param int $iMaxChunkSize Maximum rows per CSV chunk. Zero requests an unbounded chunk.
         * @return bool Always true after remembering the chunk size for deferred collection.
         */
        protected function collectSource($iMaxChunkSize = 0): bool
        {
            $this->chunkSize = (int) $iMaxChunkSize;
            return true;
        }

        /**
         * Submit a verified, possibly empty full load through the native interface.
         *
         * @param int $iMaxChunkSize Maximum rows per CSV chunk. Zero requests an unbounded chunk.
         * @return bool True when both native collection and synchronization succeed.
         * @throws \RuntimeException There is no fresh LAN inventory or native synchronization cannot complete.
         */
        protected function synchronizeSource($iMaxChunkSize = 0): bool
        {
            if ($this->chunkSize === null) {
                throw new RuntimeException('LAN subnet link synchronization requires a fresh inventory.');
            }
            $rows = self::$links->rows(static::FAMILY, (int) $this->iSourceId, self::$lans,
                LanIpv4SubnetCollector::placements(),
                /**
                 * Log a LAN-to-subnet placement warning in the Base log.
                 *
                 * @param string $warning Placement diagnostic to write to the Base log.
                 * @return void
                 */
                static fn (string $warning) => Utils::Log(LOG_WARNING, $warning),
                SourceFailures::report(...));
            $this->setPreparedRows($rows);
            return parent::collectSource($this->chunkSize) && parent::synchronizeSource($iMaxChunkSize);
        }
    }
}

namespace {
    use BR\IonosCloud\Collector\LanSubnetLinkCollector;

    /**
     * Synchronize LAN links to positively placed IPv4 subnets.
     *
     * Responsibilities:
     *  - Stage IPv4 LAN assignments for subnets accepted by the placement phase.
     *
     * Notes:
     *  - The LAN and IPv4 subnet must exist before their assignment can be reconciled.
     */
    final class BRIonosLanIpv4SubnetLinkCollector extends LanSubnetLinkCollector
    {
        protected const FAMILY = 4;
    }

    /**
     * Synchronize LAN links to existing VDC-scoped IPv6 subnets.
     *
     * Responsibilities:
     *  - Stage IPv6 LAN assignments for existing subnets in the VDC's linked address space.
     *
     * Notes:
     *  - IPv6 link creation requires an exact match for the reported network.
     */
    final class BRIonosLanIpv6SubnetLinkCollector extends LanSubnetLinkCollector
    {
        protected const FAMILY = 6;
    }
}
