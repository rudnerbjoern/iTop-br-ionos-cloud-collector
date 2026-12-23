<?php

/**
 * Retain per-source failures across the native Base initialization, collection and synchronization passes.
 *
 * @copyright   Copyright (C) 2026 Björn Rudner
 * @license     https://www.gnu.org/licenses/gpl-3.0.en.html
 */

declare(strict_types=1);

namespace BR\IonosCloud\Collector;

use RuntimeException;
use Throwable;
use Utils;

require_once __DIR__.'/Diagnostics.php';

/**
 * Failure tracking for a dependency-ordered synchronization run.
 *
 * Responsibilities:
 * - Record failures from initialization, collection and synchronization.
 * - Skip sources that depend on a failed prerequisite and report all failures at the end of the run.
 *
 * Notes:
 * - Independent sources may continue and the run reports the accumulated failures.
 *
 * @since 0.3.0
 */
final class SourceFailures
{
    /** @var array<string,list<string>> Registered sources in their actual launch order. */
    private static array $aDependencies = [];
    /** @var array<string,true> Sources that cannot safely submit this inventory. */
    private static array $aBlocked = [];
    /** @var array<string,true> Distinct errors from failed sources and partially available inventories. */
    private static array $aErrors = [];

    /**
     * Register the ordered source dependencies and clear failures from the previous run.
     *
     * @param array<string,list<string>> $aDependencies Ordered collector names mapped to their prerequisite collectors.
     * @return void
     */
    public static function Configure(array $aDependencies): void
    {
        self::$aDependencies = $aDependencies;
        self::$aBlocked = self::$aErrors = [];
    }

    /**
     * Report partial coverage while allowing the source to submit its verified scopes.
     *
     * @param string $sMessage Diagnostic to log and include in the final run result.
     * @return void
     */
    public static function Report(string $sMessage): void
    {
        $sMessage = Diagnostics::Filter($sMessage);
        if (!isset(self::$aErrors[$sMessage])) {
            self::$aErrors[$sMessage] = true;
            Utils::Log(LOG_ERR, $sMessage);
        }
    }

    /**
     * Withhold a source and remember why its dependants must skip this run.
     *
     * @param string $sSource Name of the collector to withhold.
     * @param string $sReason Diagnostic explaining why its native phase cannot proceed.
     * @return void
     */
    public static function Block(string $sSource, string $sReason): void
    {
        if (isset(self::$aDependencies[$sSource])) {
            self::$aBlocked[$sSource] = true;
            self::Report("$sSource: $sReason");
        }
    }

    /**
     * Whether an input source was withheld during this run.
     *
     * @param string $sSource Collector name in the active execution plan.
     * @return bool True when a previous failure has blocked this source.
     */
    public static function IsBlocked(string $sSource): bool
    {
        return isset(self::$aBlocked[$sSource]);
    }

    /**
     * Invoke a native phase only when this source and all of its prerequisites are available.
     *
     * @param string $sSource Collector name registered in the current plan.
     * @param string $sPhase Native phase name used in failure diagnostics.
     * @param callable():mixed $operation Phase callback. A false result or thrown error blocks the source.
     * @return void
     * @throws RuntimeException If the source was never registered in the plan.
     */
    public static function Run(string $sSource, string $sPhase, callable $operation): void
    {
        if (!isset(self::$aDependencies[$sSource])) {
            throw new RuntimeException("Unregistered IONOS source: $sSource.");
        }
        if (isset(self::$aBlocked[$sSource])) {
            return;
        }
        foreach (self::$aDependencies[$sSource] as $parent) {
            if (isset(self::$aBlocked[$parent])) {
                self::Block($sSource, "Skipping $sPhase because $parent failed.");
                return;
            }
        }
        try {
            if ($operation() === false) {
                self::Block($sSource, "Native $sPhase failed.");
            }
        } catch (Throwable $error) {
            self::Block($sSource, "$sPhase: ".Diagnostics::Failure($error));
        }
    }

    /**
     * Return a failing Base exit status only after every enabled independent source has had its turn.
     *
     * @param string $sSource Name of the collector completing its turn.
     * @return void
     * @throws RuntimeException If the last registered source has finished and the run recorded failures.
     */
    public static function Finish(string $sSource): void
    {
        if ($sSource === array_key_last(self::$aDependencies) && self::$aErrors !== []) {
            throw new RuntimeException("Incomplete IONOS run:\n".implode("\n", array_keys(self::$aErrors)));
        }
    }
}
