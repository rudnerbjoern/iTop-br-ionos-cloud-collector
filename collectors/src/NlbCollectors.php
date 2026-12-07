<?php

declare(strict_types=1);

namespace BR\IonosCloud\Collector {
    use BRIonosNlbBackendAddressCollector;
    use BRIonosNlbCollector;
    use BRIonosNlbListenerAddressCollector;
    use BRIonosNlbForwardingRuleCollector;
    use BRIonosNlbRuleTargetCollector;
    use RuntimeException;

    require_once __DIR__ . '/NetworkInventoryCollector.php';

    /** Configure the balancer, address assignments, forwarding rules and targets as native sources. */
    final class NlbSources
    {
        /** @param list<array> $balancers Complete validated observations from NlbInventory. */
        public static function setContext(array $balancers, string $scope, int $org, int $provider, bool $ipam,
            array $rules = [], array $targets = []): void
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

    /** Resolve the parent and the LAN or host references used by each load balancer source. */
    abstract class NlbCollector extends NetworkInventoryCollector
    {
        /** Resolve the two LAN roles on the balancer and the scoped host on each address assignment. */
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

    /** Native Cloud network load balancer source. */
    final class BRIonosNlbCollector extends NlbCollector
    {
        protected const DEFINITION = 'NlbCollector';
        protected const PARENT = 'cloud_id';
        protected const IDENTITY = 'provider_resource_id';
    }

    /** Native listener address assignment source. */
    final class BRIonosNlbListenerAddressCollector extends NlbCollector
    {
        protected const DEFINITION = 'NlbListenerAddressCollector';
        protected const PARENT = 'load_balancer_id';
        protected const IDENTITY = 'address';
    }

    /** Import a complete snapshot of configured forwarding rules, including a confirmed empty list. */
    final class BRIonosNlbForwardingRuleCollector extends NlbCollector
    {
        protected const DEFINITION = 'NlbForwardingRuleCollector';
        protected const PARENT = 'load_balancer_id';
        protected const IDENTITY = 'provider_resource_id';
        protected const COMPLETE_FULL_LOAD = true;
    }

    /** Import per-rule target memberships after their rules and shared host addresses. */
    final class BRIonosNlbRuleTargetCollector extends NlbCollector
    {
        protected const DEFINITION = 'NlbRuleTargetCollector';
        protected const PARENT = 'rule_id';
        protected const IDENTITY = 'address';
        protected const COMPLETE_FULL_LOAD = true;

        /** Port distinguishes services on one host. Weight and list order do not identify a target. */
        protected function replicaKey(array $row): ?string
        {
            return parent::replicaKey($row) . '/' . $row['port'];
        }
    }

    /** Native backend address assignment source. */
    final class BRIonosNlbBackendAddressCollector extends NlbCollector
    {
        protected const DEFINITION = 'NlbBackendAddressCollector';
        protected const PARENT = 'load_balancer_id';
        protected const IDENTITY = 'address';
    }
}
