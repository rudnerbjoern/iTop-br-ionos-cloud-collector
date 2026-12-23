<?php

/**
 * Configure the balancer, address assignments, forwarding rules and targets as native sources.
 *
 * @copyright   Copyright (C) 2026 Björn Rudner
 * @license     https://www.gnu.org/licenses/gpl-3.0.en.html
 */

declare(strict_types=1);

namespace BR\IonosCloud\Collector {
    use BRIonosNlbBackendAddressCollector;
    use BRIonosNlbCollector;
    use BRIonosNlbListenerAddressCollector;
    use BRIonosNlbForwardingRuleCollector;
    use BRIonosNlbRuleTargetCollector;
    use RuntimeException;

    require_once __DIR__.'/NetworkInventoryCollector.php';
    require_once __DIR__.'/ManagedLoadBalancerInventory.php';

    /**
     * Source configuration for managed network load balancers.
     *
     * Responsibilities:
     *  - Prepare the balancer, listener and backend addresses, forwarding rules and targets as separate sources.
     *
     * Notes:
     *  - Target rows are derived from the forwarding rule inventory.
     *
     * @since 0.3.0
     */
    final class NlbSources
    {
        /**
         * Bind the network load balancer, listener, backend, forwarding rule and target sources.
         *
         * @param list<array<array-key, mixed>> $aBalancers Complete validated observations from NlbInventory.
         * @param string $sScope Organization and provider scope appended to native source names.
         * @param int $iOrg Native organization ID of the customer that owns the cloud resources.
         * @param int $iProvider Native organization ID of the IONOS provider.
         * @param bool $bIpam True when the target uses TeemIP address references, false for literal addresses.
         * @param list<array<array-key, mixed>> $aRules Validated forwarding rules with their observed target lists.
         * @param list<array<array-key, mixed>> $aTargets Validated memberships of the network load balancer forwarding
         * rules.
         * @return void
         * @throws \RuntimeException If a source name or inventory snapshot is invalid.
         */
        public static function SetContext(
            array $aBalancers,
            string $sScope,
            int $iOrg,
            int $iProvider,
            bool $bIpam,
            array $aRules = [],
            array $aTargets = []
        ): void {
            [$rows, $listeners, $backends] = ManagedLoadBalancerInventory::SourceRows($aBalancers, $bIpam);
            foreach ($aRules as &$rule) {
                unset($rule['targets']);
            }
            unset($rule);
            BRIonosNlbForwardingRuleCollector::Configure(
                $aRules,
                "IONOS NLB forwarding rules - $sScope",
                $iOrg,
                $iProvider,
                $bIpam
            );
            BRIonosNlbRuleTargetCollector::Configure(
                $aTargets,
                "IONOS NLB rule targets - $sScope",
                $iOrg,
                $iProvider,
                $bIpam
            );
            BRIonosNlbCollector::Configure($rows, "IONOS network load balancers - $sScope", $iOrg, $iProvider, $bIpam);
            BRIonosNlbListenerAddressCollector::Configure(
                $listeners,
                "IONOS NLB listener addresses - $sScope",
                $iOrg,
                $iProvider,
                $bIpam
            );
            BRIonosNlbBackendAddressCollector::Configure(
                $backends,
                "IONOS NLB backend addresses - $sScope",
                $iOrg,
                $iProvider,
                $bIpam
            );
        }
    }

    /**
     * Resolve the parent and the LAN or host references used by each load balancer source.
     *
     * Responsibilities:
     *  - Resolve VDC-local LAN roles and parent-scoped address assignments for NLB rows.
     *
     * Notes:
     *  - Listener addresses must resolve on the rule's owning balancer.
     *
     * @since 0.2.0
     */
    abstract class NlbCollector extends NetworkInventoryCollector
    {
        /**
         * Resolve the two LAN roles on the balancer and the scoped host on each address assignment.
         *
         * @param array<string,mixed> $aRow Source row, updated in place with reconciled references.
         * @param int $iCloud Native iTop ID of the owning Cloud.
         * @param list<string> $aPath Provider identifiers from the VDC through the row's parent.
         * @return void
         * @throws \RuntimeException If a parent, listener assignment, rule or host cannot be resolved.
         */
        protected function ResolveReferences(array &$aRow, int $iCloud, array $aPath): void
        {
            if (static::PARENT === 'cloud_id') {
                $aRow['cloud_id'] = $iCloud;
                $aRow['listener_lan_id'] = $this->Lan($iCloud, $aRow['listener_lan_id']);
                $aRow['backend_lan_id'] = $this->Lan($iCloud, $aRow['backend_lan_id']);
                return;
            }
            $balancer = $this->Resource('CloudNetworkLoadBalancer', $iCloud, $aPath[1]);
            if (static::class === BRIonosNlbForwardingRuleCollector::class) {
                $ip = $aRow['listener_address_id'];
                $address = IpFacts::Parse($ip);
                if ($address === null || $address['prefix'] !== null) {
                    throw new RuntimeException('Invalid NLB rule listener address.');
                }
                $family = $address['family'] === 4 ? 'IPv4Address' : 'IPv6Address';
                [$field, $literal] = TeemIpHostQueries::FieldAndValue($address);
                $oql = self::$bIpam
                    ? "SELECT CloudNetworkLoadBalancerListenerAddress AS a"
                        ." JOIN $family AS h ON a.ipaddress_id = h.id"
                        ." WHERE a.load_balancer_id = $balancer"
                        ." AND h.$field = '$literal'"
                    : "SELECT CloudNetworkLoadBalancerListenerAddress"
                        ." WHERE load_balancer_id = $balancer"
                        ." AND address = '$ip'";
                $aRow['load_balancer_id'] = $balancer;
                $aRow['listener_address_id'] = $this->aIds["listener/$balancer/$ip"] ??= NetworkLookup::Id($oql);
                return;
            }
            if (static::class === BRIonosNlbRuleTargetCollector::class) {
                $uuid = $aPath[2] ?? '';
                if (!self::IsVdcId($uuid)) {
                    throw new RuntimeException('Invalid NLB forwarding rule UUID for target.');
                }
                $aRow['rule_id'] = $this->aIds["rule/$balancer/$uuid"] ??= NetworkLookup::Id(
                    "SELECT CloudNetworkLoadBalancerForwardingRule"
                        ." WHERE load_balancer_id = $balancer"
                        ." AND provider_resource_id = '$uuid'"
                );
                $this->ResolveHost($aRow, $iCloud, true);
                return;
            }
            $private = static::class === BRIonosNlbBackendAddressCollector::class || ($aPath[2] ?? '') === 'private';
            $aRow['load_balancer_id'] = $balancer;
            $this->ResolveHost($aRow, $iCloud, $private);
        }
    }
}

namespace {
    use BR\IonosCloud\Collector\NlbCollector;

    /**
     * Native Cloud network load balancer source.
     *
     * Responsibilities:
     *  - Stage managed network load balancers under their owning Clouds.
     *
     * Notes:
     *  - A balancer is identified by its parent and provider resource ID.
     *
     * @since 0.3.0
     */
    final class BRIonosNlbCollector extends NlbCollector
    {
        protected const DEFINITION = 'NlbCollector';
        protected const PARENT = 'cloud_id';
        protected const IDENTITY = 'provider_resource_id';
    }

    /**
     * Native listener address assignment source.
     *
     * Responsibilities:
     *  - Stage the listener IP addresses for each network load balancer.
     *
     * Notes:
     *  - A forwarding rule can reference the resulting assignment on its balancer.
     *
     * @since 0.3.0
     */
    final class BRIonosNlbListenerAddressCollector extends NlbCollector
    {
        protected const DEFINITION = 'NlbListenerAddressCollector';
        protected const PARENT = 'load_balancer_id';
        protected const IDENTITY = 'address';
    }

    /**
     * Import a complete snapshot of configured forwarding rules, including a confirmed empty list.
     *
     * Responsibilities:
     *  - Stage the verified forwarding rule list under each network load balancer.
     *
     * Notes:
     *  - A complete empty list is authoritative for native expiry.
     *
     * @since 0.3.0
     */
    final class BRIonosNlbForwardingRuleCollector extends NlbCollector
    {
        protected const DEFINITION = 'NlbForwardingRuleCollector';
        protected const PARENT = 'load_balancer_id';
        protected const IDENTITY = 'provider_resource_id';
        protected const COMPLETE_FULL_LOAD = true;
    }

    /**
     * Native source for the service endpoints of NLB forwarding rules.
     *
     * Responsibilities:
     *  - Stage the observed endpoints for each network forwarding rule.
     *
     * Notes:
     *  - Port distinguishes services on one address. Weight and list order do not affect identity.
     *
     * @since 0.3.0
     */
    final class BRIonosNlbRuleTargetCollector extends NlbCollector
    {
        protected const DEFINITION = 'NlbRuleTargetCollector';
        protected const PARENT = 'rule_id';
        protected const IDENTITY = 'address';
        protected const COMPLETE_FULL_LOAD = true;

        /**
         * Port distinguishes services on one host. Weight and list order do not identify a target.
         *
         * @param array<string,mixed> $aRow Source column values indexed by attribute code.
         * @return string Rule, address and target port joined into a replica key.
         */
        protected function ReplicaKey(array $aRow): string
        {
            return parent::ReplicaKey($aRow).'/'.$aRow['port'];
        }
    }

    /**
     * Native backend address assignment source.
     *
     * Responsibilities:
     *  - Stage the outbound IP addresses on the backend side of each network load balancer.
     *
     * Notes:
     *  - The address is scoped to the balancer that reported it.
     *
     * @since 0.3.0
     */
    final class BRIonosNlbBackendAddressCollector extends NlbCollector
    {
        protected const DEFINITION = 'NlbBackendAddressCollector';
        protected const PARENT = 'load_balancer_id';
        protected const IDENTITY = 'address';
    }
}
