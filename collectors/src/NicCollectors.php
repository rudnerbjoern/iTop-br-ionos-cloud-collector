<?php

/**
 * Synchronize virtual machine interfaces, IP addresses and their assignments.
 *
 * @copyright   Copyright (C) 2026 Björn Rudner
 * @license     https://www.gnu.org/licenses/gpl-3.0.en.html
 */

declare(strict_types=1);

namespace BR\IonosCloud\Collector {
    use RuntimeException;

    require_once __DIR__ . '/InventorySyncCollector.php';
    require_once __DIR__ . '/NicSync.php';
    require_once __DIR__ . '/VdcSync.php';

    /**
     * Use the Base CSV lifecycle only after this source has a complete verified snapshot.
     *
     * Responsibilities:
     *  - Prepare and stage interface or address-link rows from a verified source snapshot.
     *
     * Notes:
     *  - Staging is deferred to synchronization so prerequisite sources have completed.
     */
    abstract class NicFullLoadCollector extends InventorySyncCollector
    {
        protected const COMPLETE_FULL_LOAD = true;
        protected static NicSync $sync;
        protected const FAMILY = 0;
        protected const KIND = '';
        protected const DEFINITION = '';

        private ?int $chunkSize = null;

        /**
         * Bind the shared NIC resolver and the scoped name used for this native source.
         *
         * @param NicSync $sync Shared VM interface placement and address resolver.
         * @param string $sourceScope Organization and provider scope appended to the source name.
         * @return void
         */
        public static function setContext(NicSync $sync, string $sourceScope): void
        {
            self::$sync = $sync;
            parent::setSnapshot([], static::DEFINITION . ' - ' . $sourceScope);
        }

        /**
         * Select the interface or IP link definition for the concrete collector.
         *
         * @return string Path to the packaged native source definition.
         */
        public function GetSynchroDataSourceDefinitionFile(): string
        {
            return dirname(__DIR__) . '/json/' . match (static::KIND) {
                'placement' => 'NicCollector.json',
                'link' => 'NicAddressLinkCollector.json',
            };
        }

        /**
         * Configure the native NIC source and retain the link source ID for later ownership checks.
         *
         * @param array<string,mixed> $placeholders Configured Base substitutions for the native source definition.
         * @return bool Whether native source configuration succeeded.
         */
        protected function configureDataSource($placeholders): bool
        {
            $initialized = parent::configureDataSource($placeholders);
            if ($initialized && static::KIND === 'link') {
                self::$sync->setLinkSourceId(static::FAMILY, (int) $this->iSourceId);
            }
            return $initialized;
        }

        /**
         * The Base collects before any synchronization has run. Defer staging to the ordered synchronization phase.
         *
         * @param int $iMaxChunkSize Maximum number of rows per Base chunk, or zero for the Base default.
         * @return bool True after recording the chunk size for deferred staging.
         */
        protected function collectSource($iMaxChunkSize = 0): bool
        {
            $this->chunkSize = (int) $iMaxChunkSize;
            return true;
        }

        /**
         * Stage and synchronize verified interface placements or address links after their prerequisites.
         *
         * @param int $iMaxChunkSize Maximum number of rows per Base chunk, or zero for the Base default.
         * @return bool Native synchronization result, or true when incomplete placement withholds the full load.
         * @throws \RuntimeException If collection did not run first or the verified rows could not be staged.
         */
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
            $result = parent::synchronizeSource($iMaxChunkSize);
            if ($result && static::KIND === 'link' && $this->iSourceId !== null) {
                self::$sync->setLinkSourceId(static::FAMILY, (int) $this->iSourceId);
            }
            return $result;
        }

        /**
         * Build the NIC or interface-to-address replica identity from the observed provider values.
         *
         * @param array<string,mixed> $row Source column values indexed by attribute code.
         * @return string|null Provider NIC UUID for placement, NIC UUID plus canonical IP for a link, or null for invalid input.
         */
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

        /**
         * Apply the native null marker when the provider omits the MAC address.
         *
         * @param string $sAttCode Native synchronization attribute code to inspect.
         * @return bool Whether Base should emit its null marker for this attribute.
         */
        public function AttributeIsNullified($sAttCode): bool
        {
            return $sAttCode === 'macaddress' || parent::AttributeIsNullified($sAttCode);
        }
    }
}

namespace {
    use BR\IonosCloud\Collector\IonosCollectionPlan;
    use BR\IonosCloud\Collector\NicFullLoadCollector;

    /**
     * Native LogicalInterface source for IONOS VM interfaces.
     *
     * Responsibilities:
     *  - Stage VM interface placement and select the address fields supported by the installed model.
     *
     * Notes:
     *  - Missing IPv4 evidence preserves the scalar address. A confirmed empty list can clear it.
     */
    final class BRIonosNicCollector extends NicFullLoadCollector
    {
        protected const KIND = 'placement';
        protected const DEFINITION = 'IONOS NICs';

        /**
         * Use iTop's scalar address or TeemIP's native linked set according to the installed model.
         *
         * @param string $sAttCode Native synchronization attribute code to inspect.
         * @return bool True for the unused address representation in this profile, otherwise the native optionality.
         */
        public function AttributeIsOptional($sAttCode): bool
        {
            return match ($sAttCode) {
                'ipaddress' => IonosCollectionPlan::$useIpam,
                'ip_list' => !IonosCollectionPlan::$useIpam,
                default => parent::AttributeIsOptional($sAttCode),
            };
        }

        /**
         * A missing IPv4 observation leaves the target untouched. An explicit empty list clears it.
         *
         * @param string $sAttCode Native synchronization attribute code to inspect.
         * @return bool Whether Base should emit its null marker for this attribute.
         */
        public function AttributeIsNullified($sAttCode): bool
        {
            return $sAttCode === 'ipaddress' || parent::AttributeIsNullified($sAttCode);
        }
    }

    /**
     * Native interface-to-address source for IPv4.
     *
     * Responsibilities:
     *  - Stage native links between VM interfaces and their observed IPv4 addresses.
     *
     * Notes:
     *  - The NIC UUID and canonical IPv4 address identify the replica across MAC changes.
     */
    final class BRIonosNicIpv4LinkCollector extends NicFullLoadCollector
    {
        protected const KIND = 'link';
        protected const FAMILY = 4;
        protected const DEFINITION = 'IONOS NIC IPv4 links';
    }

    /**
     * Native interface-to-address source for IPv6.
     *
     * Responsibilities:
     *  - Stage native links between VM interfaces and their observed IPv6 addresses.
     *
     * Notes:
     *  - The NIC UUID and canonical IPv6 address identify the replica across MAC changes.
     */
    final class BRIonosNicIpv6LinkCollector extends NicFullLoadCollector
    {
        protected const KIND = 'link';
        protected const FAMILY = 6;
        protected const DEFINITION = 'IONOS NIC IPv6 links';
    }
}
