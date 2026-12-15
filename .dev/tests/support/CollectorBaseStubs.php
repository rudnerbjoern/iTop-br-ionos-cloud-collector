<?php

/**
 * Provide the minimal Combodo Base types used inside isolated PHPUnit processes.
 *
 * @copyright   Copyright (C) 2026 Björn Rudner
 * @license     https://www.gnu.org/licenses/gpl-3.0.en.html
 */

declare(strict_types=1);

// The collector extends the global classes provided by the standalone Combodo Base.
abstract class Collector
{
}

class LookupTable
{
}

class Utils
{
    /** @var list<array{int,string}> Diagnostics as received by the Base, before console formatting. */
    public static array $aMessages = [];

    public static function Log(int $iLevel, string $sMessage): void
    {
        self::$aMessages[] = [$iLevel, $sMessage];
    }
}
