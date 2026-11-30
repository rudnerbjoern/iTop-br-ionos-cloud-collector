<?php

declare(strict_types=1);

namespace BR\IonosCloud\Collector {
    use RuntimeException;
    use Utils;

    require_once __DIR__ . '/InventorySyncCollector.php';
    require_once __DIR__ . '/NicSync.php';
    require_once __DIR__ . '/VdcSync.php';

    /** Use the Base CSV lifecycle only after this source has a complete verified snapshot. */
    abstract class NicFullLoadCollector extends InventorySyncCollector
    {
        protected static NicSync $sync;
        protected const FAMILY = 0;
        protected const KIND = '';
        protected const DEFINITION = '';

        private ?int $chunkSize = null;
        private bool $immediate;
        private static bool $waitedForClock = false;

        public static function setContext(NicSync $sync, string $sourceScope): void
        {
            self::$sync = $sync;
            parent::setSnapshot([], static::DEFINITION . ' - ' . $sourceScope);
        }

        public function GetSynchroDataSourceDefinitionFile(): string
        {
            return dirname(__DIR__) . '/' . match (static::KIND) {
                'placement' => 'NicCollector.json',
                'link' => 'NicAddressLinkCollector.json',
                'literal' => 'NicAddressLiteralCollector.json',
            };
        }

        public function InitSynchroDataSource($placeholders): bool
        {
            $this->immediate = (string) ($placeholders['$full_load_interval$'] ?? '') === '0';
            $initialized = parent::InitSynchroDataSource($placeholders);
            if ($initialized && static::KIND === 'link') {
                self::$sync->setLinkSourceId(static::FAMILY, (int) $this->iSourceId);
            }
            return $initialized;
        }

        /** The Base collects before any synchronization has run. Defer staging to the ordered synchronization phase. */
        public function Collect($iMaxChunkSize = 0): bool
        {
            $this->chunkSize = (int) $iMaxChunkSize;
            return true;
        }

        public function Synchronize($iMaxChunkSize = 0): bool
        {
            if ($this->chunkSize === null) {
                throw new RuntimeException('NIC synchronization requires a fresh provider inventory.');
            }
            $rows = match (static::KIND) {
                'placement' => self::$sync->placementRows((int) $this->iSourceId),
                'link' => self::$sync->linkRows(static::FAMILY),
                'literal' => self::$sync->literalRows(static::FAMILY),
            };
            if ($rows === null) {
                return true;
            }
            $this->setPreparedRows($rows);
            if (!parent::Collect($this->immediate ? 0 : $this->chunkSize)) {
                throw new RuntimeException('Could not stage the verified NIC inventory.');
            }
            if ($this->immediate) {
                $this->synchronizeImmediate(count($rows));
                return true;
            }
            return parent::Synchronize($iMaxChunkSize);
        }

        /** Run a normal native full load for a verified empty inventory as well. */
        protected function hasRowsToSynchronize(array $rows): bool
        {
            return true;
        }

        protected function replicaKey(array $row): ?string
        {
            return match (static::KIND) {
                'placement' => self::isVdcId($row['provider_resource_id']) ? $row['provider_resource_id'] : null,
                'link' => $row['ipinterface_id'] . '/' . $row['ipaddress_id'],
                'literal' => $row['interface_id'] . '/' . $row['family'] . '/' . $row['address'],
            };
        }

        public function AttributeIsNullified($sAttCode): bool
        {
            return $sAttCode === 'macaddress' || (!in_array($sAttCode, ['prefix_length', 'cloud_prefix_length'], true)
                && parent::AttributeIsNullified($sAttCode));
        }

        /** For a zero interval, native combined import supplies the database's full-load start timestamp. */
        private function synchronizeImmediate(int $count): void
        {
            $csv = $count === 0 ? implode(';', ['primary_key', ...array_keys($this->aFields)]) . "\n"
                : file_get_contents(Utils::GetDataFilePath(get_class($this) . '-1.csv'));
            if ($csv === false || $csv === '') {
                throw new RuntimeException('The verified NIC full-load CSV is missing.');
            }
            if (!self::$waitedForClock) {
                // iTop compares replica timestamps at whole-second precision. A previous run may share this second.
                sleep(1);
                self::$waitedForClock = true;
            }
            $response = self::CallItopViaHttp('/synchro/synchro_import.php?login_mode=' . Utils::GetLoginMode(), [
                'data_source_id' => $this->iSourceId, 'csvdata' => $csv, 'separator' => ';',
                'charset' => $this->GetCharset(), 'synchronize' => '1', 'no_stop_on_import_error' => '0',
                'date_format' => Utils::GetConfigurationValue('date_format', 'Y-m-d H:i:s'), 'output' => 'summary',
            ]);
            $seen = VdcSync::fullLoadRowsSeen($response, (int) $this->iSourceId, $count);
            if ($seen !== $count || self::ParseSynchroImportOutput(strip_tags($response), true) !== '0'
                || $this->ParseSynchroExecOutput($response) !== 0) {
                throw new RuntimeException('Native NIC full-load synchronization failed.');
            }
        }
    }
}

namespace {
    use BR\IonosCloud\Collector\NicFullLoadCollector;

    final class BRIonosNicCollector extends NicFullLoadCollector
    {
        protected const KIND = 'placement';
        protected const DEFINITION = 'IONOS NICs';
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

    final class BRIonosNicIpv4LiteralCollector extends NicFullLoadCollector
    {
        protected const KIND = 'literal';
        protected const FAMILY = 4;
        protected const DEFINITION = 'IONOS NIC IPv4 literals';
    }

    final class BRIonosNicIpv6LiteralCollector extends NicFullLoadCollector
    {
        protected const KIND = 'literal';
        protected const FAMILY = 6;
        protected const DEFINITION = 'IONOS NIC IPv6 literals';
    }
}
