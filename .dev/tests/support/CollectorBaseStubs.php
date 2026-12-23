<?php

/**
 * Provide the minimal Combodo Base types used inside isolated PHPUnit processes.
 *
 * @copyright   Copyright (C) 2026 Björn Rudner
 * @license     https://www.gnu.org/licenses/gpl-3.0.en.html
 */

declare(strict_types=1);

// The collector extends the global classes provided by the standalone Combodo Base.
/**
 * Provide the Base parent class for this isolated process.
 *
 * @since 0.3.0
 */
abstract class OfflineCollector
{
}

/**
 * Stand in for the Base lookup table in offline fixtures.
 *
 * @since 0.3.0
 */
class OfflineLookupTable
{
}

/**
 * Capture Base log messages during the isolated scenario.
 *
 * @since 0.3.0
 */
class OfflineUtils
{
    /** @var list<array{int,string}> Diagnostics as received by the Base, before console formatting. */
    public static array $aMessages = [];

    public static function Log(int $iLevel, string $sMessage): void
    {
        self::$aMessages[] = [$iLevel, $sMessage];
    }
}

class_alias(OfflineCollector::class, 'Collector');
class_alias(OfflineLookupTable::class, 'LookupTable');
class_alias(OfflineUtils::class, 'Utils');
