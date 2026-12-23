<?php

/**
 * Read IONOS reservation membership and per-member IPv4 consumer evidence.
 *
 * @copyright   Copyright (C) 2026 Björn Rudner
 * @license     https://www.gnu.org/licenses/gpl-3.0.en.html
 */

declare(strict_types=1);

namespace BR\IonosCloud\Collector;

require_once __DIR__.'/IpFacts.php';
require_once __DIR__.'/VmInventory.php';
require_once __DIR__.'/VpnInventory.php';

/**
 * Read IONOS reservation membership and per-member IPv4 consumer evidence.
 *
 * Responsibilities:
 * - Project reservation members and reconcile per-address evidence of consumers.
 *
 * Notes:
 * - Missing or malformed membership data cannot establish that an address is free.
 *
 * @since 0.3.0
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
     * @param array<array-key, mixed> $aProperties Properties object from the provider response.
     * @return array<string,mixed> Allowed reservation properties with invalid or missing membership evidence preserved.
     */
    public static function Project(array $aProperties): array
    {
        $attributes = [];
        foreach (['name', 'location', 'size'] as $field) {
            if (array_key_exists($field, $aProperties)) {
                $value = $aProperties[$field];
                $attributes[$field] = is_string($value) || is_int($value) ? $value : null;
            }
        }
        foreach (['ips', 'ipConsumers'] as $field) {
            if (!array_key_exists($field, $aProperties)) {
                continue;
            }
            $list = $aProperties[$field];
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
                : array_map(self::ProjectConsumer(...), $list);
        }
        return $attributes;
    }

    /**
     * Project consumer identifiers; an invalid field keeps the list from authorizing negative evidence.
     *
     * @param mixed $Raw One consumer record reported for a reservation.
     * @return array<array-key, mixed>|null Allowed consumer identity fields, or null for a malformed consumer record.
     */
    private static function ProjectConsumer(mixed $Raw): ?array
    {
        if (!is_array($Raw)) {
            return null;
        }
        $consumer = array_intersect_key($Raw, array_flip(['ip', ...self::CONSUMER_FIELDS]));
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
     * @param array<string,mixed> $aReport Compute inventory for the configured contract.
     * @return array<string,array{name:string,location:string,complete:bool,members:array<string,?bool>}> Validated
     *     reservations indexed by provider UUID.
     *     Each member is true if consumed, false if unused in a complete consumer list, or null if unknown.
     *     The complete flag describes membership coverage.
     * @throws InventoryError A reservation identity is invalid or repeated, or an IP appears in more than one
     *     reservation.
     */
    public static function Blocks(array $aReport): array
    {
        $scopes = array_values(array_filter(
            $aReport['scopes'],
            /**
             * Select the compute scope that lists public IPv4 reservations.
             *
             * @param array<string,mixed> $scope Inventory scope to compare with the contract-level IP block route.
             * @return bool True for the contract-wide compute IP block collection.
             */
            static fn ($scope): bool =>
                $scope['product'] === 'compute'
                && $scope['template'] === self::TEMPLATE
                && $scope['path'] === self::TEMPLATE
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
            $id = VmInventory::Uuid($item['id']);
            if ($id === null || isset($blocks[$id])) {
                throw new InventoryError('ambiguous_ip_block_identity');
            }
            $attrs = $item['attributes'];
            $members = [];
            $ips = $attrs['ips'] ?? null;
            $complete = $scope['complete'] && is_array($ips) && array_is_list($ips);
            foreach (is_array($ips) ? $ips : [] as $raw) {
                $ip = self::Host($raw);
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
            self::ApplyConsumers($members, $attrs['ipConsumers'] ?? null, $complete);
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
     * @param array<array-key, mixed> $aBlocks Validated reservations indexed by provider UUID.
     * @param array<array-key, mixed>|null $nics Null when the NIC traversal could not establish its inventory.
     * @param array<array-key, mixed>|null $gateways Validated NAT observations, or null when their inventory failed.
     * @param array<array-key, mixed>|null $balancers Validated load balancers, or null when their inventory failed.
     * @param array<array-key, mixed> $aScopes Inventory scopes with per-collection coverage and origin.
     * @param array<array-key, mixed>|null $albs Application load balancers, or null when their inventory could not be
     *     established.
     * @return array<array-key, mixed> Reservations with true (in use), false (reserved only) or null (unknown) per
     *     member.
     */
    public static function WithNetworkUsage(
        array $aBlocks,
        ?array $nics,
        ?array $gateways,
        ?array $balancers,
        array $aScopes,
        ?array $albs = []
    ): array {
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
        foreach ($aScopes as $scope) {
            $classic = $scope['product'] === 'compute'
                && $scope['template'] === '/datacenters/{datacenterId}/loadbalancers';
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
                $endpoint = IpFacts::Parse($attributes[$classic ? 'ip' : 'gatewayIP'] ?? null);
                if (($endpoint['family'] ?? null) === 4 && $endpoint['prefix'] === null) {
                    $used[$endpoint['address']] = true;
                } else {
                    $complete = false;
                }
            }
        }
        foreach ($aBlocks as $id => $block) {
            foreach ($block['members'] as $ip => $consumer) {
                $aBlocks[$id]['members'][$ip] = isset($used[$ip]) || $consumer === true
                    ? true : ($complete ? $consumer : null);
            }
        }
        return $aBlocks;
    }

    /**
     * Accept only an individual IPv4 host literal in reservation membership and consumer records.
     *
     * @param mixed $Value Reported reservation member or consumer address.
     * @return string|null Canonical IPv4 host, or null for invalid input, IPv6 or an address with a prefix.
     */
    private static function Host(mixed $Value): ?string
    {
        $host = IpFacts::Parse($Value);
        return $host !== null && $host['family'] === 4 && $host['prefix'] === null ? $host['address'] : null;
    }

    /**
     * Retain positive consumer evidence even if the remaining consumer list is incomplete.
     *
     * @param array<array-key, mixed> $aMembers Usage verdicts keyed by canonical member address, updated in place.
     * @param mixed $Consumers Provider list of reported reservation consumers.
     * @param bool $bComplete Whether the reservation membership was fully observed.
     * @return void
     */
    private static function ApplyConsumers(array &$aMembers, mixed $Consumers, bool $bComplete): void
    {
        if (!is_array($Consumers) || !array_is_list($Consumers)) {
            return;
        }
        foreach ($Consumers as $consumer) {
            $ip = self::Host($consumer['ip'] ?? null);
            if ($ip === null || !array_key_exists($ip, $aMembers)) {
                $bComplete = false;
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
                    default => VmInventory::Uuid($value) !== null,
                };
                if (!$valid) {
                    $bComplete = false;
                    continue;
                }
                $hasConsumer = true;
            }
            if ($hasConsumer) {
                $aMembers[$ip] = true;
            } else {
                $bComplete = false;
            }
        }
        if ($bComplete) {
            foreach ($aMembers as $ip => $used) {
                $aMembers[$ip] = $used ?? false;
            }
        }
    }
}
