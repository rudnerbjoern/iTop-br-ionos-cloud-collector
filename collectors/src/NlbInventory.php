<?php

/**
 * Read configured network load balancers from every observed VDC.
 *
 * @copyright   Copyright (C) 2026 Björn Rudner
 * @license     https://www.gnu.org/licenses/gpl-3.0.en.html
 */

declare(strict_types=1);

namespace BR\IonosCloud\Collector;

require_once __DIR__ . '/ManagedLoadBalancerInventory.php';

/**
 * Read configured network load balancers from every observed VDC.
 *
 * Responsibilities:
 *  - Read VDC-scoped network load balancers using the common managed balancer projection.
 *
 * Notes:
 *  - The projection retains distinct listener and backend LAN roles.
 */
final class NlbInventory
{
    /**
     * Return the LAN roles and canonical listener and backend hosts.
     *
     * @param array<string,mixed> $report Shared provider inventory with per-collection coverage and resources.
     * @param list<array> $vdcs Validated VDC rows from the same provider inventory.
     * @param list<array> $lans Validated LAN rows with their VDC and public network flag.
     * @return list<array<string,mixed>> Validated VDC-scoped NLB observations, including each LAN role and its address evidence.
     * @throws \RuntimeException If required VDC coverage, a balancer identity or its LAN or address assignments are invalid.
     */
    public static function loadBalancers(array $report, array $vdcs, array $lans): array
    {
        return ManagedLoadBalancerInventory::loadBalancers($report, $vdcs, $lans, 'networkloadbalancers');
    }
}
