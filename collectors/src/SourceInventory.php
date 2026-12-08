<?php

declare(strict_types=1);

namespace BR\IonosCloud\Collector;

use RuntimeException;
use Throwable;

/** Prepare each source from the portion of the shared inventory it consumes. */
final class SourceInventory
{
    /** Block the named sources if their inputs or target context cannot be prepared. */
    public static function prepare(string|array $sources, callable $prepare): mixed
    {
        try {
            return $prepare();
        } catch (Throwable $failure) {
            foreach ((array) $sources as $source) {
                SourceFailures::block($source, $failure->getMessage());
            }
            return null;
        }
    }

    /** Require exactly one complete, possibly empty result for each path in this source's scope. */
    public static function collections(array $report, string $template, array $expected, string $label): array
    {
        $collections = [];
        $observed = false;
        foreach ($report['scopes'] as $scope) {
            if ($scope['product'] !== 'compute' || $scope['template'] !== $template) {
                continue;
            }
            $observed = true;
            $path = strtolower($scope['path']);
            if (!$scope['complete']) {
                throw new RuntimeException("Incomplete IONOS $label inventory at $path ({$scope['status']}).");
            }
            if ($scope['status'] === 'no_parents' && $scope['items'] === []) {
                continue;
            }
            if (!isset($expected[$path]) || !array_is_list($scope['items'])
                || $scope['status'] !== ($scope['items'] === [] ? 'empty' : 'present')) {
                throw new RuntimeException("Unexpected or duplicate IONOS $label inventory at $path.");
            }
            unset($expected[$path]);
            $collections[$path] = $scope['items'];
        }
        if (!$observed || $expected !== []) {
            throw new RuntimeException("Missing IONOS $label inventory at " . (array_key_first($expected) ?? $template) . '.');
        }
        return $collections;
    }

    /** Select complete compute scopes and retain their provider paths for diagnostics. */
    public static function compute(array $report, string ...$templates): array
    {
        $scopes = [];
        foreach ($report['scopes'] as $scope) {
            if ($scope['product'] !== 'compute' || !in_array($scope['template'], $templates, true)) {
                continue;
            }
            if (!$scope['complete']) {
                throw new RuntimeException("Incomplete IONOS inventory for {$scope['path']} ({$scope['status']}).");
            }
            $scopes[] = $scope;
        }
        foreach ($templates as $template) {
            if (!in_array($template, array_column($scopes, 'template'), true)) {
                throw new RuntimeException("Missing IONOS inventory for $template.");
            }
        }
        return ['complete' => true, 'scopes' => $scopes];
    }
}
