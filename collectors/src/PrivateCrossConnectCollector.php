<?php

/**
 * Synchronize each PCC by UUID, including when its last LAN has detached.
 *
 * @copyright   Copyright (C) 2026 Björn Rudner
 * @license     https://www.gnu.org/licenses/gpl-3.0.en.html
 */

declare(strict_types=1);

use BR\IonosCloud\Collector\InventorySyncCollector;
use BR\IonosCloud\Collector\VmInventory;

require_once __DIR__.'/InventorySyncCollector.php';
require_once __DIR__.'/PrivateCrossConnectInventory.php';

/**
 * Synchronize each PCC by UUID, including when its last LAN has detached.
 *
 * Responsibilities:
 * - Stage contract-level private cross-connects using the native source definition.
 *
 * Notes:
 * - The provider UUID keeps the CI stable when its last LAN detaches.
 *
 * @since 0.3.0
 */
final class BRIonosPrivateCrossConnectCollector extends InventorySyncCollector
{
    protected const COMPLETE_FULL_LOAD = true;

    /**
     * Bind the verified PCC rows or the configuration-only context.
     *
     * @param list<array<array-key, mixed>> $aRows Validated rows for the contract-wide private cross-connect source.
     * @param string $sSourceName Full native synchronization source name.
     * @return void
     * @throws \RuntimeException If the supplied snapshot rows or source name are invalid.
     */
    public static function SetContext(array $aRows, string $sSourceName): void
    {
        parent::SetSnapshot($aRows, $sSourceName);
    }

    /**
     * Preserve identity across renames, LAN changes and reappearance.
     *
     * @param array<array-key, mixed> $aRow Projected PCC row containing the provider UUID.
     * @return string|null Canonical PCC UUID, or null if the identity is invalid.
     */
    protected function ReplicaKey(array $aRow): ?string
    {
        return VmInventory::Uuid($aRow['provider_resource_id']);
    }

    /**
     * Locate the native source definition shared by both installation profiles.
     *
     * @return string Absolute path to the private cross-connect source definition.
     */
    public function GetSynchroDataSourceDefinitionFile(): string
    {
        return dirname(__DIR__).'/json/PrivateCrossConnectCollector.json';
    }
}
