<?php

declare(strict_types=1);

namespace BR\IonosCloud\Collector;

require_once __DIR__ . '/DatabaseClusterInventory.php';

/** Read the two regional MariaDB cluster APIs. */
final class MariaDbInventory extends DatabaseClusterInventory
{
    public const PRODUCTS = ['mariadb-v1' => 1, 'dbaas/mariadb' => 2];
    protected const ENGINE = 'MariaDB';
    protected const V1_VERSION = 'mariadbVersion';
    protected const V1_MAX_INSTANCES = 2147483647;
}
