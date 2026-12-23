<?php

/**
 * Apply confirmed IONOS occupancy after TeemIP has processed the address and its assignments.
 *
 * @copyright   Copyright (C) 2026 Björn Rudner
 * @license     https://www.gnu.org/licenses/gpl-3.0.en.html
 */

declare(strict_types=1);

namespace BR\IonosCloud\Collector {
    use RuntimeException;

    require_once __DIR__.'/InventorySyncCollector.php';

    /**
     * Apply confirmed IONOS occupancy after TeemIP has processed the address and its assignments.
     *
     * Responsibilities:
     *  - Apply confirmed occupancy to existing reservation members after address and link processing.
     *
     * Notes:
     *  - Only addresses accepted by the host phase with known usage receive an update.
     *
     * @since 0.3.0
     */
    abstract class ReservedIpv4StatusCollector extends InventorySyncCollector
    {
        /** @var array<string,?bool> Canonical reservation IPv4 text indexed to its observed occupancy. */
        private static array $aUsage = [];
        /** @var array<string,true> Public addresses placed by the IPv4 source. */
        private static array $aPlacements = [];
        private static int $iOrg;
        private static string $sOrgName;
        private ?int $chunkSize = null;

        /**
         * Publish only observations from the current snapshot, scoped to the address organization.
         *
         * @param array<string,?bool> $aUsage Occupancy by IPv4 literal: true for allocated, false for reserved and null
         * for unknown.
         * @param int $iOrg ID of the iTop organization that owns the addresses.
         * @param string $sOrgName Organization name used for native reconciliation.
         * @param string $sScope Customer and provider scope appended to the source name.
         * @return void
         * @throws \RuntimeException If a source name or inventory snapshot is invalid.
         */
        public static function SetContext(array $aUsage, int $iOrg, string $sOrgName, string $sScope): void
        {
            self::$aUsage = $aUsage;
            self::$iOrg = $iOrg;
            self::$sOrgName = $sOrgName;
            self::$aPlacements = [];
            parent::SetSnapshot([], "IONOS reserved IPv4 occupancy - $sScope");
        }

        /**
         * Record a member accepted by the host phase.
         *
         * @param string $sIp Canonical reserved IPv4 address successfully placed by the host source.
         * @return void
         */
        public static function Placed(string $sIp): void
        {
            self::$aPlacements[$sIp] = true;
        }

        /**
         * Select the native update-only source for an existing reservation member.
         *
         * @return string Absolute path to the status-only IPv4 source definition.
         */
        public function GetSynchroDataSourceDefinitionFile(): string
        {
            return dirname(__DIR__).'/json/ReservedIpv4StatusCollector.json';
        }

        /**
         * Wait for the shared host source and the downstream native link updates.
         *
         * @param int $iMaxChunkSize Native CSV chunk limit to retain for the later host-status pass.
         * @return bool True once the chunk limit has been recorded.
         */
        protected function CollectSource($iMaxChunkSize = 0): bool
        {
            $this->chunkSize = (int) $iMaxChunkSize;
            return true;
        }

        /**
         * Submit evidenced statuses after TeemIP's native hooks have run, omitting unknowns.
         *
         * @param int $iMaxChunkSize Chunk limit passed to native synchronization.
         * @return bool True if both native collection and synchronization succeed.
         * @throws RuntimeException If no collection phase recorded a fresh chunk limit.
         */
        protected function SynchronizeSource($iMaxChunkSize = 0): bool
        {
            if ($this->chunkSize === null) {
                throw new RuntimeException('IPv4 occupancy requires a fresh reservation inventory.');
            }
            $this->SetPreparedRows(self::Rows());
            return parent::CollectSource($this->chunkSize) && parent::SynchronizeSource($iMaxChunkSize);
        }

        /**
         * Return only successfully placed members with an explicit occupancy observation.
         *
         * @return list<array{primary_key:string,org_id:string,ip:string,status:string}> Native update rows for placed
         *     members with confirmed usage.
         */
        public static function Rows(): array
        {
            $rows = [];
            foreach (array_keys(self::$aPlacements) as $ip) {
                $used = self::$aUsage[$ip] ?? null;
                if ($used !== null) {
                    $rows[] = ['primary_key' => self::$iOrg."/$ip", 'org_id' => self::$sOrgName,
                        'ip' => $ip, 'status' => $used ? 'allocated' : 'reserved'];
                }
            }
            return $rows;
        }

        /**
         * Keep the same address organization and IP identity as the shared host source.
         *
         * @param array<array-key, mixed> $aRow Status row containing the canonical IPv4 address.
         * @return string Configured organization ID and IPv4 address joined by a slash.
         */
        protected function ReplicaKey(array $aRow): ?string
        {
            return self::$iOrg.'/'.$aRow['ip'];
        }
    }
}

namespace {
    /**
     * Native Data Collector Base entry point for confirmed reservation occupancy.
     *
     * Responsibilities:
     *  - Expose the IPv4 occupancy update phase to Combodo Base.
     *
     * Notes:
     *  - Its parent updates existing reservation members after TeemIP link processing.
     *
     * @since 0.3.0
     */
    final class BRIonosReservedIpv4StatusCollector extends \BR\IonosCloud\Collector\ReservedIpv4StatusCollector
    {
    }
}
