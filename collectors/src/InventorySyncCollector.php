<?php

/**
 * Share the native CSV and data source lifecycle for complete IONOS inventories.
 *
 * @copyright   Copyright (C) 2026 Björn Rudner
 * @license     https://www.gnu.org/licenses/gpl-3.0.en.html
 */

declare(strict_types=1);

namespace BR\IonosCloud\Collector;

use Collector;
use RestClient;
use RuntimeException;
use Utils;

require_once __DIR__ . '/SourceFailures.php';
require_once __DIR__ . '/SourceDefinitions.php';

/**
 * Shared native synchronization lifecycle for validated IONOS inventories.
 *
 * Responsibilities:
 *  - Validate rows against the configured source columns and replica key.
 *  - Coordinate source initialization, CSV collection and native synchronization.
 *
 * Notes:
 *  - First use and an empty refresh depend on the verified inventory supplied by the concrete collector.
 */
abstract class InventorySyncCollector extends Collector
{
    /** @var array<class-string,array{name:string,rows:list<array>,error:?string,withholdEmpty:bool}> Snapshot per registered collector. */
    private static array $contexts = [];

    /** Sources with verified whole-inventory coverage can apply native immediate expiry. */
    protected const COMPLETE_FULL_LOAD = false;

    /** Whether to import and execute this snapshot in one native request. */
    private bool $immediateFullLoad = false;

    /** @var array Placeholders supplied by Base for this concrete source and installation. */
    private array $placeholders = [];

    /** Permit native creation only for a synchronization with verified output. */
    private bool $allowCreation = false;

    /** Base can request the conversion again immediately before upload. */
    private bool $processed = false;

    /** Share iTop's one-second timestamp boundary across full loads in this run. */
    private static bool $waitedForClock = false;

    /** @var int Index of the next validated row. */
    private int $position = 0;

    /** @var bool Whether this process successfully collected all currently prepared rows. */
    private bool $collected = false;

    /**
     * Accept a complete snapshot or an empty configuration-only context.
     *
     * @param list<array<string,string|int|null>> $rows Validated records for this source.
     * @param string $sourceName Full name of the native synchronization source.
     * @param string|null $error Coverage error to report when this source reaches its synchronization phase.
     * @return void
     * @throws \RuntimeException The source name or snapshot format is invalid.
     */
    protected static function setSnapshot(array $rows, string $sourceName, ?string $error = null): void
    {
        if (!array_is_list($rows) || trim($sourceName) === '' || $sourceName !== trim($sourceName)) {
            throw new RuntimeException('Invalid IONOS synchronization context.');
        }
        self::$contexts[static::class] = ['name' => $sourceName, 'rows' => $error === null ? $rows : [],
            'error' => $error, 'withholdEmpty' => false];
    }

    /**
     * Preserve existing replicas when missing optional evidence yields no rows; verified rows remain importable.
     *
     * @return void
     */
    final public static function withholdEmptyLoad(): void
    {
        self::$contexts[static::class]['withholdEmpty'] = true;
    }

    /**
     * Return the expected native replica key for a row, or null if its provider identity is invalid.
     *
     * @param array $row Candidate source row containing the identity columns declared by this collector.
     * @return string|null Expected native replica key, or null for invalid provider identity.
     */
    abstract protected function replicaKey(array $row): ?string;

    /**
     * Recognize an IONOS VDC UUID.
     *
     * @param mixed $id Unvalidated Cloud identifier from a source row.
     * @return bool True for a UUID in the provider's VDC identifier format.
     */
    protected static function isVdcId(mixed $id): bool
    {
        return is_string($id) && preg_match('/^[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}$/Di', $id) === 1;
    }

    /**
     * Let the Base reach independent sources even if a definition or its inventory is invalid.
     *
     * @return void
     * @throws \RuntimeException If the launch sequence did not register this source.
     */
    final public function Init(): void
    {
        SourceFailures::run(static::class, 'initialization', $this->initializeSource(...));
    }

    /**
     * Configure this native source and finish an explicitly configuration-only run at its final source.
     *
     * @param array $placeholders Configured replacements for native source definition placeholders.
     * @return bool True to let Base advance after recording the source configuration outcome.
     * @throws \RuntimeException If the source is unregistered or the final configuration check reports failures.
     */
    final public function InitSynchroDataSource($placeholders): bool
    {
        SourceFailures::run(
            static::class,
            'configuration',
            /**
             * Configure this source within its isolated failure handler.
             *
             * @return bool Result of configuring this native source.
             */
            fn () => $this->configureDataSource($placeholders)
        );
        if (Utils::ReadBooleanParameter('configure_only', false)) {
            SourceFailures::finish(static::class);
        }
        return true;
    }

    /**
     * Let the Base finish staging other sources if this source cannot collect its rows.
     *
     * @param int $iMaxChunkSize Maximum rows per CSV chunk. Zero requests an unbounded chunk.
     * @return bool True to let Base advance after recording the source collection outcome.
     * @throws \RuntimeException If the launch sequence did not register this source.
     */
    final public function Collect($iMaxChunkSize = 0): bool
    {
        SourceFailures::run(
            static::class,
            'collection',
            /**
             * Collect this source using the requested CSV chunk size.
             *
             * @return bool Result of collecting this source's rows.
             */
            fn () => $this->collectSource($iMaxChunkSize)
        );
        return true;
    }

    /**
     * Keep native synchronization ordered and deliver the aggregate outcome to the Base CLI.
     *
     * @param int $iMaxChunkSize Maximum rows per CSV chunk. Zero requests an unbounded chunk.
     * @return bool True after the phase is processed and any final failure check succeeds.
     * @throws \RuntimeException If the source is unregistered or the final phase reports accumulated failures.
     */
    final public function Synchronize($iMaxChunkSize = 0): bool
    {
        SourceFailures::run(
            static::class,
            'synchronization',
            /**
             * Synchronize this source within its isolated failure handler.
             *
             * @return bool Result of synchronizing the staged source.
             */
            fn () => $this->synchronizeSource($iMaxChunkSize)
        );
        SourceFailures::finish(static::class);
        return true;
    }

    /**
     * Initialize the native field map and check every row before the Base can configure iTop.
     *
     * @return void
     * @throws \RuntimeException The configured columns or replica keys disagree with the source rows.
     */
    protected function initializeSource(): void
    {
        parent::Init();
        $this->validateRows(self::$contexts[static::class]['rows']);
    }

    /**
     * Replace a configured source's snapshot once prerequisite sources have synchronized.
     *
     * @param array $rows Validated rows for this synchronization source.
     * @return void
     * @throws \RuntimeException A row fails column or replica identity validation.
     */
    protected function setPreparedRows(array $rows): void
    {
        $this->validateRows($rows);
        self::setSnapshot($rows, $this->sSourceName);
    }

    /**
     * Return the CSV columns managed by this source in the installed data model.
     *
     * @return array<string,true> Expected CSV column names indexed as a set, including primary_key.
     */
    protected function importColumns(): array
    {
        $columns = ['primary_key' => true];
        foreach ($this->aFields as $code => $field) {
            if (($field['update'] || $field['reconcile']) && !$this->AttributeIsOptional($code)) {
                $columns += array_fill_keys($field['columns'], true);
            }
        }
        return $columns;
    }

    /**
     * Verify the exact source columns and require a unique, consistent replica key for every row.
     *
     * @param array $rows Validated rows for this synchronization source.
     * @return void
     * @throws \RuntimeException A row has missing or extra columns, a mismatched key or a duplicate identity.
     */
    private function validateRows(array $rows): void
    {
        $fields = $this->importColumns();
        $seen = [];
        foreach ($rows as $row) {
            if (!is_array($row) || array_diff_key($fields, $row) || array_diff_key($row, $fields)
                || !is_string($row['primary_key']) || $row['primary_key'] !== $this->replicaKey($row)
                || isset($seen[strtolower($row['primary_key'])])) {
                throw new RuntimeException('The inventory has inconsistent columns or replica identities.');
            }
            $seen[strtolower($row['primary_key'])] = true;
        }
    }

    /**
     * Render the data source with exactly the attributes installed in the target.
     *
     * @param array $aPlaceHolders Base template substitutions, including the full-load interval when set.
     * @return string Native JSON source definition with its effective placeholders and attributes.
     * @throws \RuntimeException The synchronization context is missing or its full-load interval is invalid.
     * @throws \JsonException If the native source definition cannot be decoded or encoded.
     */
    public function GetSynchroDataSourceDefinition($aPlaceHolders = []): string
    {
        $context = self::$contexts[static::class] ?? throw new RuntimeException('IONOS synchronization context is missing.');
        $this->sSynchroDataSourceDefinitionFile = $this->GetSynchroDataSourceDefinitionFile();
        $definition = json_decode(file_get_contents($this->sSynchroDataSourceDefinitionFile), true, flags: JSON_THROW_ON_ERROR);
        $intervalKey = $definition['full_load_periodicity'];
        if (isset($aPlaceHolders[$intervalKey])) {
            $seconds = filter_var($aPlaceHolders[$intervalKey], FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
            if ($seconds === false) {
                throw new RuntimeException('The full load interval must be a nonnegative number of seconds.');
            }
            $definition['full_load_periodicity'] = (string) $seconds;
        }
        $definition['name'] = $context['name'];
        $definition['user_id'] = (int) ($aPlaceHolders['$synchro_user$'] ?? 0);
        $definition['notify_contact_id'] = (int) ($aPlaceHolders['$contact_to_notify$'] ?? 0);
        return json_encode($definition, JSON_THROW_ON_ERROR);
    }

    /**
     * Return the collector version packaged alongside the Base.
     *
     * @return string Packaged release version, or development when the version file is absent.
     */
    public function GetVersion(): string
    {
        $path = dirname(__DIR__) . '/VERSION';
        return is_file($path) ? trim(file_get_contents($path)) : 'development';
    }

    /**
     * Read the effective expiry interval once the Base has applied the operator's placeholders.
     *
     * @param array $placeholders Configured replacements for native source definition placeholders.
     * @return bool True for a deferred new source, otherwise the Base configuration result.
     */
    protected function configureDataSource($placeholders): bool
    {
        $this->immediateFullLoad = static::COMPLETE_FULL_LOAD && (string) ($placeholders['$full_load_interval$'] ?? '') === '0';
        $this->placeholders = $placeholders;
        $context = self::$contexts[static::class];
        $this->sSourceName = $context['name'];
        if (!SourceDefinitions::exists($this->sSourceName)) {
            return true;
        }
        return parent::InitSynchroDataSource($placeholders);
    }

    /**
     * Whether all inventory required to establish this new source was available.
     *
     * @return bool True by default. Subclasses can require additional evidence for first use.
     */
    protected function canCreateSource(): bool
    {
        return true;
    }

    /**
     * Configure a missing source at the point where a concrete worker has rows ready for import.
     *
     * @return void
     * @throws \RuntimeException First use lacks a verified row or the native source could not be activated.
     */
    final protected function activateSource(): void
    {
        if ($this->iSourceId !== null) {
            return;
        }
        if (self::$contexts[static::class]['rows'] === [] || Utils::ReadBooleanParameter('configure_only', false)) {
            throw new RuntimeException("First use of {$this->sSourceName} requires a regular import with data.");
        }
        $this->allowCreation = true;
        try {
            if (!parent::InitSynchroDataSource($this->placeholders) || $this->iSourceId === null) {
                throw new RuntimeException("Cannot activate IONOS synchronization source {$this->sSourceName}.");
            }
        } finally {
            $this->allowCreation = false;
        }
    }

    /**
     * Respect a manual deletion between target discovery and the Base configuration pass.
     *
     * @param array $aSourceDefinition Native source definition including its managed attribute metadata.
     * @param string $sComment Audit comment passed to the native source operation.
     * @return int|false|null Native ID on creation, false on failure, or null while creation is withheld.
     */
    protected function CreateSynchroDataSource($aSourceDefinition, $sComment)
    {
        return $this->allowCreation ? parent::CreateSynchroDataSource($aSourceDefinition, $sComment) : null;
    }

    /**
     * Clear old Base CSV chunks and refuse to continue if any survived the cleanup.
     *
     * @return bool True after resetting iteration and clearing earlier CSV chunks.
     * @throws \RuntimeException A CSV chunk from a previous run survives cleanup.
     */
    protected function Prepare(): bool
    {
        $this->position = 0;
        $this->collected = false;
        $this->processed = false;
        parent::Prepare();
        foreach (['-*.csv', '.raw-*.csv'] as $pattern) {
            if (glob(Utils::GetDataFilePath(get_class($this) . $pattern)) !== []) {
                throw new RuntimeException('Could not clear the previous IONOS import files.');
            }
        }
        return true;
    }

    /**
     * Return the next validated row or signal the end of this snapshot.
     *
     * @return array|false Next source row, or false when the snapshot has been exhausted.
     */
    protected function Fetch(): array|false
    {
        return self::$contexts[static::class]['rows'][$this->position++] ?? false;
    }

    /**
     * Record success only after the Base has written and closed all chunks.
     *
     * @param int $iMaxChunkSize Maximum rows per CSV chunk. Zero requests an unbounded chunk.
     * @return bool True if Base finished writing the source's CSV chunks.
     */
    protected function collectSource($iMaxChunkSize = 0): bool
    {
        $this->collected = parent::Collect($this->immediateFullLoad ? 0 : $iMaxChunkSize);
        return $this->collected;
    }

    /**
     * Synchronize fresh chunks and apply the source policy to verified empty full loads.
     *
     * @param int $iMaxChunkSize Maximum rows per CSV chunk. Zero requests an unbounded chunk.
     * @return bool True when import succeeds or an empty or unverified load is withheld.
     * @throws \RuntimeException Collection failed, a required scope was incomplete or native synchronization failed.
     */
    protected function synchronizeSource($iMaxChunkSize = 0): bool
    {
        if (!$this->collected) {
            throw new RuntimeException('IONOS synchronization requires a successful collection in this process.');
        }
        $context = self::$contexts[static::class];
        if ($context['error'] !== null) {
            throw new RuntimeException($context['error']);
        }
        $rows = $context['rows'];
        if (!$this->hasRowsToSynchronize($rows) || ($rows === [] && ($context['withholdEmpty'] || $this->iSourceId === null))) {
            return true;
        }
        if ($rows !== [] && $this->MustProcessBeforeSynchro()) {
            $this->DoProcessBeforeSynchro();
            if (!$this->hasPreparedOutput()) {
                // All observations were rejected during placement. This is not a confirmed withdrawal.
                return true;
            }
        }
        if ($this->iSourceId === null && !$this->canCreateSource()) {
            return true;
        }
        $this->activateSource();
        if ($this->immediateFullLoad) {
            $this->synchronizeImmediate(count($rows));
            return true;
        }
        if (!parent::Synchronize($iMaxChunkSize)) {
            throw new RuntimeException('IONOS synchronization failed.');
        }
        return true;
    }

    /**
     * Resolve target references once, before first-use activation and Base upload.
     *
     * @return void
     */
    protected function DoProcessBeforeSynchro(): void
    {
        if (!$this->processed && self::$contexts[static::class]['rows'] !== []) {
            parent::DoProcessBeforeSynchro();
            $this->processed = true;
        }
    }

    /**
     * A processed chunk with only a header contains no importable rows.
     *
     * @return bool True if any processed chunk contains at least one data row.
     * @throws \RuntimeException Processed chunks or their headers are missing or unreadable.
     */
    private function hasPreparedOutput(): bool
    {
        $chunks = glob(Utils::GetDataFilePath(get_class($this) . '-*.csv'));
        if (!$chunks) {
            throw new RuntimeException('Missing processed IONOS inventory chunks.');
        }
        foreach ($chunks as $chunk) {
            $file = fopen($chunk, 'rb');
            if ($file === false) {
                throw new RuntimeException('Cannot read processed IONOS inventory.');
            }
            try {
                // The native CSV header contains attribute codes only.
                if (fgets($file) === false) {
                    throw new RuntimeException('Missing processed IONOS inventory header.');
                }
                if (fgetc($file) !== false) {
                    return true;
                }
            } finally {
                fclose($file);
            }
        }
        return false;
    }

    /**
     * For a zero interval, native combined import supplies the database's full-load start timestamp.
     *
     * @param int $count Expected number of rows in this complete source snapshot.
     * @return void
     * @throws \RuntimeException The full-load CSV is missing or iTop reports an inconsistent or failed import.
     */
    private function synchronizeImmediate(int $count): void
    {
        $csv = $count === 0 ? implode(';', array_keys($this->importColumns())) . "\n"
            : file_get_contents(Utils::GetDataFilePath(get_class($this) . '-1.csv'));
        if ($csv === false || $csv === '') {
            throw new RuntimeException('The verified full-load CSV is missing.');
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
            throw new RuntimeException('Native full-load synchronization failed.');
        }
    }

    /**
     * An existing source also receives confirmed empty inventories under its configured policy.
     *
     * @param array $rows Validated rows for this synchronization source.
     * @return bool True by default, including for a verified empty inventory.
     */
    protected function hasRowsToSynchronize(array $rows): bool
    {
        return true;
    }

    /**
     * Correct any unmanaged attribute that the target still marks for update or reconciliation.
     * iTop enables all writable attributes when it initially generates a source's attribute list.
     *
     * @param array $expected Source definition required by the active collector.
     * @param array $current Source definition currently installed in iTop.
     * @return bool True if the native definition matches and all unmanaged attributes are disabled.
     * @throws \RuntimeException An existing source of the same name targets a different iTop class.
     */
    protected function DataSourcesAreEquivalent($expected, $current): bool
    {
        if (($current['scope_class'] ?? null) !== $expected['scope_class']) {
            throw new RuntimeException('The IONOS source name is already assigned to a different target class.');
        }
        $managed = array_column($expected['attribute_list'], 'attcode');
        foreach ($current['attribute_list'] as $attribute) {
            if (!in_array($attribute['attcode'], $managed, true)
                && (!empty($attribute['update']) || !empty($attribute['reconcile']))) {
                return false;
            }
        }
        return parent::DataSourcesAreEquivalent($expected, $current);
    }

    /**
     * Explicitly disable unmanaged fields in the current source.
     *
     * @param array $current Generated native SynchroAttribute metadata for this source.
     * @param array $expected Managed attributes declared by the collector.
     * @param string $comment Audit comment for native synchronization attribute updates.
     * @param RestClient|null $client Optional native REST client passed to the Base implementation.
     * @return bool True when Base applied the managed and disabled attribute settings.
     */
    protected function UpdateSDSAttributes($current, $expected, $comment, ?RestClient $client = null): bool
    {
        $managed = array_column($expected, 'attcode');
        foreach ($current as $attribute) {
            if (!in_array($attribute['attcode'], $managed, true)
                && (($attribute['update'] ?? null) != '0' || ($attribute['reconcile'] ?? null) != '0')) {
                $expected[] = [
                    'attcode' => $attribute['attcode'], 'finalclass' => $attribute['finalclass'],
                    'update' => '0', 'reconcile' => '0',
                ];
            }
        }
        return parent::UpdateSDSAttributes($current, $expected, $comment, $client);
    }
}
