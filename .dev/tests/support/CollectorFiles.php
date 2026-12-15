<?php

/**
 * Read the source definitions and resource plan shipped with the collector.
 *
 * @copyright   Copyright (C) 2026 Björn Rudner
 * @license     https://www.gnu.org/licenses/gpl-3.0.en.html
 */

declare(strict_types=1);

namespace BR\IonosCloud\Collector\Tests\Support;

/** Read the same checked-in JSON files that the deployed collector consumes. */
final class CollectorFiles
{
    /** Return a native synchronization definition by filename without its extension. */
    public static function Source(string $sName): array
    {
        $path = dirname(__DIR__, 3).'/collectors/json/'.$sName.'.json';
        return json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
    }

    /** Return the product resource plans used to construct inventory requests. */
    public static function Resources(): array
    {
        $path = dirname(__DIR__, 3).'/collectors/resources.json';
        return json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
    }
}
