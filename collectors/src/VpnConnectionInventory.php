<?php

/**
 * Project IONOS WireGuard peers and IPsec tunnels for gateway-scoped synchronization.
 *
 * @copyright   Copyright (C) 2026 Björn Rudner
 * @license     https://www.gnu.org/licenses/gpl-3.0.en.html
 */

declare(strict_types=1);

namespace BR\IonosCloud\Collector;

require_once __DIR__ . '/IpFacts.php';
require_once __DIR__ . '/VmInventory.php';

/**
 * Inventory of VPN connections belonging to observed protocol-specific gateways.
 *
 * Responsibilities:
 *  - Retain only the documented CMDB fields from each provider connection.
 *  - Deliver complete connection lists independently for each eligible gateway.
 *
 * Notes:
 *  - Prefixes are traffic selectors and never contribute to IPAM address observations.
 */
final class VpnConnectionInventory
{
    public const TEMPLATES = [
        'wireguard' => '/wireguardgateways/{gatewayId}/peers',
        'ipsec' => '/ipsecgateways/{gatewayId}/tunnels',
    ];

    /**
     * Select and validate connection fields before any snapshot can be written.
     *
     * @param string $id Provider connection UUID.
     * @param array $properties Raw provider properties, possibly including authentication material.
     * @param string $protocol Protocol identified by the requested resource template.
     * @return array Safe projected row with its normalized provider UUID and no IPAM observations.
     * @throws InventoryError If a required field is missing or a reported value is malformed.
     */
    public static function project(string $id, array $properties, string $protocol): array
    {
        $uuid = VmInventory::uuid($id);
        $name = $properties['name'] ?? null;
        $description = $properties['description'] ?? null;
        if ($uuid === null || !is_string($name) || trim($name) === '' || ($description !== null && !is_string($description))) {
            throw new InventoryError('invalid_vpn_connection_identity_or_description');
        }
        $fields = ['name' => $name, 'description' => $description];
        if ($protocol === 'wireguard') {
            $endpoint = $properties['endpoint'] ?? null;
            if ($endpoint !== null && (!is_array($endpoint) || !is_int($endpoint['port'] ?? null)
                || $endpoint['port'] < 1 || $endpoint['port'] > 65535)) {
                throw new InventoryError('invalid_vpn_peer_endpoint');
            }
            $fields['endpoint_host'] = $endpoint === null ? null : self::host($endpoint['host'] ?? null);
            $fields['endpoint_port'] = $endpoint['port'] ?? null;
            $fields['remote_cidrs'] = self::prefixes($properties['allowedIPs'] ?? null);
        } else {
            $fields['endpoint_host'] = self::host($properties['remoteHost'] ?? null);
            $fields['local_cidrs'] = self::prefixes($properties['cloudNetworkCIDRs'] ?? null);
            $fields['remote_cidrs'] = self::prefixes($properties['peerNetworkCIDRs'] ?? null);
        }
        return ['id' => $uuid, 'attributes' => $fields, 'ipFacts' => []];
    }

    /**
     * Accept a reported IPv4 address or DNS hostname without resolving it.
     *
     * @param mixed $value Reported endpoint host.
     * @return string Validated host text.
     * @throws InventoryError If the value is absent or not a valid host.
     */
    private static function host(mixed $value): string
    {
        if (is_string($value) && (filter_var($value, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)
            || (filter_var($value, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)
                && !preg_match('/^[0-9.]+$/D', $value)))) {
            return $value;
        }
        throw new InventoryError('invalid_vpn_connection_host');
    }

    /**
     * Normalize IPv4 and IPv6 selectors to sorted, unique network prefixes.
     *
     * @param mixed $values Required provider array of CIDRs.
     * @return string One canonical CIDR per line, or an empty string for a reported empty list.
     * @throws InventoryError If the list is missing or contains an invalid CIDR.
     */
    private static function prefixes(mixed $values): string
    {
        if (!is_array($values) || !array_is_list($values)) {
            throw new InventoryError('invalid_vpn_connection_cidrs');
        }
        $networks = [];
        foreach ($values as $value) {
            $host = IpFacts::parse($value);
            if ($host === null || $host['prefix'] === null) {
                throw new InventoryError('invalid_vpn_connection_cidr');
            }
            $bytes = inet_pton($host['address']);
            $prefix = $host['prefix'];
            for ($index = intdiv($prefix, 8); $index < strlen($bytes); ++$index) {
                $bits = max(0, $prefix - $index * 8);
                $bytes[$index] = chr(ord($bytes[$index]) & (0xff << (8 - $bits)));
            }
            $networks[inet_ntop($bytes) . '/' . $prefix] = true;
        }
        ksort($networks, SORT_STRING);
        return implode("\n", array_keys($networks));
    }

    /**
     * Return only independently complete child collections of eligible gateways.
     *
     * @param array $report Shared inventory including regional gateway child pages.
     * @param list<array> $gateways Accepted normalized parent rows from VpnInventory.
     * @param list<string> $protocols Enabled child protocols.
     * @param callable(string):void $reportError Record the affected gateway while allowing its siblings to run.
     * @return list<array{gateway:array,rows:list<array>}> Complete groups, including confirmed empty lists.
     */
    public static function snapshot(array $report, array $gateways, array $protocols, callable $reportError): array
    {
        $lists = [];
        foreach ($report['scopes'] as $scope) {
            $protocol = array_search($scope['template'], self::TEMPLATES, true);
            if ($scope['product'] !== 'vpn' || $protocol === false || !in_array($protocol, $protocols, true)) {
                continue;
            }
            $host = parse_url($scope['base'], PHP_URL_HOST);
            $parts = explode('/', trim($scope['path'], '/'));
            if (count($parts) !== 3 || !is_string($host) || !preg_match('/^vpn\.([a-z]{2}-[a-z]{3})\./D', $host, $region)) {
                continue;
            }
            $path = str_replace('{gatewayId}', $parts[1], self::TEMPLATES[$protocol]);
            if ($path === $scope['path']) {
                $lists[$region[1] . '/' . $protocol][strtolower(rawurldecode($parts[1]))][] = $scope;
            }
        }
        $groups = [];
        $parentCounts = array_count_values(array_column($gateways, 'id'));
        foreach ($gateways as $gateway) {
            if (!in_array($gateway['protocol'], $protocols, true)) {
                continue;
            }
            $id = $gateway['id'];
            $scopes = $lists[$gateway['scope']][$id] ?? [];
            $context = 'IONOS VPN ' . $gateway['scope'] . ' connections for ' . $id;
            if ($parentCounts[$id] !== 1 || count($scopes) !== 1) {
                $reportError("$context: Missing or ambiguous gateway collection.");
                continue;
            }
            $scope = $scopes[0];
            if (!$scope['complete']) {
                $reportError("$context: Incomplete inventory (" . $scope['status'] . ', ' . $scope['pages'] . ' pages read).');
                continue;
            }
            $items = $scope['items'] ?? null;
            if (!is_array($items) || !array_is_list($items) || $scope['status'] !== ($items === [] ? 'empty' : 'present')) {
                $reportError("$context: Inconsistent connection inventory.");
                continue;
            }
            $rows = [];
            foreach ($items as $child) {
                $childId = $child['id'];
                if (isset($rows[$childId])) {
                    $reportError("$context: Duplicate connection identity.");
                    continue 2;
                }
                $rows[$childId] = ['primary_key' => "$id/$childId", 'vpn_gateway_id' => $id,
                    'provider_resource_id' => $childId] + $child['attributes'];
            }
            $groups[] = ['gateway' => $gateway, 'rows' => array_values($rows)];
        }
        return $groups;
    }
}
