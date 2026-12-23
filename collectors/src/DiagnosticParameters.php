<?php

/**
 * Protect the merged configuration when Base logs or prints it.
 *
 * @copyright   Copyright (C) 2026 Björn Rudner
 * @license     https://www.gnu.org/licenses/gpl-3.0.en.html
 */

declare(strict_types=1);

namespace BR\IonosCloud\Collector;

use Parameters;
use Utils;

/**
 * Diagnostic view of the effective Base parameters.
 *
 * Responsibilities:
 * - Filter the XML dump before Base routes it to any logging destination.
 *
 * Notes:
 * - Parameter lookup, substitution and updates retain their native behaviour.
 *
 * @since 0.3.0
 */
final class DiagnosticParameters extends Parameters
{
    /** @return string Merged parameter XML with private values masked. */
    public function Dump(): string
    {
        return Diagnostics::Filter(parent::Dump());
    }
}

/**
 * Install the diagnostic view on the configuration already loaded by Base.
 *
 * Responsibilities:
 * - Preserve the merged settings and the operator's selected log levels.
 *
 * Notes:
 * - Base calls DumpConfig after loading the collector, even in dump-only mode.
 *
 * @since 0.3.0
 */
final class BaseDiagnostics extends Utils
{
    /** @return void */
    public static function Install(): void
    {
        $parameters = new DiagnosticParameters();
        $parameters->Merge(self::$oConfig);
        self::$oConfig = $parameters;
        Diagnostics::Start();
    }
}
