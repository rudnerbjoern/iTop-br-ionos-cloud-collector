<?php

declare(strict_types=1);

namespace BR\IonosCloud\Collector;

use RuntimeException;
use Throwable;
use Utils;

/** Retain per-source failures across the native Base initialization, collection and synchronization passes. */
final class SourceFailures
{
    /** @var array<class-string,list<class-string>> Registered sources in their actual launch order. */
    private static array $dependencies = [];
    /** @var array<class-string,true> Sources that cannot safely submit this inventory. */
    private static array $blocked = [];
    /** @var array<string,true> Distinct errors from failed sources and partially available inventories. */
    private static array $errors = [];

    /** Use the prerequisites already validated by the active collection plan. */
    public static function configure(array $dependencies): void
    {
        self::$dependencies = $dependencies;
        self::$blocked = self::$errors = [];
    }

    /** Report partial coverage while allowing the source to submit its verified scopes. */
    public static function report(string $message): void
    {
        if (!isset(self::$errors[$message])) {
            self::$errors[$message] = true;
            Utils::Log(LOG_ERR, $message);
        }
    }

    /** Withhold a source and remember why its dependants must skip this run. */
    public static function block(string $source, string $reason): void
    {
        if (isset(self::$dependencies[$source])) {
            self::$blocked[$source] = true;
            self::report("$source: $reason");
        }
    }

    /** Invoke a native phase only when this source and all of its prerequisites are available. */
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

    /** Return a failing Base exit status only after every enabled independent source has had its turn. */
    public static function finish(string $source): void
    {
        if ($source === array_key_last(self::$dependencies) && self::$errors !== []) {
            throw new RuntimeException("Incomplete IONOS run:\n" . implode("\n", array_keys(self::$errors)));
        }
    }
}
