<?php

declare(strict_types=1);

namespace BR\IonosCloud\Collector;

require_once __DIR__ . '/DatabaseClusterInventory.php';

/** Read the regional PostgreSQL v2 cluster APIs. */
final class PostgreSqlInventory extends DatabaseClusterInventory
{
    public const PRODUCTS = ['dbaas/psql' => 2];
    protected const ENGINE = 'PostgreSQL';
}
