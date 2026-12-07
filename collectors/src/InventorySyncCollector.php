<?php

/** Share the native CSV and data source lifecycle for complete IONOS inventories. */

declare(strict_types=1);

namespace BR\IonosCloud\Collector;

use Collector;
use RestClient;
use RuntimeException;
use Utils;

require_once __DIR__ . '/SourceFailures.php';

/** Manage the declared attributes of one target class from validated source rows. */
abstract class InventorySyncCollector extends Collector
{
    /** @var array<class-string,array{name:string,rows:list<array>,error:?string}> Snapshot per registered collector. */
    private static array $contexts = [];

    /** Sources with verified whole-inventory coverage can apply native immediate expiry. */
    protected const COMPLETE_FULL_LOAD = false;

    /** Whether to import and execute this snapshot in one native request. */
    private bool $immediateFullLoad = false;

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
     * @param string|null $error Coverage error to report when this source reaches its synchronization phase.
     */
    protected static function setSnapshot(array $rows, string $sourceName, ?string $error = null): void
    {
        if (!array_is_list($rows) || trim($sourceName) === '' || $sourceName !== trim($sourceName)) {
            throw new RuntimeException('Invalid IONOS synchronization context.');
        }
        self::$contexts[static::class] = ['name' => $sourceName, 'rows' => $error === null ? $rows : [], 'error' => $error];
    }

    /** Return the expected native replica key for a row, or null if its provider identity is invalid. */
    abstract protected function replicaKey(array $row): ?string;

    /** Recognize an IONOS VDC UUID. */
    protected static function isVdcId(mixed $id): bool
    {
        return is_string($id) && preg_match('/^[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}$/Di', $id) === 1;
    }

    /** Let the Base reach independent sources even if a definition or its inventory is invalid. */
    final public function Init(): void
    {
        SourceFailures::run(static::class, 'initialization', $this->initializeSource(...));
    }

    /** Configure this native source and finish an explicitly configuration-only run at its final source. */
    final public function InitSynchroDataSource($placeholders): bool
    {
        SourceFailures::run(static::class, 'configuration', fn () => $this->configureDataSource($placeholders));
        if (Utils::ReadBooleanParameter('configure_only', false)) {
            SourceFailures::finish(static::class);
        }
        return true;
    }

    /** Let the Base finish staging other sources if this source cannot collect its rows. */
    final public function Collect($iMaxChunkSize = 0): bool
    {
        SourceFailures::run(static::class, 'collection', fn () => $this->collectSource($iMaxChunkSize));
        return true;
    }

    /** Keep native synchronization ordered and deliver the aggregate outcome to the Base CLI. */
    final public function Synchronize($iMaxChunkSize = 0): bool
    {
        SourceFailures::run(static::class, 'synchronization', fn () => $this->synchronizeSource($iMaxChunkSize));
        SourceFailures::finish(static::class);
        return true;
    }

    /** Initialize the native field map and check every row before the Base can configure iTop. */
    protected function initializeSource(): void
    {
        parent::Init();
        $this->validateRows(self::$contexts[static::class]['rows']);
    }

    /** Replace a configured source's snapshot once prerequisite sources have synchronized. */
    protected function setPreparedRows(array $rows): void
    {
        $this->validateRows($rows);
        self::setSnapshot($rows, $this->sSourceName);
    }

    /** Return the CSV columns managed by this source in the installed data model. */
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

    /** Render the data source with exactly the attributes installed in the target. */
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

    /** Return the collector version packaged alongside the Base. */
    public function GetVersion(): string
    {
        $path = dirname(__DIR__) . '/VERSION';
        return is_file($path) ? trim(file_get_contents($path)) : 'development';
    }

    /** Read the effective expiry interval once the Base has applied the operator's placeholders. */
    protected function configureDataSource($placeholders): bool
    {
        $this->immediateFullLoad = static::COMPLETE_FULL_LOAD && (string) ($placeholders['$full_load_interval$'] ?? '') === '0';
        return parent::InitSynchroDataSource($placeholders);
    }

    /** Clear old Base CSV chunks and refuse to continue if any survived the cleanup. */
    protected function Prepare(): bool
    {
        $this->position = 0;
        $this->collected = false;
        parent::Prepare();
        foreach (['-*.csv', '.raw-*.csv'] as $pattern) {
            if (glob(Utils::GetDataFilePath(get_class($this) . $pattern)) !== []) {
                throw new RuntimeException('Could not clear the previous IONOS import files.');
            }
        }
        return true;
    }

    /** Return the next validated row or signal the end of this snapshot. */
    protected function Fetch(): array|false
    {
        return self::$contexts[static::class]['rows'][$this->position++] ?? false;
    }

    /** Record success only after the Base has written and closed all chunks. */
    protected function collectSource($iMaxChunkSize = 0): bool
    {
        $this->collected = parent::Collect($this->immediateFullLoad ? 0 : $iMaxChunkSize);
        return $this->collected;
    }

    /** Synchronize fresh chunks and apply the source policy to verified empty full loads. */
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
        if ($this->immediateFullLoad) {
            if ($this->MustProcessBeforeSynchro()) {
                $this->DoProcessBeforeSynchro();
            }
            $this->synchronizeImmediate(count($rows));
            return true;
        }
        if ($this->hasRowsToSynchronize($rows) && !parent::Synchronize($iMaxChunkSize)) {
            throw new RuntimeException('IONOS synchronization failed.');
        }
        return true;
    }

    /** For a zero interval, native combined import supplies the database's full-load start timestamp. */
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

    /** Execute the native source only when the current run has eligible rows. */
    protected function hasRowsToSynchronize(array $rows): bool
    {
        return static::COMPLETE_FULL_LOAD || $rows !== [];
    }

    /**
     * Correct any unmanaged attribute that the target still marks for update or reconciliation.
     * iTop enables all writable attributes when it initially generates a source's attribute list.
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
     * @param array $expected Managed attributes declared in the selected JSON definition.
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
