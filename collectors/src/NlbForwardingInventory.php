<?php

declare(strict_types=1);

namespace BR\IonosCloud\Collector;

use RuntimeException;

require_once __DIR__ . '/IpFacts.php';
require_once __DIR__ . '/SourceInventory.php';
require_once __DIR__ . '/VmInventory.php';

/** Validate forwarding rules and their embedded endpoint lists from the same NLB snapshot. */
final class NlbForwardingInventory
{
    /** Rule lists belong to one balancer in one observed VDC. */
    public const RULES = '/datacenters/{datacenterId}/networkloadbalancers/{networkLoadBalancerId}/forwardingrules';

    /**
     * Return rules with their original target observations for the subsequent target source.
     * @param list<array> $balancers Complete validated NLB inventory.
     * @return list<array> Native rule columns plus the embedded target list, if reported.
     */
    public static function rules(array $report, array $balancers): array
    {
        $pending = [];
        foreach ($balancers as $balancer) {
            $cloud = strtolower($balancer['cloud_resource_id']);
            $id = $balancer['provider_resource_id'];
            $pending["/datacenters/$cloud/networkloadbalancers/$id/forwardingrules"] = $balancer;
        }
        $rows = [];
        foreach (SourceInventory::compute($report, self::RULES)['scopes'] as $scope) {
            $path = strtolower($scope['path']);
            $items = $scope['items'];
            if ($scope['status'] === 'no_parents' && $items === []) {
                continue;
            }
            if (!isset($pending[$path]) || !is_array($items) || !array_is_list($items)
                || $scope['status'] !== ($items === [] ? 'empty' : 'present')) {
                throw new RuntimeException("Unexpected or duplicate NLB rule collection at $path.");
            }
            $balancer = $pending[$path];
            unset($pending[$path]);
            $owner = strtolower($balancer['cloud_resource_id']) . '/' . $balancer['provider_resource_id'];
            foreach ($items as $item) {
                $id = VmInventory::uuid($item['id'] ?? null);
                $key = "$owner/$id";
                if ($id === null || isset($rows[$key])) {
                    throw new RuntimeException("Invalid or repeated NLB forwarding rule UUID at $path.");
                }
                $attrs = $item['attributes'];
                $name = $attrs['name'] ?? null;
                $listener = self::host($attrs['listenerIp'] ?? null);
                $port = $attrs['listenerPort'] ?? null;
                $protocol = $attrs['protocol'] ?? null;
                $algorithm = $attrs['algorithm'] ?? null;
                if (!is_string($name) || trim($name) === '' || $name === '<NULL>' || mb_strlen($name) > 255
                    || preg_match('/[\x00-\x1f\x7f]/', $name) || !in_array($protocol, ['TCP', 'HTTP'], true)
                    || !in_array($algorithm, ['ROUND_ROBIN', 'LEAST_CONNECTION', 'RANDOM', 'SOURCE_IP'], true)
                    || !self::validPort($port) || !in_array($listener, $balancer['listener_ips'], true)) {
                    throw new RuntimeException("Invalid properties or unassigned listener for NLB forwarding rule $key.");
                }
                $rows[$key] = ['primary_key' => $key, 'load_balancer_id' => $owner, 'provider_resource_id' => $id,
                    'name' => $name, 'listener_address_id' => $listener, 'listener_port' => $port,
                    'protocol' => strtolower($protocol), 'algorithm' => strtolower($algorithm), 'targets' => $attrs['targets'] ?? null];
            }
        }
        if ($pending !== []) {
            throw new RuntimeException('Missing NLB forwarding rule inventory at ' . array_key_first($pending) . '.');
        }
        return array_values($rows);
    }

    /** Require the complete list for every rule before emitting a source with native deletion. */
    public static function targets(array $rules, bool $ipam, bool $ipv6): array
    {
        $rows = [];
        foreach ($rules as $rule) {
            $key = $rule['primary_key'];
            if (!is_array($rule['targets']) || !array_is_list($rule['targets'])) {
                throw new RuntimeException("Missing or malformed target list for NLB forwarding rule $key.");
            }
            foreach ($rule['targets'] as $target) {
                $ip = self::host($target['ip'] ?? null);
                $port = $target['port'] ?? null;
                $weight = $target['weight'] ?? null;
                if ($ip === null || !self::validPort($port) || !is_int($weight) || $weight < 0 || $weight > 256) {
                    throw new RuntimeException("Invalid endpoint or weight for NLB forwarding rule $key.");
                }
                if ($ipam && !$ipv6 && str_contains($ip, ':')) {
                    throw new RuntimeException("IPv6 management is required for target $ip on NLB forwarding rule $key.");
                }
                $membership = "$key/$ip/$port";
                if (isset($rows[$membership])) {
                    throw new RuntimeException("Duplicate target endpoint for NLB forwarding rule $key.");
                }
                $rows[$membership] = ['primary_key' => $membership, 'rule_id' => $key,
                    ($ipam ? 'ipaddress_id' : 'address') => $ip, 'port' => $port, 'weight' => $weight];
            }
        }
        return array_values($rows);
    }

    /** Return the canonical host of an endpoint explicitly supplied without a prefix. */
    private static function host(mixed $value): ?string
    {
        $host = IpFacts::parse($value);
        return $host !== null && $host['prefix'] === null ? $host['address'] : null;
    }

    /** IONOS requires integer listener and target ports in the TCP service range. */
    private static function validPort(mixed $port): bool
    {
        return is_int($port) && $port >= 1 && $port <= 65535;
    }
}
