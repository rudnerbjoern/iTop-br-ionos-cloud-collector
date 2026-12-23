<?php

/**
 * Select and order enabled IONOS collectors and their dependencies.
 *
 * @copyright   Copyright (C) 2026 Björn Rudner
 * @license     https://www.gnu.org/licenses/gpl-3.0.en.html
 */

declare(strict_types=1);

namespace BR\IonosCloud\Collector;

use CollectionPlan;
use Orchestrator;
use RuntimeException;

/**
 * Dependency and capability checks for the IONOS launch sequence.
 *
 * Responsibilities:
 * - Select collectors using configuration, target capabilities and their declared prerequisites.
 *
 * Notes:
 * - Combodo Base orders the selected collectors using the launch sequence.
 *
 * @since 0.1.0
 */
final class IonosCollectionPlan extends CollectionPlan
{
    /** Whether the target model represents network addresses with TeemIP references. */
    public static bool $bUseIpam;

    /** Whether the target has the IPv6 management module. */
    public static bool $bUseIpv6;

    public static bool $bUseVpn = false;

    /** Enable cluster imports only for a selected MariaDB product. */
    public static bool $bUseMariaDb = false;

    /** Enable cluster and database imports for a selected PostgreSQL product. */
    public static bool $bUsePostgreSql = false;
    public static bool $bUseMongoDb = false;
    public static bool $bUseValkey = false;

    /** Enable bucket inventory when Object Storage is selected. */
    public static bool $bUseBuckets = false;

    /** Enable Certificate Manager sources when its API is selected. */
    public static bool $bUseCertificates = false;

    /** Whether any Certificate Manager source has been registered. */
    public bool $bHasCertificateSources = false;

    /** Enable NFS phases for a selected NFS product and the installed storage representation. */
    public static bool $bUseNfs = false;
    public static bool $bUseNfsBridge = false;

    /** Whether the launch sequence imports PCCs and their LAN memberships. */
    public bool $bHasCrossConnects = false;

    /** Actual registered families after applying the launch sequence. */
    public bool $bHasMariaDbSources = false;
    public bool $bHasPostgreSqlSources = false;
    public bool $bHasMongoDbSources = false;
    public bool $bHasValkeySources = false;

    /** Whether the active plan includes any managed database source. */
    public bool $bHasDatabaseSources = false;

    /** Whether the active plan includes any VPN source. */
    public bool $bHasVpnSources = false;

    /**
     * Register each enabled collector at its requested position after its dependencies.
     *
     * @return bool True once the selected collectors and their dependencies have been registered.
     * @throws \RuntimeException An enabled collector has an invalid configuration, a duplicate entry or an unsatisfied
     *     dependency.
     */
    public function AddCollectorsToOrchestrator(): bool
    {
        $classes = [
            'BRIonosObjectStorageBucketCollector' => \BRIonosObjectStorageBucketCollector::class,
            'BRIonosCertificateProviderCollector' => \BRIonosCertificateProviderCollector::class,
            'BRIonosCertificateAutomationCollector' => \BRIonosCertificateAutomationCollector::class,
            'BRIonosCertificateCollector' => \BRIonosCertificateCollector::class,
            'BRIonosNfsClusterCollector' => \BRIonosNfsClusterCollector::class,
            'BRIonosNfsShareCollector' => \BRIonosNfsShareCollector::class,
            'BRIonosDatabaseSoftwareCollector' => \BRIonosDatabaseSoftwareCollector::class,
            'BRIonosPostgreSqlServiceCollector' => \BRIonosPostgreSqlServiceCollector::class,
            'BRIonosPostgreSqlServerCollector' => \BRIonosPostgreSqlServerCollector::class,
            'BRIonosPostgreSqlSchemaCollector' => \BRIonosPostgreSqlSchemaCollector::class,
            'BRIonosMongoDbServiceCollector' => \BRIonosMongoDbServiceCollector::class,
            'BRIonosMongoDbServerCollector' => \BRIonosMongoDbServerCollector::class,
            'BRIonosMongoDbSchemaCollector' => \BRIonosMongoDbSchemaCollector::class,
            'BRIonosValkeyServiceCollector' => \BRIonosValkeyServiceCollector::class,
            'BRIonosValkeyServerCollector' => \BRIonosValkeyServerCollector::class,
            'BRIonosMariaDbServiceCollector' => \BRIonosMariaDbServiceCollector::class,
            'BRIonosMariaDbServerCollector' => \BRIonosMariaDbServerCollector::class,
            'BRIonosMariaDbSchemaCollector' => \BRIonosMariaDbSchemaCollector::class,
            'BRIonosVdcCollector' => __NAMESPACE__.'\\VdcCollector',
            'BRIonosReservedIpv4StatusCollector' => \BRIonosReservedIpv4StatusCollector::class,
            'BRIonosBackupUnitCollector' => \BRIonosBackupUnitCollector::class,
            'BRIonosPrivateCrossConnectCollector' => \BRIonosPrivateCrossConnectCollector::class,
            'BRIonosLanCollector' => __NAMESPACE__.'\\LanCollector',
            'BRIonosLanIpv4SubnetCollector' => \BRIonosLanIpv4SubnetCollector::class,
            'BRIonosLanIpv4SubnetLinkCollector' => \BRIonosLanIpv4SubnetLinkCollector::class,
            'BRIonosLanIpv6SubnetLinkCollector' => \BRIonosLanIpv6SubnetLinkCollector::class,
            'BRIonosVdcIpv6BlockCollector' => \BRIonosVdcIpv6BlockCollector::class,
            'BRIonosVdcIpv6AllocationCollector' => \BRIonosVdcIpv6AllocationCollector::class,
            'BRIonosNatIpv4Collector' => \BRIonosNatIpv4Collector::class,
            'BRIonosNatIpv6Collector' => \BRIonosNatIpv6Collector::class,
            'BRIonosNatGatewayCollector' => \BRIonosNatGatewayCollector::class,
            'BRIonosNatGatewayLanCollector' => \BRIonosNatGatewayLanCollector::class,
            'BRIonosNatGatewayPublicAddressCollector' => \BRIonosNatGatewayPublicAddressCollector::class,
            'BRIonosNatGatewayLanAddressCollector' => \BRIonosNatGatewayLanAddressCollector::class,
            'BRIonosNatGatewayRuleCollector' => \BRIonosNatGatewayRuleCollector::class,
            'BRIonosNlbForwardingRuleCollector' => \BRIonosNlbForwardingRuleCollector::class,
            'BRIonosNlbRuleTargetCollector' => \BRIonosNlbRuleTargetCollector::class,
            'BRIonosSecurityGroupCollector' => \BRIonosSecurityGroupCollector::class,
            'BRIonosSecurityGroupRuleCollector' => \BRIonosSecurityGroupRuleCollector::class,
            'BRIonosNicFirewallRuleCollector' => \BRIonosNicFirewallRuleCollector::class,
            'BRIonosSecurityGroupVmCollector' => \BRIonosSecurityGroupVmCollector::class,
            'BRIonosSecurityGroupNicCollector' => \BRIonosSecurityGroupNicCollector::class,
            'BRIonosClassicLoadBalancerCollector' => \BRIonosClassicLoadBalancerCollector::class,
            'BRIonosClassicLoadBalancerNicCollector' => \BRIonosClassicLoadBalancerNicCollector::class,
            'BRIonosAlbCollector' => \BRIonosAlbCollector::class,
            'BRIonosAlbListenerAddressCollector' => \BRIonosAlbListenerAddressCollector::class,
            'BRIonosAlbBackendAddressCollector' => \BRIonosAlbBackendAddressCollector::class,
            'BRIonosAlbTargetGroupCollector' => \BRIonosAlbTargetGroupCollector::class,
            'BRIonosAlbForwardingRuleCollector' => \BRIonosAlbForwardingRuleCollector::class,
            'BRIonosAlbHttpRuleCollector' => \BRIonosAlbHttpRuleCollector::class,
            'BRIonosAlbTargetGroupMemberCollector' => \BRIonosAlbTargetGroupMemberCollector::class,
            'BRIonosNlbCollector' => \BRIonosNlbCollector::class,
            'BRIonosNlbListenerAddressCollector' => \BRIonosNlbListenerAddressCollector::class,
            'BRIonosNlbBackendAddressCollector' => \BRIonosNlbBackendAddressCollector::class,
            'BRIonosVpnIpsecGatewayCollector' => \BRIonosVpnIpsecGatewayCollector::class,
            'BRIonosVpnWireGuardGatewayCollector' => \BRIonosVpnWireGuardGatewayCollector::class,
            'BRIonosVpnLanCollector' => \BRIonosVpnLanCollector::class,
            'BRIonosVpnLanAddressCollector' => \BRIonosVpnLanAddressCollector::class,
            'BRIonosVpnInterfaceAddressCollector' => \BRIonosVpnInterfaceAddressCollector::class,
            'BRIonosVpnWireGuardPeerCollector' => \BRIonosVpnWireGuardPeerCollector::class,
            'BRIonosVpnIpsecTunnelCollector' => \BRIonosVpnIpsecTunnelCollector::class,
            'BRIonosOSFamilyCollector' => \BRIonosOSFamilyCollector::class,
            'BRIonosOSVersionCollector' => \BRIonosOSVersionCollector::class,
            'BRIonosVmCollector' => __NAMESPACE__.'\\VmCollector',
            'BRIonosGpuCollector' => \BRIonosGpuCollector::class,
            'BRIonosBlockVolumeCollector' => \BRIonosBlockVolumeCollector::class,
            'BRIonosVolumeAttachmentCollector' => \BRIonosVolumeAttachmentCollector::class,
            'BRIonosNicCollector' => \BRIonosNicCollector::class,
            'BRIonosNicIpv4LinkCollector' => \BRIonosNicIpv4LinkCollector::class,
            'BRIonosNicIpv6LinkCollector' => \BRIonosNicIpv6LinkCollector::class,
        ];
        $dependencies = [
            'BRIonosObjectStorageBucketCollector' => [],
            'BRIonosCertificateProviderCollector' => [],
            'BRIonosCertificateAutomationCollector' => ['BRIonosCertificateProviderCollector'],
            'BRIonosCertificateCollector' => ['BRIonosCertificateAutomationCollector'],
            'BRIonosNfsClusterCollector' => ['BRIonosVdcCollector', 'BRIonosLanCollector'],
            'BRIonosNfsShareCollector' => ['BRIonosNfsClusterCollector'],
            'BRIonosDatabaseSoftwareCollector' => [],
            'BRIonosPostgreSqlServiceCollector' => [],
            'BRIonosPostgreSqlServerCollector' => ['BRIonosPostgreSqlServiceCollector'],
            'BRIonosPostgreSqlSchemaCollector' => ['BRIonosPostgreSqlServerCollector'],
            'BRIonosMongoDbServiceCollector' => [],
            'BRIonosMongoDbServerCollector' => ['BRIonosMongoDbServiceCollector'],
            'BRIonosMongoDbSchemaCollector' => ['BRIonosMongoDbServerCollector'],
            'BRIonosValkeyServiceCollector' => [],
            'BRIonosValkeyServerCollector' => ['BRIonosValkeyServiceCollector'],
            'BRIonosMariaDbServiceCollector' => [],
            'BRIonosMariaDbServerCollector' => ['BRIonosMariaDbServiceCollector'],
            'BRIonosMariaDbSchemaCollector' => ['BRIonosMariaDbServerCollector'],
            'BRIonosVdcCollector' => [],
            'BRIonosReservedIpv4StatusCollector' => ['BRIonosNatIpv4Collector'],
            'BRIonosBackupUnitCollector' => [],
            'BRIonosPrivateCrossConnectCollector' => [],
            'BRIonosLanCollector' => ['BRIonosVdcCollector'],
            'BRIonosLanIpv4SubnetCollector' => ['BRIonosLanCollector'],
            'BRIonosLanIpv4SubnetLinkCollector' => ['BRIonosLanIpv4SubnetCollector'],
            'BRIonosLanIpv6SubnetLinkCollector' => ['BRIonosLanCollector'],
            'BRIonosVdcIpv6BlockCollector' => [],
            'BRIonosVdcIpv6AllocationCollector' => ['BRIonosVdcCollector', 'BRIonosVdcIpv6BlockCollector'],
            'BRIonosNatIpv4Collector' => ['BRIonosVdcCollector'],
            'BRIonosNatIpv6Collector' => ['BRIonosVdcCollector'],
            'BRIonosNatGatewayCollector' => ['BRIonosVdcCollector'],
            'BRIonosNatGatewayLanCollector' => ['BRIonosNatGatewayCollector', 'BRIonosLanCollector'],
            'BRIonosNatGatewayPublicAddressCollector' => ['BRIonosNatGatewayCollector'],
            'BRIonosNatGatewayRuleCollector' => ['BRIonosNatGatewayPublicAddressCollector'],
            'BRIonosNatGatewayLanAddressCollector' => ['BRIonosNatGatewayLanCollector'],
            'BRIonosNlbForwardingRuleCollector' => ['BRIonosNlbListenerAddressCollector'],
            'BRIonosNlbRuleTargetCollector' => ['BRIonosNlbForwardingRuleCollector'],
            'BRIonosSecurityGroupCollector' => ['BRIonosVdcCollector'],
            'BRIonosSecurityGroupRuleCollector' => ['BRIonosSecurityGroupCollector'],
            'BRIonosNicFirewallRuleCollector' => ['BRIonosNicCollector'],
            'BRIonosSecurityGroupVmCollector' => ['BRIonosSecurityGroupCollector', 'BRIonosVmCollector'],
            'BRIonosSecurityGroupNicCollector' => ['BRIonosSecurityGroupCollector', 'BRIonosNicCollector'],
            'BRIonosClassicLoadBalancerCollector' => ['BRIonosVdcCollector'],
            'BRIonosClassicLoadBalancerNicCollector' => ['BRIonosClassicLoadBalancerCollector', 'BRIonosNicCollector'],
            'BRIonosAlbCollector' => ['BRIonosLanCollector'],
            'BRIonosAlbListenerAddressCollector' => ['BRIonosAlbCollector'],
            'BRIonosAlbBackendAddressCollector' => ['BRIonosAlbCollector'],
            'BRIonosAlbTargetGroupCollector' => [],
            'BRIonosAlbForwardingRuleCollector' => ['BRIonosAlbListenerAddressCollector'],
            'BRIonosAlbHttpRuleCollector' => ['BRIonosAlbForwardingRuleCollector', 'BRIonosAlbTargetGroupCollector'],
            'BRIonosAlbTargetGroupMemberCollector' => ['BRIonosAlbTargetGroupCollector'],
            'BRIonosNlbCollector' => ['BRIonosLanCollector'],
            'BRIonosNlbListenerAddressCollector' => ['BRIonosNlbCollector'],
            'BRIonosNlbBackendAddressCollector' => ['BRIonosNlbCollector'],
            'BRIonosVpnIpsecGatewayCollector' => ['BRIonosLanCollector'],
            'BRIonosVpnWireGuardGatewayCollector' => ['BRIonosLanCollector'],
            'BRIonosVpnLanAddressCollector' => ['BRIonosVpnLanCollector'],
            'BRIonosVpnInterfaceAddressCollector' => ['BRIonosVpnWireGuardGatewayCollector'],
            'BRIonosVpnWireGuardPeerCollector' => ['BRIonosVpnWireGuardGatewayCollector'],
            'BRIonosVpnIpsecTunnelCollector' => ['BRIonosVpnIpsecGatewayCollector'],
            'BRIonosOSFamilyCollector' => [],
            'BRIonosOSVersionCollector' => ['BRIonosOSFamilyCollector'],
            'BRIonosVmCollector' => ['BRIonosVdcCollector'],
            'BRIonosGpuCollector' => ['BRIonosVmCollector'],
            'BRIonosBlockVolumeCollector' => ['BRIonosVdcCollector'],
            'BRIonosVolumeAttachmentCollector' => ['BRIonosBlockVolumeCollector', 'BRIonosVmCollector'],
            'BRIonosNicCollector' => ['BRIonosVmCollector', 'BRIonosLanCollector'],
            'BRIonosNicIpv4LinkCollector' => ['BRIonosNicCollector', 'BRIonosNatIpv4Collector'],
            'BRIonosNicIpv6LinkCollector' => ['BRIonosNicCollector', 'BRIonosNatIpv6Collector'],
        ];
        $sequence = $this->GetSortedLaunchSequence();
        $enabled = array_column($sequence, 'enable', 'name');
        $this->bHasCrossConnects = ($enabled['BRIonosPrivateCrossConnectCollector'] ?? 'no') === 'yes';
        if ($this->bHasCrossConnects) {
            $dependencies['BRIonosLanCollector'][] = 'BRIonosPrivateCrossConnectCollector';
        }
        foreach (['BRIonosOSFamilyCollector', 'BRIonosOSVersionCollector'] as $catalog) {
            if (($enabled[$catalog] ?? 'no') === 'yes') {
                $dependencies['BRIonosVmCollector'][] = $catalog;
            }
        }
        if (($enabled['BRIonosDatabaseSoftwareCollector'] ?? 'no') === 'yes') {
            $dependencies['BRIonosMariaDbServerCollector'][] = 'BRIonosDatabaseSoftwareCollector';
            $dependencies['BRIonosPostgreSqlServerCollector'][] = 'BRIonosDatabaseSoftwareCollector';
            $dependencies['BRIonosMongoDbServerCollector'][] = 'BRIonosDatabaseSoftwareCollector';
            $dependencies['BRIonosValkeyServerCollector'][] = 'BRIonosDatabaseSoftwareCollector';
        }
        $servicePrerequisites = ['BRIonosLanCollector'];
        if (self::$bUseIpam) {
            $servicePrerequisites[] = 'BRIonosNatIpv4Collector';
            if (self::$bUseIpv6) {
                $servicePrerequisites[] = 'BRIonosNatIpv6Collector';
            }
        }
        foreach ($servicePrerequisites as $source) {
            if (($enabled[$source] ?? 'no') === 'yes') {
                if (self::$bUseNfsBridge && $source !== 'BRIonosLanCollector') {
                    $dependencies['BRIonosNfsClusterCollector'][] = $source;
                }
                $dependencies['BRIonosMariaDbServiceCollector'][] = $source;
                $dependencies['BRIonosPostgreSqlServiceCollector'][] = $source;
                $dependencies['BRIonosMongoDbServiceCollector'][] = $source;
                $dependencies['BRIonosValkeyServiceCollector'][] = $source;
            }
        }
        $vpnRoots = array_filter(
            VpnSources::GATEWAY_COLLECTORS,
            /**
             * Select the enabled VPN gateway collectors for LAN source dependencies.
             *
             * @param string $name Configured name of a VPN gateway collector.
             * @return bool True for an explicitly enabled gateway collector.
             */
            static fn ($name) => ($enabled[$name] ?? 'no') === 'yes'
        );
        $dependencies['BRIonosVpnLanCollector'] = $vpnRoots ?: VpnSources::GATEWAY_COLLECTORS;
        if (self::$bUseIpam) {
            if (($enabled['BRIonosNicCollector'] ?? 'no') === 'yes') {
                $dependencies['BRIonosNatIpv4Collector'][] = 'BRIonosNicCollector';
                $dependencies['BRIonosNatIpv6Collector'][] = 'BRIonosNicCollector';
            }
            $dependencies['BRIonosClassicLoadBalancerCollector'][] = 'BRIonosNatIpv4Collector';
            $addressCollectors = ['BRIonosNatGatewayPublicAddressCollector', 'BRIonosNatGatewayLanAddressCollector',
                'BRIonosNlbListenerAddressCollector', 'BRIonosNlbBackendAddressCollector'];
            if (self::$bUseVpn && $vpnRoots !== []) {
                // VPN host validation resolves the gateway's Cloud LANs before staging its IPs.
                $dependencies['BRIonosNatIpv4Collector'][] = 'BRIonosLanCollector';
                $dependencies['BRIonosNatIpv6Collector'][] = 'BRIonosLanCollector';
                foreach ($vpnRoots as $root) {
                    $dependencies[$root][] = 'BRIonosNatIpv4Collector';
                }
                $addressCollectors[] = 'BRIonosVpnLanAddressCollector';
                $addressCollectors[] = 'BRIonosVpnInterfaceAddressCollector';
            }
            $assignments = [...$addressCollectors, 'BRIonosNicIpv4LinkCollector', ...(self::$bUseVpn ? $vpnRoots : [])];
            foreach ($assignments as $source) {
                if (($enabled[$source] ?? 'no') === 'yes') {
                    $dependencies['BRIonosReservedIpv4StatusCollector'][] = $source;
                }
            }
            $dependencies['BRIonosAlbTargetGroupMemberCollector'][] = 'BRIonosAlbHttpRuleCollector';
            array_push(
                $addressCollectors,
                'BRIonosAlbListenerAddressCollector',
                'BRIonosAlbBackendAddressCollector',
                'BRIonosAlbTargetGroupMemberCollector'
            );
            $addressCollectors[] = 'BRIonosNlbRuleTargetCollector';
            foreach ($addressCollectors as $name) {
                $dependencies[$name][] = 'BRIonosNatIpv4Collector';
                if (self::$bUseIpv6) {
                    $dependencies[$name][] = 'BRIonosNatIpv6Collector';
                }
            }
        }
        $registered = [];
        foreach ($sequence as $entry) {
            $name = $entry['name'] ?? '';
            if (
                !isset($classes[$name]) || !in_array($entry['enable'] ?? '', ['yes', 'no'], true)
                || !ctype_digit((string) $entry['rank'])
            ) {
                throw new RuntimeException('Invalid entry in collectors_launch_sequence.');
            }
            $certificate = str_starts_with($name, 'BRIonosCertificate');
            $vpn = str_starts_with($name, 'BRIonosVpn');
            $software = $name === 'BRIonosDatabaseSoftwareCollector';
            $mariaDb = str_starts_with($name, 'BRIonosMariaDb') || ($software && self::$bUseMariaDb);
            $postgreSql = str_starts_with($name, 'BRIonosPostgreSql') || ($software && self::$bUsePostgreSql);
            $mongoDb = str_starts_with($name, 'BRIonosMongoDb') || ($software && self::$bUseMongoDb);
            $valkey = str_starts_with($name, 'BRIonosValkey') || ($software && self::$bUseValkey);
            if (
                $entry['enable'] === 'no'
                || ($software && !$mariaDb && !$postgreSql && !$mongoDb && !$valkey)
                || ($vpn && !self::$bUseVpn)
                || ($mariaDb && !self::$bUseMariaDb)
                || ($certificate && !self::$bUseCertificates)
                || ($name === 'BRIonosObjectStorageBucketCollector' && !self::$bUseBuckets)
                || (str_starts_with($name, 'BRIonosNfs') && !self::$bUseNfs)
                || ($postgreSql && !self::$bUsePostgreSql)
                || ($mongoDb && !self::$bUseMongoDb)
                || ($valkey && !self::$bUseValkey)
                || (in_array(
                    $name,
                    [
                        'BRIonosLanIpv4SubnetCollector',
                        'BRIonosLanIpv4SubnetLinkCollector',
                        'BRIonosLanIpv6SubnetLinkCollector'
                    ],
                    true
                )
                    && (!self::$bUseIpam || ($enabled['BRIonosLanCollector'] ?? 'no') !== 'yes'))
                || ($name === 'BRIonosLanIpv4SubnetLinkCollector'
                    && ($enabled['BRIonosLanIpv4SubnetCollector'] ?? 'no') !== 'yes')
                || ($name === 'BRIonosLanIpv6SubnetLinkCollector' && !self::$bUseIpv6)
                || (in_array(
                    $name,
                    ['BRIonosNatIpv4Collector', 'BRIonosNicIpv4LinkCollector', 'BRIonosReservedIpv4StatusCollector'],
                    true
                ) && !self::$bUseIpam)
                || (in_array(
                    $name,
                    [
                        'BRIonosNatIpv6Collector',
                        'BRIonosVdcIpv6BlockCollector',
                        'BRIonosVdcIpv6AllocationCollector',
                        'BRIonosNicIpv6LinkCollector'
                    ],
                    true
                )
                    && !(self::$bUseIpam && self::$bUseIpv6))
            ) {
                continue;
            }
            // Volume updates are independent, but reported unit UUIDs require the unit source to run first.
            if ($name === 'BRIonosBackupUnitCollector' && isset($registered['BRIonosBlockVolumeCollector'])) {
                throw new RuntimeException("Schedule $name before the block volume collector.");
            }
            // Hosts can still synchronize if subnet placement fails, but subnet placement must run first.
            if ($name === 'BRIonosLanIpv4SubnetCollector' && isset($registered['BRIonosNatIpv4Collector'])) {
                throw new RuntimeException("Schedule $name before the IPv4 host collector.");
            }
            if (
                $name === 'BRIonosLanIpv6SubnetLinkCollector'
                && ($enabled['BRIonosVdcIpv6AllocationCollector'] ?? 'no') === 'yes'
                && !isset($registered['BRIonosVdcIpv6AllocationCollector'])
            ) {
                throw new RuntimeException("Schedule $name after VDC IPv6 allocation.");
            }
            if (isset($registered[$name]) || array_diff($dependencies[$name], array_keys($registered))) {
                throw new RuntimeException(
                    "Check the order and enabled prerequisites for $name in collectors_launch_sequence."
                );
            }
            if ($certificate) {
                $this->bHasCertificateSources = true;
            }
            if ($vpn) {
                $this->bHasVpnSources = true;
            }
            if ($mariaDb || $postgreSql || $mongoDb || $valkey) {
                $this->bHasMariaDbSources = $this->bHasMariaDbSources || $mariaDb;
                $this->bHasPostgreSqlSources = $this->bHasPostgreSqlSources || $postgreSql;
                $this->bHasMongoDbSources = $this->bHasMongoDbSources || $mongoDb;
                $this->bHasValkeySources = $this->bHasValkeySources || $valkey;
                $this->bHasDatabaseSources = true;
            }
            $registered[$name] = array_values($dependencies[$name]);
            Orchestrator::AddCollector(count($registered), $classes[$name]);
        }
        SourceFailures::Configure($registered);
        return true;
    }
}
