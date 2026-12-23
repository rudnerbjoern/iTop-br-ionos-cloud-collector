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
 * @param string $sVersion Candidate X.Y.Z release number without leading zeros.
 * @return string The original version string after validation.
 * @throws RuntimeException If the candidate does not match the release format.
 */
function ValidateVersion(string $sVersion): string
{
    if (!preg_match('/^(0|[1-9]\d*)\.(0|[1-9]\d*)\.(0|[1-9]\d*)$/D', $sVersion)) {
        throw new RuntimeException('Expected a version in X.Y.Z format without leading zeros.');
    }
    return $sVersion;
}

/**
 * Extract the canonical collector version from the source branch.
 *
 * @param string $sBranch Source branch of the release request.
 * @return string Version without the tag prefix.
 * @throws RuntimeException If the branch name is missing or malformed.
 */
function ReleaseBranchVersion(string $sBranch): string
{
    if (!preg_match('~^release/((?:0|[1-9]\d*)\.(?:0|[1-9]\d*)\.(?:0|[1-9]\d*))$~D', $sBranch, $aMatch)) {
        throw new RuntimeException('Expected release/MAJOR.MINOR.PATCH.');
    }
    return $aMatch[1];
}

if (realpath($_SERVER['SCRIPT_FILENAME']) === __FILE__) {
    $root = dirname(__DIR__);
    $contents = file_get_contents($root.'/VERSION') ?: throw new \RuntimeException('Missing input.');
    $version = ValidateVersion(trim($contents));
    if (ReleaseBranchVersion($argv[1] ?? '') !== $version) {
        throw new RuntimeException('Release branch and project version must match.');
    }
    if (!is_file($root.'/collectors/main.php')) {
        throw new RuntimeException('Publication requires the collector entry point in collectors/main.php.');
    }
    echo $version, PHP_EOL;
}
