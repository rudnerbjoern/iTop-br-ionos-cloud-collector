<?php

/**
 * Dispatch native child synchronization sources scoped to individual provider resources.
 *
 * @copyright   Copyright (C) 2026 Björn Rudner
 * @license     https://www.gnu.org/licenses/gpl-3.0.en.html
 */

declare(strict_types=1);

namespace BR\IonosCloud\Collector;

use Closure;
use RuntimeException;
use Throwable;
use Utils;

require_once __DIR__.'/InventorySyncCollector.php';
require_once __DIR__.'/VmInventory.php';

/**
 * CSV directory selection for per-parent sources.
 *
 * Responsibilities:
 * - Keep each worker's Base chunks under its own parent directory.
 *
 * Notes:
 * - Restore the original Base path after each operation, including failures.
 *
 * @since 0.3.0
 */
final class ParentSourceFiles extends Utils
{
    /**
     * Run one native phase in its parent-specific data directory.
     *
     * @param string $sSubdirectory Source-specific directory under the configured data path.
     * @param string $sParentId Validated parent or owner identifier.
     * @param Closure():bool $operation Base collection or synchronization operation.
     * @return bool Result of the native operation.
     * @throws Throwable If the operation fails.
     */
    public static function ForParent(string $sSubdirectory, string $sParentId, Closure $operation): bool
    {
        $directory = dirname(parent::GetDataFilePath($sSubdirectory));
        $original = self::$oConfig->Get('data_path', '%APPROOT%/data/');
        self::$oConfig->Set('data_path', "$directory/$sSubdirectory/$sParentId");
        try {
            return $operation();
        } finally {
            self::$oConfig->Set('data_path', $original);
        }
    }
}

/**
 * Per-parent native sources with isolated Base state and CSV chunks.
 *
 * Responsibilities:
 * - Dispatch the four Base phases to one worker per verified parent.
 * - Refresh confirmed empty groups and preserve parents missing from the snapshot.
 *
 * Notes:
 * - Configuration-only runs discover existing definitions from source metadata.
 * @phpstan-consistent-constructor
 *
 * @since 0.3.0
 */
abstract class ParentScopedCollector extends InventorySyncCollector
{
    protected const SOURCE_LABEL = '';
    protected const DATA_DIRECTORY = '';

    protected const COMPLETE_FULL_LOAD = true;
    /** Trusted source/directory identifier format; resource parents normally use provider UUIDs. */
    protected const PARENT_PATTERN = SourceDefinitions::UUID_PATTERN;
    /**
     * @var array<class-string,array<string,list<array<array-key, mixed>>>> Complete rows by collector and parent
     *     identifier.
      */
    private static array $aGroups = [];
    /** @var array<class-string,string> Organization and provider scope of each collector. */
    private static array $aScopes = [];
    /** @var array<string,static> Base worker for each eligible parent. */
    private array $aWorkers = [];
    protected string $sParentId;

    /**
     * Bind only verified child lists, including authoritative empty lists.
     *
     * @param array<string,list<array<array-key, mixed>>> $aRowsByParent Complete snapshots keyed by parent identifier.
     * @param string $sScope Organization and provider scope of the source.
     * @return void
     */
    protected static function BindParents(array $aRowsByParent, string $sScope): void
    {
        self::$aGroups[static::class] = $aRowsByParent;
        self::$aScopes[static::class] = $sScope;
    }

    /**
     * Create workers from verified inventory or, in configuration-only mode, existing source names.
     *
     * @return void
     * @throws RuntimeException If a parent identifier is invalid.
     */
    protected function InitializeSource(): void
    {
        $prefix = static::SOURCE_LABEL.' - ';
        $suffix = ' - '.self::$aScopes[static::class];
        $parents = Utils::ReadBooleanParameter('configure_only', false)
            ? SourceDefinitions::ParentIds($prefix, $suffix, static::PARENT_PATTERN)
            : array_keys(self::$aGroups[static::class]);
        foreach ($parents as $parentKey) {
            if (preg_match('/^'.static::PARENT_PATTERN.'$/D', $parentKey) !== 1) {
                throw new RuntimeException('Invalid parent identity for '.static::SOURCE_LABEL.'.');
            }
            $worker = new static();
            $worker->sParentId = $parentKey;
            $this->aWorkers[$parentKey] = $worker;
        }
        $this->EachParent('initialization');
    }

    /**
     * Configure each existing source using its own Base worker.
     *
     * @param array<string,mixed> $placeholders Base template substitutions.
     * @return bool True once all eligible parents have been processed.
     */
    protected function ConfigureDataSource($placeholders): bool
    {
        return $this->EachParent('configuration', $placeholders);
    }

    /**
     * Collect each complete snapshot into an independent set of CSV chunks.
     *
     * @param int $iMaxChunkSize Maximum Base chunk size, or zero for its default.
     * @return bool True once all eligible parents have been processed.
     */
    protected function CollectSource($iMaxChunkSize = 0): bool
    {
        return $this->EachParent('collection', $iMaxChunkSize);
    }

    /**
     * Synchronize each previously collected snapshot.
     *
     * @param int $iMaxChunkSize Maximum Base chunk size, or zero for its default.
     * @return bool True once all eligible parents have been processed.
     */
    protected function SynchronizeSource($iMaxChunkSize = 0): bool
    {
        return $this->EachParent('synchronization', $iMaxChunkSize);
    }

    /**
     * Isolate failures by parent and skip later phases for a failed worker.
     *
     * @param string $sPhase Native phase to run.
     * @param mixed $Argument Configuration placeholders or the Base chunk size.
     * @return bool True after each eligible worker has run or reported its failure.
     */
    private function EachParent(string $sPhase, mixed $Argument = null): bool
    {
        foreach ($this->aWorkers as $parentKey => $worker) {
            try {
                if (!$worker->NativePhase($sPhase, $Argument)) {
                    throw new RuntimeException('Native operation failed.');
                }
            } catch (Throwable $error) {
                unset($this->aWorkers[$parentKey]);
                SourceFailures::Report(static::SOURCE_LABEL." $parentKey $sPhase: ".Diagnostics::Failure($error));
            }
        }
        return true;
    }

    /**
     * Restore this worker's complete snapshot before delegating to the Base.
     *
     * @param string $sPhase Native phase to run.
     * @param mixed $Argument Configuration placeholders or the Base chunk size.
     * @return bool Native result, or true after initialization.
     * @throws Throwable If the native phase fails.
     */
    private function NativePhase(string $sPhase, mixed $Argument): bool
    {
        $parentKey = $this->sParentId;
        $name = static::SOURCE_LABEL." - $parentKey - ".self::$aScopes[static::class];
        static::SetSnapshot(self::$aGroups[static::class][$parentKey] ?? [], $name);
        if ($sPhase === 'initialization') {
            parent::InitializeSource();
            return true;
        }
        if ($sPhase === 'configuration') {
            return parent::ConfigureDataSource($Argument);
        }
        return ParentSourceFiles::ForParent(
            static::DATA_DIRECTORY,
            $parentKey,
            /**
             * Run the Base operation with this parent's CSV path.
             *
             * @return bool Result of the native collection or synchronization.
             */
            fn(): bool => $sPhase === 'collection'
            ? parent::CollectSource($Argument) : parent::SynchronizeSource($Argument)
        );
    }
}
