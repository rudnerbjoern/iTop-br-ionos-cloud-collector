<?php

/**
 * Project server GPU cards and preserve per-VM inventory coverage.
 *
 * @copyright   Copyright (C) 2026 Björn Rudner
 * @license     https://www.gnu.org/licenses/gpl-3.0.en.html
 */

declare(strict_types=1);

namespace BR\IonosCloud\Collector;

use RuntimeException;

require_once __DIR__ . '/SourceInventory.php';
require_once __DIR__ . '/VmInventory.php';

/**
 * GPU inventory for the native sources attached to individual VMs.
 *
 * Responsibilities:
 *  - Retain the card UUID and the reported name, vendor, model and attachment mode.
 *  - Supply only verified, complete lists for uniquely identified servers.
 *
 * Notes:
 *  - Cards of the same model on the same VM remain distinct provider instances.
 */
final class GpuInventory
{
    /** Compute collection of cards attached to a particular server. */
    public const TEMPLATE = '/datacenters/{datacenterId}/servers/{serverId}/gpus';

    /**
     * Extract the allowlisted card properties for both reporting and synchronization.
     *
     * @param string $id Canonical provider UUID of this card.
     * @param mixed $properties GPU properties from the individual API item.
     * @return array{id:string,attributes:array,ipFacts:array} Projected observation.
     * @throws InventoryError If reported fields cannot be safely represented in native text attributes.
     */
    public static function project(string $id, mixed $properties): array
    {
        if (!is_array($properties)) {
            throw new InventoryError('invalid_gpu_properties');
        }
        $attributes = array_intersect_key($properties, array_flip(['name', 'vendor', 'model', 'type']));
        foreach ($attributes as $field => $value) {
            if ($value === null || $value === '') {
                unset($attributes[$field]);
            } elseif (!is_string($value) || $value === '<NULL>' || trim($value) !== $value
                || mb_strlen($value) > 255 || preg_match('/[\x00-\x1f\x7f]/', $value)) {
                throw new InventoryError('invalid_gpu_property');
            }
        }
        return ['id' => $id, 'attributes' => $attributes, 'ipFacts' => []];
    }

    /**
     * Prepare one full load per VM, including confirmed empty lists.
     *
     * @param array $report Shared compute inventory with concrete GPU paths and coverage.
     * @param list<array> $servers Verified VM rows with their VDC and server UUIDs.
     * @param int $org Customer organization assigned to the cards.
     * @param callable(string):void $reportError Report withheld sources while processing independent VMs.
     * @return array<string,list<array>> Native card rows keyed by their parent VM's UUID.
     */
    public static function byServer(array $report, array $servers, int $org, callable $reportError): array
    {
        $byPath = [];
        foreach ($report['scopes'] as $scope) {
            if ($scope['product'] === 'compute' && $scope['template'] === self::TEMPLATE) {
                $byPath[strtolower($scope['path'])][] = $scope;
            }
        }
        $counts = array_count_values(array_column($servers, 'provider_resource_id'));
        $groups = [];
        foreach ($servers as $server) {
            $id = $server['provider_resource_id'];
            $path = '/datacenters/' . $server['virtualhost_id'] . "/servers/$id/gpus";
            if ($counts[$id] !== 1) {
                $reportError("Ambiguous IONOS server UUID for GPU inventory at $path.");
                continue;
            }
            try {
                $list = SourceInventory::collections(['scopes' => $byPath[$path] ?? []],
                    self::TEMPLATE, [$path => true], 'GPU')[$path];
            } catch (RuntimeException $error) {
                $reportError($error->getMessage());
                continue;
            }
            $rows = [];
            foreach ($list as $card) {
                $uuid = $card['id'];
                $attrs = $card['attributes'];
                $rows[] = ['primary_key' => $uuid, 'provider_resource_id' => $uuid,
                    'virtualmachine_id' => $id, 'org_id' => $org, 'name' => $attrs['name'] ?? "GPU $uuid",
                    'vendor' => $attrs['vendor'] ?? null, 'model' => $attrs['model'] ?? null,
                    'attachment_mode' => $attrs['type'] ?? null, 'status' => 'production'];
            }
            $groups[$id] = $rows;
        }
        return $groups;
    }
}
