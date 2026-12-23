<?php

/**
 * Project Classic Load Balancers and the VM interfaces reported as their members.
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
 * Inventory of classic load balancers and balanced NICs.
 *
 * Responsibilities:
 * - Build balancer rows and project their balanced NIC memberships.
 *
 * Notes:
 * - A balancer can appear in the inventory with no member NICs.
 *
 * @since 0.3.0
 */
final class ClassicLoadBalancerInventory
{
    /** VDC inventory of Classic Load Balancers. */
    public const BALANCERS = '/datacenters/{datacenterId}/loadbalancers';

    /** Balanced interface collection belonging to a single Classic Load Balancer. */
    public const MEMBERSHIPS = self::BALANCERS.'/{loadbalancerId}/balancednics';

    /**
     * Return one CI per verified provider UUID, including balancers without members.
     *
     * @param array<array-key, mixed> $aReport Inventory report with resource observations and per-scope coverage.
     * @param array<array-key, mixed> $aVdcs Validated VDC rows from the same inventory.
     * @return list<array<array-key, mixed>> Verified balancer CI rows from complete VDC child lists.
     * @throws \RuntimeException A VDC listing is incomplete or a balancer identity, DHCP setting or IPv4 address is
     *     invalid.
     */
    public static function Balancers(array $aReport, array $aVdcs): array
    {
        $paths = [];
        foreach ($aVdcs as $vdc) {
            $paths['/datacenters/'.strtolower($vdc['provider_resource_id']).'/loadbalancers'] = $vdc;
        }
        $rows = [];
        foreach (
            SourceInventory::Collections(
                $aReport,
                self::BALANCERS,
                $paths,
                'classic load balancer'
            ) as $path => $items
        ) {
            $vdc = $paths[$path];
            foreach ($items as $item) {
                $id = VmInventory::Uuid($item['id']);
                $properties = $item['attributes'];
                $name = $properties['name'] ?? '';
                if (
                    $id === null || isset($rows[$id]) || !is_string($name)
                    || $name === '<NULL>' || mb_strlen($name) > 255 || preg_match('/[\x00-\x1f\x7f]/', $name)
                ) {
                    throw new RuntimeException("Invalid or repeated classic load balancer identity or name at $path.");
                }
                $dhcp = $properties['dhcp'] ?? null;
                if ($dhcp !== null && !is_bool($dhcp)) {
                    throw new RuntimeException("Invalid DHCP setting on classic load balancer $id at $path.");
                }
                $address = array_key_exists('ip', $properties) ? ($properties['ip'] ?? '') : null;
                if ($address !== null && $address !== '') {
                    $host = IpFacts::Parse($address);
                    if ($host === null || $host['family'] !== 4 || $host['prefix'] !== null) {
                        throw new RuntimeException("Invalid IPv4 address on classic load balancer $id at $path.");
                    }
                    $address = $host['address'];
                }
                $rows[$id] = ['primary_key' => $id, 'provider_resource_id' => $id,
                    'cloud_id' => strtolower($vdc['provider_resource_id']), 'org_id' => $vdc['org_id'],
                    'name' => trim($name) === '' ? "Classic load balancer $id" : $name,
                    'ip_address' => $address, 'dhcp' => $dhcp === null ? null : (string) (int) $dhcp,
                    'status' => 'production'];
            }
        }
        return array_values($rows);
    }

    /**
     * Require all member lists and match their NIC UUIDs to interfaces observed in the same VDC.
     *
     * @param array<array-key, mixed> $aReport Inventory report with resource observations and per-scope coverage.
     * @param array<array-key, mixed> $aBalancers Validated load balancers from the compute inventory.
     * @param array<array-key, mixed> $aNics Observed VM interfaces available for membership reconciliation.
     * @return list<array<array-key, mixed>> Verified assignments with both provider UUIDs for native reconciliation.
     * @throws \RuntimeException A membership listing is incomplete or a member NIC is unknown, repeated or belongs to
     *     another VDC.
     */
    public static function Memberships(array $aReport, array $aBalancers, array $aNics): array
    {
        $paths = [];
        foreach ($aBalancers as $balancer) {
            $paths['/datacenters/'.$balancer['cloud_id']
                 .'/loadbalancers/'.$balancer['provider_resource_id']
                 .'/balancednics'] = $balancer;
        }
        $rows = [];
        foreach (
            SourceInventory::Collections(
                $aReport,
                self::MEMBERSHIPS,
                $paths,
                'classic load balancer NIC'
            ) as $path => $items
        ) {
            $balancer = $paths[$path];
            $id = $balancer['provider_resource_id'];
            foreach ($items as $item) {
                $nic = VmInventory::Uuid($item['id']);
                $key = "$id/$nic";
                if (
                    $nic === null || strtolower(
                        $aNics[$nic]['cloud'] ?? ''
                    ) !== $balancer['cloud_id'] || isset($rows[$key])
                ) {
                    throw new RuntimeException("Invalid, unknown or repeated member NIC at $path.");
                }
                $rows[$key] = ['primary_key' => $key, 'load_balancer_id' => $id, 'logicalinterface_id' => $nic];
            }
        }
        return array_values($rows);
    }
}
