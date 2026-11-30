<?php

declare(strict_types=1);

namespace BR\IonosCloud\Collector {
    use BRIonosNlbBackendAddressCollector;
    use BRIonosNlbCollector;
    use BRIonosNlbListenerAddressCollector;

    require_once __DIR__ . '/NetworkInventoryCollector.php';

    /** Feed the balancer and its two address collections to separate native synchronization sources. */
    final class NlbSources
    {
        /** @param list<array> $balancers Complete validated observations from NlbInventory. */
        public static function setContext(array $balancers, string $scope, int $org, int $provider, bool $ipam): void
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
                foreach (array_keys($balancer['listener_ips']) as $host) {
                    $listeners[] = ['primary_key' => "$listenerKey/$host", 'load_balancer_id' => $listenerKey, $addressField => $host];
                }
                foreach ($balancer['backend_ips'] as $host => $prefix) {
                    $backends[] = ['primary_key' => "$key/$host", 'load_balancer_id' => $key, $addressField => $host,
                        'prefix_length' => $prefix];
                }
            }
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
            $private = isset($row['prefix_length']) || ($path[2] ?? '') === 'private';
            $row['load_balancer_id'] = $this->resource('CloudNetworkLoadBalancer', $cloud, $path[1]);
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

    /** Native backend address and prefix assignment source. */
    final class BRIonosNlbBackendAddressCollector extends NlbCollector
    {
        protected const DEFINITION = 'NlbBackendAddressCollector';
        protected const PARENT = 'load_balancer_id';
        protected const IDENTITY = 'address';
    }
}
