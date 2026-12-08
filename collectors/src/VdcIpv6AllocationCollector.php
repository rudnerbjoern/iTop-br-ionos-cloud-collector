<?php

/**
 * Synchronize each observed VDC's complete IPv6 allocation through its own native source.
 *
 * @copyright   Copyright (C) 2026 Björn Rudner
 * @license     https://www.gnu.org/licenses/gpl-3.0.en.html
 */

declare(strict_types=1);

namespace BR\IonosCloud\Collector {
    use RuntimeException;
    use Throwable;
    use Utils;

    require_once __DIR__ . '/InventorySyncCollector.php';
    require_once __DIR__ . '/VdcSync.php';
    require_once __DIR__ . '/NetworkLookup.php';

    /**
     * Synchronize each observed VDC's complete IPv6 allocation through its own native source.
     *
     * Responsibilities:
     *  - Run a native source for each VDC's observed IPv6 block allocation.
     *
     * Notes:
     *  - Each source uses the same definition with a separate native replica table.
     */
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
        /** A failed parent withholds dependent shared sources after independent VDCs finish. */
        private bool $complete = true;
        private string $uuid;
        private bool $immediateWithdrawal;

        /**
         * Bind the snapshot whose VDCs and allocated blocks were validated before source setup.
         *
         * @param array<string,?string> $allocations VDC UUIDs mapped to their observed IPv6 prefixes, or null for a released prefix.
         * @param string $scope Full source name prefix shared by per-VDC definitions.
         * @param int $org ID of the customer organization owning the VDCs and IPv6 blocks.
         * @param int $provider ID of the Cloud provider organization.
         * @return void
         * @throws RuntimeException If an allocation has an invalid or duplicate VDC identity or an invalid value type.
         */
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

        /**
         * Use the same definition for every VDC while iTop assigns each source its own replica table.
         *
         * @return string Absolute path to the VDC IPv6 allocation source definition.
         */
        public function GetSynchroDataSourceDefinitionFile(): string
        {
            return dirname(__DIR__) . '/json/VdcIpv6AllocationCollector.json';
        }

        /**
         * Keep old and new blocks independently identifiable during replacement.
         *
         * @param array $row Allocation row containing the TeemIP block reference.
         * @return string VDC UUID and block ID joined by a slash.
         */
        protected function replicaKey(array $row): ?string
        {
            return $this->uuid . '/' . $row['ipobject_id'];
        }

        /**
         * Prepare observed VDCs, or refresh existing scoped definitions during configuration only.
         *
         * @param array<string,mixed> $aPlaceholders Base source template substitutions, including the full-load interval.
         * @return bool True after all candidate sources have been considered. Per-VDC failures are recorded separately.
         */
        protected function configureDataSource($aPlaceholders): bool
        {
            $prefix = self::$scope . ' - VDC ';
            $parents = Utils::ReadBooleanParameter('configure_only', false)
                ? SourceDefinitions::parentIds($prefix)
                : array_keys(self::$allocations);
            foreach ($parents as $uuid) {
                try {
                    $source = new static();
                    $source->uuid = $uuid;
                    $source->immediateWithdrawal = (int) $aPlaceholders['$full_load_interval$'] === 0;
                    parent::setSnapshot([], $prefix . $uuid);
                    $source->initializeSource();
                    if (!$source->configureSource($aPlaceholders)) {
                        throw new RuntimeException('Native source configuration failed.');
                    }
                    if ($source->iSourceId !== null || isset(self::$allocations[$uuid])) {
                        $this->sources[$uuid] = $source;
                    }
                } catch (Throwable $error) {
                    $this->complete = false;
                    SourceFailures::report("VDC IPv6 allocation $uuid: " . $error->getMessage());
                }
            }
            return true;
        }

        /**
         * Initialize this individual source through the Base on its dedicated instance.
         *
         * @param array<string,mixed> $placeholders Template substitutions for this VDC-specific source.
         * @return bool Result of configuring this individual source through the Base.
         */
        private function configureSource(array $placeholders): bool
        {
            return parent::configureDataSource($placeholders);
        }

        /**
         * The provider inventory is ready before iTop creates newly reported parent Clouds.
         *
         * @param int $iMaxChunkSize Base chunk limit. Per-VDC allocation loads contain at most one assignment.
         * @return bool True once the fresh allocation snapshot is ready for synchronization.
         */
        protected function collectSource($iMaxChunkSize = 0): bool
        {
            $this->ready = true;
            return true;
        }

        /**
         * Resolve all Clouds and blocks after their native sources have synchronized.
         *
         * @param int $iMaxChunkSize Base chunk limit. Each allocation is handled as its own full load.
         * @return bool True when every configured VDC allocation was prepared and synchronized successfully.
         * @throws RuntimeException If synchronization starts without a fresh, configured snapshot.
         */
        protected function synchronizeSource($iMaxChunkSize = 0): bool
        {
            if (!$this->ready) {
                throw new RuntimeException('VDC IPv6 synchronization requires a fresh, configured snapshot.');
            }
            $resolver = new VdcResolver();
            foreach ($this->sources as $uuid => $source) {
                try {
                    $cloud = NetworkLookup::cloud(self::$org, self::$provider, $uuid);
                    $prefix = self::$allocations[$uuid];
                    $block = $prefix === null ? null : $resolver->ipv6Block(self::$org, $prefix);
                    $source->synchronizeAllocation($cloud, $block);
                } catch (Throwable $error) {
                    $this->complete = false;
                    SourceFailures::report("VDC IPv6 allocation $uuid: " . $error->getMessage());
                }
            }
            return $this->complete;
        }

        /**
         * Establish a reported replacement before executing the native withdrawal policy for this VDC.
         *
         * @param int $cloud Native iTop ID of the Cloud owning the allocation.
         * @param int|null $block Native IPv6 block ID, or null to submit an empty allocation for withdrawal.
         * @return void
         * @throws RuntimeException If native collection, loading or confirmation of the expected assignment fails.
         */
        private function synchronizeAllocation(int $cloud, ?int $block): void
        {
            $csv = "primary_key;cloud_id;ipobject_id\n";
            $expectedRows = 0;
            if ($block !== null) {
                $row = ['primary_key' => $this->uuid . '/' . $block, 'cloud_id' => $cloud, 'ipobject_id' => $block];
                $this->setPreparedRows([$row]);
                if (!parent::collectSource()) {
                    throw new RuntimeException("Could not establish the IPv6 allocation for VDC {$this->uuid}.");
                }
                $csv = file_get_contents(Utils::GetDataFilePath(get_class($this) . '-1.csv'));
                if ($csv === false || $csv === '') {
                    throw new RuntimeException('The native allocation CSV is missing.');
                }
                $expectedRows = 1;
                $this->activateSource();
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

        /**
         * Run the public combined import/exec endpoint so iTop expires unseen replicas using its own clock.
         *
         * @param string $csv Native semicolon-separated full-load contents including the header.
         * @param int $expectedRows Number of data rows submitted, excluding the header.
         * @param bool $simulate Run the import and execution in simulation mode when true.
         * @return int Replica count reported as touched since the last synchronization.
         * @throws RuntimeException If the native response or import and execution statistics fail validation.
         */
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
    /**
     * Combodo Base entry point for VDC IPv6 allocation links.
     *
     * Responsibilities:
     *  - Expose per-VDC IPv6 allocation synchronization in the Base launch sequence.
     *
     * Notes:
     *  - The global class name is used in CSV filenames.
     */
    final class BRIonosVdcIpv6AllocationCollector extends \BR\IonosCloud\Collector\VdcIpv6AllocationCollector
    {
    }
}
