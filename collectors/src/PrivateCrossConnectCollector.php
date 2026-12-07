<?php

declare(strict_types=1);

use BR\IonosCloud\Collector\InventorySyncCollector;
use BR\IonosCloud\Collector\VmInventory;

require_once __DIR__ . '/InventorySyncCollector.php';
require_once __DIR__ . '/PrivateCrossConnectInventory.php';

/** Synchronize each PCC by UUID, including when its last LAN has detached. */
final class BRIonosPrivateCrossConnectCollector extends InventorySyncCollector
{
    protected const COMPLETE_FULL_LOAD = true;

    /** Bind the verified PCC rows or the configuration-only context. */
    public static function setContext(array $rows, string $sourceName): void
    {
        parent::setSnapshot($rows, $sourceName);
    }

    /** Preserve identity across renames, LAN changes and reappearance. */
    protected function replicaKey(array $row): ?string
    {
        return VmInventory::uuid($row['provider_resource_id']);
    }

    /** Locate the native source definition shared by both installation profiles. */
    public function GetSynchroDataSourceDefinitionFile(): string
    {
        return dirname(__DIR__) . '/json/PrivateCrossConnectCollector.json';
    }
}
