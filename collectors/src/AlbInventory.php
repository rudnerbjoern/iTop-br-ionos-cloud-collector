<?php

/**
 * Project the VDC-scoped ALBs and independent contract-level target groups.
 *
 * @copyright   Copyright (C) 2026 Björn Rudner
 * @license     https://www.gnu.org/licenses/gpl-3.0.en.html
 */

declare(strict_types=1);

namespace BR\IonosCloud\Collector;

use RuntimeException;

require_once __DIR__.'/ManagedLoadBalancerInventory.php';
require_once __DIR__.'/SourceInventory.php';
require_once __DIR__.'/VmInventory.php';

/**
 * Project the VDC-scoped ALBs and independent contract-level target groups.
 *
 * Responsibilities:
 * - Collect VDC-scoped balancers and contract-wide target groups, including unused groups.
 *
 * Notes:
 * - Group membership evidence is retained for processing by the separate member source.
 *
 * @since 0.3.0
 */
final class AlbInventory
{
    public const BALANCERS = '/datacenters/{datacenterId}/applicationloadbalancers';
    public const GROUPS = '/targetgroups';

    /**
     * Return ALBs with their observed LAN roles and canonical IP addresses.
     *
     * @param array<array-key, mixed> $aReport Inventory report with resource observations and per-scope coverage.
     * @param list<array<string,mixed>> $aVdcs Validated VDC rows from the same inventory.
     * @param list<array<string,mixed>> $aLans Validated Cloud LAN rows used to resolve both balancer roles.
     * @return list<array<array-key, mixed>> Balancers with validated LAN roles and listener and backend address
     *     observations.
     * @throws \RuntimeException A required VDC collection is incomplete or a balancer identity or LAN role is invalid.
     */
    public static function LoadBalancers(array $aReport, array $aVdcs, array $aLans): array
    {
        $selected = SourceInventory::Compute(
            $aReport,
            '/datacenters',
            '/datacenters/{datacenterId}/lans',
            self::BALANCERS
        );
        return ManagedLoadBalancerInventory::LoadBalancers($selected, $aVdcs, $aLans, 'applicationloadbalancers');
    }

    /**
     * Return all groups, including unused groups, and retain raw membership evidence for its own source.
     *
     * @param array<array-key, mixed> $aReport Inventory report with resource observations and per-scope coverage.
     * @param int $iOrg Native organization ID owning the imported CIs.
     * @return list<array<array-key, mixed>> Group source rows including the original membership evidence.
     * @throws \RuntimeException Target group coverage is incomplete, a UUID is repeated or a group has invalid
     *     attributes.
     */
    public static function TargetGroups(array $aReport, int $iOrg): array
    {
        $scopes = SourceInventory::Compute($aReport, self::GROUPS)['scopes'];
        $scope = $scopes[0];
        $items = $scope['items'] ?? null;
        if (
            count($scopes) !== 1 || $scope['path'] !== self::GROUPS || !is_array($items) || !array_is_list($items)
            || $scope['status'] !== ($items === [] ? 'empty' : 'present')
        ) {
            throw new RuntimeException('Unexpected or duplicate IONOS inventory for /targetgroups.');
        }
        $groups = [];
        foreach ($items as $item) {
            $id = VmInventory::Uuid($item['id'] ?? null);
            $attributes = $item['attributes'] ?? [];
            $algorithm = $attributes['algorithm'] ?? null;
            $name = $attributes['name'] ?? null;
            $protocol = $attributes['protocol'] ?? null;
            $version = $attributes['protocolVersion'] ?? null;
            if (
                $id === null || isset($groups[$id]) || !self::ValidText($name) || !self::ValidText($protocol)
                || ($version !== null && !self::ValidText($version)) || !is_string($algorithm)
                || !in_array(strtolower($algorithm), ['round_robin', 'least_connection', 'random', 'source_ip'], true)
            ) {
                throw new RuntimeException(
                    'Invalid or duplicate IONOS target group at /targetgroups/'.($id ?? '?').'.'
                );
            }
            $groups[$id] = ['primary_key' => $id, 'provider_resource_id' => $id, 'org_id' => $iOrg, 'name' => $name,
                'status' => 'production', 'algorithm' => strtolower($algorithm), 'protocol' => $protocol,
                'protocol_version' => $version, 'targets' => $attributes['targets'] ?? null];
        }
        return array_values($groups);
    }

    /**
     * Check whether the provider value fits a native text cell without colliding with the Base null marker.
     *
     * @param mixed $Value Candidate target group text value.
     * @return bool True for a nonempty string suitable for a native text cell.
     */
    private static function ValidText(mixed $Value): bool
    {
        return is_string($Value) && trim($Value) !== '' && mb_strlen($Value) <= 255 && $Value !== '<NULL>'
            && !preg_match('/[\x00-\x1f\x7f]/', $Value);
    }
}
