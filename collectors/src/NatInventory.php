<?php

/**
 * Validate observed NAT gateways and retain the LAN context of every private host address.
 *
 * @copyright   Copyright (C) 2026 Björn Rudner
 * @license     https://www.gnu.org/licenses/gpl-3.0.en.html
 */

declare(strict_types=1);

namespace BR\IonosCloud\Collector;

use RuntimeException;

require_once __DIR__.'/LanSync.php';
require_once __DIR__.'/IpFacts.php';
require_once __DIR__.'/VmInventory.php';

/**
 * Validate observed NAT gateways and retain the LAN context of every private host address.
 *
 * Responsibilities:
 * - Validate gateway lists, translation rules and the addresses reported on LAN attachments.
 *
 * Notes:
 * - Private addresses retain their LAN context for subsequent placement.
 *
 * @since 0.1.0
 */
final class NatInventory
{
    /** Rules are listed separately for each gateway in its owning VDC. */
    public const RULES = '/datacenters/{datacenterId}/natgateways/{natGatewayId}/rules';

    /**
     * Validate the gateway lists and project their public hosts and private LAN attachments.
     *
     * @param array<string,mixed> $aReport Complete VDC, LAN and NAT inventory.
     * @param list<array<array-key, mixed>> $aParents Validated VDC synchronization rows for this inventory.
     * @return list<array{
     *     cloud_resource_id:string,
     *     org_id:int,
     *     provider_resource_id:string,
     *     name:string,
     *     public_ips:list<string>,
     *     lans:list<array<array-key, mixed>>
     * }> Gateways with their public hosts and private LAN attachments.
     * @throws \RuntimeException If required provider lists are incomplete or a gateway or attachment is invalid.
     */
    public static function Gateways(array $aReport, array $aParents): array
    {
        $lans = [];
        foreach (LanSync::Rows($aReport, $aParents) as $lan) {
            $lans[$lan['cloud_id']][$lan['provider_resource_id']] = $lan['public'];
        }
        $collections = VdcChildScopes::Items($aReport, $aParents, 'natgateways');
        $gateways = [];
        foreach ($aParents as $parent) {
            $cloud = $parent['provider_resource_id'];
            $seen = [];
            foreach ($collections[$cloud] as $item) {
                $id = $item['id'] ?? null;
                $attributes = $item['attributes'] ?? [];
                $name = $attributes['name'] ?? null;
                if (
                    !is_string($id) || !preg_match('/^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/iD', $id)
                    || isset($seen[strtolower($id)]) || !is_string($name) || trim($name) === ''
                ) {
                    throw new RuntimeException('A NAT gateway has an invalid or repeated UUID or a missing name.');
                }
                $seen[strtolower($id)] = true;
                $gateways[] = [
                    'cloud_resource_id' => $cloud, 'org_id' => $parent['org_id'],
                    'provider_resource_id' => strtolower($id), 'name' => $name,
                    'public_ips' => self::Addresses($attributes['publicIps'] ?? null, false),
                    'lans' => self::Attachments($attributes['lans'] ?? null, $lans[$cloud] ?? []),
                ];
            }
        }
        return $gateways;
    }

    /**
     * Return one source row per rule after checking coverage for every observed gateway.
     *
     * @param array<array-key, mixed> $aReport Shared compute inventory, including rule collection results.
     * @param list<array<array-key, mixed>> $aGateways Validated gateways and their assigned public addresses.
     * @return list<array<array-key, mixed>> Native rule rows keyed by VDC, gateway and rule UUID.
     * @throws \RuntimeException If a rule list is missing or inconsistent, or a rule has invalid properties.
     */
    public static function Rules(array $aReport, array $aGateways): array
    {
        $pending = [];
        foreach ($aGateways as $gateway) {
            $vdc = strtolower($gateway['cloud_resource_id']);
            $id = $gateway['provider_resource_id'];
            $pending["/datacenters/$vdc/natgateways/$id/rules"] = $gateway;
        }
        $rows = [];
        foreach ($aReport['scopes'] as $scope) {
            if ($scope['product'] !== 'compute' || $scope['template'] !== self::RULES) {
                continue;
            }
            $path = strtolower($scope['path']);
            if (!$scope['complete']) {
                throw new RuntimeException("Incomplete IONOS NAT rule inventory at $path ({$scope['status']}).");
            }
            $items = $scope['items'];
            if ($scope['status'] === 'no_parents' && $items === []) {
                continue;
            }
            if (
                !isset($pending[$path]) || !is_array($items) || !array_is_list($items)
                || $scope['status'] !== ($items === [] ? 'empty' : 'present')
            ) {
                throw new RuntimeException("Unexpected or duplicate IONOS NAT rule collection at $path.");
            }
            $gateway = $pending[$path];
            unset($pending[$path]);
            $owner = strtolower($gateway['cloud_resource_id']).'/'.$gateway['provider_resource_id'];
            foreach ($items as $item) {
                $id = VmInventory::Uuid($item['id'] ?? null);
                if ($id === null || isset($rows["$owner/$id"])) {
                    throw new RuntimeException("Invalid or repeated IONOS NAT rule UUID at $path.");
                }
                $key = "$owner/$id";
                $rows[$key] = ['primary_key' => $key, 'nat_gateway_id' => $owner, 'provider_resource_id' => $id]
                    + self::RuleProperties($item['attributes'], $gateway['public_ips'], $key);
            }
        }
        if ($pending !== []) {
            throw new RuntimeException('Missing IONOS NAT rule collection at '.array_key_first($pending).'.');
        }
        return array_values($rows);
    }

    /**
     * Validate the provider filters and translate the gateway's public address into a scoped reference.
     *
     * @param array<string,mixed> $aAttrs Projected provider attributes for the resource.
     * @param list<string> $aAddresses Public host addresses assigned to the owning gateway.
     * @param string $sKey Scoped rule identity used in validation errors.
     * @return array<string,mixed> Native rule attributes including port bounds, CIDRs and the assigned public host.
     * @throws \RuntimeException If the rule fields, port range, network filters or public assignment are invalid.
     */
    private static function RuleProperties(array $aAttrs, array $aAddresses, string $sKey): array
    {
        $name = $aAttrs['name'] ?? null;
        $type = $aAttrs['type'] ?? 'SNAT';
        $protocol = $aAttrs['protocol'] ?? 'ALL';
        if (
            !is_string($name) || trim($name) === '' || $name === '<NULL>' || mb_strlen($name) > 255
            || preg_match('/[\x00-\x1f\x7f]/', $name) || $type !== 'SNAT'
            || !in_array($protocol, ['ALL', 'TCP', 'UDP', 'ICMP'], true)
        ) {
            throw new RuntimeException("Invalid IONOS NAT rule name, type or protocol for $sKey.");
        }
        $address = IpFacts::Parse($aAttrs['publicIp'] ?? null);
        if ($address === null || $address['prefix'] !== null || !in_array($address['address'], $aAddresses, true)) {
            throw new RuntimeException("The public address of IONOS NAT rule $sKey is not assigned to its gateway.");
        }
        $range = $aAttrs['targetPortRange'] ?? [];
        if (!is_array($range) || ($range !== [] && array_is_list($range))) {
            throw new RuntimeException("Invalid IONOS NAT port range for $sKey.");
        }
        $start = $range['start'] ?? null;
        $end = $range['end'] ?? null;
        foreach ([$start, $end] as $port) {
            if ($port !== null && (!is_int($port) || $port < 0 || $port > 65535 || $protocol === 'ICMP')) {
                throw new RuntimeException("Invalid IONOS NAT port for $sKey.");
            }
        }
        if ($start !== null && $end !== null && $start > $end) {
            throw new RuntimeException("Reversed IONOS NAT port range for $sKey.");
        }
        $destination = $aAttrs['targetSubnet'] ?? '';
        return ['name' => $name, 'rule_type' => strtolower($type), 'protocol' => strtolower($protocol),
            'source_cidr' => self::Cidr($aAttrs['sourceSubnet'] ?? null, $sKey),
            'destination_cidr' => $destination === '' ? '' : self::Cidr($destination, $sKey),
            'destination_port_start' => $start, 'destination_port_end' => $end,
            'public_address_id' => $address['address']];
    }

    /**
     * Keep a CIDR as a rule filter, including its prefix and any provider-supplied host bits.
     *
     * @param mixed $Value Raw provider value to validate.
     * @param string $sKey Scoped rule identity used in validation errors.
     * @return string Canonical host address followed by the reported prefix length.
     * @throws \RuntimeException If the value lacks a valid host address and prefix.
     */
    private static function Cidr(mixed $Value, string $sKey): string
    {
        $host = IpFacts::Parse($Value);
        if ($host === null || $host['prefix'] === null) {
            throw new RuntimeException("Invalid network filter on IONOS NAT rule $sKey.");
        }
        return $host['address'].'/'.$host['prefix'];
    }

    /**
     * Map private LAN attachments to the gateway's VDC-local LAN numbers.
     *
     * @param mixed $Items Provider LAN attachment list.
     * @param array<int|string,string|int|null> $aLanFlags Map of provider LAN numbers to public network flags in the
     *     owning VDC.
     * @return list<array{
     *     provider_resource_id:string,
     *     addresses:list<string>
     * }> One attachment per private LAN in this Cloud.
     * @throws \RuntimeException If an attachment list, private LAN reference or host assignment is invalid.
     */
    private static function Attachments(mixed $Items, array $aLanFlags): array
    {
        if (!is_array($Items) || !array_is_list($Items)) {
            throw new RuntimeException('A NAT gateway has no authoritative LAN list.');
        }
        $rows = [];
        foreach ($Items as $item) {
            $id = $item['id'] ?? null;
            if (
                (!is_int($id) && !is_string($id)) || !preg_match('/^[1-9][0-9]*$/D', (string) $id)
                || ($aLanFlags[$id] ?? null) !== '0' || isset($rows[$id])
            ) {
                throw new RuntimeException('A NAT attachment references an unknown, public or duplicate LAN.');
            }
            $rows[$id] = [
                'provider_resource_id' => (string) $id,
                'addresses' => self::Addresses($item['gatewayIps'] ?? null, true)
            ];
        }
        return array_values($rows);
    }

    /**
     * Validate the hosts and reject duplicates for a public or private NAT assignment.
     *
     * @param mixed $Values Provider address list to validate.
     * @param bool $bPrivate True for prefixed private host addresses, false for bare public addresses.
     * @return list<string> Canonical host addresses.
     * @throws \RuntimeException If the list is malformed or a host has an invalid prefix or occurs twice.
     */
    private static function Addresses(mixed $Values, bool $bPrivate): array
    {
        if (!is_array($Values) || !array_is_list($Values)) {
            throw new RuntimeException('A NAT gateway address list is missing or malformed.');
        }
        $rows = [];
        foreach ($Values as $value) {
            $host = IpFacts::Parse($value);
            if ($host === null || ($host['prefix'] !== null) !== $bPrivate || isset($rows[$host['address']])) {
                throw new RuntimeException('A NAT gateway address has an invalid host, prefix or duplicate.');
            }
            $rows[$host['address']] = $host['address'];
        }
        return array_values($rows);
    }
}
