<?php

/**
 * Prepare each source from the portion of the shared inventory it consumes.
 *
 * @copyright   Copyright (C) 2026 Björn Rudner
 * @license     https://www.gnu.org/licenses/gpl-3.0.en.html
 */

declare(strict_types=1);

namespace BR\IonosCloud\Collector;

use RuntimeException;
use Throwable;

require_once __DIR__.'/SourceFailures.php';

/**
 * Prepare each source from the portion of the shared inventory it consumes.
 *
 * Responsibilities:
 * - Select and validate the scope results a synchronization source needs.
 *
 * Notes:
 * - Failures are reported against the affected sources so unrelated inventory can still be processed.
 *
 * @since 0.3.0
 */
final class SourceInventory
{
    /**
     * Block the named sources if their inputs or target context cannot be prepared.
     *
     * @param string|array<array-key,string> $sources Collector names to block if preparation fails.
     * @template TResult
     * @param callable():TResult $prepare Callback preparing the verified source context.
     * @return TResult|null Callback result on success, or null after recording a preparation failure.
     */
    public static function Prepare(string|array $sources, callable $prepare): mixed
    {
        try {
            return $prepare();
        } catch (Throwable $failure) {
            foreach ((array) $sources as $source) {
                SourceFailures::Block($source, Diagnostics::Failure($failure));
            }
            return null;
        }
    }

    /**
     * Require exactly one complete, possibly empty result for each path in this source's scope.
     *
     * @param array<array-key, mixed> $aReport Shared compute inventory containing the per-path scopes.
     * @param string $sTemplate Resource route template to verify.
     * @param array<string,mixed> $aExpected Lowercase concrete collection paths keyed to their known parents.
     * @param string $sLabel Resource name used in failure messages.
     * @return array<string,list<array<array-key, mixed>>> Validated item lists indexed by concrete path, including
     *     confirmed empty lists.
     * @throws RuntimeException If any required path is missing, incomplete, duplicated or inconsistent.
     */
    public static function Collections(array $aReport, string $sTemplate, array $aExpected, string $sLabel): array
    {
        $collections = [];
        $observed = false;
        foreach ($aReport['scopes'] as $scope) {
            if ($scope['product'] !== 'compute' || $scope['template'] !== $sTemplate) {
                continue;
            }
            $observed = true;
            $path = strtolower($scope['path']);
            if (!$scope['complete']) {
                throw new RuntimeException("Incomplete IONOS $sLabel inventory at $path ({$scope['status']}).");
            }
            if ($scope['status'] === 'no_parents' && $scope['items'] === []) {
                continue;
            }
            if (
                !isset($aExpected[$path]) || !array_is_list($scope['items'])
                || $scope['status'] !== ($scope['items'] === [] ? 'empty' : 'present')
            ) {
                throw new RuntimeException("Unexpected or duplicate IONOS $sLabel inventory at $path.");
            }
            unset($aExpected[$path]);
            $collections[$path] = $scope['items'];
        }
        if (!$observed || $aExpected !== []) {
            throw new RuntimeException(
                "Missing IONOS $sLabel inventory at ".(array_key_first($aExpected) ?? $sTemplate).'.'
            );
        }
        return $collections;
    }

    /**
     * Select complete compute scopes and retain their provider paths for diagnostics.
     *
     * @param array<array-key, mixed> $aReport Shared product inventory with its scope records.
     * @param string $sTemplates Compute route templates for which complete coverage is required.
     * @return array{complete:bool,scopes:list<array<array-key, mixed>>} Filtered inventory containing the accepted
     *     compute scopes.
     * @throws RuntimeException If a requested template is missing or any selected scope is incomplete.
     */
    public static function Compute(array $aReport, string ...$sTemplates): array
    {
        $scopes = [];
        foreach ($aReport['scopes'] as $scope) {
            if ($scope['product'] !== 'compute' || !in_array($scope['template'], $sTemplates, true)) {
                continue;
            }
            if (!$scope['complete']) {
                throw new RuntimeException("Incomplete IONOS inventory for {$scope['path']} ({$scope['status']}).");
            }
            $scopes[] = $scope;
        }
        foreach ($sTemplates as $template) {
            if (!in_array($template, array_column($scopes, 'template'), true)) {
                throw new RuntimeException("Missing IONOS inventory for $template.");
            }
        }
        return ['complete' => true, 'scopes' => $scopes];
    }
}
