<?php

declare(strict_types=1);

namespace BR\IonosCloud\Collector;

require_once __DIR__ . '/DatabaseClusterInventory.php';

/** Project regional In-Memory DB v2 clusters with their Valkey primary endpoint. */
final class ValkeyInventory extends DatabaseClusterInventory
{
    public const PRODUCTS = ['dbaas/inmemorydb' => 2];
    protected const ENGINE = 'Valkey';
    protected const API_HOST_PREFIX = 'in-memory-db';
    protected const REPORTS_DATABASE_NAME = false;
}
