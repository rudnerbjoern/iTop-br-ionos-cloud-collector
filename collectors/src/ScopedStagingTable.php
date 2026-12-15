<?php

/**
 * Assign short staging table names to native link sources with long class names.
 *
 * @copyright   Copyright (C) 2026 Björn Rudner
 * @license     https://www.gnu.org/licenses/gpl-3.0.en.html
 */

declare(strict_types=1);

namespace BR\IonosCloud\Collector;

/**
 * Keep each link source's staging table within the database identifier limit.
 *
 * Responsibilities:
 *  - Use the source name to distinguish collector scopes on first creation.
 *
 * Notes:
 *  - Reconfiguring an existing source preserves its installed staging table.
 */
trait ScopedStagingTable
{
    /**
     * Give each new source a short staging table stem, scoped by its full native source name.
     *
     * @param array<array-key, mixed> $aSourceDefinition Native source definition including its managed attribute
     *     metadata.
     * @param string $sComment Audit comment passed to the native source operation.
     * @return int|false|null Native source ID on creation, false on failure, or null when creation is withheld.
     */
    protected function CreateSynchroDataSource($aSourceDefinition, $sComment)
    {
        $aSourceDefinition['database_table_name'] .= '_'.substr(hash('sha256', $aSourceDefinition['name']), 0, 16);
        return parent::CreateSynchroDataSource($aSourceDefinition, $sComment);
    }

    /**
     * Keep the existing staging table when Base updates a source's configuration.
     *
     * @param array<array-key, mixed> $aSourceDefinition Native source definition including its managed attribute
     *     metadata.
     * @param string $sComment Audit comment passed to the native source operation.
     * @return bool True when the source and its managed attributes were updated successfully.
     */
    protected function UpdateSynchroDataSource($aSourceDefinition, $sComment)
    {
        unset($aSourceDefinition['database_table_name']);
        return parent::UpdateSynchroDataSource($aSourceDefinition, $sComment);
    }
}
