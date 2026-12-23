<?php

/**
 * Map application listeners, ordered HTTP actions and independent target memberships from one snapshot.
 *
 * @copyright   Copyright (C) 2026 Björn Rudner
 * @license     https://www.gnu.org/licenses/gpl-3.0.en.html
 */

declare(strict_types=1);

namespace BR\IonosCloud\Collector;

use RuntimeException;

require_once __DIR__.'/IpFacts.php';
require_once __DIR__.'/SourceInventory.php';
require_once __DIR__.'/VmInventory.php';

/**
 * Map application listeners, ordered HTTP actions and independent target memberships from one snapshot.
 *
 * Responsibilities:
 * - Project forwarding rules, ordered HTTP actions and target memberships from their observed parents.
 *
 * Notes:
 * - Rule order and mutable member settings are separate from replica identity.
 *
 * @since 0.3.0
 */
final class AlbRoutingInventory
{
    /** Nested forwarding rule collection in the Compute API. */
    public const RULES = '/datacenters/{datacenterId}/applicationloadbalancers/'
        .'{applicationLoadBalancerId}/forwardingrules';

    /**
     * Validate every balancer's rule pages before allowing native rule expiry.
     *
     * @param array<array-key, mixed> $aReport Inventory report with resource observations and per-scope coverage.
     * @param array<array-key, mixed> $aBalancers Application load balancers with their VDC and configured listener
     *     addresses.
     * @return list<array<array-key, mixed>> Forwarding rule rows carrying their embedded HTTP actions.
     * @throws \RuntimeException A balancer's rule list is incomplete or a forwarding rule has an invalid or repeated
     *     identity or endpoint.
     */
    public static function Rules(array $aReport, array $aBalancers): array
    {
        $parents = [];
        foreach ($aBalancers as $balancer) {
            $cloud = $balancer['cloud_resource_id'];
            $id = $balancer['provider_resource_id'];
            $parents[strtolower("/datacenters/$cloud/applicationloadbalancers/$id/forwardingrules")] = $balancer;
        }
        $rows = [];
        foreach (
            SourceInventory::Collections(
                $aReport,
                self::RULES,
                $parents,
                'ALB forwarding rule'
            ) as $path => $items
        ) {
            $balancer = $parents[$path];
            $owner = strtolower($balancer['cloud_resource_id'].'/'.$balancer['provider_resource_id']);
            foreach ($items as $item) {
                $id = VmInventory::Uuid($item['id'] ?? null);
                $attrs = $item['attributes'] ?? [];
                $name = $attrs['name'] ?? null;
                $ip = self::Host($attrs['listenerIp'] ?? null);
                $port = $attrs['listenerPort'] ?? null;
                $protocol = $attrs['protocol'] ?? null;
                $key = "$owner/$id";
                if (
                    $id === null || isset($rows[$key]) || !self::ValidName($name)
                    || !in_array($ip, $balancer['listener_ips'], true) || !self::ValidPort($port)
                    || !in_array($protocol, ['HTTP', 'HTTPS'], true)
                ) {
                    throw new RuntimeException("Invalid or duplicate ALB forwarding rule at $path ($id).");
                }
                $rows[$key] = ['primary_key' => $key, 'load_balancer_id' => $owner, 'provider_resource_id' => $id,
                    'name' => $name,
                    'listener_address_id' => $ip,
                    'listener_port' => $port,
                    'protocol' => strtolower($protocol),
                    'httpRules' => $attrs['httpRules'] ?? null];
            }
        }
        return array_values($rows);
    }

    /**
     * Return the ordered, named actions independently of their position and target assignment.
     *
     * @param array<array-key, mixed> $aRules Validated forwarding rules with their nested HTTP actions.
     * @param array<array-key, mixed> $aGroups Target group rows with the reported member lists.
     * @return list<array<array-key, mixed>> Ordered action rows with their forwarding rule parent and optional target
     * group.
     * @throws \RuntimeException An HTTP action list, action identity, action-specific value or referenced group is
     * invalid.
     * @throws \JsonException If JSON processing fails.
     */
    public static function HttpRules(array $aRules, array $aGroups): array
    {
        $knownGroups = array_fill_keys(array_column($aGroups, 'provider_resource_id'), true);
        $rows = [];
        foreach ($aRules as $rule) {
            $parent = $rule['primary_key'];
            $actions = $rule['httpRules'];
            if (!is_array($actions) || !array_is_list($actions)) {
                throw new RuntimeException("Missing or malformed httpRules for ALB forwarding rule $parent.");
            }
            $names = [];
            foreach ($actions as $index => $action) {
                $name = $action['name'] ?? null;
                $type = $action['type'] ?? null;
                if (
                    !self::ValidName($name) || !in_array($type, ['FORWARD', 'REDIRECT', 'STATIC'], true)
                    || isset($names[mb_strtolower($name)])
                ) {
                    throw new RuntimeException(
                        "Invalid or duplicate HTTP rule at position ".($index + 1)." on $parent."
                    );
                }
                $names[mb_strtolower($name)] = true;
                $key = $parent.'/'.hash('sha256', $name);
                $group = $location = $code = null;
                if ($type === 'FORWARD') {
                    $group = VmInventory::Uuid($action['targetGroup'] ?? null);
                    if ($group === null || !isset($knownGroups[$group])) {
                        throw new RuntimeException("Missing target group for HTTP forward action $key.");
                    }
                } elseif ($type === 'REDIRECT') {
                    $location = $action['location'] ?? null;
                    $code = $action['statusCode'] ?? 301;
                    if (
                        !is_string($location) || trim($location) === '' || $location === '<NULL>'
                        || !in_array($code, [301, 302, 303, 307, 308], true)
                    ) {
                        throw new RuntimeException("Invalid redirect location or status code on HTTP rule $key.");
                    }
                } else {
                    $code = $action['statusCode'] ?? 503;
                    if (!is_int($code) || $code < 200 || $code > 599) {
                        throw new RuntimeException("Invalid response code on static HTTP rule $key.");
                    }
                }
                $rows[] = [
                    'primary_key' => $key,
                    'forwarding_rule_id' => $parent,
                    'name' => $name,
                    'position' => $index + 1,
                    'action' => strtolower($type),
                    'conditions' => self::Conditions($action, $key),
                    'target_group_id' => $group,
                    'redirect_location' => $location,
                    'status_code' => $code
                ];
            }
        }
        return $rows;
    }

    /**
     * Preserve each reported match expression as a readable line and retain its typed operands.
     *
     * @param array<array-key, mixed> $aAction Provider HTTP action containing the optional condition list.
     * @param string $sKey HTTP rule replica key included in condition errors.
     * @return string|null Newline-separated conditions, an empty string for an empty list, or null if omitted.
     * @throws \RuntimeException The conditions are malformed or contain unsupported operands.
     * @throws \JsonException If JSON processing fails.
     */
    private static function Conditions(array $aAction, string $sKey): ?string
    {
        if (!array_key_exists('conditions', $aAction)) {
            return null;
        }
        $conditions = $aAction['conditions'];
        if (!is_array($conditions) || !array_is_list($conditions)) {
            throw new RuntimeException("Malformed conditions for ALB HTTP rule $sKey.");
        }
        $lines = [];
        foreach ($conditions as $condition) {
            if (!is_array($condition) || !is_string($condition['type'] ?? null) || trim($condition['type']) === '') {
                throw new RuntimeException("Missing condition type for ALB HTTP rule $sKey.");
            }
            $expression = ['type' => $condition['type']];
            foreach (['condition', 'negate', 'key', 'value'] as $field) {
                if (!array_key_exists($field, $condition)) {
                    continue;
                }
                $value = $condition[$field];
                if ($value !== null && ($field === 'negate' ? !is_bool($value) : !is_string($value))) {
                    throw new RuntimeException("Invalid condition $field for ALB HTTP rule $sKey.");
                }
                $expression[$field] = $value;
            }
            $lines[] = json_encode($expression, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        }
        return implode("\n", $lines);
    }

    /**
     * Validate all target lists and retain the referring backend scopes needed for TeemIP placement.
     *
     * @param array<array-key, mixed> $aGroups Target group rows with the reported member lists.
     * @param array<array-key, mixed> $aHttpRules Projected HTTP actions, including their forwarding rule and target
     *     group references.
     * @param array<array-key, mixed> $aBalancers Validated load balancers from the compute inventory.
     * @param bool $bIpam Whether to use TeemIP address references in place of literal addresses.
     * @param bool $bIpv6 Whether the installed TeemIP profile supports IPv6 hosts.
     * @return list<array<array-key, mixed>> Member source rows with endpoint identity and placement evidence.
     * @throws \RuntimeException Group membership is malformed, refers to an unknown balancer or repeats an endpoint.
     */
    public static function Members(
        array $aGroups,
        array $aHttpRules,
        array $aBalancers,
        bool $bIpam,
        bool $bIpv6
    ): array {
        $networks = [];
        foreach ($aBalancers as $balancer) {
            $cloud = strtolower($balancer['cloud_resource_id']);
            $owner = "$cloud/".strtolower($balancer['provider_resource_id']);
            $networks[$owner] = "$cloud/".$balancer['backend_lan'];
        }
        $contexts = [];
        foreach ($aHttpRules as $action) {
            if ($action['action'] !== 'forward') {
                continue;
            }
            [$cloud, $balancer] = explode('/', $action['forwarding_rule_id'], 3);
            $owner = "$cloud/$balancer";
            if (!isset($networks[$owner])) {
                throw new RuntimeException("Unknown ALB $owner for HTTP rule ".$action['primary_key'].'.');
            }
            $contexts[$action['target_group_id']][$networks[$owner]] = true;
        }
        $rows = [];
        foreach ($aGroups as $group) {
            $id = $group['provider_resource_id'];
            $targets = $group['targets'] ?? null;
            if (!is_array($targets) || !array_is_list($targets)) {
                throw new RuntimeException("Missing or malformed target list for ALB group $id.");
            }
            foreach ($targets as $target) {
                $ip = self::Host($target['ip'] ?? null);
                $port = $target['port'] ?? null;
                $weight = $target['weight'] ?? null;
                $maintenance = $target['maintenanceEnabled'] ?? null;
                if (
                    $ip === null || !self::ValidPort($port) || !is_int($weight) || $weight < 0 || $weight > 256
                    || ($maintenance !== null && !is_bool($maintenance))
                ) {
                    throw new RuntimeException("Invalid endpoint for ALB target group $id.");
                }
                $key = "$id/$ip/$port";
                if (isset($rows[$key])) {
                    throw new RuntimeException("Duplicate endpoint $ip:$port for ALB target group $id.");
                }
                $scope = null;
                $warning = null;
                if ($bIpam) {
                    if (!$bIpv6 && str_contains($ip, ':')) {
                        $warning = 'IPv6 management is unavailable';
                    } elseif (IpFacts::IsPublic($ip)) {
                        $scope = 'public';
                    } elseif (count($contexts[$id] ?? []) === 1) {
                        $scope = array_key_first($contexts[$id]);
                    } else {
                        $warning = 'expected one referring backend LAN, found '.count($contexts[$id] ?? []);
                    }
                }
                $rows[$key] = ['primary_key' => $key, 'target_group_id' => $id,
                    ($bIpam ? 'ipaddress_id' : 'address') => $ip, 'port' => $port, 'weight' => $weight,
                    'maintenance_enabled' => $maintenance === null ? null : ($maintenance ? 'enabled' : 'disabled'),
                    'network' => $scope, 'warning' => $warning];
            }
        }
        return array_values($rows);
    }

    /**
     * Return deduplicated creation requests for the existing shared IPAM sources.
     *
     * @param array<array-key, mixed> $aMembers Projected target group member rows.
     * @return list<array{scope:string,ip:string}> Unique host requests for members with a known placement scope.
     */
    public static function MemberHosts(array $aMembers): array
    {
        $hosts = [];
        foreach ($aMembers as $row) {
            if (!isset($row['ipaddress_id'], $row['network'])) {
                continue;
            }
            [$scope] = explode('/', $row['network'], 2);
            $ip = $row['ipaddress_id'];
            $hosts["$scope/$ip"] = ['scope' => $scope, 'ip' => $ip];
        }
        return array_values($hosts);
    }

    /**
     * Accept host literals only and canonicalize IPv4 and IPv6 before composing replica keys.
     *
     * @param mixed $Value Reported endpoint address, expected to be a host literal.
     * @return string|null Canonical address, or null for an invalid literal or a network prefix.
     */
    private static function Host(mixed $Value): ?string
    {
        $parsed = IpFacts::Parse($Value);
        return $parsed !== null && $parsed['prefix'] === null ? $parsed['address'] : null;
    }

    /**
     * Validate names before passing them to native iTop string and reconciliation fields.
     *
     * @param mixed $Value Reported name of a listener or HTTP action.
     * @return bool True if the name can be used as a native reconciliation value.
     */
    private static function ValidName(mixed $Value): bool
    {
        return is_string($Value) && trim($Value) !== '' && $Value !== '<NULL>' && mb_strlen($Value) <= 255
            && !preg_match('/[\x00-\x1f\x7f]/', $Value);
    }

    /**
     * Check the range of a listener or backend service port.
     *
     * @param mixed $Value Reported TCP service port.
     * @return bool True for an integer in the inclusive range 1 through 65535.
     */
    private static function ValidPort(mixed $Value): bool
    {
        return is_int($Value) && $Value >= 1 && $Value <= 65535;
    }
}
