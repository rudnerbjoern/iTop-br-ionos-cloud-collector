<?php

/**
 * Collect a single synthetic endpoint through the real inventory reader.
 *
 * @copyright   Copyright (C) 2026 Björn Rudner
 * @license     https://www.gnu.org/licenses/gpl-3.0.en.html
 */

declare(strict_types=1);

namespace BR\IonosCloud\Collector\Tests\Support;

use BR\IonosCloud\Collector\Inventory;
use Closure;

require_once __DIR__.'/../../../collectors/src/Inventory.php';

/** Fix the page size and endpoint while letting the test supply the response and pagination policy. */
final class InventoryFixture
{
    /**
     * Collect a single resource using a synthetic transport and a two-item page size.
     * @param Closure(string,string,array):array $get Fixture page provider.
     * @param array<string,mixed> $aOptions Endpoint pagination settings.
     * @return array<string,mixed> Scope including projected items and coverage.
     */
    public static function CollectScope(Closure $get, array $aOptions = ['offset' => true], int $iMaxPages = 8): array
    {
        $inventory = new Inventory($get, 2, $iMaxPages);
        $plan = ['fixture' => ['bases' => ['https://example.invalid'], 'resources' => ['/items' => $aOptions]]];

        return $inventory->Collect($plan)['scopes'][0];
    }
}
