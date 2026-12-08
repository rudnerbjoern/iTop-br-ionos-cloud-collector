<?php

/**
 * Validate collector release metadata for the release workflow.
 *
 * @copyright   Copyright (C) 2026 Björn Rudner
 * @license     https://www.gnu.org/licenses/gpl-3.0.en.html
 */

declare(strict_types=1);

/**
 * Validate a three-part numeric release identifier.
 *
 * @param string $version Candidate X.Y.Z release number without leading zeros.
 * @return string The original version string after validation.
 * @throws RuntimeException If the candidate does not match the release format.
 */
function validateVersion(string $version): string
{
    if (!preg_match('/^(0|[1-9]\d*)\.(0|[1-9]\d*)\.(0|[1-9]\d*)$/D', $version)) {
        throw new RuntimeException('Expected a version in X.Y.Z format without leading zeros.');
    }
    return $version;
}

if (realpath($_SERVER['SCRIPT_FILENAME']) === __FILE__) {
    $root = dirname(__DIR__);
    $version = validateVersion(trim(file_get_contents($root . '/VERSION')));
    if (($argv[1] ?? '') !== '' && $argv[1] !== 'release/' . $version) {
        throw new RuntimeException('Release branch and project version must match.');
    }
    if (!is_file($root . '/collectors/main.php')) {
        throw new RuntimeException('Publication requires the collector entry point in collectors/main.php.');
    }
    echo $version, PHP_EOL;
}
