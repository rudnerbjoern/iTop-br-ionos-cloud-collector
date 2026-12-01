<?php

declare(strict_types=1);

namespace BR\IonosCloud\Collector;

use RuntimeException;

require_once __DIR__ . '/IpFacts.php';
require_once __DIR__ . '/VmInventory.php';

/** Validate the data and references within one complete regional gateway list. */
final class VpnInventory
{
    public const PROTOCOLS = ['/ipsecgateways' => 'ipsec', '/wireguardgateways' => 'wireguard'];
    public const GATEWAY_CLASSES = ['ipsec' => 'CloudIpsecGateway', 'wireguard' => 'CloudWireGuardGateway'];

    /**
     * Validate each regional service list and reject ambiguous gateway identities before staging.
     *
     * @param callable(string):void $reportError Records a failure without discarding other regions or protocols.
     * @param array $vdcRows Rows from the complete, validated Compute VDC inventory.
     * @param callable(string):void $reportWarning Reports a gateway whose only VDC is outside that inventory.
     * @param list<string> $protocols Protocols with an enabled native gateway source.
     * @return list<array> Gateway observations from the accepted provider scopes.
     */
    public static function snapshot(
        array $report, array $vdcRows, array $lanRows, callable $reportError,
        callable $reportWarning, array $protocols = ['ipsec', 'wireguard']
    ): array {
        $vdcs = $lans = $groups = [];
        foreach ($vdcRows as $row) {
            $vdcs[strtolower($row['provider_resource_id'])] = true;
        }
        foreach ($lanRows as $row) {
            $lans[strtolower($row['cloud_id'])][$row['provider_resource_id']] = true;
        }
        foreach ($report['scopes'] as $scope) {
            if ($scope['product'] !== 'vpn') {
                continue;
            }
            $host = parse_url($scope['base'], PHP_URL_HOST);
            $protocol = self::PROTOCOLS[$scope['path']] ?? null;
            if ($protocol !== null && !in_array($protocol, $protocols, true)) {
                continue;
            }
            if (!is_string($host) || !preg_match('/^vpn\.([a-z]{2}-[a-z]{3})\./D', $host, $match) || $protocol === null) {
                $reportError('Unknown IONOS VPN region or gateway collection.');
                continue;
            }
            $region = $match[1];
            $collection = "$region/$protocol";
            try {
                if (isset($groups[$collection])) {
                    throw new RuntimeException('Duplicate VPN collection.');
                }
                if (!$scope['complete']) {
                    throw new RuntimeException("Incomplete inventory ({$scope['status']}, {$scope['pages']} pages read).");
                }
                $groups[$collection] = [];
                foreach (self::gateways($scope, $vdcs, $lans) as $gateway) {
                    $groups[$collection][] = $gateway + ['scope' => $collection];
                }
            } catch (RuntimeException $error) {
                $groups[$collection] = [];
                $reportError("IONOS VPN $region/$protocol: " . $error->getMessage());
            }
        }
        // One VDC/ID reported by two regional or protocol collections has no unambiguous source row.
        $owners = $conflicts = [];
        foreach ($groups as $collection => $gateways) {
            foreach ($gateways as $gateway) {
                $key = $gateway['key'];
                if (isset($owners[$key])) {
                    $conflicts[$owners[$key]] = $conflicts[$collection] = $key;
                } else {
                    $owners[$key] = $collection;
                }
            }
        }
        foreach ($conflicts as $collection => $key) {
            unset($groups[$collection]);
            $reportError("IONOS VPN $collection: Duplicate VPN gateway identity $key in regional collections.");
        }
        $visible = [];
        foreach ($groups as $collection => $gateways) {
            foreach ($gateways as $gateway) {
                if (!isset($vdcs[$gateway['cloud']])) {
                    $reportWarning("IONOS VPN $collection: Skipping gateway {$gateway['id']}. VDC {$gateway['cloud']}"
                        . ' is absent from the complete Compute inventory.');
                    continue;
                }
                $visible[] = $gateway;
            }
        }
        return $visible;
    }

    /** @return list<array> Gateways with normalized endpoint, LAN and interface hosts. */
    public static function gateways(array $scope, array $vdcs, array $lans): array
    {
        $protocol = self::PROTOCOLS[$scope['path']];
        $gateways = [];
        foreach ($scope['items'] as $item) {
            $id = is_string($item['id'] ?? null) ? strtolower($item['id']) : '';
            if (!preg_match('/^[a-z0-9][a-z0-9._-]{0,127}$/D', $id)) {
                throw new RuntimeException('Invalid VPN gateway ID.');
            }
            $a = $item['attributes'];
            $name = $a['name'] ?? null;
            $port = $protocol === 'wireguard' ? ($a['listenPort'] ?? null) : null;
            $ike = $protocol === 'ipsec' ? ($a['version'] ?? null) : null;
            $description = $a['description'] ?? '';
            $tier = $a['tier'] ?? '';
            if (!is_string($name) || trim($name) === '' || !is_string($description)
                || !is_string($tier)
                || ($ike !== null && !is_string($ike) && !is_int($ike))
                || ($port !== null && (!is_int($port) || $port < 1 || $port > 65535))) {
                throw new RuntimeException("Gateway $id has invalid properties.");
            }
            $endpoint = IpFacts::parse($a['gatewayIP'] ?? null);
            if (($endpoint['family'] ?? null) !== 4 || $endpoint['prefix'] !== null) {
                throw new RuntimeException("Gateway $id has an invalid public IPv4 endpoint.");
            }

            $connections = $a['connections'] ?? null;
            if (!is_array($connections) || !array_is_list($connections) || $connections === []) {
                throw new RuntimeException("Gateway $id has missing or invalid LAN connections.");
            }
            $cloud = null;
            $attachments = [];
            foreach ($connections as $connection) {
                $vdc = $connection['datacenterId'] ?? null;
                $lan = $connection['lanId'] ?? null;
                $vdc = is_string($vdc) ? strtolower($vdc) : '';
                if ($vdc === '') {
                    throw new RuntimeException("Gateway $id has a connection without a datacenterId.");
                }
                if (VmInventory::uuid($vdc) === null) {
                    throw new RuntimeException("Gateway $id has an invalid datacenterId.");
                }
                if ($cloud !== null && $cloud !== $vdc) {
                    throw new RuntimeException("Gateway $id has connections to multiple VDCs ($cloud, $vdc).");
                }
                if ((!is_int($lan) && !is_string($lan)) || !preg_match('/^[1-9][0-9]*$/D', (string) $lan)
                    || (isset($vdcs[$vdc]) && !isset($lans[$vdc][$lan])) || isset($attachments[$lan])) {
                    throw new RuntimeException("Gateway $id has an unresolved or duplicate LAN connection.");
                }
                $cloud = $vdc;
                $attachments[$lan] = self::hosts($connection, 'ipv4CIDR', 'ipv6CIDR', $id);
            }
            $key = "$cloud/$id";
            if (isset($gateways[$key])) {
                throw new RuntimeException("Duplicate VPN gateway identity $key.");
            }
            $gateways[$key] = [
                'key' => $key, 'id' => $id, 'cloud' => $cloud, 'protocol' => $protocol, 'endpoint' => $endpoint['address'],
                'attachments' => $attachments,
                'interface' => $protocol === 'wireguard'
                    ? self::hosts($a, 'interfaceIPv4CIDR', 'interfaceIPv6CIDR', $id) : [],
                'fields' => ['name' => $name, 'description' => $description, 'ionos_tier' => $tier]
                    + ($protocol === 'ipsec' ? ['ike_version' => $ike === null ? '' : (string) $ike] : ['listen_port' => $port]),
            ];
        }
        return array_values($gateways);
    }

    /** @return array<string,int> Host literals with reported prefix lengths. */
    private static function hosts(array $data, string $v4, string $v6, string $id): array
    {
        $hosts = [];
        foreach ([$v4 => 4, $v6 => 6] as $field => $family) {
            if (!isset($data[$field])) {
                continue;
            }
            $ip = IpFacts::parse($data[$field]);
            if (($ip['family'] ?? null) !== $family || $ip['prefix'] === null) {
                throw new RuntimeException("Gateway $id has an invalid $field.");
            }
            $hosts[$ip['address']] = $ip['prefix'];
        }
        return $hosts;
    }
}
