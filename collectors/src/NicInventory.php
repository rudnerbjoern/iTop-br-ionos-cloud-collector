<?php

/**
 * Establish the authority of the server NIC inventory and of each NIC's two host arrays.
 *
 * @copyright   Copyright (C) 2026 Björn Rudner
 * @license     https://www.gnu.org/licenses/gpl-3.0.en.html
 */

declare(strict_types=1);

namespace BR\IonosCloud\Collector;

use RuntimeException;

require_once __DIR__.'/IpFacts.php';
require_once __DIR__.'/VmInventory.php';

/**
 * Establish the authority of the server NIC inventory and of each NIC's two host arrays.
 *
 * Responsibilities:
 * - Verify NIC coverage for each observed server and normalize each interface's addresses.
 *
 * Notes:
 * - Missing host observations and confirmed empty address lists carry different meanings.
 *
 * @since 0.3.0
 */
final class NicInventory
{
    public const TEMPLATE = '/datacenters/{datacenterId}/servers/{serverId}/nics';

    /**
     * Read exactly one complete NIC scope per reported server in every selected VDC.
     * A null host set indicates that the provider did not establish the family's inventory.
     *
     * @param array<string,mixed> $aReport Shared provider inventory with per-collection coverage and resources.
     * @param list<array<array-key, mixed>> $aVdcs Validated VDC rows from the same provider inventory.
     * @param list<array<array-key, mixed>> $aLans Validated LAN rows with their VDC and public network flag.
     * @return array<string,array<array-key, mixed>> NIC observations indexed by provider NIC UUID, including LAN
     *     placement and host lists by family.
     * @throws \RuntimeException If parent coverage, NIC identity, LAN placement, name or MAC validation fails.
     */
    public static function Observations(array $aReport, array $aVdcs, array $aLans): array
    {
        $collections = [VmInventory::TEMPLATE => [], self::TEMPLATE => []];
        foreach ($aReport['scopes'] as $scope) {
            if ($scope['product'] !== 'compute' || !isset($collections[$scope['template']])) {
                continue;
            }
            if (!$scope['complete']) {
                throw new RuntimeException("Incomplete NIC inventory at {$scope['path']} ({$scope['status']}).");
            }
            if ($scope['status'] !== 'no_parents') {
                $template = $scope['template'];
                $path = $scope['path'];
                if (isset($collections[$template][$path])) {
                    throw new RuntimeException("Repeated NIC inventory scope at $path.");
                }
                $collections[$template][$path] = $scope['items'];
            }
        }
        $lanScopes = [];
        foreach ($aLans as $lan) {
            $lanScopes[$lan['cloud_id']][$lan['provider_resource_id']] = $lan['public'] === '1';
        }
        $observations = [];
        foreach ($aVdcs as $vdc) {
            $cloud = $vdc['provider_resource_id'];
            $serverPath = '/datacenters/'.rawurlencode($cloud).'/servers';
            $servers = $collections[VmInventory::TEMPLATE][$serverPath]
                ?? throw new RuntimeException("Missing server inventory at $serverPath.");
            unset($collections[VmInventory::TEMPLATE][$serverPath]);
            foreach ($servers as $server) {
                $serverId = VmInventory::Uuid($server['id']);
                if ($serverId === null) {
                    throw new RuntimeException("Invalid server identity in NIC inventory at $serverPath.");
                }
                $path = $serverPath.'/'.rawurlencode($server['id']).'/nics';
                $items = $collections[self::TEMPLATE][$path]
                    ?? throw new RuntimeException("Missing NIC inventory at $path.");
                unset($collections[self::TEMPLATE][$path]);
                foreach ($items as $item) {
                    $id = VmInventory::Uuid($item['id']);
                    if ($id === null || isset($observations[$id])) {
                        throw new RuntimeException("Invalid or conflicting NIC identity at $path.");
                    }
                    $attrs = $item['attributes'];
                    $lan = $attrs['lan'] ?? null;
                    if (
                        (!is_int($lan) && !is_string($lan)) || !preg_match('/^(0|[1-9][0-9]*)$/D', (string) $lan)
                        || !array_key_exists($lan, $lanScopes[$cloud] ?? [])
                    ) {
                        throw new RuntimeException("NIC $id has no verified LAN in its VDC $cloud.");
                    }
                    $name = $attrs['name'] ?? '';
                    $mac = ($attrs['mac'] ?? '') === '' ? null : $attrs['mac'];
                    if (
                        !is_string($name) || mb_strlen($name) > 255 || preg_match('/[\x00-\x1f\x7f]/', $name)
                        || $name === '<NULL>' || ($mac !== null && (!is_string($mac)
                            || !preg_match('/^(?:[0-9a-f]{2}:){5}[0-9a-f]{2}$/Di', $mac)))
                    ) {
                        throw new RuntimeException("NIC $id has an invalid name or MAC address.");
                    }
                    $observations[$id] = [
                        'cloud' => $cloud, 'server' => $serverId, 'lan' => (string) $lan,
                        'public' => $lanScopes[$cloud][$lan], 'name' => trim($name) === '' ? "NIC $id" : $name,
                        'mac' => $mac, 'hosts' => [4 => self::Hosts($attrs['ips'] ?? null, 4),
                            6 => self::Hosts($attrs['ipv6Ips'] ?? null, 6)],
                    ];
                }
            }
        }
        if ($collections[VmInventory::TEMPLATE] !== [] || $collections[self::TEMPLATE] !== []) {
            throw new RuntimeException('Unexpected server or NIC scope outside the verified parent inventory.');
        }
        return $observations;
    }

    /**
     * Deduplicate canonical hosts while retaining any consistent reported prefix length.
     *
     * @param mixed $Raw Address observations supplied for this interface and family.
     * @param int $iFamily IP address family, either 4 or 6.
     * @return array<string,int|null>|null Canonical hosts mapped to prefix lengths, or null for missing or inconsistent
     *     observations.
     */
    private static function Hosts(mixed $Raw, int $iFamily): ?array
    {
        if (!is_array($Raw) || !array_is_list($Raw)) {
            return null;
        }
        $hosts = [];
        foreach ($Raw as $value) {
            $host = IpFacts::Parse($value);
            if ($host === null || $host['family'] !== $iFamily) {
                return null;
            }
            $ip = $host['address'];
            $prefix = $host['prefix'];
            if (isset($hosts[$ip]) && $prefix !== null && $hosts[$ip] !== $prefix) {
                return null;
            }
            $hosts[$ip] = $prefix ?? $hosts[$ip] ?? null;
        }
        return $hosts;
    }
}
