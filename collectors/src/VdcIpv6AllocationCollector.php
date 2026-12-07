<?php

declare(strict_types=1);

namespace BR\IonosCloud\Collector {
    use RuntimeException;
    use Utils;

    require_once __DIR__ . '/InventorySyncCollector.php';
    require_once __DIR__ . '/VdcSync.php';
    require_once __DIR__ . '/NetworkLookup.php';

    /** Synchronize each observed VDC's complete IPv6 allocation through its own native source. */
    abstract class VdcIpv6AllocationCollector extends InventorySyncCollector
    {
        /** @var array<string,string|null> Observed VDC UUIDs and their canonical prefix or explicit withdrawal. */
        private static array $allocations;
        private static string $scope;
        private static int $org;
        private static int $provider;

        /** @var array<string,self> Base instances with their individual native source IDs. */
        private array $sources = [];
        private bool $ready = false;
        private string $uuid;
        private bool $immediateWithdrawal;

        /** Bind the snapshot whose VDCs and allocated blocks were validated before source setup. */
        public static function setContext(array $allocations, string $scope, int $org, int $provider): void
        {
            self::$allocations = [];
            foreach ($allocations as $uuid => $block) {
                if (!self::isVdcId($uuid) || array_key_exists(strtolower($uuid), self::$allocations)
                    || ($block !== null && !is_string($block))) {
                    throw new RuntimeException('Invalid or duplicate VDC IPv6 allocation.');
                }
                self::$allocations[strtolower($uuid)] = $block;
            }
            self::$scope = $scope;
            self::$org = $org;
            self::$provider = $provider;
            parent::setSnapshot([], $scope);
        }

        /** Use the same definition for every VDC while iTop assigns each source its own replica table. */
        public function GetSynchroDataSourceDefinitionFile(): string
        {
            return dirname(__DIR__) . '/json/VdcIpv6AllocationCollector.json';
        }

        /** Keep old and new blocks independently identifiable during replacement. */
        protected function replicaKey(array $row): ?string
        {
            return $this->uuid . '/' . $row['ipobject_id'];
        }

        /** Configure only the VDCs observed on this run, using the native Base source lifecycle. */
        protected function configureDataSource($aPlaceholders): bool
        {
            foreach (self::$allocations as $uuid => $block) {
                $source = new static();
                $source->uuid = $uuid;
                $source->immediateWithdrawal = (int) $aPlaceholders['$full_load_interval$'] === 0;
                parent::setSnapshot([], self::$scope . ' - VDC ' . $uuid);
                $source->initializeSource();
                if (!$source->configureSource($aPlaceholders)) {
                    throw new RuntimeException("Could not configure the IPv6 allocation source for VDC $uuid.");
                }
                $this->sources[$uuid] = $source;
            }
            return true;
        }

        /** Initialize this individual source through the Base on its dedicated instance. */
        private function configureSource(array $placeholders): bool
        {
            return parent::configureDataSource($placeholders);
        }

        /** The provider inventory is ready before iTop creates newly reported parent Clouds. */
        protected function collectSource($iMaxChunkSize = 0): bool
        {
            $this->ready = true;
            return true;
        }

        /** Resolve all Clouds and blocks after their native sources have synchronized. */
        protected function synchronizeSource($iMaxChunkSize = 0): bool
        {
            if (!$this->ready || array_keys($this->sources) !== array_keys(self::$allocations)) {
                throw new RuntimeException('VDC IPv6 synchronization requires a fresh, configured snapshot.');
            }
            $resolver = new VdcResolver();
            $clouds = $blocks = [];
            foreach (self::$allocations as $uuid => $block) {
                $clouds[$uuid] = NetworkLookup::cloud(self::$org, self::$provider, $uuid);
                $blocks[$uuid] = $block === null ? null : $resolver->ipv6Block(self::$org, $block);
            }
            foreach ($this->sources as $uuid => $source) {
                $source->synchronizeAllocation($clouds[$uuid], $blocks[$uuid]);
            }
            return true;
        }

        /** Establish a reported replacement before executing the native withdrawal policy for this VDC. */
        private function synchronizeAllocation(int $cloud, ?int $block): void
        {
            $csv = "primary_key;cloud_id;ipobject_id\n";
            $expectedRows = 0;
            if ($block !== null) {
                $row = ['primary_key' => $this->uuid . '/' . $block, 'cloud_id' => $cloud, 'ipobject_id' => $block];
                parent::setSnapshot([$row], $this->sSourceName);
                if (!parent::collectSource()) {
                    throw new RuntimeException("Could not establish the IPv6 allocation for VDC {$this->uuid}.");
                }
                $csv = file_get_contents(Utils::GetDataFilePath(get_class($this) . '-1.csv'));
                if ($csv === false || $csv === '') {
                    throw new RuntimeException('The native allocation CSV is missing.');
                }
                $expectedRows = 1;
                if ($this->immediateWithdrawal) {
                    // With interval zero, the Base's separate execution establishes the new link without expiring old ones.
                    if (!parent::synchronizeSource()) {
                        throw new RuntimeException("Could not establish the IPv6 allocation for VDC {$this->uuid}.");
                    }
                } else {
                    // iTop expires old links before reconciling new ones. Check the replacement in a native rollback first.
                    $this->fullLoad($csv, $expectedRows, true);
                }
            }

            // With interval zero, last_seen can match the database start time within the same second.
            $seen = $this->fullLoad($csv, $expectedRows);
            if ($this->immediateWithdrawal && $seen > $expectedRows) {
                sleep(1);
                $seen = $this->fullLoad($csv, $expectedRows);
            }
            if ($seen < $expectedRows || ($this->immediateWithdrawal && $seen !== $expectedRows)) {
                throw new RuntimeException("iTop did not confirm the expected IPv6 allocation count for VDC {$this->uuid}.");
            }
        }

        /** Run the public combined import/exec endpoint so iTop expires unseen replicas using its own clock. */
        private function fullLoad(string $csv, int $expectedRows, bool $simulate = false): int
        {
            $response = self::CallItopViaHttp('/synchro/synchro_import.php?login_mode=' . Utils::GetLoginMode(), [
                'data_source_id' => $this->iSourceId, 'csvdata' => $csv, 'separator' => ';',
                'charset' => $this->GetCharset(), 'synchronize' => '1', 'no_stop_on_import_error' => '0',
                'output' => 'summary', 'simulate' => $simulate ? '1' : '0',
            ]);
            $seen = VdcSync::fullLoadRowsSeen($response, (int) $this->iSourceId, $expectedRows);
            if (self::ParseSynchroImportOutput(strip_tags($response), true) !== '0'
                || $this->ParseSynchroExecOutput($response) !== 0) {
                throw new RuntimeException("Native IPv6 allocation synchronization failed for VDC {$this->uuid}.");
            }
            return $seen;
        }
    }
}

namespace {
    /** Use a filesystem-safe class name for the Base CSV lifecycle. */
    final class BRIonosVdcIpv6AllocationCollector extends \BR\IonosCloud\Collector\VdcIpv6AllocationCollector
    {
    }
}
