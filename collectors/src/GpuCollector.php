<?php

/**
 * Synchronize GPUs reported for each IONOS virtual machine.
 *
 * @copyright   Copyright (C) 2026 Björn Rudner
 * @license     https://www.gnu.org/licenses/gpl-3.0.en.html
 */

declare(strict_types=1);

use BR\IonosCloud\Collector\ParentScopedCollector;
use BR\IonosCloud\Collector\VmInventory;

require_once __DIR__.'/ParentScopedCollector.php';
require_once __DIR__.'/GpuInventory.php';

/**
 * Native GPU source scoped to one observed server.
 *
 * Responsibilities:
 * - Bind complete card lists to the corresponding virtual machine.
 * - Submit the VM's provider UUID for native foreign-key reconciliation.
 *
 * Notes:
 * - A complete empty list permits native withdrawal after the configured interval.
 * - An unobserved server or incomplete card list preserves its previous inventory.
 *
 * @since 0.3.0
 */
final class BRIonosGpuCollector extends ParentScopedCollector
{
    protected const SOURCE_LABEL = 'IONOS VM GPUs';
    protected const DATA_DIRECTORY = 'vm-gpus';

    /**
     * Bind authoritative card lists, including verified empty lists.
     *
     * @param array<string,list<array<array-key, mixed>>> $aGroups Complete card rows keyed by VM UUID.
     * @param string $sScope Customer and provider scope appended to each native source name.
     * @return void
     */
    public static function SetServers(array $aGroups, string $sScope): void
    {
        parent::BindParents($aGroups, $sScope);
    }

    /**
     * Validate the card identity in this VM's source.
     *
     * @param array<string,mixed> $aRow Staged card attributes.
     * @return string|null GPU UUID when this row belongs to the source VM.
     */
    protected function ReplicaKey(array $aRow): ?string
    {
        return $aRow['virtualmachine_id'] === $this->sParentId
            ? VmInventory::Uuid($aRow['provider_resource_id'])
            : null;
    }

    /**
     * Locate the packaged synchronization definition.
     *
     * @return string Absolute path to the native GPU source definition.
     */
    public function GetSynchroDataSourceDefinitionFile(): string
    {
        return dirname(__DIR__).'/json/GpuCollector.json';
    }
}
