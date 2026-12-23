<?php

/**
 * Verify native network inventory reconciliation and retention in each supported address model.
 *
 * @copyright   Copyright (C) 2026 Björn Rudner
 * @license     https://www.gnu.org/licenses/gpl-3.0.en.html
 */

declare(strict_types=1);

namespace BR\IonosCloud\Collector\Tests\Unit\Network;

use BR\IonosCloud\Collector\Tests\Support\CollectorFiles;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__.'/../../support/CollectorFiles.php';

/**
 * Verify native network inventory reconciliation and retention in each supported address model.
 *
 * @since 0.3.0
 */
final class NetworkSourceDefinitionTest extends TestCase
{
    /**
     * The interface and its IP link use distinct native reconciliation keys.
     *
     * @throws \PHPUnit\Framework\Exception If a test assertion cannot be evaluated.
     * @throws \JsonException If JSON processing fails.
     * @throws \RuntimeException If the fixture is invalid.
     */
    public function testNicSourcesUseNativeIdentityAndWithdrawal(): void
    {
        $definitions = [
            'NicCollector' => ['LogicalInterface', ['virtualmachine_id', 'provider_resource_id']],
            'NicAddressLinkCollector' => ['lnkIPInterfaceToIPAddress', ['ipinterface_id', 'ipaddress_id']],
        ];
        foreach ($definitions as $file => [$class, $keys]) {
            $definition = CollectorFiles::Source($file);
            self::assertSame($class, $definition['scope_class']);
            self::assertSame('use_attributes', $definition['reconciliation_policy']);
            self::assertSame('delete', $definition['delete_policy']);
            self::assertSame('error', $definition['action_on_multiple']);
            $fields = array_column($definition['attribute_list'], null, 'attcode');
            self::assertSame(
                $keys,
                array_keys(array_filter($fields, static fn (array $attr): bool => $attr['reconcile'] === '1'))
            );
            if ($class === 'LogicalInterface') {
                self::assertSame('master_locked', $fields['provider_resource_id']['update_policy']);
                self::assertArrayNotHasKey('org_id', $fields);
                self::assertSame('1', $fields['ipaddress']['update']);
                self::assertSame('master_unlocked', $fields['ipaddress']['update_policy']);
                self::assertSame('0', $fields['ip_list']['update']);
                self::assertSame('SynchroAttLinkSet', $fields['ip_list']['finalclass']);
            } else {
                self::assertSame(['ipinterface_id', 'ipaddress_id'], array_keys($fields));
                self::assertSame(['macaddress', 'friendlyname'], array_column($fields, 'reconciliation_attcode'));
                self::assertSame(['SynchroAttExtKey', 'SynchroAttExtKey'], array_column($fields, 'finalclass'));
            }
        }
    }

    /**
     * A membership stores both reported endpoints. A rule source manages only the owner it observed.
     *
     * @throws \PHPUnit\Framework\ExpectationFailedException If the result differs from the expected value.
     * @throws \JsonException If JSON processing fails.
     * @throws \RuntimeException If the fixture is invalid.
     */
    public function testFirewallSourcesReconcileOnlyExplicitOwnersAndMemberships(): void
    {
        $sources = [
            'SecurityGroupRule' => ['CloudFirewallRule', 'security_group_id', 'provider_resource_id'],
            'NicFirewallRule' => ['CloudFirewallRule', 'logicalinterface_id', 'provider_resource_id'],
            'SecurityGroupVm' => ['lnkCloudSecurityGroupToVirtualMachine', 'security_group_id', 'virtualmachine_id'],
            'SecurityGroupNic' => [
                'lnkCloudSecurityGroupToLogicalInterface',
                'security_group_id',
                'logicalinterface_id'
            ],
        ];
        foreach ($sources as $source => [$class, $owner, $member]) {
            $definition = CollectorFiles::Source($source.'Collector');
            self::assertSame($class, $definition['scope_class']);
            self::assertSame('delete', $definition['delete_policy']);
            $fields = array_column($definition['attribute_list'], null, 'attcode');
            self::assertSame(
                [$owner, $member],
                array_keys(array_filter($fields, static fn (array $attr): bool => $attr['reconcile'] === '1'))
            );
            $references = array_filter(
                $fields,
                static fn (array $attr): bool => $attr['finalclass'] === 'SynchroAttExtKey'
            );
            self::assertSame(
                $member === 'provider_resource_id' ? [$owner] : [$owner, $member],
                array_keys($references)
            );
            foreach ($references as $reference) {
                self::assertSame('provider_resource_id', $reference['reconciliation_attcode']);
                self::assertSame('master_locked', $reference['update_policy']);
            }
        }
    }

    /** @return array<string,array{string,string,list<string>}> File, target and natural key per source. */
    public static function Definitions(): array
    {
        $definitions = [
            'classic balancer membership' => [
                'ClassicLoadBalancerNicCollector',
                'lnkCloudClassicLoadBalancerToLogicalInterface',
                ['load_balancer_id', 'logicalinterface_id']
            ],
            'PCC' => ['PrivateCrossConnectCollector', 'CloudPrivateCrossConnect', ['provider_resource_id']],
            'LAN' => ['LanCollector', 'CloudLan', ['cloud_id', 'provider_resource_id']],
            'LAN IPv4 subnet' => ['LanIpv4SubnetCollector', 'IPv4Subnet', ['block_id', 'ip', 'mask']],
            'LAN subnet link' => ['LanSubnetLinkCollector', 'lnkCloudLanToIPSubnet', ['cloudlan_id', 'ipsubnet_id']],
            'NAT rule' => [
                'NatGatewayRuleCollector',
                'CloudNatGatewayRule',
                ['nat_gateway_id', 'provider_resource_id']
            ],
            'gateway' => ['NatGatewayCollector', 'CloudNatGateway', ['cloud_id', 'org_id', 'provider_resource_id']],
            'NLB rule' => [
                'NlbForwardingRuleCollector',
                'CloudNetworkLoadBalancerForwardingRule',
                ['load_balancer_id', 'provider_resource_id']
            ],
            'load balancer' => [
                'NlbCollector',
                'CloudNetworkLoadBalancer',
                ['cloud_id', 'org_id', 'provider_resource_id']
            ],
            'VPN LAN' => ['VpnLanCollector', 'CloudVpnGatewayLan', ['vpn_gateway_id', 'cloud_lan_id']],
            'attachment' => ['NatGatewayLanCollector', 'CloudNatGatewayLan', ['nat_gateway_id', 'cloud_lan_id']],
        ];
        foreach ([4, 6] as $family) {
            $definitions["IPv$family host"] = [
                "NatIpv{$family}Collector",
                "IPv{$family}Address",
                $family === 4 ? ['org_id', 'ip'] : ['org_id', 'subnet_id', 'ip']
            ];
        }
        foreach (['' => 'address', 'TeemIp' => 'ipaddress_id'] as $variant => $field) {
            $definitions["classic balancer $field"] = ['ClassicLoadBalancerCollector'.$variant,
                'CloudClassicLoadBalancer', ['cloud_id', 'provider_resource_id']];
            $definitions["IPsec gateway $field"] = ['VpnIpsecGatewayCollector'.$variant,
                'CloudIpsecGateway', ['cloud_id', 'provider_resource_id']];
            $definitions["WireGuard gateway $field"] = ['VpnWireGuardGatewayCollector'.$variant,
                'CloudWireGuardGateway', ['cloud_id', 'provider_resource_id']];
            $definitions["VPN LAN $field"] = ['VpnLanAddressCollector'.$variant,
                'CloudVpnGatewayLanAddress', ['attachment_id', $field]];
            $definitions["VPN interface $field"] = ['VpnInterfaceAddressCollector'.$variant,
                'CloudVpnGatewayInterfaceAddress', ['vpn_gateway_id', $field]];
            $definitions["private $field"] = ['NatGatewayLanAddressCollector'.$variant,
                'CloudNatGatewayLanAddress', ['attachment_id', $field]];
            $definitions["NLB target $field"] = ['NlbRuleTargetCollector'.$variant,
                'CloudNetworkLoadBalancerRuleTarget', ['rule_id', $field, 'port']];
            $definitions["NLB listener $field"] = ['NlbListenerAddressCollector'.$variant,
                'CloudNetworkLoadBalancerListenerAddress', ['load_balancer_id', $field]];
            $definitions["NLB backend $field"] = ['NlbBackendAddressCollector'.$variant,
                'CloudNetworkLoadBalancerBackendAddress', ['load_balancer_id', $field]];
            $definitions["public $field"] = ['NatGatewayPublicAddressCollector'.$variant,
                'CloudNatGatewayPublicAddress', ['nat_gateway_id', $field]];
        }
        return $definitions;
    }

    /**
     * The source accounts for identity, keeps absent CIs and exposes a single address representation.
     *
     * @param list<string> $aKeys
     * @throws \PHPUnit\Framework\Exception If a test assertion cannot be evaluated.
     * @throws \JsonException If JSON processing fails.
     * @throws \RuntimeException If the fixture is invalid.
     */
    #[DataProvider('definitions')]
    public function testSourcePolicy(string $sFile, string $sTarget, array $aKeys): void
    {
        $definition = CollectorFiles::Source($sFile);
        self::assertSame($sTarget, $definition['scope_class']);
        self::assertSame('use_attributes', $definition['reconciliation_policy']);
        self::assertSame('create', $definition['action_on_zero']);
        self::assertSame('update', $definition['action_on_one']);
        self::assertSame('error', $definition['action_on_multiple']);
        $retire = in_array($sTarget, ['CloudLan', 'CloudPrivateCrossConnect', 'CloudClassicLoadBalancer'], true);
        $withdraw = in_array(
            $sTarget,
            ['CloudNetworkLoadBalancerForwardingRule', 'CloudNetworkLoadBalancerRuleTarget', 'lnkCloudLanToIPSubnet',
                'lnkCloudClassicLoadBalancerToLogicalInterface'],
            true
        );
        self::assertSame($retire ? 'update' : ($withdraw ? 'delete' : 'ignore'), $definition['delete_policy']);
        self::assertSame($retire ? 'status:obsolete' : '', $definition['delete_policy_update']);
        $fields = array_column($definition['attribute_list'], null, 'attcode');
        $reconcile = array_filter($fields, static fn (array $field): bool => $field['reconcile'] === '1');
        self::assertEqualsCanonicalizing($aKeys, array_keys($reconcile));
        $locked = match ($sTarget) {
            'CloudClassicLoadBalancer' => ['cloud_id', 'provider_resource_id', 'org_id', 'name', 'status', 'dhcp',
                str_ends_with($sFile, 'TeemIp') ? 'ip_address_id' : 'ip_address'],
            'lnkCloudClassicLoadBalancerToLogicalInterface' => ['load_balancer_id', 'logicalinterface_id'],
            'lnkCloudLanToIPSubnet' => ['cloudlan_id', 'ipsubnet_id'],
            'IPv4Subnet' => ['org_id', 'block_id', 'ip', 'mask'],
            'IPv4Address' => ['org_id', 'ip', 'ipconfig_id'],
            'CloudLan' => [
                'cloud_id',
                'provider_resource_id',
                'org_id',
                'public',
                'name',
                'status',
                'cross_connect_id'
            ],
            'CloudPrivateCrossConnect' => ['provider_resource_id', 'org_id', 'name', 'status'],
            'CloudNatGatewayRule' => [
                'nat_gateway_id',
                'provider_resource_id',
                'name',
                'rule_type',
                'protocol',
                'source_cidr',
                'destination_cidr',
                'destination_port_start',
                'destination_port_end',
                'public_address_id'
            ],
            'CloudNatGateway' => ['cloud_id', 'provider_resource_id', 'org_id', 'name'],
            'CloudNetworkLoadBalancerForwardingRule' => ['load_balancer_id', 'provider_resource_id', 'name',
                'listener_address_id', 'listener_port', 'protocol', 'algorithm'],
            'CloudNetworkLoadBalancerRuleTarget' => [
                'rule_id',
                str_ends_with($sFile, 'TeemIp') ? 'ipaddress_id' : 'address',
                'port',
                'weight'
            ],
            'CloudNetworkLoadBalancer' => [
                'cloud_id',
                'provider_resource_id',
                'org_id',
                'name',
                'listener_lan_id',
                'backend_lan_id'
            ],
            'CloudIpsecGateway', 'CloudWireGuardGateway' => [
                'cloud_id',
                'provider_resource_id',
                'org_id',
                'name',
                'ionos_tier',
                str_ends_with($sFile, 'TeemIp') ? 'public_endpoint_id' : 'public_endpoint',
                $sTarget === 'CloudIpsecGateway' ? 'ike_version' : 'listen_port'
            ],
            default => array_intersect($aKeys, ['provider_resource_id']),
        };
        foreach ($locked as $code) {
            self::assertSame('1', $fields[$code]['update'], $code);
            self::assertSame('master_locked', $fields[$code]['update_policy'], $code);
        }
        foreach (array_diff($aKeys, $locked) as $code) {
            self::assertSame('write_if_empty', $fields[$code]['update_policy'], $code);
        }
        if ($sTarget === 'IPv4Subnet') {
            self::assertSame('1', $fields['name']['update']);
            self::assertSame('0', $fields['name']['reconcile']);
            self::assertSame('write_if_empty', $fields['name']['update_policy']);
        }
        if ($sTarget === 'lnkCloudClassicLoadBalancerToLogicalInterface') {
            foreach (['load_balancer_id', 'logicalinterface_id'] as $field) {
                self::assertSame('provider_resource_id', $fields[$field]['reconciliation_attcode']);
            }
        }
        if ($sTarget === 'CloudClassicLoadBalancer') {
            self::assertCount(1, array_intersect(['ip_address', 'ip_address_id'], array_keys($fields)));
        }
        if ($sTarget === 'CloudLan') {
            self::assertSame('provider_resource_id', $fields['cross_connect_id']['reconciliation_attcode']);
        }
        if ($sTarget === 'CloudPrivateCrossConnect') {
            self::assertSame('write_if_empty', $fields['description']['update_policy']);
        }
        if ($sTarget === 'IPv4Address') {
            self::assertSame('name', $fields['org_id']['reconciliation_attcode']);
            self::assertSame('org_name', $fields['ipconfig_id']['reconciliation_attcode']);
            self::assertSame('1', $fields['subnet_id']['update']);
            self::assertSame('0', $fields['subnet_id']['reconcile']);
            self::assertSame('write_if_empty', $fields['subnet_id']['update_policy']);
            self::assertArrayNotHasKey('short_name', $fields);
        }
        if (in_array($sTarget, ['IPv4Address', 'IPv6Address'], true)) {
            self::assertSame('write_if_empty', $fields['status']['update_policy']);
        }
        if (in_array($sTarget, ['CloudIpsecGateway', 'CloudWireGuardGateway'], true)) {
            self::assertEqualsCanonicalizing([...$locked, 'description'], array_keys($fields));
            self::assertCount(1, array_intersect(['public_endpoint', 'public_endpoint_id'], array_keys($fields)));
            self::assertSame('write_if_empty', $fields['description']['update_policy']);
        }
        if (str_starts_with($sTarget, 'Cloud') && str_ends_with($sTarget, 'Address')) {
            self::assertCount(1, array_intersect(['address', 'ipaddress_id'], array_keys($fields)));
        }
    }
}
