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

    require_once __DIR__.'/LanIpv4SubnetCollector.php';
    require_once __DIR__.'/LanSubnetLinks.php';

    /**
     * Import verified links independently per family, after the LAN and subnet phases.
     *
     * Responsibilities:
     *  - Stage verified LAN and subnet endpoint pairs for one address family.
     *
     * Notes:
     *  - Each family has its own full load and expiry scope.
     *
     * @since 0.3.0
     */
    abstract class LanSubnetLinkCollector extends InventorySyncCollector
    {
        protected const COMPLETE_FULL_LOAD = true;
        protected const FAMILY = 0;
        /** @var array<array-key, mixed> */
        private static array $aLans = [];
        private static LanSubnetLinks $links;
        private ?int $chunkSize = null;

        /**
         * Bind both family sources to the same complete provider inventory for this run.
         *
         * @param array<array-key, mixed> $aLans Complete provider LAN observations indexed by VDC UUID.
         * @param LanSubnetLinks $links Placement and retention resolver for LAN-to-subnet assignments.
         * @param string $sScope Customer and provider scope appended to the native source name.
         * @return void
         * @throws \RuntimeException If a source name or inventory snapshot is invalid.
         */
        public static function SetContext(array $aLans, LanSubnetLinks $links, string $sScope): void
        {
            self::$aLans = $aLans;
            self::$links = $links;
            parent::SetSnapshot([], 'IONOS LAN IPv'.static::FAMILY." subnet links - $sScope");
        }

        /**
         * Both families use the native bridge link class and reconcile its two endpoints.
         *
         * @return string Path to the shared LAN-to-subnet source definition.
         */
        public function GetSynchroDataSourceDefinitionFile(): string
        {
            return dirname(__DIR__).'/json/LanSubnetLinkCollector.json';
        }

        /**
         * Validate the exact immutable native endpoint pair.
         *
         * @param array<array-key, mixed> $aRow Link row with resolved Cloud LAN and subnet IDs.
         * @return string Native LAN and subnet ID pair identifying the link replica.
         */
        protected function ReplicaKey(array $aRow): string
        {
            return $aRow['cloudlan_id'].'/'.$aRow['ipsubnet_id'];
        }

        /**
         * Postpone target lookups until the prerequisite sources have synchronized.
         *
         * @param int $iMaxChunkSize Maximum rows per CSV chunk. Zero requests an unbounded chunk.
         * @return bool Always true after remembering the chunk size for deferred collection.
         */
        protected function CollectSource($iMaxChunkSize = 0): bool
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
        protected function SynchronizeSource($iMaxChunkSize = 0): bool
        {
            if ($this->chunkSize === null) {
                throw new RuntimeException('LAN subnet link synchronization requires a fresh inventory.');
            }
            $rows = self::$links->Rows(
                static::FAMILY,
                (int) $this->iSourceId,
                self::$aLans,
                LanIpv4SubnetCollector::Placements(),
                Diagnostics::Warning(...),
                SourceFailures::Report(...)
            );
            $this->SetPreparedRows($rows);
            return parent::CollectSource($this->chunkSize) && parent::SynchronizeSource($iMaxChunkSize);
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
     *
     * @since 0.3.0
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
     *
     * @since 0.3.0
     */
    final class BRIonosLanIpv6SubnetLinkCollector extends LanSubnetLinkCollector
    {
        protected const FAMILY = 6;
    }
}
