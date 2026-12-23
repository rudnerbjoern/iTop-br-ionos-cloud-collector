<?php

/**
 * Check the complete collection of one VDC child resource for every observed parent.
 *
 * @copyright   Copyright (C) 2026 Björn Rudner
 * @license     https://www.gnu.org/licenses/gpl-3.0.en.html
 */

declare(strict_types=1);

namespace BR\IonosCloud\Collector;

use RuntimeException;

/**
 * Check the complete collection of one VDC child resource for every observed parent.
 *
 * Responsibilities:
 * - Verify and gather the requested child collection for every observed VDC.
 *
 * Notes:
 * - An incomplete parent scope prevents that collection from being treated as a full load.
 *
 * @since 0.1.0
 */
final class VdcChildScopes
{
    /**
     * Index complete child resource lists by the VDC that owns each collection.
     *
     * @param array<string,mixed> $aReport Synchronization inventory from the compute endpoint.
     * @param list<array<array-key, mixed>> $aVdcs Validated parent rows.
     * @param string $sResource Compute child collection name below the datacenter route.
     * @return array<string,list<array<array-key, mixed>>> Child items keyed by their owning VDC's provider ID.
     * @throws RuntimeException If a parent, scope, path or child list is missing, duplicated or inconsistent.
     */
    public static function Items(array $aReport, array $aVdcs, string $sResource): array
    {
        if (($aReport['complete'] ?? null) !== true) {
            throw new RuntimeException('Cannot synchronize an incomplete IONOS inventory.');
        }
        $template = '/datacenters/{datacenterId}/'.$sResource;
        $pending = [];
        foreach ($aVdcs as $vdc) {
            $id = $vdc['provider_resource_id'];
            $path = '/datacenters/'.$id.'/'.$sResource;
            if (isset($pending[$path])) {
                throw new RuntimeException('Duplicate VDC in synchronization inventory.');
            }
            $pending[$path] = $id;
        }
        $items = [];
        $noParents = false;
        foreach (array_slice($aReport['scopes'], 1) as $scope) {
            if (
                ($scope['complete'] ?? null) !== true || ($scope['product'] ?? null) !== 'compute'
                || !in_array($scope['template'] ?? null, ['/datacenters/{datacenterId}/lans',
                    '/datacenters/{datacenterId}/natgateways', '/datacenters/{datacenterId}/networkloadbalancers',
                    '/datacenters/{datacenterId}/applicationloadbalancers'], true)
            ) {
                throw new RuntimeException('Unexpected or incomplete VDC child collection.');
            }
            if ($scope['template'] !== $template) {
                continue;
            }
            $rows = $scope['items'] ?? null;
            if (!is_array($rows) || !array_is_list($rows)) {
                throw new RuntimeException('Invalid VDC child collection.');
            }
            $path = $scope['path'] ?? '';
            if (
                $aVdcs === []
                && !$noParents
                && $path === '/datacenters'
                && $rows === []
                && ($scope['status'] ?? null) === 'no_parents'
            ) {
                $noParents = true;
                continue;
            }
            if (!isset($pending[$path]) || ($scope['status'] ?? null) !== ($rows === [] ? 'empty' : 'present')) {
                throw new RuntimeException('Unknown, duplicate or inconsistent VDC child collection.');
            }
            $items[$pending[$path]] = $rows;
            unset($pending[$path]);
        }
        if ($pending !== [] || ($aVdcs === [] && !$noParents)) {
            throw new RuntimeException('Missing VDC child collection.');
        }
        return $items;
    }
}
