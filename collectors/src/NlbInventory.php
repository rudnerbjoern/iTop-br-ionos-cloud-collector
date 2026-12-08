<?php

declare(strict_types=1);

namespace BR\IonosCloud\Collector;

require_once __DIR__ . '/ManagedLoadBalancerInventory.php';

/** Read configured network load balancers from every observed VDC. */
final class NlbInventory
{
    /** Return the LAN roles and canonical listener and backend hosts. */
    public static function loadBalancers(array $report, array $vdcs, array $lans): array
    {
        return ManagedLoadBalancerInventory::loadBalancers($report, $vdcs, $lans, 'networkloadbalancers');
    }
}
