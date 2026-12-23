<?php

/**
 * Read the regional PostgreSQL v2 cluster APIs.
 *
 * @copyright   Copyright (C) 2026 Björn Rudner
 * @license     https://www.gnu.org/licenses/gpl-3.0.en.html
 */

declare(strict_types=1);

namespace BR\IonosCloud\Collector;

require_once __DIR__.'/DatabaseClusterInventory.php';

/**
 * Read the regional PostgreSQL v2 cluster APIs.
 *
 * Responsibilities:
 * - Select PostgreSQL v2 cluster observations for the shared service mapping.
 *
 * Notes:
 * - The regional cluster list supplies the observed service and its initial database name.
 *
 * @since 0.3.0
 */
final class PostgreSqlInventory extends DatabaseClusterInventory
{
    public const PRODUCTS = ['dbaas/psql' => 2];
    protected const ENGINE = 'PostgreSQL';
}
