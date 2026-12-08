<?php

/**
 * Synchronize application load balancers and their listener and backend addresses.
 *
 * @copyright   Copyright (C) 2026 Björn Rudner
 * @license     https://www.gnu.org/licenses/gpl-3.0.en.html
 */

declare(strict_types=1);

namespace BR\IonosCloud\Collector {
    require_once __DIR__ . '/AlbInventory.php';
    require_once __DIR__ . '/NetworkInventoryCollector.php';

    /**
     * Source configuration for application load balancers and their addresses.
     *
     * Responsibilities:
     *  - Bind the balancer and each address role to their respective synchronization snapshots.
     *
     * Notes:
     *  - Coverage is evaluated separately for listener and backend addresses.
     */
    final class AlbSources
    {
        /**
         * Bind each address role independently so an unavailable list preserves that role.
         *
         * @param array $balancers Validated load balancers from the compute inventory.
         * @param string $scope Customer and provider scope appended to the native source name.
         * @param int $org Native organization ID owning the imported CIs.
         * @param int $provider Native organization ID of the cloud provider.
         * @param bool $ipam Whether to use TeemIP address references in place of literal addresses.
         * @param bool $ipv6 Whether the installed TeemIP profile supports IPv6 hosts.
         * @return void
         */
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
                    } elseif ($ipam && !$ipv6 && array_filter(
                        $balancer[$field],
                        /**
                         * Check whether this ALB address needs IPv6 support.
                         *
                         * @param string $ip Listener or backend address to test for IPv6.
                         * @return bool True for an IPv6 literal.
                         */
                        static fn ($ip) => str_contains($ip, ':')
                    )) {
                        $errors[] = "ALB {$balancer['provider_resource_id']} has $role addresses requiring TeemIP IPv6.";
                    }
                }
                $source::configure($rows, "IONOS ALB $role addresses - $scope", $org, $provider, $ipam,
                    $errors === [] ? null : implode("\n", $errors));
            }
        }
    }

    /**
     * Reference resolution shared by application load balancer sources.
     *
     * Responsibilities:
     *  - Resolve the balancer's VDC-local LANs and its address assignments before upload.
     *
     * Notes:
     *  - The installed address model determines how to resolve a host.
     */
    abstract class AlbCollector extends NetworkInventoryCollector
    {
        /**
         * Resolve the numeric LAN in its VDC or the shared TeemIP host in its configured address space.
         *
         * @param array $row Balancer or address assignment row updated in place with native references.
         * @param int $cloud Native ID of the owning Cloud.
         * @param array $path Components of the provider-scoped replica key.
         * @return void
         * @throws \RuntimeException A parent LAN, balancer or scoped TeemIP host cannot be resolved uniquely.
         */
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

    /**
     * Import observed application load balancers and apply native lifecycle expiry.
     *
     * Responsibilities:
     *  - Stage application load balancers under their owning Clouds and apply the native full-load lifecycle.
     *
     * Notes:
     *  - The provider resource ID identifies the balancer within its parent.
     */
    final class BRIonosAlbCollector extends AlbCollector
    {
        protected const DEFINITION = 'AlbCollector';
        protected const PARENT = 'cloud_id';
        protected const IDENTITY = 'provider_resource_id';
        protected const COMPLETE_FULL_LOAD = true;
    }

    /**
     * Import configured frontend addresses under their application load balancer.
     *
     * Responsibilities:
     *  - Stage frontend address assignments for each application load balancer.
     *
     * Notes:
     *  - The assignment key combines the balancer and listener address.
     */
    final class BRIonosAlbListenerAddressCollector extends AlbCollector
    {
        protected const DEFINITION = 'AlbListenerAddressCollector';
        protected const PARENT = 'load_balancer_id';
        protected const IDENTITY = 'address';
    }

    /**
     * Import outbound balancer addresses in the private backend network.
     *
     * Responsibilities:
     *  - Stage the application load balancer's outbound address assignments.
     *
     * Notes:
     *  - Backend addresses are scoped to their balancer and resolved in its backend network.
     */
    final class BRIonosAlbBackendAddressCollector extends AlbCollector
    {
        protected const DEFINITION = 'AlbBackendAddressCollector';
        protected const PARENT = 'load_balancer_id';
        protected const IDENTITY = 'address';
    }

    /**
     * Import contract-level target groups independently of their use on a forwarding rule.
     *
     * Responsibilities:
     *  - Stage target group CIs from the contract-wide inventory.
     *
     * Notes:
     *  - The group UUID remains stable when members or forwarding rules change.
     */
    final class BRIonosAlbTargetGroupCollector extends InventorySyncCollector
    {
        protected const COMPLETE_FULL_LOAD = true;

        /**
         * Exclude the nested target list, which is consumed independently by the member source.
         *
         * @param array $groups Target group rows with the reported member lists.
         * @param string $sourceName Full name of the native synchronization source.
         * @return void
         */
        public static function setContext(array $groups, string $sourceName): void
        {
            foreach ($groups as &$group) {
                unset($group['targets']);
            }
            unset($group);
            parent::setSnapshot($groups, $sourceName);
        }

        /**
         * A group's provider UUID identifies its replica throughout its lifecycle.
         *
         * @param array $row Target group row containing the provider UUID.
         * @return string|null Canonical group UUID, or null for an invalid identity.
         */
        protected function replicaKey(array $row): ?string
        {
            return VmInventory::uuid($row['provider_resource_id']);
        }

        /**
         * Return the native group source used in both profiles.
         *
         * @return string Path to the native target group JSON definition.
         */
        public function GetSynchroDataSourceDefinitionFile(): string
        {
            return dirname(__DIR__) . '/json/AlbTargetGroupCollector.json';
        }
    }
}
