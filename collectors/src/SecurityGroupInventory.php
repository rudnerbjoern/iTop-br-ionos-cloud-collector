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

require_once __DIR__ . '/SourceInventory.php';
require_once __DIR__ . '/VmInventory.php';
require_once __DIR__ . '/NicInventory.php';

/**
 * Project security configuration from the shared compute snapshot.
 *
 * Responsibilities:
 *  - Preserve the owner reported for each firewall rule and group assignment.
 *  - Verify complete coverage separately for each native synchronization source.
 *
 * Notes:
 *  - VM assignments do not imply NIC assignment rows.
 *  - Rule address filters can describe external networks and keep their CIDR prefix.
 */
final class SecurityGroupInventory
{
    public const GROUPS = '/datacenters/{datacenterId}/securitygroups';
    public const GROUP_RULES = self::GROUPS . '/{securityGroupId}/rules';
    public const NIC_RULES = NicInventory::TEMPLATE . '/{nicId}/firewallrules';
    public const RULE_FIELDS = ['name', 'protocol', 'type', 'ipVersion', 'sourceMac', 'sourceIp',
        'targetIp', 'portRangeStart', 'portRangeEnd', 'icmpCode', 'icmpType'];

    /**
     * Extract only UUIDs from a completely expanded membership list on one VM or NIC.
     *
     * @param array $item IONOS server or NIC resource at collection depth three.
     * @return list<string>|null Explicit member group UUIDs, including an empty list, or null for unknown coverage.
     */
    public static function groupReferences(array $item): ?array
    {
        $collection = $item['entities']['securitygroups'] ?? null;
        $members = $collection['items'] ?? null;
        if (!is_array($members) || !array_is_list($members)
            || !empty($collection['_links']['next']) || !empty($collection['links']['next'])
            || ($collection['offset'] ?? 0) !== 0 || ($collection['totalCount'] ?? $collection['total'] ?? count($members)) !== count($members)) {
            return null;
        }
        $ids = [];
        foreach ($members as $member) {
            $id = VmInventory::uuid($member['id'] ?? null);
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
     * @param array $report Shared compute inventory.
     * @param array $vdcs Complete VDC rows.
     * @return list<array> Security groups keyed for native reconciliation.
     * @throws RuntimeException If group coverage, identity or properties are invalid.
     */
    public static function groups(array $report, array $vdcs): array
    {
        $paths = [];
        foreach ($vdcs as $vdc) {
            $paths['/datacenters/' . strtolower($vdc['provider_resource_id']) . '/securitygroups'] = $vdc;
        }
        $rows = [];
        foreach (SourceInventory::collections($report, self::GROUPS, $paths, 'security group') as $path => $items) {
            foreach ($items as $item) {
                $id = VmInventory::uuid($item['id']);
                $properties = $item['attributes'];
                $description = $properties['description'] ?? '';
                if ($id === null || isset($rows[$id]) || !is_string($description) || $description === '<NULL>') {
                    throw new RuntimeException("Invalid or repeated security group at $path.");
                }
                $rows[$id] = ['primary_key' => $id, 'provider_resource_id' => $id,
                    'name' => self::name($properties['name'] ?? null, "Security group $id"),
                    'org_id' => $paths[$path]['org_id'], 'cloud_id' => strtolower($paths[$path]['provider_resource_id']),
                    'status' => 'production', 'description' => $description];
            }
        }
        return array_values($rows);
    }

    /**
     * Resolve the complete owner lists and emit explicit assignment pairs for one endpoint class.
     *
     * @param array $report Shared inventory with the selected endpoint lists at depth three.
     * @param array $vdcs Complete VDC rows.
     * @param array $groups Verified security groups in these VDCs.
     * @param string $kind Endpoint type, either vm or nic.
     * @return list<array> Group and VM or NIC UUIDs for native reconciliation.
     * @throws RuntimeException For missing or invalid membership evidence or endpoints outside their VDC.
     */
    public static function memberships(array $report, array $vdcs, array $groups, string $kind): array
    {
        if (!in_array($kind, ['vm', 'nic'], true)) {
            throw new RuntimeException('Unknown security group member type.');
        }
        $paths = [];
        foreach ($vdcs as $vdc) {
            $cloud = strtolower($vdc['provider_resource_id']);
            $paths["/datacenters/$cloud/servers"] = $cloud;
        }
        $collections = SourceInventory::collections($report, VmInventory::TEMPLATE, $paths, 'security group server');
        $field = 'virtualmachine_id';
        if ($kind === 'nic') {
            $nicPaths = [];
            foreach ($collections as $path => $servers) {
                foreach ($servers as $server) {
                    $serverId = VmInventory::uuid($server['id']) ?? throw new RuntimeException("Invalid server at $path.");
                    $nicPath = "$path/$serverId/nics";
                    if (isset($nicPaths[$nicPath])) {
                        throw new RuntimeException("Repeated server at $path.");
                    }
                    $nicPaths[$nicPath] = $paths[$path];
                }
            }
            $paths = $nicPaths;
            $collections = SourceInventory::collections($report, NicInventory::TEMPLATE, $paths, 'security group NIC');
            $field = 'logicalinterface_id';
        }
        $clouds = array_column($groups, 'cloud_id', 'provider_resource_id');
        $rows = [];
        $seen = [];
        foreach ($collections as $path => $owners) {
            foreach ($owners as $owner) {
                $id = VmInventory::uuid($owner['id']);
                $groupIds = $owner['attributes']['securitygroups'] ?? null;
                if ($id === null || isset($seen[$id]) || !is_array($groupIds) || !array_is_list($groupIds)) {
                    throw new RuntimeException("Incomplete or invalid security group membership for $kind at $path.");
                }
                $seen[$id] = true;
                foreach ($groupIds as $group) {
                    if (($clouds[$group] ?? null) !== $paths[$path]) {
                        throw new RuntimeException("Unknown security group for $kind $id at $path.");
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
     * @param array $report Shared compute inventory.
     * @param array $groups Verified security group rows.
     * @return list<array> Firewall rule rows owned by a group.
     * @throws RuntimeException If coverage or rule properties are invalid.
     */
    public static function groupRules(array $report, array $groups): array
    {
        $paths = [];
        foreach ($groups as $group) {
            $id = $group['provider_resource_id'];
            $paths["/datacenters/{$group['cloud_id']}/securitygroups/$id/rules"] = $id;
        }
        return self::rules($report, self::GROUP_RULES, $paths, 'security_group_id');
    }

    /**
     * Read the firewall rules attached directly to each observed NIC.
     *
     * @param array $report Shared compute inventory.
     * @param array $nics NIC observations indexed by provider UUID.
     * @return list<array> Firewall rule rows owned by a NIC.
     * @throws RuntimeException If coverage or rule properties are invalid.
     */
    public static function nicRules(array $report, array $nics): array
    {
        $paths = [];
        foreach ($nics as $id => $nic) {
            $paths["/datacenters/{$nic['cloud']}/servers/{$nic['server']}/nics/$id/firewallrules"] = $id;
        }
        return self::rules($report, self::NIC_RULES, $paths, 'logicalinterface_id');
    }

    /**
     * Map firewall properties from complete owner lists without inferring IPAM ownership.
     *
     * @param array $report Shared compute inventory.
     * @param string $template Rule collection template.
     * @param array $paths Expected concrete collection paths indexed to owner UUID.
     * @param string $field Native external key for the single owner.
     * @return list<array> Validated firewall rule rows.
     * @throws RuntimeException If list coverage, identity, selectors or bounds are invalid.
     */
    private static function rules(array $report, string $template, array $paths, string $field): array
    {
        $rows = [];
        foreach (SourceInventory::collections($report, $template, $paths, 'firewall rule') as $path => $items) {
            foreach ($items as $item) {
                $id = VmInventory::uuid($item['id']) ?? throw new RuntimeException("Invalid firewall rule UUID at $path.");
                $key = $paths[$path] . '/' . $id;
                $p = $item['attributes'];
                $protocol = $p['protocol'] ?? null;
                $direction = $p['type'] ?? 'INGRESS';
                $version = $p['ipVersion'] ?? null;
                if (isset($rows[$key]) || !in_array($protocol, ['TCP', 'UDP', 'ICMP', 'ICMPv6', 'GRE', 'VRRP', 'ESP', 'AH', 'ANY'], true)
                    || !in_array($direction, ['INGRESS', 'EGRESS'], true) || !in_array($version, [null, 'IPv4', 'IPv6'], true)) {
                    throw new RuntimeException("Invalid or repeated firewall rule $id at $path.");
                }
                $mac = $p['sourceMac'] ?? null;
                if ($mac !== null && (!is_string($mac) || !preg_match('/^(?:[0-9a-f]{2}:){5}[0-9a-f]{2}$/Di', $mac))) {
                    throw new RuntimeException("Invalid source MAC on firewall rule $id.");
                }
                $row = ['primary_key' => $key, 'provider_resource_id' => $id, $field => $paths[$path],
                    'name' => self::name($p['name'] ?? null, "Firewall rule $id"), 'protocol' => strtolower($protocol),
                    'direction' => strtolower($direction), 'ip_version' => $version === null ? null : strtolower($version),
                    'source_mac' => $mac === null ? '' : strtolower($mac)];
                foreach (['sourceIp' => 'source_ip', 'targetIp' => 'target_ip'] as $property => $attcode) {
                    $raw = $p[$property] ?? null;
                    if ($raw !== null && IpFacts::parse($raw) === null) {
                        throw new RuntimeException("Invalid $property on firewall rule $id.");
                    }
                    $row[$attcode] = $raw ?? '';
                }
                foreach (['portRangeStart' => 'port_range_start', 'portRangeEnd' => 'port_range_end',
                    'icmpCode' => 'icmp_code', 'icmpType' => 'icmp_type'] as $property => $attcode) {
                    $value = $p[$property] ?? null;
                    $port = str_starts_with($property, 'port');
                    if ($value !== null && (!is_int($value) || $value < ($port ? 1 : 0) || $value > ($port ? 65535 : 254))) {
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
     * @param mixed $value Reported resource name.
     * @param string $fallback Stable display name for unnamed resources.
     * @return string The validated name or the supplied fallback.
     * @throws RuntimeException If the name exceeds the model limit or contains an unsafe value.
     */
    private static function name(mixed $value, string $fallback): string
    {
        if ($value === null || (is_string($value) && trim($value) === '')) {
            return $fallback;
        }
        if (!is_string($value) || mb_strlen($value) > 255 || $value === '<NULL>' || preg_match('/[\x00-\x1f\x7f]/', $value)) {
            throw new RuntimeException("Invalid name for $fallback.");
        }
        return $value;
    }
}
