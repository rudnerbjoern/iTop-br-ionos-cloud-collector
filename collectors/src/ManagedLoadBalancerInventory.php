<?php

/**
 * Validate both LAN roles and the load balancer's own addresses for every observed VDC.
 *
 * @copyright   Copyright (C) 2026 Björn Rudner
 * @license     https://www.gnu.org/licenses/gpl-3.0.en.html
 */

declare(strict_types=1);

namespace BR\IonosCloud\Collector;

use RuntimeException;

require_once __DIR__ . '/VdcChildScopes.php';
require_once __DIR__ . '/IpFacts.php';

/**
 * Validate both LAN roles and the load balancer's own addresses for every observed VDC.
 *
 * Responsibilities:
 *  - Match the listener and backend LANs in the reporting VDC.
 *  - Prepare the balancer row and the address assignments for each role.
 *
 * Notes:
 *  - LAN numbers are interpreted in the reporting VDC.
 */
final class ManagedLoadBalancerInventory
{
    /**
     * Read each VDC's balancers and resolve their LAN roles independently of address-list coverage.
     *
     * @param array<string,mixed> $report Shared provider inventory with per-collection coverage and resources.
     * @param list<array> $vdcs VDC rows.
     * @param list<array> $lans LAN rows from the same inventory.
     * @param string $resource Compute API child collection name for this balancer family.
     * @return list<array<string,mixed>> Validated balancers. For ALBs, each address role retains its own coverage error.
     * @throws \RuntimeException If the required scope, balancer identity, LAN assignment or NLB address list is invalid.
     */
    public static function loadBalancers(array $report, array $vdcs, array $lans, string $resource): array
    {
        $lanFlags = [];
        foreach ($lans as $lan) {
            $lanFlags[$lan['cloud_id']][$lan['provider_resource_id']] = $lan['public'] === '1';
        }
        $collections = VdcChildScopes::items($report, $vdcs, $resource);
        $balancers = [];
        foreach ($vdcs as $vdc) {
            $uuid = $vdc['provider_resource_id'];
            $seen = [];
            foreach ($collections[$uuid] as $item) {
                $id = $item['id'] ?? null;
                $properties = $item['attributes'] ?? [];
                $name = $properties['name'] ?? null;
                if (!is_string($id) || !preg_match('/^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/iD', $id)
                    || isset($seen[strtolower($id)]) || !is_string($name) || trim($name) === '') {
                    throw new RuntimeException("Invalid or duplicate load balancer in $uuid/$resource.");
                }
                $id = strtolower($id);
                $seen[$id] = true;
                $listener = self::lan($properties['listenerLan'] ?? null, $lanFlags[$uuid] ?? []);
                $backend = self::lan($properties['targetLan'] ?? null, $lanFlags[$uuid] ?? []);
                $balancer = [
                    'cloud_resource_id' => $uuid, 'org_id' => $vdc['org_id'],
                    'provider_resource_id' => $id, 'name' => $name,
                    'listener_lan' => $listener, 'backend_lan' => $backend,
                    'listener_public' => $lanFlags[$uuid][$listener],
                ];
                foreach (['ips' => 'listener_ips', 'lbPrivateIps' => 'backend_ips'] as $field => $role) {
                    try {
                        $balancer[$role] = self::addresses($properties[$field] ?? null, $field === 'lbPrivateIps');
                    } catch (RuntimeException $error) {
                        if ($resource === 'networkloadbalancers') {
                            throw $error;
                        }
                        // A missing address list withholds only its ALB role source.
                        $balancer[$role] = [];
                        $balancer['address_errors'][$role] = "$uuid/$resource/$id $field: " . $error->getMessage();
                    }
                }
                $balancers[] = $balancer;
            }
        }
        return $balancers;
    }

    /**
     * Build the parent CI and address-assignment rows consumed by both managed balancer families.
     *
     * @param list<array> $balancers Validated managed load balancer observations.
     * @param bool $ipam True when the target uses TeemIP address references, false for literal addresses.
     * @return array{list<array>,list<array>,list<array>} Parent, listener-address and backend-address row lists, in that order.
     */
    public static function sourceRows(array $balancers, bool $ipam): array
    {
        $rows = $listeners = $backends = [];
        $addressField = $ipam ? 'ipaddress_id' : 'address';
        foreach ($balancers as $balancer) {
            $vdc = strtolower($balancer['cloud_resource_id']);
            $uuid = $balancer['provider_resource_id'];
            $key = "$vdc/$uuid";
            $rows[] = ['primary_key' => $key, 'cloud_id' => $vdc, 'provider_resource_id' => $uuid,
                'name' => $balancer['name'], 'org_id' => $balancer['org_id'],
                'listener_lan_id' => $balancer['listener_lan'], 'backend_lan_id' => $balancer['backend_lan']];
            $listenerKey = $key;
            if ($ipam) {
                $listenerKey .= $balancer['listener_public'] ? '/public' : '/private';
            }
            foreach ($balancer['listener_ips'] as $host) {
                $listeners[] = ['primary_key' => "$listenerKey/$host", 'load_balancer_id' => $listenerKey, $addressField => $host];
            }
            foreach ($balancer['backend_ips'] as $host) {
                $backends[] = ['primary_key' => "$key/$host", 'load_balancer_id' => $key, $addressField => $host];
            }
        }
        return [$rows, $listeners, $backends];
    }

    /**
     * Resolve a numeric provider LAN ID against the inventory of this VDC.
     *
     * @param mixed $id Provider LAN number to validate against its VDC.
     * @param array<int|string,bool> $lanFlags Map of provider LAN numbers to public network flags in the owning VDC.
     * @return string Verified provider LAN number in string form.
     * @throws \RuntimeException If the ID is malformed or absent from the VDC's LAN inventory.
     */
    private static function lan(mixed $id, array $lanFlags): string
    {
        if ((!is_int($id) && !is_string($id)) || !preg_match('/^[1-9][0-9]*$/D', (string) $id)
            || !isset($lanFlags[$id])) {
            throw new RuntimeException('A load balancer references an unknown LAN in its VDC.');
        }
        return (string) $id;
    }

    /**
     * Validate the reported host list and strip the expected CIDR prefixes.
     *
     * @param mixed $values Provider address list to validate.
     * @param bool $withPrefix True to require a prefix on every host, false to require bare hosts.
     * @return list<string> Canonical host addresses.
     * @throws \RuntimeException If the list, address syntax, expected prefix or host uniqueness check fails.
     */
    private static function addresses(mixed $values, bool $withPrefix): array
    {
        if (!is_array($values) || !array_is_list($values)) {
            throw new RuntimeException('A load balancer address list is missing or malformed.');
        }
        $addresses = [];
        foreach ($values as $value) {
            $host = IpFacts::parse($value);
            if ($host === null || ($host['prefix'] !== null) !== $withPrefix
                || array_key_exists($host['address'], $addresses)) {
                throw new RuntimeException('A load balancer has an invalid or duplicate host address or prefix.');
            }
            $addresses[$host['address']] = $host['address'];
        }
        return array_values($addresses);
    }
}
