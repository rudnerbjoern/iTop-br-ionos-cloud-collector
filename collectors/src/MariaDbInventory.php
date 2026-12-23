<?php

/**
 * Read the two regional MariaDB cluster APIs.
 *
 * @copyright   Copyright (C) 2026 Björn Rudner
 * @license     https://www.gnu.org/licenses/gpl-3.0.en.html
 */

declare(strict_types=1);

namespace BR\IonosCloud\Collector;

require_once __DIR__.'/DatabaseClusterInventory.php';

/**
 * Read the two regional MariaDB cluster APIs.
 *
 * Responsibilities:
 * - Select regional MariaDB cluster observations and map engine-specific fields.
 *
 * Notes:
 * - Both MariaDB API generations feed the shared cluster projection.
 *
 * @since 0.3.0
 */
final class MariaDbInventory extends DatabaseClusterInventory
{
    public const PRODUCTS = ['mariadb-v1' => 1, 'dbaas/mariadb' => 2];
    protected const ENGINE = 'MariaDB';
    protected const V1_VERSION = 'mariadbVersion';
    protected const V1_MAX_INSTANCES = 2147483647;
}
