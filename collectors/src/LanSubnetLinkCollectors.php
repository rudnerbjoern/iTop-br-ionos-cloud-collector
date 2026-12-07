<?php

declare(strict_types=1);

namespace BR\IonosCloud\Collector {
    use RuntimeException;
    use Utils;

    require_once __DIR__ . '/LanIpv4SubnetCollector.php';
    require_once __DIR__ . '/LanSubnetLinks.php';

    /** Import verified links independently per family, after the LAN and subnet phases. */
    abstract class LanSubnetLinkCollector extends InventorySyncCollector
    {
        protected const COMPLETE_FULL_LOAD = true;
        protected const FAMILY = 0;
        private static array $lans = [];
        private static LanSubnetLinks $links;
        private ?int $chunkSize = null;

        /** Bind both family sources to the same complete provider inventory for this run. */
        public static function setContext(array $lans, LanSubnetLinks $links, string $scope): void
        {
            self::$lans = $lans;
            self::$links = $links;
            parent::setSnapshot([], 'IONOS LAN IPv' . static::FAMILY . " subnet links - $scope");
        }

        /** Both families use the native bridge link class and reconcile its two endpoints. */
        public function GetSynchroDataSourceDefinitionFile(): string
        {
            return dirname(__DIR__) . '/json/LanSubnetLinkCollector.json';
        }

        /** Validate the exact immutable native endpoint pair. */
        protected function replicaKey(array $row): string
        {
            return $row['cloudlan_id'] . '/' . $row['ipsubnet_id'];
        }

        /** Postpone target lookups until the prerequisite sources have synchronized. */
        protected function collectSource($iMaxChunkSize = 0): bool
        {
            $this->chunkSize = (int) $iMaxChunkSize;
            return true;
        }

        /** Submit a verified, possibly empty full load through the native interface. */
        protected function synchronizeSource($iMaxChunkSize = 0): bool
        {
            if ($this->chunkSize === null) {
                throw new RuntimeException('LAN subnet link synchronization requires a fresh inventory.');
            }
            $rows = self::$links->rows(static::FAMILY, (int) $this->iSourceId, self::$lans,
                LanIpv4SubnetCollector::placements(), static fn (string $warning) => Utils::Log(LOG_WARNING, $warning),
                SourceFailures::report(...));
            $this->setPreparedRows($rows);
            return parent::collectSource($this->chunkSize) && parent::synchronizeSource($iMaxChunkSize);
        }
    }
}

namespace {
    use BR\IonosCloud\Collector\LanSubnetLinkCollector;

    /** Synchronize LAN links to positively placed IPv4 subnets. */
    final class BRIonosLanIpv4SubnetLinkCollector extends LanSubnetLinkCollector
    {
        protected const FAMILY = 4;
    }

    /** Synchronize LAN links to existing VDC-scoped IPv6 subnets. */
    final class BRIonosLanIpv6SubnetLinkCollector extends LanSubnetLinkCollector
    {
        protected const FAMILY = 6;
    }
}
