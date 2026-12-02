<?php

declare(strict_types=1);

namespace BR\IonosCloud\Collector;

use Closure;
use RuntimeException;

require_once __DIR__ . '/InventorySyncCollector.php';

/** Resolve a provider resource's owning VDC within its configured provider and organization. */
abstract class CloudChildCollector extends InventorySyncCollector
{
    /** @var array<class-string,Closure(string):int> Resolve a parent VDC UUID after the Cloud source has synchronized. */
    private static array $resolvers = [];

    /** @var array<string,int> Resolved iTop Cloud IDs for this run. */
    private array $clouds = [];

    /** @var int Position of the parent key in the current CSV chunk. */
    private int $cloudColumn;

    /**
     * Accept all child rows in the selected VDCs or a configuration-only context.
     *
     * @param list<array<string,string|int|null>> $rows Source rows with the parent Cloud's IONOS UUID.
     * @param Closure(string):int $resolveCloud Look up one VDC in the configured provider and customer.
     * @param string|null $error Coverage error that blocks native execution of this source.
     */
    public static function setContext(array $rows, string $sourceName, Closure $resolveCloud, ?string $error = null): void
    {
        parent::setSnapshot($rows, $sourceName, $error);
        self::$resolvers[static::class] = $resolveCloud;
    }

    /** Use the native Base lookup pass after the VDC source has created or updated the parents. */
    protected function MustProcessBeforeSynchro(): bool
    {
        return true;
    }

    /**
     * Replace the source UUID with the scoped iTop primary key before any CSV chunk is uploaded.
     *
     * @param array $aLineData Ordered cells in the raw Base CSV chunk.
     * @param int $iLineIndex Zero for the header of each chunk.
     */
    protected function ProcessLineBeforeSynchro(&$aLineData, $iLineIndex): void
    {
        if ($iLineIndex === 0) {
            $column = array_search('cloud_id', $aLineData, true);
            if ($column === false) {
                throw new RuntimeException('The Cloud child import is missing its parent Cloud column.');
            }
            $this->cloudColumn = $column;
            return;
        }
        $uuid = $aLineData[$this->cloudColumn] ?? null;
        if (!self::isVdcId($uuid)) {
            throw new RuntimeException('Invalid VDC UUID in the Cloud child import.');
        }
        $aLineData[$this->cloudColumn] = $this->clouds[$uuid] ??= (self::$resolvers[static::class])($uuid);
    }

    /** Apply native disappearance rules even when the complete child inventory is empty. */
    protected function hasRowsToSynchronize(array $rows): bool
    {
        return true;
    }
}
