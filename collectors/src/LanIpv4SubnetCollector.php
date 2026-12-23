<?php

/**
 * Synchronize reported IPv4 LAN subnets after their Cloud parents exist in iTop.
 *
 * @copyright   Copyright (C) 2026 Björn Rudner
 * @license     https://www.gnu.org/licenses/gpl-3.0.en.html
 */

declare(strict_types=1);

namespace BR\IonosCloud\Collector {
    use Closure;
    use RuntimeException;

    require_once __DIR__.'/InventorySyncCollector.php';
    require_once __DIR__.'/LanIpv4Subnets.php';

    /**
     * Synchronize reported IPv4 LAN subnets after their Cloud parents exist in iTop.
     *
     * Responsibilities:
     *  - Place verified LAN prefixes under existing IPv4 blocks and stage the resulting subnet rows.
     *
     * Notes:
     *  - The LAN link phase reuses the placements verified by this source.
     *
     * @since 0.3.0
     */
    abstract class LanIpv4SubnetCollector extends InventorySyncCollector
    {
        /** @var array<string,list<array<array-key, mixed>>> Per-VDC LAN prefixes from this run. */
        private static array $aObservations = [];
        /**
         * @var array<string,array<int|string,array<string,mixed>>> Successfully submitted subnet identities per VDC and
         *     LAN.
          */
        private static array $aPlacements = [];
        private static int $iOrg;
        private static Closure $resolveCloud;
        private static CheckedTargetRead $read;
        private ?int $chunkSize = null;

        /**
         * Accept the provider snapshot and the parent lookups for the configured address organization.
         *
         * @param array<array-key, mixed> $aObservations Reported LAN prefixes grouped by VDC UUID.
         * @param string $sSource Full native source name for this organization and provider.
         * @param int $iIpOrg Native organization ID owning the TeemIP addresses and subnets.
         * @param Closure(string):int $resolveCloud Resolve a provider VDC UUID to its native Cloud ID.
         * @param CheckedTargetRead $read Validated native query reader for network objects and replica bindings.
         * @return void
         * @throws \RuntimeException If a source name or inventory snapshot is invalid.
         */
        public static function SetContext(
            array $aObservations,
            string $sSource,
            int $iIpOrg,
            Closure $resolveCloud,
            CheckedTargetRead $read
        ): void {
            self::$aPlacements = [];
            self::$aObservations = $aObservations;
            self::$iOrg = $iIpOrg;
            self::$resolveCloud = $resolveCloud;
            self::$read = $read;
            parent::SetSnapshot([], $sSource);
        }

        /**
         * Return the IPv4 parent selection shared with the LAN link phase of this run.
         *
         * @return array<string,array<int|string,array<string,mixed>>> Accepted IPv4 subnet rows indexed by VDC and LAN.
         */
        public static function Placements(): array
        {
            return self::$aPlacements;
        }

        /**
         * Native subnet definition used only by the TeemIP profile.
         *
         * @return string Path to the native IPv4Subnet source definition.
         */
        public function GetSynchroDataSourceDefinitionFile(): string
        {
            return dirname(__DIR__).'/json/LanIpv4SubnetCollector.json';
        }

        /**
         * Identify a network by its resolved parent and its native network address and mask.
         *
         * @param array<array-key, mixed> $aRow Subnet row with the parent block ID, network address and mask.
         * @return string Replica key composed of the native block ID, network address and mask.
         */
        protected function ReplicaKey(array $aRow): string
        {
            return $aRow['block_id'].'/'.$aRow['ip'].'/'.$aRow['mask'];
        }

        /**
         * Defer collection of the native rows until after the VDC and LAN phases have synchronized.
         *
         * @param int $iMaxChunkSize Maximum rows per CSV chunk. Zero requests an unbounded chunk.
         * @return bool Always true after remembering the requested chunk size.
         */
        protected function CollectSource($iMaxChunkSize = 0): bool
        {
            $this->chunkSize = (int) $iMaxChunkSize;
            return true;
        }

        /**
         * Check live block assignments and submit only the positively placed subnets to the native interface.
         *
         * @param int $iMaxChunkSize Maximum rows per CSV chunk. Zero requests an unbounded chunk.
         * @return bool True after successful collection and synchronization, false if either phase fails.
         * @throws \RuntimeException No fresh inventory was collected or the native source cannot be synchronized.
         */
        protected function SynchronizeSource($iMaxChunkSize = 0): bool
        {
            if ($this->chunkSize === null) {
                throw new RuntimeException('LAN IPv4 subnet synchronization requires a fresh inventory.');
            }
            $placements = [];
            $rows = LanIpv4Subnets::Rows(
                self::$aObservations,
                self::$iOrg,
                self::$resolveCloud,
                self::$read,
                Diagnostics::Warning(...),
                SourceFailures::Report(...),
                /**
                 * Record the subnet placement for this VDC and LAN for the later link phase.
                 *
                 * @param string $cloud Provider VDC UUID.
                 * @param string $lan Provider LAN number within the VDC.
                 * @param array<string,mixed> $row Verified IPv4 subnet row shared with the link source.
                 * @return void
                 */
                static function (string $cloud, string $lan, array $row) use (&$placements): void {
                    $placements[$cloud][$lan] = $row;
                }
            );
            $this->SetPreparedRows($rows);
            if (!parent::CollectSource($this->chunkSize) || !parent::SynchronizeSource($iMaxChunkSize)) {
                return false;
            }
            self::$aPlacements = $placements;
            return true;
        }
    }
}

namespace {
    /**
     * Combodo Base entry point for IPv4 LAN subnets.
     *
     * Responsibilities:
     *  - Expose IPv4 LAN subnet synchronization to the Base launch sequence.
     *
     * Notes:
     *  - Its parent performs placement against the blocks associated with the Cloud.
     *
     * @since 0.3.0
     */
    final class BRIonosLanIpv4SubnetCollector extends \BR\IonosCloud\Collector\LanIpv4SubnetCollector
    {
    }
}
