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

    require_once __DIR__ . '/NetworkInventoryCollector.php';
    require_once __DIR__ . '/ManagedLoadBalancerInventory.php';

    /**
     * Source configuration for managed network load balancers.
     *
     * Responsibilities:
     *  - Prepare the balancer, listener and backend addresses, forwarding rules and targets as separate sources.
     *
     * Notes:
     *  - Target rows are derived from the forwarding rule inventory.
     */
    final class NlbSources
    {
        /**
         * Bind the network load balancer, listener, backend, forwarding rule and target sources.
         *
         * @param list<array> $balancers Complete validated observations from NlbInventory.
         * @param string $scope Organization and provider scope appended to native source names.
         * @param int $org Native organization ID of the customer that owns the cloud resources.
         * @param int $provider Native organization ID of the IONOS provider.
         * @param bool $ipam True when the target uses TeemIP address references, false for literal addresses.
         * @param list<array> $rules Validated forwarding rules with their observed target lists.
         * @param list<array> $targets Validated memberships of the network load balancer forwarding rules.
         * @return void
         */
        public static function setContext(array $balancers, string $scope, int $org, int $provider, bool $ipam,
            array $rules = [], array $targets = []): void
        {
            [$rows, $listeners, $backends] = ManagedLoadBalancerInventory::sourceRows($balancers, $ipam);
            foreach ($rules as &$rule) {
                unset($rule['targets']);
            }
            unset($rule);
            BRIonosNlbForwardingRuleCollector::configure($rules, "IONOS NLB forwarding rules - $scope", $org, $provider, $ipam);
            BRIonosNlbRuleTargetCollector::configure($targets, "IONOS NLB rule targets - $scope", $org, $provider, $ipam);
            BRIonosNlbCollector::configure($rows, "IONOS network load balancers - $scope", $org, $provider, $ipam);
            BRIonosNlbListenerAddressCollector::configure($listeners, "IONOS NLB listener addresses - $scope", $org, $provider, $ipam);
            BRIonosNlbBackendAddressCollector::configure($backends, "IONOS NLB backend addresses - $scope", $org, $provider, $ipam);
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
     */
    abstract class NlbCollector extends NetworkInventoryCollector
    {
        /**
         * Resolve the two LAN roles on the balancer and the scoped host on each address assignment.
         *
         * @param array<string,mixed> $row Source row, updated in place with reconciled references.
         * @param int $cloud Native iTop ID of the owning Cloud.
         * @param list<string> $path Provider identifiers from the VDC through the row's parent.
         * @return void
         * @throws \RuntimeException If a parent, listener assignment, rule or host cannot be resolved.
         */
        protected function resolveReferences(array &$row, int $cloud, array $path): void
        {
            if (static::PARENT === 'cloud_id') {
                $row['cloud_id'] = $cloud;
                $row['listener_lan_id'] = $this->lan($cloud, $row['listener_lan_id']);
                $row['backend_lan_id'] = $this->lan($cloud, $row['backend_lan_id']);
                return;
            }
            $balancer = $this->resource('CloudNetworkLoadBalancer', $cloud, $path[1]);
            if (static::class === BRIonosNlbForwardingRuleCollector::class) {
                $ip = $row['listener_address_id'];
                $address = IpFacts::parse($ip);
                if ($address === null || $address['prefix'] !== null) {
                    throw new RuntimeException('Invalid NLB rule listener address.');
                }
                $family = $address['family'] === 4 ? 'IPv4Address' : 'IPv6Address';
                [$field, $literal] = TeemIpHostQueries::fieldAndValue($address);
                $oql = self::$ipam
                    ? "SELECT CloudNetworkLoadBalancerListenerAddress AS a JOIN $family AS h ON a.ipaddress_id = h.id WHERE a.load_balancer_id = $balancer AND h.$field = '$literal'"
                    : "SELECT CloudNetworkLoadBalancerListenerAddress WHERE load_balancer_id = $balancer AND address = '$ip'";
                $row['load_balancer_id'] = $balancer;
                $row['listener_address_id'] = $this->ids["listener/$balancer/$ip"] ??= NetworkLookup::id($oql);
                return;
            }
            if (static::class === BRIonosNlbRuleTargetCollector::class) {
                $uuid = $path[2] ?? '';
                if (!self::isVdcId($uuid)) {
                    throw new RuntimeException('Invalid NLB forwarding rule UUID for target.');
                }
                $row['rule_id'] = $this->ids["rule/$balancer/$uuid"] ??= NetworkLookup::id(
                    "SELECT CloudNetworkLoadBalancerForwardingRule WHERE load_balancer_id = $balancer AND provider_resource_id = '$uuid'"
                );
                $this->resolveHost($row, $cloud, true);
                return;
            }
            $private = static::class === BRIonosNlbBackendAddressCollector::class || ($path[2] ?? '') === 'private';
            $row['load_balancer_id'] = $balancer;
            $this->resolveHost($row, $cloud, $private);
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
         * @param array<string,mixed> $row Source column values indexed by attribute code.
         * @return string|null Rule, address and target port joined into a replica key.
         */
        protected function replicaKey(array $row): ?string
        {
            return parent::replicaKey($row) . '/' . $row['port'];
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
     */
    final class BRIonosNlbBackendAddressCollector extends NlbCollector
    {
        protected const DEFINITION = 'NlbBackendAddressCollector';
        protected const PARENT = 'load_balancer_id';
        protected const IDENTITY = 'address';
    }
}
