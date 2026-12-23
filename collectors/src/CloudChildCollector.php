<?php

/**
 * Resolve a provider resource's owning VDC within its configured provider and organization.
 *
 * @copyright   Copyright (C) 2026 Björn Rudner
 * @license     https://www.gnu.org/licenses/gpl-3.0.en.html
 */

declare(strict_types=1);

namespace BR\IonosCloud\Collector;

use Closure;
use RuntimeException;

require_once __DIR__.'/InventorySyncCollector.php';

/**
 * Parent Cloud resolution for VDC-scoped collectors.
 *
 * Responsibilities:
 * - Replace a child's VDC UUID with its owning Cloud reference before CSV upload.
 *
 * Notes:
 * - Parent resolution runs after the VDC source and uses the configured organization and provider.
 *
 * @since 0.3.0
 */
abstract class CloudChildCollector extends InventorySyncCollector
{
    /**
     * @var array<class-string,Closure(string):int> Resolve a parent VDC UUID after the Cloud source has synchronized.
      */
    private static array $aResolvers = [];

    /** @var array<string,int> Resolved iTop Cloud IDs for this run. */
    private array $aClouds = [];

    /** @var int Position of the parent key in the current CSV chunk. */
    private int $iCloudColumn;

    /**
     * Accept all child rows in the selected VDCs or a configuration-only context.
     *
     * @param list<array<string,string|int|null>> $aRows Source rows with the parent Cloud's IONOS UUID.
     * @param string $sSourceName Full name of the native synchronization source.
     * @param Closure(string):int $resolveCloud Look up one VDC in the configured provider and customer.
     * @param string|null $error Coverage error that blocks native execution of this source.
     * @return void
     * @throws \RuntimeException If a source name or inventory snapshot is invalid.
     */
    public static function SetContext(
        array $aRows,
        string $sSourceName,
        Closure $resolveCloud,
        ?string $error = null
    ): void {
        parent::SetSnapshot($aRows, $sSourceName, $error);
        self::$aResolvers[static::class] = $resolveCloud;
    }

    /**
     * Use the native Base lookup pass after the VDC source has created or updated the parents.
     *
     * @return bool Always true so the Base runs parent resolution before upload.
     */
    protected function MustProcessBeforeSynchro(): bool
    {
        return true;
    }

    /**
     * Replace the source UUID with the scoped iTop primary key before any CSV chunk is uploaded.
     *
     * @param array<int,mixed> $aLineData Ordered cells in the raw Base CSV chunk.
     * @param int $iLineIndex Zero for the header of each chunk.
     * @return void
     * @throws \RuntimeException The CSV omits the parent column or the provider UUID cannot be resolved to a Cloud.
     */
    protected function ProcessLineBeforeSynchro(&$aLineData, $iLineIndex): void
    {
        if ($iLineIndex === 0) {
            $column = array_search('cloud_id', $aLineData, true);
            if (!is_int($column)) {
                throw new RuntimeException('The Cloud child import is missing its parent Cloud column.');
            }
            $this->iCloudColumn = $column;
            return;
        }
        $uuid = $aLineData[$this->iCloudColumn] ?? null;
        if (!self::IsVdcId($uuid)) {
            throw new RuntimeException('Invalid VDC UUID in the Cloud child import.');
        }
        $aLineData[$this->iCloudColumn] = $this->aClouds[$uuid] ??= (self::$aResolvers[static::class])($uuid);
    }
}
