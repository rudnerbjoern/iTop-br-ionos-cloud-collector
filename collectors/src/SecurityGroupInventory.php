<?php

/**
 * Map IONOS security groups, explicitly assigned members and owner-scoped firewall rules.
 *
 * @copyright   Copyright (C) 2026 Björn Rudner
 * @license     https://www.gnu.org/licenses/gpl-3.0.en.html
 */

declare(strict_types=1);

namespace BR\IonosCloud\Collector;

use RuntimeException;

require_once __DIR__.'/SourceInventory.php';
require_once __DIR__.'/VmInventory.php';
require_once __DIR__.'/NicInventory.php';

/**
 * Project security configuration from the shared compute snapshot.
 *
 * Responsibilities:
 * - Preserve the owner reported for each firewall rule and group assignment.
 * - Verify complete coverage separately for each native synchronization source.
 *
 * Notes:
 * - VM assignments do not imply NIC assignment rows.
 * - Rule address filters can describe external networks and keep their CIDR prefix.
 *
 * @since 0.3.0
 */
final class SecurityGroupInventory
{
    public const GROUPS = '/datacenters/{datacenterId}/securitygroups';
    public const GROUP_RULES = self::GROUPS.'/{securityGroupId}/rules';
    public const NIC_RULES = NicInventory::TEMPLATE.'/{nicId}/firewallrules';
    public const RULE_FIELDS = ['name', 'protocol', 'type', 'ipVersion', 'sourceMac', 'sourceIp',
        'targetIp', 'portRangeStart', 'portRangeEnd', 'icmpCode', 'icmpType'];

    /**
     * Extract only UUIDs from a completely expanded membership list on one VM or NIC.
     *
     * @param array<array-key, mixed> $aItem IONOS server or NIC resource at collection depth three.
     * @return list<string>|null Explicit member group UUIDs, including an empty list, or null for unknown coverage.
     */
    public static function GroupReferences(array $aItem): ?array
    {
        $collection = $aItem['entities']['securitygroups'] ?? null;
        $members = $collection['items'] ?? null;
        if (
            !is_array($members) || !array_is_list($members)
            || !empty($collection['_links']['next']) || !empty($collection['links']['next'])
            || ($collection['offset'] ?? 0) !== 0
            || ($collection['totalCount'] ?? $collection['total'] ?? count($members)) !== count($members)
        ) {
            return null;
        }
        $ids = [];
        foreach ($members as $member) {
            $id = VmInventory::Uuid($member['id'] ?? null);
            if ($id === null || isset($ids[$id])) {
                return null;
            }
            $ids[$id] = $id;
        }
        return array_values($ids);
    }

    /**
     * Build security group CI rows, including groups with no rules or memberships.
     *
     * @param array<array-key, mixed> $aReport Shared compute inventory.
     * @param array<array-key, mixed> $aVdcs Complete VDC rows.
     * @return list<array<array-key, mixed>> Security groups keyed for native reconciliation.
     * @throws RuntimeException If group coverage, identity or properties are invalid.
     */
    public static function Groups(array $aReport, array $aVdcs): array
    {
        $paths = [];
        foreach ($aVdcs as $vdc) {
            $paths['/datacenters/'.strtolower($vdc['provider_resource_id']).'/securitygroups'] = $vdc;
        }
        $rows = [];
        foreach (SourceInventory::Collections($aReport, self::GROUPS, $paths, 'security group') as $path => $items) {
            foreach ($items as $item) {
                $id = VmInventory::Uuid($item['id']);
                $properties = $item['attributes'];
                $description = $properties['description'] ?? '';
                if ($id === null || isset($rows[$id]) || !is_string($description) || $description === '<NULL>') {
                    throw new RuntimeException("Invalid or repeated security group at $path.");
                }
                $rows[$id] = ['primary_key' => $id, 'provider_resource_id' => $id,
                    'name' => self::Name($properties['name'] ?? null, "Security group $id"),
                    'org_id' => $paths[$path]['org_id'], 'cloud_id' => strtolower(
                        $paths[$path]['provider_resource_id']
                    ),
                    'status' => 'production', 'description' => $description];
            }
        }
        return array_values($rows);
    }

    /**
     * Resolve the complete owner lists and emit explicit assignment pairs for one endpoint class.
     *
     * @param array<array-key, mixed> $aReport Shared inventory with the selected endpoint lists at depth three.
     * @param array<array-key, mixed> $aVdcs Complete VDC rows.
     * @param array<array-key, mixed> $aGroups Verified security groups in these VDCs.
     * @param string $sKind Endpoint type, either vm or nic.
     * @return list<array<array-key, mixed>> Group and VM or NIC UUIDs for native reconciliation.
     * @throws RuntimeException For missing or invalid membership evidence or endpoints outside their VDC.
     */
    public static function Memberships(array $aReport, array $aVdcs, array $aGroups, string $sKind): array
    {
        if (!in_array($sKind, ['vm', 'nic'], true)) {
            throw new RuntimeException('Unknown security group member type.');
        }
        $paths = [];
        foreach ($aVdcs as $vdc) {
            $cloud = strtolower($vdc['provider_resource_id']);
            $paths["/datacenters/$cloud/servers"] = $cloud;
        }
        $collections = SourceInventory::Collections($aReport, VmInventory::TEMPLATE, $paths, 'security group server');
        $field = 'virtualmachine_id';
        if ($sKind === 'nic') {
            $nicPaths = [];
            foreach ($collections as $path => $servers) {
                foreach ($servers as $server) {
                    $serverId = VmInventory::Uuid($server['id']) ?? throw new RuntimeException(
                        "Invalid server at $path."
                    );
                    $nicPath = "$path/$serverId/nics";
                    if (isset($nicPaths[$nicPath])) {
                        throw new RuntimeException("Repeated server at $path.");
                    }
                    $nicPaths[$nicPath] = $paths[$path];
                }
            }
            $paths = $nicPaths;
            $collections = SourceInventory::Collections($aReport, NicInventory::TEMPLATE, $paths, 'security group NIC');
            $field = 'logicalinterface_id';
        }
        $clouds = array_column($aGroups, 'cloud_id', 'provider_resource_id');
        $rows = [];
        $seen = [];
        foreach ($collections as $path => $owners) {
            foreach ($owners as $owner) {
                $id = VmInventory::Uuid($owner['id']);
                $groupIds = $owner['attributes']['securitygroups'] ?? null;
                if ($id === null || isset($seen[$id]) || !is_array($groupIds) || !array_is_list($groupIds)) {
                    throw new RuntimeException("Incomplete or invalid security group membership for $sKind at $path.");
                }
                $seen[$id] = true;
                foreach ($groupIds as $group) {
                    if (($clouds[$group] ?? null) !== $paths[$path]) {
                        throw new RuntimeException("Unknown security group for $sKind $id at $path.");
                    }
                    $rows[] = ['primary_key' => "$group/$id", 'security_group_id' => $group, $field => $id];
                }
            }
        }
        return $rows;
    }

    /**
     * Read the authoritative rule list of each observed security group.
     *
     * @param array<array-key, mixed> $aReport Shared compute inventory.
     * @param array<array-key, mixed> $aGroups Verified security group rows.
     * @return list<array<array-key, mixed>> Firewall rule rows owned by a group.
     * @throws RuntimeException If coverage or rule properties are invalid.
     */
    public static function GroupRules(array $aReport, array $aGroups): array
    {
        $paths = [];
        foreach ($aGroups as $group) {
            $id = $group['provider_resource_id'];
            $paths["/datacenters/{$group['cloud_id']}/securitygroups/$id/rules"] = $id;
        }
        return self::Rules($aReport, self::GROUP_RULES, $paths, 'security_group_id');
    }

    /**
     * Read the firewall rules attached directly to each observed NIC.
     *
     * @param array<array-key, mixed> $aReport Shared compute inventory.
     * @param array<array-key, mixed> $aNics NIC observations indexed by provider UUID.
     * @return list<array<array-key, mixed>> Firewall rule rows owned by a NIC.
     * @throws RuntimeException If coverage or rule properties are invalid.
     */
    public static function NicRules(array $aReport, array $aNics): array
    {
        $paths = [];
        foreach ($aNics as $id => $nic) {
            $paths["/datacenters/{$nic['cloud']}/servers/{$nic['server']}/nics/$id/firewallrules"] = $id;
        }
        return self::Rules($aReport, self::NIC_RULES, $paths, 'logicalinterface_id');
    }

    /**
     * Map firewall properties from complete owner lists without inferring IPAM ownership.
     *
     * @param array<array-key, mixed> $aReport Shared compute inventory.
     * @param string $sTemplate Rule collection template.
     * @param array<array-key, mixed> $aPaths Expected concrete collection paths indexed to owner UUID.
     * @param string $sField Native external key for the single owner.
     * @return list<array<array-key, mixed>> Validated firewall rule rows.
     * @throws RuntimeException If list coverage, identity, selectors or bounds are invalid.
     */
    private static function Rules(array $aReport, string $sTemplate, array $aPaths, string $sField): array
    {
        $rows = [];
        foreach (SourceInventory::Collections($aReport, $sTemplate, $aPaths, 'firewall rule') as $path => $items) {
            foreach ($items as $item) {
                $id = VmInventory::Uuid($item['id']) ?? throw new RuntimeException(
                    "Invalid firewall rule UUID at $path."
                );
                $key = $aPaths[$path].'/'.$id;
                $p = $item['attributes'];
                $protocol = $p['protocol'] ?? null;
                $direction = $p['type'] ?? 'INGRESS';
                $version = $p['ipVersion'] ?? null;
                if (
                    isset($rows[$key]) || !in_array(
                        $protocol,
                        ['TCP', 'UDP', 'ICMP', 'ICMPv6', 'GRE', 'VRRP', 'ESP', 'AH', 'ANY'],
                        true
                    )
                    || !in_array(
                        $direction,
                        ['INGRESS', 'EGRESS'],
                        true
                    ) || !in_array($version, [null, 'IPv4', 'IPv6'], true)
                ) {
                    throw new RuntimeException("Invalid or repeated firewall rule $id at $path.");
                }
                $mac = $p['sourceMac'] ?? null;
                if ($mac !== null && (!is_string($mac) || !preg_match('/^(?:[0-9a-f]{2}:){5}[0-9a-f]{2}$/Di', $mac))) {
                    throw new RuntimeException("Invalid source MAC on firewall rule $id.");
                }
                $row = ['primary_key' => $key, 'provider_resource_id' => $id, $sField => $aPaths[$path],
                    'name' => self::Name($p['name'] ?? null, "Firewall rule $id"), 'protocol' => strtolower($protocol),
                    'direction' => strtolower($direction),
                    'ip_version' => $version === null ? null : strtolower($version),
                    'source_mac' => $mac === null ? '' : strtolower($mac)];
                foreach (['sourceIp' => 'source_ip', 'targetIp' => 'target_ip'] as $property => $attcode) {
                    $raw = $p[$property] ?? null;
                    if ($raw !== null && IpFacts::Parse($raw) === null) {
                        throw new RuntimeException("Invalid $property on firewall rule $id.");
                    }
                    $row[$attcode] = $raw ?? '';
                }
                foreach (
                    ['portRangeStart' => 'port_range_start', 'portRangeEnd' => 'port_range_end',
                    'icmpCode' => 'icmp_code', 'icmpType' => 'icmp_type'] as $property => $attcode
                ) {
                    $value = $p[$property] ?? null;
                    $port = str_starts_with($property, 'port');
                    if (
                        $value !== null
                        && (!is_int($value) || $value < ($port ? 1 : 0) || $value > ($port ? 65535 : 254))
                    ) {
                        throw new RuntimeException("Invalid $property on firewall rule $id.");
                    }
                    $row[$attcode] = $value === null ? null : (string) $value;
                }
                if (isset($p['portRangeStart'], $p['portRangeEnd']) && $p['portRangeStart'] > $p['portRangeEnd']) {
                    throw new RuntimeException("Reversed port range on firewall rule $id.");
                }
                $rows[$key] = $row;
            }
        }
        return array_values($rows);
    }

    /**
     * Validate the name before submitting a native CI or rule row.
     *
     * @param mixed $Value Reported resource name.
     * @param string $sFallback Stable display name for unnamed resources.
     * @return string The validated name or the supplied fallback.
     * @throws RuntimeException If the name exceeds the model limit or contains an unsafe value.
     */
    private static function Name(mixed $Value, string $sFallback): string
    {
        if ($Value === null || (is_string($Value) && trim($Value) === '')) {
            return $sFallback;
        }
        if (
            !is_string($Value) || mb_strlen($Value) > 255 || $Value === '<NULL>' || preg_match(
                '/[\x00-\x1f\x7f]/',
                $Value
            )
        ) {
            throw new RuntimeException("Invalid name for $sFallback.");
        }
        return $Value;
    }
}
