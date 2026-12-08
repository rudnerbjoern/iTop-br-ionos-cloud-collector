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

/**
 * Failure tracking for a dependency-ordered synchronization run.
 *
 * Responsibilities:
 *  - Record failures from initialization, collection and synchronization.
 *  - Skip sources that depend on a failed prerequisite and report all failures at the end of the run.
 *
 * Notes:
 *  - Independent sources may continue and the run reports the accumulated failures.
 */
final class SourceFailures
{
    /** @var array<class-string,list<class-string>> Registered sources in their actual launch order. */
    private static array $dependencies = [];
    /** @var array<class-string,true> Sources that cannot safely submit this inventory. */
    private static array $blocked = [];
    /** @var array<string,true> Distinct errors from failed sources and partially available inventories. */
    private static array $errors = [];

    /**
     * Register the ordered source dependencies and clear failures from the previous run.
     *
     * @param array<string,list<string>> $dependencies Ordered collector names mapped to their prerequisite collectors.
     * @return void
     */
    public static function configure(array $dependencies): void
    {
        self::$dependencies = $dependencies;
        self::$blocked = self::$errors = [];
    }

    /**
     * Report partial coverage while allowing the source to submit its verified scopes.
     *
     * @param string $message Diagnostic to log and include in the final run result.
     * @return void
     */
    public static function report(string $message): void
    {
        if (!isset(self::$errors[$message])) {
            self::$errors[$message] = true;
            Utils::Log(LOG_ERR, $message);
        }
    }

    /**
     * Withhold a source and remember why its dependants must skip this run.
     *
     * @param string $source Name of the collector to withhold.
     * @param string $reason Diagnostic explaining why its native phase cannot proceed.
     * @return void
     */
    public static function block(string $source, string $reason): void
    {
        if (isset(self::$dependencies[$source])) {
            self::$blocked[$source] = true;
            self::report("$source: $reason");
        }
    }

    /**
     * Whether an input source was withheld during this run.
     *
     * @param string $source Collector name in the active execution plan.
     * @return bool True when a previous failure has blocked this source.
     */
    public static function isBlocked(string $source): bool
    {
        return isset(self::$blocked[$source]);
    }

    /**
     * Invoke a native phase only when this source and all of its prerequisites are available.
     *
     * @param string $source Collector name registered in the current plan.
     * @param string $phase Native phase name used in failure diagnostics.
     * @param callable():mixed $operation Phase callback. A false result or thrown error blocks the source.
     * @return void
     * @throws RuntimeException If the source was never registered in the plan.
     */
    public static function run(string $source, string $phase, callable $operation): void
    {
        if (!isset(self::$dependencies[$source])) {
            throw new RuntimeException("Unregistered IONOS source: $source.");
        }
        if (isset(self::$blocked[$source])) {
            return;
        }
        foreach (self::$dependencies[$source] as $parent) {
            if (isset(self::$blocked[$parent])) {
                self::block($source, "Skipping $phase because $parent failed.");
                return;
            }
        }
        try {
            if ($operation() === false) {
                self::block($source, "Native $phase failed.");
            }
        } catch (Throwable $error) {
            self::block($source, "$phase: " . $error->getMessage());
        }
    }

    /**
     * Return a failing Base exit status only after every enabled independent source has had its turn.
     *
     * @param string $source Name of the collector completing its turn.
     * @return void
     * @throws RuntimeException If the last registered source has finished and the run recorded failures.
     */
    public static function finish(string $source): void
    {
        if ($source === array_key_last(self::$dependencies) && self::$errors !== []) {
            throw new RuntimeException("Incomplete IONOS run:\n" . implode("\n", array_keys(self::$errors)));
        }
    }
}
