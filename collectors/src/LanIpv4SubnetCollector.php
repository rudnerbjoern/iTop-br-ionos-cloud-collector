<?php

declare(strict_types=1);

namespace BR\IonosCloud\Collector {
    use Closure;
    use RuntimeException;
    use Utils;

    require_once __DIR__ . '/InventorySyncCollector.php';
    require_once __DIR__ . '/LanIpv4Subnets.php';

    /** Synchronize reported IPv4 LAN subnets after their Cloud parents exist in iTop. */
    abstract class LanIpv4SubnetCollector extends InventorySyncCollector
    {
        /** @var array<string,list<array>> Per-VDC LAN prefixes from this run. */
        private static array $observations = [];
        /** @var array<string,array<string,array>> Successfully submitted subnet identities per VDC and LAN. */
        private static array $placements = [];
        private static int $org;
        private static Closure $resolveCloud;
        private static CheckedTargetRead $read;
        private ?int $chunkSize = null;

        /** Accept the provider snapshot and the parent lookups for the configured address organization. */
        public static function setContext(array $observations, string $source, int $ipOrg, Closure $resolveCloud,
            CheckedTargetRead $read): void
        {
            self::$placements = [];
            self::$observations = $observations;
            self::$org = $ipOrg;
            self::$resolveCloud = $resolveCloud;
            self::$read = $read;
            parent::setSnapshot([], $source);
        }

        /** Return the IPv4 parent selection shared with the LAN link phase of this run. */
        public static function placements(): array
        {
            return self::$placements;
        }

        /** Native subnet definition used only by the TeemIP profile. */
        public function GetSynchroDataSourceDefinitionFile(): string
        {
            return dirname(__DIR__) . '/json/LanIpv4SubnetCollector.json';
        }

        /** Identify a network by its resolved parent and its native network address and mask. */
        protected function replicaKey(array $row): string
        {
            return $row['block_id'] . '/' . $row['ip'] . '/' . $row['mask'];
        }

        /** Defer collection of the native rows until after the VDC and LAN phases have synchronized. */
        protected function collectSource($iMaxChunkSize = 0): bool
        {
            $this->chunkSize = (int) $iMaxChunkSize;
            return true;
        }

        /** Check live block assignments and submit only the positively placed subnets to the native interface. */
        protected function synchronizeSource($iMaxChunkSize = 0): bool
        {
            if ($this->chunkSize === null) {
                throw new RuntimeException('LAN IPv4 subnet synchronization requires a fresh inventory.');
            }
            $placements = [];
            $rows = LanIpv4Subnets::rows(self::$observations, self::$org, self::$resolveCloud, self::$read,
                static fn (string $warning) => Utils::Log(LOG_WARNING, $warning), SourceFailures::report(...),
                static function (string $cloud, string $lan, array $row) use (&$placements): void {
                    $placements[$cloud][$lan] = $row;
                });
            $this->setPreparedRows($rows);
            if (!parent::collectSource($this->chunkSize) || !parent::synchronizeSource($iMaxChunkSize)) {
                return false;
            }
            self::$placements = $placements;
            return true;
        }
    }
}

namespace {
    /** Entry point used by the Combodo Data Collector Base launch sequence. */
    final class BRIonosLanIpv4SubnetCollector extends \BR\IonosCloud\Collector\LanIpv4SubnetCollector
    {
    }
}
