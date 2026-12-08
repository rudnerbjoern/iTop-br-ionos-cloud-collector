<?php

declare(strict_types=1);

namespace BR\IonosCloud\Collector {
    require_once __DIR__ . '/AlbInventory.php';
    require_once __DIR__ . '/NetworkInventoryCollector.php';

    /** Configure independent balancer, listener and backend sources from one inventory. */
    final class AlbSources
    {
        /** Bind each address role independently so an unavailable list preserves that role. */
        public static function setContext(array $balancers, string $scope, int $org, int $provider, bool $ipam, bool $ipv6 = true): void
        {
            [$rows, $listeners, $backends] = ManagedLoadBalancerInventory::sourceRows($balancers, $ipam);
            foreach ($rows as &$row) {
                $row['status'] = 'production';
            }
            unset($row);
            \BRIonosAlbCollector::configure($rows, "IONOS application load balancers - $scope", $org, $provider, $ipam);
            foreach ([['listener_ips', 'listener', \BRIonosAlbListenerAddressCollector::class, $listeners],
                ['backend_ips', 'backend', \BRIonosAlbBackendAddressCollector::class, $backends]] as [$field, $role, $source, $rows]) {
                $errors = [];
                foreach ($balancers as $balancer) {
                    if (isset($balancer['address_errors'][$field])) {
                        $errors[] = $balancer['address_errors'][$field];
                    } elseif ($ipam && !$ipv6 && array_filter($balancer[$field], static fn ($ip) => str_contains($ip, ':'))) {
                        $errors[] = "ALB {$balancer['provider_resource_id']} has $role addresses requiring TeemIP IPv6.";
                    }
                }
                $source::configure($rows, "IONOS ALB $role addresses - $scope", $org, $provider, $ipam,
                    $errors === [] ? null : implode("\n", $errors));
            }
        }
    }

    /** Resolve native VDC-local LANs and shared address objects after their own synchronization. */
    abstract class AlbCollector extends NetworkInventoryCollector
    {
        /** Resolve the numeric LAN in its VDC or the shared TeemIP host in its configured address space. */
        protected function resolveReferences(array &$row, int $cloud, array $path): void
        {
            if (static::PARENT === 'cloud_id') {
                $row['cloud_id'] = $cloud;
                $row['listener_lan_id'] = $this->lan($cloud, $row['listener_lan_id']);
                $row['backend_lan_id'] = $this->lan($cloud, $row['backend_lan_id']);
                return;
            }
            $row['load_balancer_id'] = $this->resource('CloudApplicationLoadBalancer', $cloud, $path[1]);
            $private = static::class === \BRIonosAlbBackendAddressCollector::class || ($path[2] ?? '') === 'private';
            if (isset($row['ipaddress_id'])) {
                NetworkIpSources::assertServiceHostScope($private ? $path[0] : 'public', $row['ipaddress_id']);
                $this->resolveHost($row, $cloud, $private);
            }
        }
    }
}

namespace {
    use BR\IonosCloud\Collector\AlbCollector;
    use BR\IonosCloud\Collector\InventorySyncCollector;
    use BR\IonosCloud\Collector\VmInventory;

    /** Import observed application load balancers and apply native lifecycle expiry. */
    final class BRIonosAlbCollector extends AlbCollector
    {
        protected const DEFINITION = 'AlbCollector';
        protected const PARENT = 'cloud_id';
        protected const IDENTITY = 'provider_resource_id';
        protected const COMPLETE_FULL_LOAD = true;
    }

    /** Import configured frontend addresses under their application load balancer. */
    final class BRIonosAlbListenerAddressCollector extends AlbCollector
    {
        protected const DEFINITION = 'AlbListenerAddressCollector';
        protected const PARENT = 'load_balancer_id';
        protected const IDENTITY = 'address';
    }

    /** Import outbound balancer addresses in the private backend network. */
    final class BRIonosAlbBackendAddressCollector extends AlbCollector
    {
        protected const DEFINITION = 'AlbBackendAddressCollector';
        protected const PARENT = 'load_balancer_id';
        protected const IDENTITY = 'address';
    }

    /** Import contract-level target groups independently of their use on a forwarding rule. */
    final class BRIonosAlbTargetGroupCollector extends InventorySyncCollector
    {
        protected const COMPLETE_FULL_LOAD = true;

        /** Exclude the nested target list, which is consumed independently by the member source. */
        public static function setContext(array $groups, string $sourceName): void
        {
            foreach ($groups as &$group) {
                unset($group['targets']);
            }
            unset($group);
            parent::setSnapshot($groups, $sourceName);
        }

        /** A group's provider UUID identifies its replica throughout its lifecycle. */
        protected function replicaKey(array $row): ?string
        {
            return VmInventory::uuid($row['provider_resource_id']);
        }

        /** Return the native group source used in both profiles. */
        public function GetSynchroDataSourceDefinitionFile(): string
        {
            return dirname(__DIR__) . '/json/AlbTargetGroupCollector.json';
        }
    }
}
