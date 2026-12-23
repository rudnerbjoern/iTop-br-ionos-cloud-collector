<?php

/**
 * Synchronize application load balancers and their listener and backend addresses.
 *
 * @copyright   Copyright (C) 2026 Björn Rudner
 * @license     https://www.gnu.org/licenses/gpl-3.0.en.html
 */

declare(strict_types=1);

namespace BR\IonosCloud\Collector {
    require_once __DIR__.'/AlbInventory.php';
    require_once __DIR__.'/NetworkInventoryCollector.php';

    /**
     * Source configuration for application load balancers and their addresses.
     *
     * Responsibilities:
     *  - Bind the balancer and each address role to their respective synchronization snapshots.
     *
     * Notes:
     *  - Coverage is evaluated separately for listener and backend addresses.
     *
     * @since 0.3.0
     */
    final class AlbSources
    {
        /**
         * Bind each address role independently so an unavailable list preserves that role.
         *
         * @param list<array<string,mixed>> $aBalancers Validated load balancers from the compute inventory.
         * @param string $sScope Customer and provider scope appended to the native source name.
         * @param int $iOrg Native organization ID owning the imported CIs.
         * @param int $iProvider Native organization ID of the cloud provider.
         * @param bool $bIpam Whether to use TeemIP address references in place of literal addresses.
         * @param bool $bIpv6 Whether the installed TeemIP profile supports IPv6 hosts.
         * @return void
         * @throws \RuntimeException If a source name or inventory snapshot is invalid.
         */
        public static function SetContext(
            array $aBalancers,
            string $sScope,
            int $iOrg,
            int $iProvider,
            bool $bIpam,
            bool $bIpv6 = true
        ): void {
            [$rows, $listeners, $backends] = ManagedLoadBalancerInventory::SourceRows($aBalancers, $bIpam);
            foreach ($rows as &$row) {
                $row['status'] = 'production';
            }
            unset($row);
            \BRIonosAlbCollector::Configure(
                $rows,
                "IONOS application load balancers - $sScope",
                $iOrg,
                $iProvider,
                $bIpam
            );
            foreach (
                [
                    ['listener_ips', 'listener', \BRIonosAlbListenerAddressCollector::class, $listeners],
                    ['backend_ips', 'backend', \BRIonosAlbBackendAddressCollector::class, $backends]
                ] as [$field, $role, $source, $rows]
            ) {
                $errors = [];
                foreach ($aBalancers as $balancer) {
                    if (isset($balancer['address_errors'][$field])) {
                        $errors[] = $balancer['address_errors'][$field];
                    } elseif (
                        $bIpam && !$bIpv6 && array_filter(
                            $balancer[$field],
                            /**
                            * Check whether this ALB address needs IPv6 support.
                            *
                            * @param string $ip Listener or backend address to test for IPv6.
                            * @return bool True for an IPv6 literal.
                            */
                            static fn ($ip) => str_contains($ip, ':')
                        )
                    ) {
                        $errors[] =
                            "ALB {$balancer['provider_resource_id']} has $role addresses requiring TeemIP IPv6.";
                    }
                }
                $source::Configure(
                    $rows,
                    "IONOS ALB $role addresses - $sScope",
                    $iOrg,
                    $iProvider,
                    $bIpam,
                    $errors === [] ? null : implode("\n", $errors)
                );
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
     *
     * @since 0.3.0
     */
    abstract class AlbCollector extends NetworkInventoryCollector
    {
        /**
         * Resolve the numeric LAN in its VDC or the shared TeemIP host in its configured address space.
         *
         * @param array<array-key, mixed> $aRow Balancer or address assignment row updated in place with native
         *     references.
         * @param int $iCloud Native ID of the owning Cloud.
         * @param array<array-key, mixed> $aPath Components of the provider-scoped replica key.
         * @return void
         * @throws \RuntimeException A parent LAN, balancer or scoped TeemIP host cannot be resolved uniquely.
         */
        protected function ResolveReferences(array &$aRow, int $iCloud, array $aPath): void
        {
            if (static::PARENT === 'cloud_id') {
                $aRow['cloud_id'] = $iCloud;
                $aRow['listener_lan_id'] = $this->Lan($iCloud, $aRow['listener_lan_id']);
                $aRow['backend_lan_id'] = $this->Lan($iCloud, $aRow['backend_lan_id']);
                return;
            }
            $aRow['load_balancer_id'] = $this->Resource('CloudApplicationLoadBalancer', $iCloud, $aPath[1]);
            $private = static::class === \BRIonosAlbBackendAddressCollector::class || ($aPath[2] ?? '') === 'private';
            if (isset($aRow['ipaddress_id'])) {
                NetworkIpSources::AssertServiceHostScope($private ? $aPath[0] : 'public', $aRow['ipaddress_id']);
                $this->ResolveHost($aRow, $iCloud, $private);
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
     *
     * @since 0.3.0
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
     *
     * @since 0.3.0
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
     *
     * @since 0.3.0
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
     *
     * @since 0.3.0
     */
    final class BRIonosAlbTargetGroupCollector extends InventorySyncCollector
    {
        protected const COMPLETE_FULL_LOAD = true;

        /**
         * Exclude the nested target list, which is consumed independently by the member source.
         *
         * @param list<array<string,mixed>> $aGroups Target group rows with the reported member lists.
         * @param string $sSourceName Full name of the native synchronization source.
         * @return void
         * @throws \RuntimeException If a source name or inventory snapshot is invalid.
         */
        public static function SetContext(array $aGroups, string $sSourceName): void
        {
            foreach ($aGroups as &$group) {
                unset($group['targets']);
            }
            unset($group);
            parent::SetSnapshot($aGroups, $sSourceName);
        }

        /**
         * A group's provider UUID identifies its replica throughout its lifecycle.
         *
         * @param array<array-key, mixed> $aRow Target group row containing the provider UUID.
         * @return string|null Canonical group UUID, or null for an invalid identity.
         */
        protected function ReplicaKey(array $aRow): ?string
        {
            return VmInventory::Uuid($aRow['provider_resource_id']);
        }

        /**
         * Return the native group source used in both profiles.
         *
         * @return string Path to the native target group JSON definition.
         */
        public function GetSynchroDataSourceDefinitionFile(): string
        {
            return dirname(__DIR__).'/json/AlbTargetGroupCollector.json';
        }
    }
}
