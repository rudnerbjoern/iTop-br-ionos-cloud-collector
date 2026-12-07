<?php

declare(strict_types=1);

namespace BR\IonosCloud\Collector {
    use RuntimeException;

    require_once __DIR__ . '/InventorySyncCollector.php';

    /** Apply confirmed IONOS occupancy after TeemIP has processed the address and its assignments. */
    abstract class ReservedIpv4StatusCollector extends InventorySyncCollector
    {
        /** @var array<string,?bool> Canonical reservation IPv4 text indexed to its observed occupancy. */
        private static array $usage = [];
        /** @var array<string,true> Public addresses placed by the IPv4 source. */
        private static array $placements = [];
        private static int $org;
        private static string $orgName;
        private ?int $chunkSize = null;

        /** Publish only observations from the current snapshot, scoped to the address organization. */
        public static function setContext(array $usage, int $org, string $orgName, string $scope): void
        {
            self::$usage = $usage;
            self::$org = $org;
            self::$orgName = $orgName;
            self::$placements = [];
            parent::setSnapshot([], "IONOS reserved IPv4 occupancy - $scope");
        }

        /** Record a member accepted by the host phase. */
        public static function placed(string $ip): void
        {
            self::$placements[$ip] = true;
        }

        /** Select the native update-only source for an existing reservation member. */
        public function GetSynchroDataSourceDefinitionFile(): string
        {
            return dirname(__DIR__) . '/json/ReservedIpv4StatusCollector.json';
        }

        /** Wait for the shared host source and the downstream native link updates. */
        protected function collectSource($iMaxChunkSize = 0): bool
        {
            $this->chunkSize = (int) $iMaxChunkSize;
            return true;
        }

        /** Submit evidenced statuses after TeemIP's native hooks have run, omitting unknowns. */
        protected function synchronizeSource($iMaxChunkSize = 0): bool
        {
            if ($this->chunkSize === null) {
                throw new RuntimeException('IPv4 occupancy requires a fresh reservation inventory.');
            }
            $this->setPreparedRows(self::rows());
            return parent::collectSource($this->chunkSize) && parent::synchronizeSource($iMaxChunkSize);
        }

        /** Return only successfully placed members with an explicit occupancy observation. */
        public static function rows(): array
        {
            $rows = [];
            foreach (array_keys(self::$placements) as $ip) {
                $used = self::$usage[$ip] ?? null;
                if ($used !== null) {
                    $rows[] = ['primary_key' => self::$org . "/$ip", 'org_id' => self::$orgName,
                        'ip' => $ip, 'status' => $used ? 'allocated' : 'reserved'];
                }
            }
            return $rows;
        }

        /** Keep the same address organization and IP identity as the shared host source. */
        protected function replicaKey(array $row): ?string
        {
            return self::$org . '/' . $row['ip'];
        }
    }
}

namespace {
    /** Native Data Collector Base entry point for confirmed reservation occupancy. */
    final class BRIonosReservedIpv4StatusCollector extends \BR\IonosCloud\Collector\ReservedIpv4StatusCollector
    {
    }
}
