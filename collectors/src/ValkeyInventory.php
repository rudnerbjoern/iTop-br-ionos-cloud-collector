<?php

/**
 * Project regional In-Memory DB v2 clusters with their Valkey primary endpoint.
 *
 * @copyright   Copyright (C) 2026 Björn Rudner
 * @license     https://www.gnu.org/licenses/gpl-3.0.en.html
 */

declare(strict_types=1);

namespace BR\IonosCloud\Collector;

require_once __DIR__.'/DatabaseClusterInventory.php';

/**
 * Project regional In-Memory DB v2 clusters with their Valkey primary endpoint.
 *
 * Responsibilities:
 * - Select regional In-Memory DB v2 services and map their Valkey primary endpoints.
 *
 * Notes:
 * - These clusters supply no database name for schema synchronization.
 *
 * @since 0.3.0
 */
final class ValkeyInventory extends DatabaseClusterInventory
{
    public const PRODUCTS = ['dbaas/inmemorydb' => 2];
    protected const V2_BACKUP_PROPERTY = 'snapshot';
    protected const ENGINE = 'Valkey';
    protected const API_HOST_PREFIX = 'in-memory-db';
    protected const REPORTS_DATABASE_NAME = false;
}
