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

    require_once __DIR__.'/InventorySyncCollector.php';
    require_once __DIR__.'/VdcSync.php';
    require_once __DIR__.'/NetworkLookup.php';

    /**
     * Synchronize each observed VDC's complete IPv6 allocation through its own native source.
     *
     * Responsibilities:
     *  - Run a native source for each VDC's observed IPv6 block allocation.
     *
     * Notes:
     *  - Each source uses the same definition with a separate native replica table.
     * @phpstan-consistent-constructor
     *
     * @since 0.3.0
     */
    abstract class VdcIpv6AllocationCollector extends InventorySyncCollector
    {
        /** @var array<string,string|null> Observed VDC UUIDs and their canonical prefix or explicit withdrawal. */
        private static array $aAllocations;
        private static string $sScope;
        private static int $iOrg;
        private static int $iProvider;

        /** @var array<string,self> Base instances with their individual native source IDs. */
        private array $aSources = [];
        private bool $bReady = false;
        /** A failed parent withholds dependent shared sources after independent VDCs finish. */
        private bool $bComplete = true;
        private string $sUuid;
        private bool $bImmediateWithdrawal;

        /**
         * Bind the snapshot whose VDCs and allocated blocks were validated before source setup.
         *
         * @param array<string,mixed> $aAllocations VDC UUIDs mapped to their observed IPv6 prefixes, or null for a
         *     released prefix.
         * @param string $sScope Full source name prefix shared by per-VDC definitions.
         * @param int $iOrg ID of the customer organization owning the VDCs and IPv6 blocks.
         * @param int $iProvider ID of the Cloud provider organization.
         * @return void
         * @throws RuntimeException If an allocation has an invalid or duplicate VDC identity or an invalid value type.
         */
        public static function SetContext(array $aAllocations, string $sScope, int $iOrg, int $iProvider): void
        {
            self::$aAllocations = [];
            foreach ($aAllocations as $uuid => $block) {
                if (
                    !self::IsVdcId($uuid) || array_key_exists(strtolower($uuid), self::$aAllocations)
                    || ($block !== null && !is_string($block))
                ) {
                    throw new RuntimeException('Invalid or duplicate VDC IPv6 allocation.');
                }
                self::$aAllocations[strtolower($uuid)] = $block;
            }
            self::$sScope = $sScope;
            self::$iOrg = $iOrg;
            self::$iProvider = $iProvider;
            parent::SetSnapshot([], $sScope);
        }

        /**
         * Use the same definition for every VDC while iTop assigns each source its own replica table.
         *
         * @return string Absolute path to the VDC IPv6 allocation source definition.
         */
        public function GetSynchroDataSourceDefinitionFile(): string
        {
            return dirname(__DIR__).'/json/VdcIpv6AllocationCollector.json';
        }

        /**
         * Keep old and new blocks independently identifiable during replacement.
         *
         * @param array<array-key, mixed> $aRow Allocation row containing the TeemIP block reference.
         * @return string VDC UUID and block ID joined by a slash.
         */
        protected function ReplicaKey(array $aRow): ?string
        {
            return $this->sUuid.'/'.$aRow['ipobject_id'];
        }

        /**
         * Prepare observed VDCs, or refresh existing scoped definitions during configuration only.
         *
         * @param array<string,mixed> $aPlaceholders Base source template substitutions, including the full-load
         *     interval.
         * @return bool True after all candidate sources have been considered. Per-VDC failures are recorded separately.
         */
        protected function ConfigureDataSource($aPlaceholders): bool
        {
            $prefix = self::$sScope.' - VDC ';
            $parents = Utils::ReadBooleanParameter('configure_only', false)
                ? SourceDefinitions::ParentIds($prefix)
                : array_keys(self::$aAllocations);
            foreach ($parents as $uuid) {
                try {
                    $source = new static();
                    $source->sUuid = $uuid;
                    $source->bImmediateWithdrawal = (int) $aPlaceholders['$full_load_interval$'] === 0;
                    parent::SetSnapshot([], $prefix.$uuid);
                    $source->InitializeSource();
                    if (!$source->ConfigureSource($aPlaceholders)) {
                        throw new RuntimeException('Native source configuration failed.');
                    }
                    if ($source->iSourceId !== null || isset(self::$aAllocations[$uuid])) {
                        $this->aSources[$uuid] = $source;
                    }
                } catch (Throwable $error) {
                    $this->bComplete = false;
                    SourceFailures::Report("VDC IPv6 allocation $uuid: ".Diagnostics::Failure($error));
                }
            }
            return true;
        }

        /**
         * Initialize this individual source through the Base on its dedicated instance.
         *
         * @param array<string,mixed> $aPlaceholders Template substitutions for this VDC-specific source.
         * @return bool Result of configuring this individual source through the Base.
         */
        private function ConfigureSource(array $aPlaceholders): bool
        {
            return parent::ConfigureDataSource($aPlaceholders);
        }

        /**
         * The provider inventory is ready before iTop creates newly reported parent Clouds.
         *
         * @param int $iMaxChunkSize Base chunk limit. Per-VDC allocation loads contain at most one assignment.
         * @return bool True once the fresh allocation snapshot is ready for synchronization.
         */
        protected function CollectSource($iMaxChunkSize = 0): bool
        {
            $this->bReady = true;
            return true;
        }

        /**
         * Resolve all Clouds and blocks after their native sources have synchronized.
         *
         * @param int $iMaxChunkSize Base chunk limit. Each allocation is handled as its own full load.
         * @return bool True when every configured VDC allocation was prepared and synchronized successfully.
         * @throws RuntimeException If synchronization starts without a fresh, configured snapshot.
         */
        protected function SynchronizeSource($iMaxChunkSize = 0): bool
        {
            if (!$this->bReady) {
                throw new RuntimeException('VDC IPv6 synchronization requires a fresh, configured snapshot.');
            }
            $resolver = new VdcResolver();
            foreach ($this->aSources as $uuid => $source) {
                try {
                    $cloud = NetworkLookup::Cloud(self::$iOrg, self::$iProvider, $uuid);
                    $prefix = self::$aAllocations[$uuid];
                    $block = $prefix === null ? null : $resolver->Ipv6Block(self::$iOrg, $prefix);
                    $source->SynchronizeAllocation($cloud, $block);
                } catch (Throwable $error) {
                    $this->bComplete = false;
                    SourceFailures::Report("VDC IPv6 allocation $uuid: ".Diagnostics::Failure($error));
                }
            }
            return $this->bComplete;
        }

        /**
         * Establish a reported replacement before executing the native withdrawal policy for this VDC.
         *
         * @param int $iCloud Native iTop ID of the Cloud owning the allocation.
         * @param int|null $block Native IPv6 block ID, or null to submit an empty allocation for withdrawal.
         * @return void
         * @throws RuntimeException If native collection, loading or confirmation of the expected assignment fails.
         */
        private function SynchronizeAllocation(int $iCloud, ?int $block): void
        {
            $csv = "primary_key;cloud_id;ipobject_id\n";
            $expectedRows = 0;
            if ($block !== null) {
                $row = ['primary_key' => $this->sUuid.'/'.$block, 'cloud_id' => $iCloud, 'ipobject_id' => $block];
                $this->SetPreparedRows([$row]);
                if (!parent::CollectSource()) {
                    throw new RuntimeException("Could not establish the IPv6 allocation for VDC {$this->sUuid}.");
                }
                $csv = file_get_contents(Utils::GetDataFilePath(get_class($this).'-1.csv'));
                if ($csv === false || $csv === '') {
                    throw new RuntimeException('The native allocation CSV is missing.');
                }
                $expectedRows = 1;
                $this->ActivateSource();
                if ($this->bImmediateWithdrawal) {
                    // With interval zero, the Base's separate execution establishes the new link without expiring old
                    // ones.
                    if (!parent::SynchronizeSource()) {
                        throw new RuntimeException("Could not establish the IPv6 allocation for VDC {$this->sUuid}.");
                    }
                } else {
                    // iTop expires old links before reconciling new ones. Check the replacement in a native rollback
                    // first.
                    $this->FullLoad($csv, $expectedRows, true);
                }
            }

            // With interval zero, last_seen can match the database start time within the same second.
            $seen = $this->FullLoad($csv, $expectedRows);
            if ($this->bImmediateWithdrawal && $seen > $expectedRows) {
                sleep(1);
                $seen = $this->FullLoad($csv, $expectedRows);
            }
            if ($seen < $expectedRows || ($this->bImmediateWithdrawal && $seen !== $expectedRows)) {
                throw new RuntimeException(
                    "iTop did not confirm the expected IPv6 allocation count for VDC {$this->sUuid}."
                );
            }
        }

        /**
         * Run the public combined import/exec endpoint so iTop expires unseen replicas using its own clock.
         *
         * @param string $sCsv Native semicolon-separated full-load contents including the header.
         * @param int $iExpectedRows Number of data rows submitted, excluding the header.
         * @param bool $bSimulate Run the import and execution in simulation mode when true.
         * @return int Replica count reported as touched since the last synchronization.
         * @throws RuntimeException If the native response or import and execution statistics fail validation.
         */
        private function FullLoad(string $sCsv, int $iExpectedRows, bool $bSimulate = false): int
        {
            $response = self::CallItopViaHttp('/synchro/synchro_import.php?login_mode='.Utils::GetLoginMode(), [
                'data_source_id' => $this->iSourceId, 'csvdata' => $sCsv, 'separator' => ';',
                'charset' => $this->GetCharset(), 'synchronize' => '1', 'no_stop_on_import_error' => '0',
                'output' => 'summary', 'simulate' => $bSimulate ? '1' : '0',
            ]);
            $seen = VdcSync::FullLoadRowsSeen($response, (int) $this->iSourceId, $iExpectedRows);
            if (
                self::ParseSynchroImportOutput(strip_tags($response), true) !== '0'
                || $this->ParseSynchroExecOutput($response) !== 0
            ) {
                throw new RuntimeException("Native IPv6 allocation synchronization failed for VDC {$this->sUuid}.");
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
     *
     * @since 0.3.0
     */
    final class BRIonosVdcIpv6AllocationCollector extends \BR\IonosCloud\Collector\VdcIpv6AllocationCollector
    {
    }
}
