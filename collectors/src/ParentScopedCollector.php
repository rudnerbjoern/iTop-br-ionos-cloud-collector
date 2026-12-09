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

require_once __DIR__ . '/InventorySyncCollector.php';
require_once __DIR__ . '/VmInventory.php';

/**
 * CSV directory selection for per-parent sources.
 *
 * Responsibilities:
 *  - Keep each worker's Base chunks under its own parent directory.
 *
 * Notes:
 *  - Restore the original Base path after each operation, including failures.
 */
final class ParentSourceFiles extends Utils
{
    /**
     * Run one native phase in its parent-specific data directory.
     *
     * @param string $subdirectory Source-specific directory under the configured data path.
     * @param string $parentId Validated parent UUID.
     * @param Closure():bool $operation Base collection or synchronization operation.
     * @return bool Result of the native operation.
     * @throws Throwable If the operation fails.
     */
    public static function forParent(string $subdirectory, string $parentId, Closure $operation): bool
    {
        $directory = dirname(parent::GetDataFilePath($subdirectory));
        $original = self::$oConfig->Get('data_path', '%APPROOT%/data/');
        self::$oConfig->Set('data_path', "$directory/$subdirectory/$parentId");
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
 *  - Dispatch the four Base phases to one worker per verified parent.
 *  - Refresh confirmed empty groups and preserve parents missing from the snapshot.
 *
 * Notes:
 *  - Configuration-only runs discover existing definitions from source metadata.
 */
abstract class ParentScopedCollector extends InventorySyncCollector
{
    protected const COMPLETE_FULL_LOAD = true;
    /** @var array<class-string,array<string,list<array>>> Complete rows by collector and parent UUID. */
    private static array $groups = [];
    /** @var array<class-string,string> Organization and provider scope of each collector. */
    private static array $scopes = [];
    /** @var array<string,static> Base worker for each eligible parent. */
    private array $workers = [];
    protected string $parentId;

    /**
     * Bind only verified child lists, including authoritative empty lists.
     *
     * @param array<string,list<array>> $rowsByParent Complete snapshots keyed by parent UUID.
     * @param string $scope Organization and provider scope of the source.
     * @return void
     */
    protected static function bindParents(array $rowsByParent, string $scope): void
    {
        self::$groups[static::class] = $rowsByParent;
        self::$scopes[static::class] = $scope;
    }

    /**
     * Create workers from verified inventory or, in configuration-only mode, existing source names.
     *
     * @return void
     * @throws RuntimeException If a parent UUID is invalid.
     */
    protected function initializeSource(): void
    {
        $prefix = static::SOURCE_LABEL . ' - ';
        $suffix = ' - ' . self::$scopes[static::class];
        $parents = Utils::ReadBooleanParameter('configure_only', false)
            ? SourceDefinitions::parentIds($prefix, $suffix)
            : array_keys(self::$groups[static::class]);
        foreach ($parents as $uuid) {
            if (!is_string($uuid) || VmInventory::uuid($uuid) !== $uuid) {
                throw new RuntimeException('Invalid parent UUID for ' . static::SOURCE_LABEL . '.');
            }
            $worker = new static();
            $worker->parentId = $uuid;
            $this->workers[$uuid] = $worker;
        }
        $this->eachParent('initialization');
    }

    /**
     * Configure each existing source using its own Base worker.
     *
     * @param array<string,mixed> $placeholders Base template substitutions.
     * @return bool True once all eligible parents have been processed.
     */
    protected function configureDataSource($placeholders): bool
    {
        return $this->eachParent('configuration', $placeholders);
    }

    /**
     * Collect each complete snapshot into an independent set of CSV chunks.
     *
     * @param int $iMaxChunkSize Maximum Base chunk size, or zero for its default.
     * @return bool True once all eligible parents have been processed.
     */
    protected function collectSource($iMaxChunkSize = 0): bool
    {
        return $this->eachParent('collection', $iMaxChunkSize);
    }

    /**
     * Synchronize each previously collected snapshot.
     *
     * @param int $iMaxChunkSize Maximum Base chunk size, or zero for its default.
     * @return bool True once all eligible parents have been processed.
     */
    protected function synchronizeSource($iMaxChunkSize = 0): bool
    {
        return $this->eachParent('synchronization', $iMaxChunkSize);
    }

    /**
     * Isolate failures by parent and skip later phases for a failed worker.
     *
     * @param string $phase Native phase to run.
     * @param mixed $argument Configuration placeholders or the Base chunk size.
     * @return bool True after each eligible worker has run or reported its failure.
     */
    private function eachParent(string $phase, mixed $argument = null): bool
    {
        foreach ($this->workers as $uuid => $worker) {
            try {
                if (!$worker->nativePhase($phase, $argument)) {
                    throw new RuntimeException('Native operation failed.');
                }
            } catch (Throwable $error) {
                unset($this->workers[$uuid]);
                SourceFailures::report(static::SOURCE_LABEL . " $uuid $phase: " . $error->getMessage());
            }
        }
        return true;
    }

    /**
     * Restore this worker's complete snapshot before delegating to the Base.
     *
     * @param string $phase Native phase to run.
     * @param mixed $argument Configuration placeholders or the Base chunk size.
     * @return bool Native result, or true after initialization.
     * @throws Throwable If the native phase fails.
     */
    private function nativePhase(string $phase, mixed $argument): bool
    {
        $uuid = $this->parentId;
        $name = static::SOURCE_LABEL . " - $uuid - " . self::$scopes[static::class];
        static::setSnapshot(self::$groups[static::class][$uuid] ?? [], $name);
        if ($phase === 'initialization') {
            parent::initializeSource();
            return true;
        }
        if ($phase === 'configuration') {
            return parent::configureDataSource($argument);
        }
        return ParentSourceFiles::forParent(static::DATA_DIRECTORY, $uuid,
            /**
             * Run the Base operation with this parent's CSV path.
             *
             * @return bool Result of the native collection or synchronization.
             */
            fn(): bool => $phase === 'collection'
                ? parent::collectSource($argument) : parent::synchronizeSource($argument));
    }
}
