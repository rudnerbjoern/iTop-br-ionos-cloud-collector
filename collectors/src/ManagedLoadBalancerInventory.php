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

require_once __DIR__.'/VdcChildScopes.php';
require_once __DIR__.'/IpFacts.php';

/**
 * Validate both LAN roles and the load balancer's own addresses for every observed VDC.
 *
 * Responsibilities:
 * - Match the listener and backend LANs in the reporting VDC.
 * - Prepare the balancer row and the address assignments for each role.
 *
 * Notes:
 * - LAN numbers are interpreted in the reporting VDC.
 *
 * @since 0.3.0
 */
final class ManagedLoadBalancerInventory
{
    /**
     * Read each VDC's balancers and resolve their LAN roles independently of address-list coverage.
     *
     * @param array<string,mixed> $aReport Shared provider inventory with per-collection coverage and resources.
     * @param list<array<array-key, mixed>> $aVdcs VDC rows.
     * @param list<array<array-key, mixed>> $aLans LAN rows from the same inventory.
     * @param string $sResource Compute API child collection name for this balancer family.
     * @return list<array<string,mixed>> Validated balancers. For ALBs, each address role retains its own coverage
     *     error.
     * @throws \RuntimeException If the required scope, balancer identity, LAN assignment or NLB address list is
     *     invalid.
     */
    public static function LoadBalancers(array $aReport, array $aVdcs, array $aLans, string $sResource): array
    {
        $lanFlags = [];
        foreach ($aLans as $lan) {
            $lanFlags[$lan['cloud_id']][$lan['provider_resource_id']] = $lan['public'] === '1';
        }
        $collections = VdcChildScopes::Items($aReport, $aVdcs, $sResource);
        $balancers = [];
        foreach ($aVdcs as $vdc) {
            $uuid = $vdc['provider_resource_id'];
            $seen = [];
            foreach ($collections[$uuid] as $item) {
                $id = $item['id'] ?? null;
                $properties = $item['attributes'] ?? [];
                $name = $properties['name'] ?? null;
                if (
                    !is_string($id) || !preg_match('/^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/iD', $id)
                    || isset($seen[strtolower($id)]) || !is_string($name) || trim($name) === ''
                ) {
                    throw new RuntimeException("Invalid or duplicate load balancer in $uuid/$sResource.");
                }
                $id = strtolower($id);
                $seen[$id] = true;
                $listener = self::Lan($properties['listenerLan'] ?? null, $lanFlags[$uuid] ?? []);
                $backend = self::Lan($properties['targetLan'] ?? null, $lanFlags[$uuid] ?? []);
                $balancer = [
                    'cloud_resource_id' => $uuid, 'org_id' => $vdc['org_id'],
                    'provider_resource_id' => $id, 'name' => $name,
                    'listener_lan' => $listener, 'backend_lan' => $backend,
                    'listener_public' => $lanFlags[$uuid][$listener],
                ];
                foreach (['ips' => 'listener_ips', 'lbPrivateIps' => 'backend_ips'] as $field => $role) {
                    try {
                        $balancer[$role] = self::Addresses($properties[$field] ?? null, $field === 'lbPrivateIps');
                    } catch (RuntimeException $error) {
                        if ($sResource === 'networkloadbalancers') {
                            throw $error;
                        }
                        // A missing address list withholds only its ALB role source.
                        $balancer[$role] = [];
                        $balancer['address_errors'][$role] = "$uuid/$sResource/$id $field: ".$error->getMessage();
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
     * @param list<array<array-key, mixed>> $aBalancers Validated managed load balancer observations.
     * @param bool $bIpam True when the target uses TeemIP address references, false for literal addresses.
     * @return array{list<array<array-key, mixed>>,list<array<array-key, mixed>>,list<array<array-key, mixed>>} Parent,
     *     listener-address and backend-address row lists, in that order.
     */
    public static function SourceRows(array $aBalancers, bool $bIpam): array
    {
        $rows = $listeners = $backends = [];
        $addressField = $bIpam ? 'ipaddress_id' : 'address';
        foreach ($aBalancers as $balancer) {
            $vdc = strtolower($balancer['cloud_resource_id']);
            $uuid = $balancer['provider_resource_id'];
            $key = "$vdc/$uuid";
            $rows[] = ['primary_key' => $key, 'cloud_id' => $vdc, 'provider_resource_id' => $uuid,
                'name' => $balancer['name'], 'org_id' => $balancer['org_id'],
                'listener_lan_id' => $balancer['listener_lan'], 'backend_lan_id' => $balancer['backend_lan']];
            $listenerKey = $key;
            if ($bIpam) {
                $listenerKey .= $balancer['listener_public'] ? '/public' : '/private';
            }
            foreach ($balancer['listener_ips'] as $host) {
                $listeners[] = [
                    'primary_key' => "$listenerKey/$host",
                    'load_balancer_id' => $listenerKey,
                    $addressField => $host
                ];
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
     * @param mixed $Id Provider LAN number to validate against its VDC.
     * @param array<int|string,bool> $aLanFlags Map of provider LAN numbers to public network flags in the owning VDC.
     * @return string Verified provider LAN number in string form.
     * @throws \RuntimeException If the ID is malformed or absent from the VDC's LAN inventory.
     */
    private static function Lan(mixed $Id, array $aLanFlags): string
    {
        if (
            (!is_int($Id) && !is_string($Id)) || !preg_match('/^[1-9][0-9]*$/D', (string) $Id)
            || !isset($aLanFlags[$Id])
        ) {
            throw new RuntimeException('A load balancer references an unknown LAN in its VDC.');
        }
        return (string) $Id;
    }

    /**
     * Validate the reported host list and strip the expected CIDR prefixes.
     *
     * @param mixed $Values Provider address list to validate.
     * @param bool $bWithPrefix True to require a prefix on every host, false to require bare hosts.
     * @return list<string> Canonical host addresses.
     * @throws \RuntimeException If the list, address syntax, expected prefix or host uniqueness check fails.
     */
    private static function Addresses(mixed $Values, bool $bWithPrefix): array
    {
        if (!is_array($Values) || !array_is_list($Values)) {
            throw new RuntimeException('A load balancer address list is missing or malformed.');
        }
        $addresses = [];
        foreach ($Values as $value) {
            $host = IpFacts::Parse($value);
            if (
                $host === null || ($host['prefix'] !== null) !== $bWithPrefix
                || array_key_exists($host['address'], $addresses)
            ) {
                throw new RuntimeException('A load balancer has an invalid or duplicate host address or prefix.');
            }
            $addresses[$host['address']] = $host['address'];
        }
        return array_values($addresses);
    }
}
