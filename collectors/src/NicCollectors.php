<?php

declare(strict_types=1);

namespace BR\IonosCloud\Collector {
    use RuntimeException;

    require_once __DIR__ . '/InventorySyncCollector.php';
    require_once __DIR__ . '/NicSync.php';
    require_once __DIR__ . '/VdcSync.php';

    /** Use the Base CSV lifecycle only after this source has a complete verified snapshot. */
    abstract class NicFullLoadCollector extends InventorySyncCollector
    {
        protected const COMPLETE_FULL_LOAD = true;
        protected static NicSync $sync;
        protected const FAMILY = 0;
        protected const KIND = '';
        protected const DEFINITION = '';

        private ?int $chunkSize = null;

        public static function setContext(NicSync $sync, string $sourceScope): void
        {
            self::$sync = $sync;
            parent::setSnapshot([], static::DEFINITION . ' - ' . $sourceScope);
        }

        public function GetSynchroDataSourceDefinitionFile(): string
        {
            return dirname(__DIR__) . '/json/' . match (static::KIND) {
                'placement' => 'NicCollector.json',
                'link' => 'NicAddressLinkCollector.json',
            };
        }

        protected function configureDataSource($placeholders): bool
        {
            $initialized = parent::configureDataSource($placeholders);
            if ($initialized && static::KIND === 'link') {
                self::$sync->setLinkSourceId(static::FAMILY, (int) $this->iSourceId);
            }
            return $initialized;
        }

        /** The Base collects before any synchronization has run. Defer staging to the ordered synchronization phase. */
        protected function collectSource($iMaxChunkSize = 0): bool
        {
            $this->chunkSize = (int) $iMaxChunkSize;
            return true;
        }

        protected function synchronizeSource($iMaxChunkSize = 0): bool
        {
            if ($this->chunkSize === null) {
                throw new RuntimeException('NIC synchronization requires a fresh provider inventory.');
            }
            $rows = match (static::KIND) {
                'placement' => self::$sync->placementRows((int) $this->iSourceId, IonosCollectionPlan::$useIpam),
                'link' => self::$sync->linkRows(static::FAMILY),
            };
            if ($rows === null) {
                return true;
            }
            $this->setPreparedRows($rows);
            if (!parent::collectSource($this->chunkSize)) {
                throw new RuntimeException('Could not stage the verified NIC inventory.');
            }
            return parent::synchronizeSource($iMaxChunkSize);
        }

        protected function replicaKey(array $row): ?string
        {
            if (static::KIND === 'placement') {
                return self::isVdcId($row['provider_resource_id']) ? $row['provider_resource_id'] : null;
            }
            // The provider NIC identity keeps the replica stable across a MAC change.
            $nic = explode('/', $row['primary_key'], 2)[0];
            $host = IpFacts::parse($row['ipaddress_id']);
            return self::isVdcId($nic) && $host !== null ? $nic . '/' . $host['address'] : null;
        }

        public function AttributeIsNullified($sAttCode): bool
        {
            return $sAttCode === 'macaddress' || parent::AttributeIsNullified($sAttCode);
        }
    }
}

namespace {
    use BR\IonosCloud\Collector\IonosCollectionPlan;
    use BR\IonosCloud\Collector\NicFullLoadCollector;

    final class BRIonosNicCollector extends NicFullLoadCollector
    {
        protected const KIND = 'placement';
        protected const DEFINITION = 'IONOS NICs';

        /** Use iTop's scalar address or TeemIP's native linked set according to the installed model. */
        public function AttributeIsOptional($sAttCode): bool
        {
            return match ($sAttCode) {
                'ipaddress' => IonosCollectionPlan::$useIpam,
                'ip_list' => !IonosCollectionPlan::$useIpam,
                default => parent::AttributeIsOptional($sAttCode),
            };
        }

        /** A missing IPv4 observation leaves the target untouched. An explicit empty list clears it. */
        public function AttributeIsNullified($sAttCode): bool
        {
            return $sAttCode === 'ipaddress' || parent::AttributeIsNullified($sAttCode);
        }
    }

    final class BRIonosNicIpv4LinkCollector extends NicFullLoadCollector
    {
        protected const KIND = 'link';
        protected const FAMILY = 4;
        protected const DEFINITION = 'IONOS NIC IPv4 links';
    }

    final class BRIonosNicIpv6LinkCollector extends NicFullLoadCollector
    {
        protected const KIND = 'link';
        protected const FAMILY = 6;
        protected const DEFINITION = 'IONOS NIC IPv6 links';
    }
}
