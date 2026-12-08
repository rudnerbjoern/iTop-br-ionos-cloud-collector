<?php

declare(strict_types=1);

namespace BR\IonosCloud\Collector;

use RuntimeException;

require_once __DIR__ . '/ManagedLoadBalancerInventory.php';
require_once __DIR__ . '/SourceInventory.php';
require_once __DIR__ . '/VmInventory.php';

/** Project the VDC-scoped ALBs and independent contract-level target groups. */
final class AlbInventory
{
    public const BALANCERS = '/datacenters/{datacenterId}/applicationloadbalancers';
    public const GROUPS = '/targetgroups';

    /** Return ALBs with their observed LAN roles and canonical IP addresses. */
    public static function loadBalancers(array $report, array $vdcs, array $lans): array
    {
        $selected = SourceInventory::compute($report, '/datacenters', '/datacenters/{datacenterId}/lans', self::BALANCERS);
        return ManagedLoadBalancerInventory::loadBalancers($selected, $vdcs, $lans, 'applicationloadbalancers');
    }

    /** Return all groups, including unused groups, and retain raw membership evidence for its own source. */
    public static function targetGroups(array $report, int $org): array
    {
        $scopes = SourceInventory::compute($report, self::GROUPS)['scopes'];
        $scope = $scopes[0];
        $items = $scope['items'] ?? null;
        if (count($scopes) !== 1 || $scope['path'] !== self::GROUPS || !is_array($items) || !array_is_list($items)
            || $scope['status'] !== ($items === [] ? 'empty' : 'present')) {
            throw new RuntimeException('Unexpected or duplicate IONOS inventory for /targetgroups.');
        }
        $groups = [];
        foreach ($items as $item) {
            $id = VmInventory::uuid($item['id'] ?? null);
            $attributes = $item['attributes'] ?? [];
            $algorithm = $attributes['algorithm'] ?? null;
            $name = $attributes['name'] ?? null;
            $protocol = $attributes['protocol'] ?? null;
            $version = $attributes['protocolVersion'] ?? null;
            if ($id === null || isset($groups[$id]) || !self::validText($name) || !self::validText($protocol)
                || ($version !== null && !self::validText($version)) || !is_string($algorithm)
                || !in_array(strtolower($algorithm), ['round_robin', 'least_connection', 'random', 'source_ip'], true)) {
                throw new RuntimeException('Invalid or duplicate IONOS target group at /targetgroups/' . ($id ?? '?') . '.');
            }
            $groups[$id] = ['primary_key' => $id, 'provider_resource_id' => $id, 'org_id' => $org, 'name' => $name,
                'status' => 'production', 'algorithm' => strtolower($algorithm), 'protocol' => $protocol,
                'protocol_version' => $version, 'targets' => $attributes['targets'] ?? null];
        }
        return array_values($groups);
    }

    /** Check whether the provider value fits a native text cell without colliding with the Base null marker. */
    private static function validText(mixed $value): bool
    {
        return is_string($value) && trim($value) !== '' && mb_strlen($value) <= 255 && $value !== '<NULL>'
            && !preg_match('/[\x00-\x1f\x7f]/', $value);
    }
}
