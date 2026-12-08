<?php

/**
 * Validate each VDC's complete server listing independently of the other VDCs.
 *
 * @copyright   Copyright (C) 2026 Björn Rudner
 * @license     https://www.gnu.org/licenses/gpl-3.0.en.html
 */

declare(strict_types=1);

namespace BR\IonosCloud\Collector;

use RuntimeException;

/**
 * Validate each VDC's complete server listing independently of the other VDCs.
 *
 * Responsibilities:
 *  - Validate the per-VDC server lists and map observed VM properties into source rows.
 *
 * Notes:
 *  - Missing or ambiguous server coverage is reported before a full load.
 */
final class VmInventory
{
    public const TEMPLATE = '/datacenters/{datacenterId}/servers';

    /**
     * Return native source rows and report any incomplete scope or ambiguous provider observations.
     *
     * @param array $report Shared compute inventory containing each VDC server listing.
     * @param list<array> $vdcs Validated Cloud rows with their provider and organization IDs.
     * @param callable(string):void $reportError Receives a diagnostic for each rejected VDC server list.
     * @return list<array> VM source rows from complete and unambiguous listings.
     */
    public static function rows(array $report, array $vdcs, callable $reportError): array
    {
        $scopes = [];
        foreach ($report['scopes'] as $scope) {
            if ($scope['template'] === self::TEMPLATE && $scope['product'] === 'compute') {
                $scopes[$scope['path']][] = $scope;
            }
        }
        $result = [];
        foreach ($vdcs as $vdc) {
            $vdcId = $vdc['provider_resource_id'];
            $matches = $scopes["/datacenters/$vdcId/servers"] ?? [];
            $scope = $matches[0] ?? null;
            if (count($matches) !== 1 || !$scope['complete']) {
                $status = $scope['status'] ?? 'missing';
                $reportError("Incomplete IONOS server listing for VDC $vdcId ($status).");
                continue;
            }
            $hostId = strtolower($vdcId);
            $rows = [];
            $names = [];
            try {
                foreach ($scope['items'] as $item) {
                    $id = self::uuid($item['id']);
                    $attributes = $item['attributes'];
                    $name = self::property($attributes['name'] ?? null);
                    $type = self::property($attributes['type'] ?? null);
                    if ($id === null || $name === null || $type === null || isset($rows[$id])) {
                        throw new RuntimeException('Invalid or repeated server identity, name or type.');
                    }
                    $matchName = mb_strtolower($name);
                    if (isset($names[$matchName])) {
                        throw new RuntimeException('Multiple IONOS servers have the same name in this VDC.');
                    }
                    $names[$matchName] = true;
                    $cpu = self::measurement($attributes['cores'] ?? null);
                    $ram = self::measurement($attributes['ram'] ?? null);
                    $rows[$id] = [
                        'primary_key' => $hostId . '/' . $id, 'virtualhost_id' => $hostId,
                        'provider_resource_id' => $id, 'name' => $name, 'status' => 'production',
                        'hostname' => self::property($attributes['hostname'] ?? null),
                        'ionos_server_type' => $type, 'cpu' => $cpu, 'ram' => $ram !== null ? "$ram MB" : null,
                        'org_id' => $vdc['org_id'],
                    ];
                }
            } catch (RuntimeException $error) {
                $reportError("Invalid IONOS server listing for VDC $vdcId. {$error->getMessage()}");
                continue;
            }
            array_push($result, ...array_values($rows));
        }
        return $result;
    }

    /**
     * Normalize a provider identifier for UUID-based reconciliation.
     *
     * @param mixed $value Provider value to check against the UUID format.
     * @return string|null Lowercase UUID, or null if the value is absent or malformed.
     */
    public static function uuid(mixed $value): ?string
    {
        return is_string($value) && preg_match('/^[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}$/Di', $value)
            ? strtolower($value) : null;
    }

    /**
     * Check that an observed VM property can be represented in a native text field.
     *
     * @param mixed $value Raw provider text to validate.
     * @return string|null Original text, or null for empty, oversized, untrimmed or unsafe values.
     */
    private static function property(mixed $value): ?string
    {
        return is_string($value) && $value !== '' && $value !== '<NULL>' && trim($value) === $value
            && mb_strlen($value) <= 255 && !preg_match('/[\x00-\x1F\x7F]/', $value) ? $value : null;
    }

    /**
     * Convert an observed CPU count or RAM measurement into a native source cell.
     *
     * @param mixed $value Provider measurement, or null if it was omitted.
     * @return string|null Positive integer as decimal text, or null for a missing measurement.
     * @throws RuntimeException If the supplied value is not a positive integer.
     */
    private static function measurement(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }
        if (!is_int($value) || $value <= 0) {
            throw new RuntimeException('Invalid reported CPU or RAM.');
        }
        return (string) $value;
    }
}
