<?php

/**
 * Read IONOS reservation membership and per-member IPv4 consumer evidence.
 *
 * @copyright   Copyright (C) 2026 Björn Rudner
 * @license     https://www.gnu.org/licenses/gpl-3.0.en.html
 */

declare(strict_types=1);

namespace BR\IonosCloud\Collector;

require_once __DIR__ . '/IpFacts.php';
require_once __DIR__ . '/VmInventory.php';
require_once __DIR__ . '/VpnInventory.php';

/**
 * Read IONOS reservation membership and per-member IPv4 consumer evidence.
 *
 * Responsibilities:
 *  - Project reservation members and reconcile per-address evidence of consumers.
 *
 * Notes:
 *  - Missing or malformed membership data cannot establish that an address is free.
 */
final class Ipv4Reservations
{
    /** Contract-wide Cloud API collection of public reservations. */
    public const TEMPLATE = '/ipblocks';

    /** Provider fields describing the resource consuming an individual member. */
    private const CONSUMER_FIELDS = ['mac', 'nicId', 'serverId', 'serverName', 'datacenterId', 'datacenterName',
        'k8sNodePoolUuid', 'k8sClusterUuid'];

    /**
     * Keep only documented properties and preserve malformed or omitted lists as unknown evidence.
     *
     * @param array $properties Properties object from the provider response.
     * @return array<string,mixed> Allowed reservation properties with invalid or missing membership evidence preserved.
     */
    public static function project(array $properties): array
    {
        $attributes = [];
        foreach (['name', 'location', 'size'] as $field) {
            if (array_key_exists($field, $properties)) {
                $value = $properties[$field];
                $attributes[$field] = is_string($value) || is_int($value) ? $value : null;
            }
        }
        foreach (['ips', 'ipConsumers'] as $field) {
            if (!array_key_exists($field, $properties)) {
                continue;
            }
            $list = $properties[$field];
            if (!is_array($list) || !array_is_list($list)) {
                $attributes[$field] = null;
                continue;
            }
            $attributes[$field] = $field === 'ips'
                ? array_map(
                    /**
                     * Keep one reservation address entry for membership validation.
                     *
                     * @param mixed $ip One raw entry in the public reservation's IP list.
                     * @return string|null Original address text, or null for a non-string member.
                     */
                    static fn ($ip) => is_string($ip) ? $ip : null,
                    $list
                )
                : array_map(self::projectConsumer(...), $list);
        }
        return $attributes;
    }

    /**
     * Project consumer identifiers; an invalid field keeps the list from authorizing negative evidence.
     *
     * @param mixed $raw One consumer record reported for a reservation.
     * @return array|null Allowed consumer identity fields, or null for a malformed consumer record.
     */
    private static function projectConsumer(mixed $raw): ?array
    {
        if (!is_array($raw)) {
            return null;
        }
        $consumer = array_intersect_key($raw, array_flip(['ip', ...self::CONSUMER_FIELDS]));
        return array_map(
            /**
             * Keep the allowed scalar representation of a consumer identity field.
             *
             * @param mixed $value One projected consumer identity field.
             * @return string|false|null Original string or null, or false for an unexpected field type.
             */
            static fn ($value) => is_string($value) || $value === null ? $value : false,
            $consumer
        );
    }

    /**
     * Index public IPv4 reservations and the observed usage of their member addresses.
     *
     * @param array<string,mixed> $report Compute inventory for the configured contract.
     * @return array<string,array{name:string,location:string,complete:bool,members:array<string,?bool>}> Validated reservations indexed by provider UUID.
     *     Each member is true if consumed, false if unused in a complete consumer list, or null if unknown.
     *     The complete flag describes membership coverage.
     * @throws InventoryError A reservation identity is invalid or repeated, or an IP appears in more than one reservation.
     */
    public static function blocks(array $report): array
    {
        $scopes = array_values(array_filter(
            $report['scopes'],
            /**
             * Select the compute scope that lists public IPv4 reservations.
             *
             * @param array<string,mixed> $scope Inventory scope to compare with the contract-level IP block route.
             * @return bool True for the contract-wide compute IP block collection.
             */
            static fn ($scope): bool =>
                $scope['product'] === 'compute' && $scope['template'] === self::TEMPLATE && $scope['path'] === self::TEMPLATE
        ));
        if (count($scopes) !== 1) {
            return [];
        }
        $scope = $scopes[0];
        if (($scope['status'] ?? '') === 'missing_or_repeated_id') {
            throw new InventoryError('ambiguous_ip_block_identity');
        }
        $blocks = [];
        $owners = [];
        foreach ($scope['items'] as $item) {
            $id = VmInventory::uuid($item['id']);
            if ($id === null || isset($blocks[$id])) {
                throw new InventoryError('ambiguous_ip_block_identity');
            }
            $attrs = $item['attributes'];
            $members = [];
            $ips = $attrs['ips'] ?? null;
            $complete = $scope['complete'] && is_array($ips) && array_is_list($ips);
            foreach (is_array($ips) ? $ips : [] as $raw) {
                $ip = self::host($raw);
                if ($ip === null || array_key_exists($ip, $members)) {
                    $complete = false;
                    continue;
                }
                if (isset($owners[$ip])) {
                    throw new InventoryError('ambiguous_ip_block_membership');
                }
                $owners[$ip] = $id;
                $members[$ip] = null;
            }
            if (array_key_exists('size', $attrs) && $attrs['size'] !== count($members)) {
                $complete = false;
            }
            self::applyConsumers($members, $attrs['ipConsumers'] ?? null, $complete);
            $blocks[$id] = [
                'name' => is_string($attrs['name'] ?? null) ? $attrs['name'] : '',
                'location' => is_string($attrs['location'] ?? null) ? $attrs['location'] : '',
                'complete' => $complete, 'members' => $members,
            ];
        }
        return $blocks;
    }

    /**
     * Combine per-address consumer evidence with public endpoint and interface observations.
     *
     * @param array $blocks Validated reservations indexed by provider UUID.
     * @param array|null $nics Null when the NIC traversal could not establish its inventory.
     * @param array|null $gateways Validated NAT observations, or null when their inventory failed.
     * @param array|null $balancers Validated load balancers, or null when their inventory failed.
     * @param array $scopes Inventory scopes with per-collection coverage and origin.
     * @param array|null $albs Application load balancers, or null when their inventory could not be established.
     * @return array Reservations with true (in use), false (reserved only) or null (unknown) per member.
     */
    public static function withNetworkUsage(array $blocks, ?array $nics, ?array $gateways, ?array $balancers, array $scopes, ?array $albs = []): array
    {
        $complete = $nics !== null && $gateways !== null && $balancers !== null && $albs !== null;
        $used = [];
        foreach ($nics ?? [] as $nic) {
            if (!$nic['public']) {
                continue;
            }
            $hosts = $nic['hosts'][4];
            if ($hosts === null) {
                $complete = false;
                continue;
            }
            foreach (array_keys($hosts) as $ip) {
                $used[$ip] = true;
            }
        }
        foreach ($gateways ?? [] as $gateway) {
            foreach ($gateway['public_ips'] as $ip) {
                $used[$ip] = true;
            }
        }
        foreach (array_merge($balancers ?? [], $albs ?? []) as $balancer) {
            if ($balancer['listener_public']) {
                if (isset($balancer['address_errors']['listener_ips'])) {
                    $complete = false;
                }
                foreach ($balancer['listener_ips'] as $ip) {
                    $used[$ip] = true;
                }
            }
        }
        // A provider endpoint can occupy a reservation even if its own CI source is disabled.
        foreach ($scopes as $scope) {
            $classic = $scope['product'] === 'compute' && $scope['template'] === '/datacenters/{datacenterId}/loadbalancers';
            $vpn = $scope['product'] === 'vpn' && isset(VpnInventory::PROTOCOLS[$scope['template']]);
            if (!$classic && !$vpn) {
                continue;
            }
            if (!$scope['complete']) {
                $complete = false;
            }
            foreach ($scope['items'] as $item) {
                $attributes = $item['attributes'];
                if ($classic && array_key_exists('ip', $attributes) && $attributes['ip'] === null) {
                    continue;
                }
                $endpoint = IpFacts::parse($attributes[$classic ? 'ip' : 'gatewayIP'] ?? null);
                if (($endpoint['family'] ?? null) === 4 && $endpoint['prefix'] === null) {
                    $used[$endpoint['address']] = true;
                } else {
                    $complete = false;
                }
            }
        }
        foreach ($blocks as $id => $block) {
            foreach ($block['members'] as $ip => $consumer) {
                $blocks[$id]['members'][$ip] = isset($used[$ip]) || $consumer === true
                    ? true : ($complete ? $consumer : null);
            }
        }
        return $blocks;
    }

    /**
     * Accept only an individual IPv4 host literal in reservation membership and consumer records.
     *
     * @param mixed $value Reported reservation member or consumer address.
     * @return string|null Canonical IPv4 host, or null for invalid input, IPv6 or an address with a prefix.
     */
    private static function host(mixed $value): ?string
    {
        $host = IpFacts::parse($value);
        return $host !== null && $host['family'] === 4 && $host['prefix'] === null ? $host['address'] : null;
    }

    /**
     * Retain positive consumer evidence even if the remaining consumer list is incomplete.
     *
     * @param array $members Usage verdicts keyed by canonical member address, updated in place.
     * @param mixed $consumers Provider list of reported reservation consumers.
     * @param bool $complete Whether the reservation membership was fully observed.
     * @return void
     */
    private static function applyConsumers(array &$members, mixed $consumers, bool $complete): void
    {
        if (!is_array($consumers) || !array_is_list($consumers)) {
            return;
        }
        foreach ($consumers as $consumer) {
            $ip = self::host($consumer['ip'] ?? null);
            if ($ip === null || !array_key_exists($ip, $members)) {
                $complete = false;
                continue;
            }
            $hasConsumer = false;
            foreach (self::CONSUMER_FIELDS as $field) {
                $value = $consumer[$field] ?? null;
                if ($value === null || $value === '') {
                    continue;
                }
                $valid = match ($field) {
                    'mac' => is_string($value) && filter_var($value, FILTER_VALIDATE_MAC) !== false,
                    'serverName', 'datacenterName' => is_string($value) && trim($value) !== ''
                        && !preg_match('/[[:cntrl:]]/', $value),
                    default => VmInventory::uuid($value) !== null,
                };
                if (!$valid) {
                    $complete = false;
                    continue;
                }
                $hasConsumer = true;
            }
            if ($hasConsumer) {
                $members[$ip] = true;
            } else {
                $complete = false;
            }
        }
        if ($complete) {
            foreach ($members as $ip => $used) {
                $members[$ip] = $used ?? false;
            }
        }
    }
}
