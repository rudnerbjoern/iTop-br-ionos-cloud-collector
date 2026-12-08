<?php

declare(strict_types=1);

namespace BR\IonosCloud\Collector;

use RuntimeException;

require_once __DIR__ . '/IpFacts.php';
require_once __DIR__ . '/SourceInventory.php';
require_once __DIR__ . '/VmInventory.php';

/** Map application listeners, ordered HTTP actions and independent target memberships from one snapshot. */
final class AlbRoutingInventory
{
    /** Nested forwarding rule collection in the Compute API. */
    public const RULES = '/datacenters/{datacenterId}/applicationloadbalancers/{applicationLoadBalancerId}/forwardingrules';

    /** Validate every balancer's rule pages before allowing native rule expiry. */
    public static function rules(array $report, array $balancers): array
    {
        $parents = [];
        foreach ($balancers as $balancer) {
            $cloud = $balancer['cloud_resource_id'];
            $id = $balancer['provider_resource_id'];
            $parents[strtolower("/datacenters/$cloud/applicationloadbalancers/$id/forwardingrules")] = $balancer;
        }
        $rows = [];
        foreach (SourceInventory::collections($report, self::RULES, $parents, 'ALB forwarding rule') as $path => $items) {
            $balancer = $parents[$path];
            $owner = strtolower($balancer['cloud_resource_id'] . '/' . $balancer['provider_resource_id']);
            foreach ($items as $item) {
                $id = VmInventory::uuid($item['id'] ?? null);
                $attrs = $item['attributes'] ?? [];
                $name = $attrs['name'] ?? null;
                $ip = self::host($attrs['listenerIp'] ?? null);
                $port = $attrs['listenerPort'] ?? null;
                $protocol = $attrs['protocol'] ?? null;
                $key = "$owner/$id";
                if ($id === null || isset($rows[$key]) || !self::validName($name)
                    || !in_array($ip, $balancer['listener_ips'], true) || !self::validPort($port)
                    || !in_array($protocol, ['HTTP', 'HTTPS'], true)) {
                    throw new RuntimeException("Invalid or duplicate ALB forwarding rule at $path ($id).");
                }
                $rows[$key] = ['primary_key' => $key, 'load_balancer_id' => $owner, 'provider_resource_id' => $id,
                    'name' => $name, 'listener_address_id' => $ip, 'listener_port' => $port, 'protocol' => strtolower($protocol),
                    'httpRules' => $attrs['httpRules'] ?? null];
            }
        }
        return array_values($rows);
    }

    /** Return the ordered, named actions independently of their position and target assignment. */
    public static function httpRules(array $rules, array $groups): array
    {
        $knownGroups = array_fill_keys(array_column($groups, 'provider_resource_id'), true);
        $rows = [];
        foreach ($rules as $rule) {
            $parent = $rule['primary_key'];
            $actions = $rule['httpRules'];
            if (!is_array($actions) || !array_is_list($actions)) {
                throw new RuntimeException("Missing or malformed httpRules for ALB forwarding rule $parent.");
            }
            $names = [];
            foreach ($actions as $index => $action) {
                $name = $action['name'] ?? null;
                $type = $action['type'] ?? null;
                if (!self::validName($name) || !in_array($type, ['FORWARD', 'REDIRECT', 'STATIC'], true)
                    || isset($names[mb_strtolower($name)])) {
                    throw new RuntimeException("Invalid or duplicate HTTP rule at position " . ($index + 1) . " on $parent.");
                }
                $names[mb_strtolower($name)] = true;
                $key = $parent . '/' . hash('sha256', $name);
                $group = $location = $code = null;
                if ($type === 'FORWARD') {
                    $group = VmInventory::uuid($action['targetGroup'] ?? null);
                    if ($group === null || !isset($knownGroups[$group])) {
                        throw new RuntimeException("Missing target group for HTTP forward action $key.");
                    }
                } elseif ($type === 'REDIRECT') {
                    $location = $action['location'] ?? null;
                    $code = $action['statusCode'] ?? 301;
                    if (!is_string($location) || trim($location) === '' || $location === '<NULL>'
                        || !in_array($code, [301, 302, 303, 307, 308], true)) {
                        throw new RuntimeException("Invalid redirect location or status code on HTTP rule $key.");
                    }
                } else {
                    $code = $action['statusCode'] ?? 503;
                    if (!is_int($code) || $code < 200 || $code > 599) {
                        throw new RuntimeException("Invalid response code on static HTTP rule $key.");
                    }
                }
                $rows[] = ['primary_key' => $key, 'forwarding_rule_id' => $parent, 'name' => $name, 'position' => $index + 1,
                    'action' => strtolower($type), 'conditions' => self::conditions($action, $key),
                    'target_group_id' => $group, 'redirect_location' => $location, 'status_code' => $code];
            }
        }
        return $rows;
    }

    /** Preserve each reported match expression as a readable line and retain its typed operands. */
    private static function conditions(array $action, string $key): ?string
    {
        if (!array_key_exists('conditions', $action)) {
            return null;
        }
        $conditions = $action['conditions'];
        if (!is_array($conditions) || !array_is_list($conditions)) {
            throw new RuntimeException("Malformed conditions for ALB HTTP rule $key.");
        }
        $lines = [];
        foreach ($conditions as $condition) {
            if (!is_array($condition) || !is_string($condition['type'] ?? null) || trim($condition['type']) === '') {
                throw new RuntimeException("Missing condition type for ALB HTTP rule $key.");
            }
            $expression = ['type' => $condition['type']];
            foreach (['condition', 'negate', 'key', 'value'] as $field) {
                if (!array_key_exists($field, $condition)) {
                    continue;
                }
                $value = $condition[$field];
                if ($value !== null && ($field === 'negate' ? !is_bool($value) : !is_string($value))) {
                    throw new RuntimeException("Invalid condition $field for ALB HTTP rule $key.");
                }
                $expression[$field] = $value;
            }
            $lines[] = json_encode($expression, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        }
        return implode("\n", $lines);
    }

    /** Validate all target lists and retain the referring backend scopes needed for TeemIP placement. */
    public static function members(array $groups, array $httpRules, array $balancers, bool $ipam, bool $ipv6): array
    {
        $networks = [];
        foreach ($balancers as $balancer) {
            $cloud = strtolower($balancer['cloud_resource_id']);
            $owner = "$cloud/" . strtolower($balancer['provider_resource_id']);
            $networks[$owner] = "$cloud/" . $balancer['backend_lan'];
        }
        $contexts = [];
        foreach ($httpRules as $action) {
            if ($action['action'] !== 'forward') {
                continue;
            }
            [$cloud, $balancer] = explode('/', $action['forwarding_rule_id'], 3);
            $owner = "$cloud/$balancer";
            if (!isset($networks[$owner])) {
                throw new RuntimeException("Unknown ALB $owner for HTTP rule " . $action['primary_key'] . '.');
            }
            $contexts[$action['target_group_id']][$networks[$owner]] = true;
        }
        $rows = [];
        foreach ($groups as $group) {
            $id = $group['provider_resource_id'];
            $targets = $group['targets'] ?? null;
            if (!is_array($targets) || !array_is_list($targets)) {
                throw new RuntimeException("Missing or malformed target list for ALB group $id.");
            }
            foreach ($targets as $target) {
                $ip = self::host($target['ip'] ?? null);
                $port = $target['port'] ?? null;
                $weight = $target['weight'] ?? null;
                $maintenance = $target['maintenanceEnabled'] ?? null;
                if ($ip === null || !self::validPort($port) || !is_int($weight) || $weight < 0 || $weight > 256
                    || ($maintenance !== null && !is_bool($maintenance))) {
                    throw new RuntimeException("Invalid endpoint for ALB target group $id.");
                }
                $key = "$id/$ip/$port";
                if (isset($rows[$key])) {
                    throw new RuntimeException("Duplicate endpoint $ip:$port for ALB target group $id.");
                }
                $scope = null;
                $warning = null;
                if ($ipam) {
                    if (!$ipv6 && str_contains($ip, ':')) {
                        $warning = 'IPv6 management is unavailable';
                    } elseif (IpFacts::isPublic($ip)) {
                        $scope = 'public';
                    } elseif (count($contexts[$id] ?? []) === 1) {
                        $scope = array_key_first($contexts[$id]);
                    } else {
                        $warning = 'expected one referring backend LAN, found ' . count($contexts[$id] ?? []);
                    }
                }
                $rows[$key] = ['primary_key' => $key, 'target_group_id' => $id,
                    ($ipam ? 'ipaddress_id' : 'address') => $ip, 'port' => $port, 'weight' => $weight,
                    'maintenance_enabled' => $maintenance === null ? null : ($maintenance ? 'enabled' : 'disabled'),
                    'network' => $scope, 'warning' => $warning];
            }
        }
        return array_values($rows);
    }

    /** Return deduplicated creation requests for the existing shared IPAM sources. */
    public static function memberHosts(array $members): array
    {
        $hosts = [];
        foreach ($members as $row) {
            if (!isset($row['ipaddress_id'], $row['network'])) {
                continue;
            }
            [$scope] = explode('/', $row['network'], 2);
            $ip = $row['ipaddress_id'];
            $hosts["$scope/$ip"] = ['scope' => $scope, 'ip' => $ip];
        }
        return array_values($hosts);
    }

    /** Accept host literals only and canonicalize IPv4 and IPv6 before composing replica keys. */
    private static function host(mixed $value): ?string
    {
        $parsed = IpFacts::parse($value);
        return $parsed !== null && $parsed['prefix'] === null ? $parsed['address'] : null;
    }

    /** Validate names before passing them to native iTop string and reconciliation fields. */
    private static function validName(mixed $value): bool
    {
        return is_string($value) && trim($value) !== '' && $value !== '<NULL>' && mb_strlen($value) <= 255
            && !preg_match('/[\x00-\x1f\x7f]/', $value);
    }

    /** Check the range of a listener or backend service port. */
    private static function validPort(mixed $value): bool
    {
        return is_int($value) && $value >= 1 && $value <= 65535;
    }
}
