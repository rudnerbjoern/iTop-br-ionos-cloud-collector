<?php

declare(strict_types=1);

namespace BR\IonosCloud\Collector;

use CollectionPlan;
use Orchestrator;
use RuntimeException;

/** Use the Base sequence sorter and enforce the dependencies of each enabled IONOS phase. */
final class IonosCollectionPlan extends CollectionPlan
{
    /** Whether the target model represents network addresses with TeemIP references. */
    public static bool $useIpam;

    /** Whether the target has the IPv6 management module. */
    public static bool $useIpv6;

    public static bool $useVpn = false;

    /** Last enabled VPN source reports any skipped regional inventories after valid rows have synchronized. */
    public ?string $lastVpnSource = null;

    /** Register each enabled collector at its requested position after its dependencies. */
    public function AddCollectorsToOrchestrator(): bool
    {
        $classes = [
            'BRIonosVdcCollector' => VdcCollector::class,
            'BRIonosLanCollector' => LanCollector::class,
            'BRIonosVdcIpv6AllocationCollector' => \BRIonosVdcIpv6AllocationCollector::class,
            'BRIonosNatIpv4Collector' => \BRIonosNatIpv4Collector::class,
            'BRIonosNatIpv6Collector' => \BRIonosNatIpv6Collector::class,
            'BRIonosNatGatewayCollector' => \BRIonosNatGatewayCollector::class,
            'BRIonosNatGatewayLanCollector' => \BRIonosNatGatewayLanCollector::class,
            'BRIonosNatGatewayPublicAddressCollector' => \BRIonosNatGatewayPublicAddressCollector::class,
            'BRIonosNatGatewayLanAddressCollector' => \BRIonosNatGatewayLanAddressCollector::class,
            'BRIonosNlbCollector' => \BRIonosNlbCollector::class,
            'BRIonosNlbListenerAddressCollector' => \BRIonosNlbListenerAddressCollector::class,
            'BRIonosNlbBackendAddressCollector' => \BRIonosNlbBackendAddressCollector::class,
            'BRIonosVpnIpsecGatewayCollector' => \BRIonosVpnIpsecGatewayCollector::class,
            'BRIonosVpnWireGuardGatewayCollector' => \BRIonosVpnWireGuardGatewayCollector::class,
            'BRIonosVpnLanCollector' => \BRIonosVpnLanCollector::class,
            'BRIonosVpnLanAddressCollector' => \BRIonosVpnLanAddressCollector::class,
            'BRIonosVpnInterfaceAddressCollector' => \BRIonosVpnInterfaceAddressCollector::class,
            'BRIonosVmCollector' => VmCollector::class,
            'BRIonosNicCollector' => \BRIonosNicCollector::class,
            'BRIonosNicIpv4LinkCollector' => \BRIonosNicIpv4LinkCollector::class,
            'BRIonosNicIpv6LinkCollector' => \BRIonosNicIpv6LinkCollector::class,
            'BRIonosNicIpv4LiteralCollector' => \BRIonosNicIpv4LiteralCollector::class,
            'BRIonosNicIpv6LiteralCollector' => \BRIonosNicIpv6LiteralCollector::class,
        ];
        $dependencies = [
            'BRIonosVdcCollector' => [],
            'BRIonosLanCollector' => ['BRIonosVdcCollector'],
            'BRIonosVdcIpv6AllocationCollector' => ['BRIonosVdcCollector'],
            'BRIonosNatIpv4Collector' => ['BRIonosVdcCollector'],
            'BRIonosNatIpv6Collector' => ['BRIonosVdcCollector'],
            'BRIonosNatGatewayCollector' => ['BRIonosVdcCollector'],
            'BRIonosNatGatewayLanCollector' => ['BRIonosNatGatewayCollector', 'BRIonosLanCollector'],
            'BRIonosNatGatewayPublicAddressCollector' => ['BRIonosNatGatewayCollector'],
            'BRIonosNatGatewayLanAddressCollector' => ['BRIonosNatGatewayLanCollector'],
            'BRIonosNlbCollector' => ['BRIonosLanCollector'],
            'BRIonosNlbListenerAddressCollector' => ['BRIonosNlbCollector'],
            'BRIonosNlbBackendAddressCollector' => ['BRIonosNlbCollector'],
            'BRIonosVpnIpsecGatewayCollector' => ['BRIonosLanCollector'],
            'BRIonosVpnWireGuardGatewayCollector' => ['BRIonosLanCollector'],
            'BRIonosVpnLanAddressCollector' => ['BRIonosVpnLanCollector'],
            'BRIonosVpnInterfaceAddressCollector' => ['BRIonosVpnWireGuardGatewayCollector'],
            'BRIonosVmCollector' => ['BRIonosVdcCollector'],
            'BRIonosNicCollector' => ['BRIonosVmCollector', 'BRIonosLanCollector'],
            'BRIonosNicIpv4LinkCollector' => ['BRIonosNicCollector', 'BRIonosNatIpv4Collector'],
            'BRIonosNicIpv6LinkCollector' => ['BRIonosNicCollector', 'BRIonosNatIpv6Collector'],
            'BRIonosNicIpv4LiteralCollector' => ['BRIonosNicCollector'],
            'BRIonosNicIpv6LiteralCollector' => ['BRIonosNicCollector'],
        ];
        $sequence = $this->GetSortedLaunchSequence();
        $enabled = array_column($sequence, 'enable', 'name');
        $vpnRoots = array_filter(VpnSources::GATEWAY_COLLECTORS, static fn ($name) => ($enabled[$name] ?? 'no') === 'yes');
        $dependencies['BRIonosVpnLanCollector'] = $vpnRoots ?: VpnSources::GATEWAY_COLLECTORS;
        if (self::$useIpam) {
            if (($enabled['BRIonosNicCollector'] ?? 'no') === 'yes') {
                $dependencies['BRIonosNatIpv4Collector'][] = 'BRIonosNicCollector';
                $dependencies['BRIonosNatIpv6Collector'][] = 'BRIonosNicCollector';
            }
            if (($enabled['BRIonosNicIpv4LinkCollector'] ?? 'no') === 'yes') {
                $dependencies['BRIonosNicIpv4LiteralCollector'][] = 'BRIonosNicIpv4LinkCollector';
            }
            if (self::$useIpv6 && ($enabled['BRIonosNicIpv6LinkCollector'] ?? 'no') === 'yes') {
                $dependencies['BRIonosNicIpv6LiteralCollector'][] = 'BRIonosNicIpv6LinkCollector';
            }
            $addressCollectors = ['BRIonosNatGatewayPublicAddressCollector', 'BRIonosNatGatewayLanAddressCollector',
                'BRIonosNlbListenerAddressCollector', 'BRIonosNlbBackendAddressCollector'];
            if (self::$useVpn && $vpnRoots !== []) {
                // VPN host validation resolves the gateway's Cloud LANs before staging its IPs.
                $dependencies['BRIonosNatIpv4Collector'][] = 'BRIonosLanCollector';
                $dependencies['BRIonosNatIpv6Collector'][] = 'BRIonosLanCollector';
                foreach ($vpnRoots as $root) {
                    $dependencies[$root][] = 'BRIonosNatIpv4Collector';
                }
                $addressCollectors[] = 'BRIonosVpnLanAddressCollector';
                $addressCollectors[] = 'BRIonosVpnInterfaceAddressCollector';
            }
            foreach ($addressCollectors as $name) {
                $dependencies[$name][] = 'BRIonosNatIpv4Collector';
                if (self::$useIpv6) {
                    $dependencies[$name][] = 'BRIonosNatIpv6Collector';
                }
            }
        }
        $registered = [];
        foreach ($sequence as $entry) {
            $name = $entry['name'] ?? '';
            if (!isset($classes[$name]) || !in_array($entry['enable'] ?? '', ['yes', 'no'], true)
                || !ctype_digit((string) $entry['rank'])) {
                throw new RuntimeException('Invalid entry in collectors_launch_sequence.');
            }
            $vpn = str_starts_with($name, 'BRIonosVpn');
            if ($entry['enable'] === 'no' || ($vpn && !self::$useVpn)
                || (in_array($name, ['BRIonosNatIpv4Collector', 'BRIonosNicIpv4LinkCollector'], true) && !self::$useIpam)
                || (in_array($name, ['BRIonosNatIpv6Collector', 'BRIonosVdcIpv6AllocationCollector', 'BRIonosNicIpv6LinkCollector'], true)
                    && !(self::$useIpam && self::$useIpv6))) {
                continue;
            }
            if (isset($registered[$name]) || array_diff($dependencies[$name], array_keys($registered))) {
                throw new RuntimeException("Check the order and enabled prerequisites for $name in collectors_launch_sequence.");
            }
            if ($vpn) {
                $this->lastVpnSource = $classes[$name];
            }
            $registered[$name] = true;
            Orchestrator::AddCollector(count($registered), $classes[$name]);
        }
        return true;
    }
}
