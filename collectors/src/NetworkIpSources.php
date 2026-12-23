<?php

/**
 * Prepare shared TeemIP hosts before gateway and load balancer sources reference their native IDs.
 *
 * @copyright   Copyright (C) 2026 Björn Rudner
 * @license     https://www.gnu.org/licenses/gpl-3.0.en.html
 */

declare(strict_types=1);

namespace BR\IonosCloud\Collector {
    use IgnoredRowException;
    use RuntimeException;

    require_once __DIR__.'/NetworkLookup.php';
    require_once __DIR__.'/VpnTargetScopes.php';
    require_once __DIR__.'/TeemIpHostQueries.php';
    require_once __DIR__.'/InventorySyncCollector.php';
    require_once __DIR__.'/ReservedIpv4StatusCollector.php';

    /**
     * Prepare shared TeemIP hosts before gateway and load balancer sources reference their native IDs.
     *
     * Responsibilities:
     *  - Combine host observations from network resources and prepare the shared TeemIP address sources.
     *
     * Notes:
     *  - Optional consumer placement failures can be isolated from unrelated hosts.
     *
     * @since 0.3.0
     */
    final class NetworkIpSources
    {
        /**
         * @var array<string,array<string,true>> Regional VPN collections requesting a host absent from NAT/NLB
         *     inventory.
          */
        private static array $aVpnOnly = [];
        /** Consumer-specific hosts may fail placement without withholding other shared hosts. */
        /** @var array<array-key, mixed> */
        private static array $aOptionalHosts = [];
        /**
         * @var array<string,true> Scoped host requests withheld because another address space requested the same IPv4.
          */
        private static array $aAmbiguousHosts = [];
        /** @var array<string,true> NFS endpoints observed in the shared address inventory. */
        private static array $aNfsHosts = [];
        /** @var array<int,bool> Provider coverage for the enabled consumers of each IP source. */
        private static array $aComplete = [4 => true, 6 => true];
        private static NicSync $nics;
        private static int $iIpOrg;
        /** @var array<string,string> Reservation UUID indexed by its public IPv4 address. */
        private static array $aReservations = [];

        /**
         * Combine scoped host observations and prepare the enabled IPv4 and IPv6 sources.
         *
         * @param list<array<array-key, mixed>> $aGateways Validated NAT gateways.
         * @param list<array<array-key, mixed>> $aBalancers Validated network load balancers.
         * @param string $sSourceScope Organization and provider scope appended to the source name.
         * @param int $iCustomerOrg Owner of the Cloud used for private network placement.
         * @param int $iProvider Native organization ID of the IONOS provider.
         * @param int $iIpOrg TeemIP address and subnet owner for both address families.
         * @param string $sIpOrgName Exact organization name used to reconcile TeemIP IPv4 addresses.
         * @param bool $bIpv6 Whether the target can synchronize IPv6 address objects.
         * @param array<string,string> $aEnabled Configured launch flags by collector name.
         * @param list<array<array-key, mixed>> $aVpnGateways Validated VPN gateways and their regional API collections.
         * @param NicSync $nics Shared VM interface placement and address resolver.
         * @param array<array-key, mixed> $aReservations Validated reservation blocks with tri-state usage by canonical
         * public IPv4.
         * @param list<array<array-key, mixed>> $aDatabaseServices Database services with a scoped host address.
         * @param list<array<array-key, mixed>> $aNlbTargets Validated target membership rows in their backend VDC
         * address scope.
         * @param list<array<array-key, mixed>> $aClassicBalancers Classic balancer IPv4 endpoints in the current
         * inventory.
         * @param list<array<array-key, mixed>> $aAlbBalancers Application load balancers with their scoped listener and
         * backend hosts.
         * @param list<array{scope:string, ip:string}> $aAlbMemberHosts Public or VDC-scoped ALB member hosts.
         * @param list<array<array-key, mixed>> $aNfsClusters Observed NFS cluster endpoints in their Cloud address
         * space.
         * @param array<int,bool> $aComplete Completeness of the selected host inputs indexed by address family.
         * @return void
         * @throws \RuntimeException If the network inventory requires IPv6 management but it is disabled.
         */
        public static function SetContext(
            array $aGateways,
            array $aBalancers,
            string $sSourceScope,
            int $iCustomerOrg,
            int $iProvider,
            int $iIpOrg,
            string $sIpOrgName,
            bool $bIpv6,
            array $aEnabled,
            array $aVpnGateways,
            NicSync $nics,
            array $aReservations = [],
            array $aDatabaseServices = [],
            array $aNlbTargets = [],
            array $aClassicBalancers = [],
            array $aAlbBalancers = [],
            array $aAlbMemberHosts = [],
            array $aNfsClusters = [],
            array $aComplete = [4 => true, 6 => true]
        ): void {
            self::$nics = $nics;
            self::$aComplete = $aComplete;
            self::$aAmbiguousHosts = self::$aNfsHosts = [];
            self::$iIpOrg = $iIpOrg;
            $hosts = [4 => [], 6 => []];
            foreach ($aGateways as $gateway) {
                foreach ($gateway['public_ips'] as $ip) {
                    self::add($hosts, 'public', $ip, $iIpOrg);
                }
                foreach ($gateway['lans'] as $lan) {
                    foreach ($lan['addresses'] as $address) {
                        self::add($hosts, $gateway['cloud_resource_id'], $address, $iIpOrg);
                    }
                }
            }
            foreach ($aBalancers as $balancer) {
                $cloud = $balancer['cloud_resource_id'];
                if (($aEnabled['BRIonosNlbListenerAddressCollector'] ?? 'no') === 'yes') {
                    $scope = $balancer['listener_public'] ? 'public' : $cloud;
                    foreach ($balancer['listener_ips'] as $host) {
                        self::add($hosts, $scope, $host, $iIpOrg);
                    }
                }
                if (($aEnabled['BRIonosNlbBackendAddressCollector'] ?? 'no') === 'yes') {
                    foreach ($balancer['backend_ips'] as $host) {
                        self::add($hosts, $cloud, $host, $iIpOrg);
                    }
                }
            }
            if (!$bIpv6 && $hosts[6] !== []) {
                throw new RuntimeException('IPv6 management is required for IPv6 network addresses.');
            }
            self::$aVpnOnly = [];
            foreach ($aVpnGateways as $gateway) {
                foreach (VpnTargetScopes::Addresses($gateway, $aEnabled) as [$scope, $ip]) {
                    $scope = strtolower($scope);
                    $key = "$scope/$ip";
                    $family = str_contains($ip, ':') ? 6 : 4;
                    if (!isset($hosts[$family][$key]) || isset(self::$aVpnOnly[$key])) {
                        self::$aVpnOnly[$key][$gateway['scope']] = true;
                        self::add($hosts, $scope, $ip, $iIpOrg);
                    }
                }
            }
            self::$aOptionalHosts = [];
            foreach ($aDatabaseServices as $service) {
                $connection = $service['connection'];
                $host = $connection['address'] ?? null;
                if ($host === null || $connection['cloud_id'] === null) {
                    continue;
                }
                $family = str_contains($host, ':') ? 6 : 4;
                if ($family === 6 && !$bIpv6) {
                    continue;
                }
                $scope = $connection['cloud_id'];
                $key = "$scope/$host";
                if (!isset($hosts[$family][$key])) {
                    self::$aOptionalHosts[$key] = 'managed database';
                    self::add($hosts, $scope, $host, $iIpOrg);
                }
                unset(self::$aVpnOnly[$key]);
            }
            foreach ($aNfsClusters as $cluster) {
                $ip = $cluster['address'];
                if ($ip === null || (str_contains($ip, ':') && !$bIpv6)) {
                    continue;
                }
                $scope = $cluster['cloud_id'];
                $key = "$scope/$ip";
                $family = str_contains($ip, ':') ? 6 : 4;
                self::$aNfsHosts[$key] = true;
                if (!isset($hosts[$family][$key])) {
                    self::$aOptionalHosts[$key] = 'managed NFS';
                    self::add($hosts, $scope, $ip, $iIpOrg);
                }
                unset(self::$aVpnOnly[$key]);
            }
            foreach ($aNlbTargets as $target) {
                [$cloud] = explode('/', $target['rule_id'], 2);
                $ip = $target['ipaddress_id'];
                $family = str_contains($ip, ':') ? 6 : 4;
                $key = "$cloud/$ip";
                if (!isset($hosts[$family][$key])) {
                    self::$aOptionalHosts[$key] = 'NLB target';
                    self::add($hosts, $cloud, $ip, $iIpOrg);
                }
                unset(self::$aVpnOnly[$key]);
            }
            foreach ($aClassicBalancers as $balancer) {
                $ip = $balancer['ip_address'];
                if ($ip === null || $ip === '') {
                    continue;
                }
                $scope = IpFacts::IsPublic($ip) ? 'public' : $balancer['cloud_id'];
                $key = "$scope/$ip";
                if (!isset($hosts[4][$key])) {
                    self::$aOptionalHosts[$key] = 'classic load balancer';
                    self::add($hosts, $scope, $ip, $iIpOrg);
                }
                unset(self::$aVpnOnly[$key]);
            }
            foreach ($aAlbBalancers as $balancer) {
                $cloud = $balancer['cloud_resource_id'];
                foreach (
                    [
                    'listener_ips' => 'BRIonosAlbListenerAddressCollector',
                    'backend_ips' => 'BRIonosAlbBackendAddressCollector'
                    ] as $field => $source
                ) {
                    if (isset($balancer['address_errors'][$field]) && ($aEnabled[$source] ?? 'no') === 'yes') {
                        self::$aComplete = [4 => false, 6 => false];
                    }
                }
                if (($aEnabled['BRIonosAlbListenerAddressCollector'] ?? 'no') === 'yes') {
                    $scope = $balancer['listener_public'] ? 'public' : $cloud;
                    foreach ($balancer['listener_ips'] as $ip) {
                        $aAlbMemberHosts[] = ['scope' => $scope, 'ip' => $ip];
                    }
                }
                if (($aEnabled['BRIonosAlbBackendAddressCollector'] ?? 'no') === 'yes') {
                    foreach ($balancer['backend_ips'] as $ip) {
                        $aAlbMemberHosts[] = ['scope' => $cloud, 'ip' => $ip];
                    }
                }
            }
            foreach ($aAlbMemberHosts as ['scope' => $scope, 'ip' => $ip]) {
                $family = str_contains($ip, ':') ? 6 : 4;
                if ($family === 6 && !$bIpv6) {
                    continue;
                }
                $key = "$scope/$ip";
                if (!isset($hosts[$family][$key])) {
                    self::$aOptionalHosts[$key] = 'application load balancer';
                    self::add($hosts, $scope, $ip, $iIpOrg);
                }
                unset(self::$aVpnOnly[$key]);
            }
            self::$aReservations = [];
            $usage = [];
            foreach ($aReservations as $uuid => $block) {
                foreach ($block['members'] as $ip => $used) {
                    self::$aReservations[$ip] = $uuid;
                    $usage[$ip] = $used;
                    $key = "public/$ip";
                    unset(self::$aVpnOnly[$key]);
                    unset(self::$aOptionalHosts[$key]);
                    $hosts[4][$key] = self::HostRow('public', $ip, $iIpOrg);
                    $hosts[4][$key]['status'] = match ($used) {
                        true => 'allocated', false => 'reserved', null => 'unassigned',
                        default => throw new \RuntimeException('Invalid IPv4 reservation usage.'),
                    };
                }
            }
            \BRIonosReservedIpv4StatusCollector::SetContext($usage, $iIpOrg, $sIpOrgName, $sSourceScope);
            \BRIonosNatIpv4Collector::SetContext(
                array_values($hosts[4]),
                "IONOS NAT IPv4 addresses - $sSourceScope",
                $iCustomerOrg,
                $iProvider,
                $iIpOrg,
                $sIpOrgName
            );
            if ($bIpv6) {
                \BRIonosNatIpv6Collector::SetContext(
                    array_values($hosts[6]),
                    "IONOS NAT IPv6 addresses - $sSourceScope",
                    $iCustomerOrg,
                    $iProvider,
                    $iIpOrg,
                    $sIpOrgName
                );
            }
        }

        /**
         * Establish complete coverage before first use or a source-wide empty refresh.
         *
         * @param int $iFamily IP address family, either 4 or 6.
         * @return bool True if all required host inputs, including NIC and VPN placement, are complete for this family.
         */
        public static function Complete(int $iFamily): bool
        {
            return self::$aComplete[$iFamily] && ($iFamily !== 4 || self::$aAmbiguousHosts === [])
                && self::$nics->HostCoverageComplete($iFamily) && VpnTargetScopes::Complete();
        }

        /**
         * Identify hosts whose consumers can handle a missing scoped address independently.
         *
         * @param string $sKey Address-space key formed from scope and canonical IP.
         * @return string|null Optional consumer name, or null if the host has no optional-only consumer recorded.
         */
        public static function OptionalHostConsumer(string $sKey): ?string
        {
            return self::$aOptionalHosts[$sKey] ?? null;
        }

        /**
         * Return the owning block for placement diagnostics and final status reconciliation.
         *
         * @param string $sScope Public address space or the VDC UUID supplied by the consumer.
         * @param string $sIp Canonical host address from the provider observation.
         * @return string|null Block UUID for an observed public member, or null if the host is outside that reservation
         *     inventory.
         */
        public static function Reservation(string $sScope, string $sIp): ?string
        {
            return $sScope === 'public' ? (self::$aReservations[$sIp] ?? null) : null;
        }

        /**
         * Group repeated hosts by their source address space before resolving the TeemIP subnet.
         *
         * @param array<int,array<string,array<array-key, mixed>>> $aHosts Host rows grouped by address family and
         *     indexed by scope and host.
         * @param string $sScope Public address space or the VDC UUID for a private host.
         * @param string $sIp Canonical host address from the provider observation.
         * @param int $iIpOrg Native organization ID that owns the TeemIP addresses.
         * @return void
         */
        private static function Add(array &$aHosts, string $sScope, string $sIp, int $iIpOrg): void
        {
            $sScope = strtolower($sScope);
            $family = str_contains($sIp, ':') ? 6 : 4;
            $key = "$sScope/$sIp";
            $aHosts[$family][$key] = self::HostRow($sScope, $sIp, $iIpOrg);
        }

        /**
         * Build a staged host row before TeemIP subnet placement.
         *
         * @param string $sScope Public address space or the VDC UUID for a private host.
         * @param string $sIp Canonical host address from the provider observation.
         * @param int $iIpOrg Native organization ID that owns the TeemIP addresses.
         * @return array{primary_key:string,org_id:int,subnet_id:string,ip:string,status:string} Scoped replica key,
         *     address owner, unresolved subnet scope, canonical IP and initial status.
         */
        private static function HostRow(string $sScope, string $sIp, int $iIpOrg): array
        {
            return [
                'primary_key' => "$sScope/$sIp",
                'org_id' => $iIpOrg,
                'subnet_id' => $sScope,
                'ip' => $sIp,
                'status' => 'allocated',
            ];
        }

        /**
         * A shared host remains eligible if any independently valid source observed it.
         *
         * @param string $sKey Address-space key formed from scope and canonical IP.
         * @return bool True when an observation is independent of VPN validation or an observing VPN scope was
         *     accepted.
         */
        public static function AcceptsHost(string $sKey): bool
        {
            if (!isset(self::$aVpnOnly[$sKey])) {
                return true;
            }
            foreach (array_keys(self::$aVpnOnly[$sKey]) as $collection) {
                if (VpnTargetScopes::Accepts($collection)) {
                    return true;
                }
            }
            return false;
        }

        /**
         * Include NICs whose host and subnet lookups completed after native interface placement.
         *
         * @param int $iFamily IP address family, either 4 or 6.
         * @param array<string,array<array-key, mixed>> $aHosts Host rows for the selected family; updated with verified
         *     NIC requests.
         * @return array<string,int> Subnet IDs for verified NIC hosts, keyed by scope and canonical IP.
         */
        public static function IncludeNicHosts(int $iFamily, array &$aHosts): array
        {
            $otherHosts = array_filter(
                array_keys($aHosts),
                /**
                 * Select independent host requests that participate in NIC placement conflict checks.
                 *
                 * @param string $key Address-space scope and canonical host address.
                 * @return bool True if this accepted observation must constrain NIC placement.
                 */
                static fn (string $key): bool => self::AcceptsHost($key)
                    && !in_array(self::OptionalHostConsumer($key), ['application load balancer', 'managed NFS'], true)
            );
            $subnets = self::$nics->HostRows($iFamily, $otherHosts);
            foreach (array_keys($subnets) as $key) {
                [$scope, $ip] = explode('/', $key, 2);
                $aHosts[$key] ??= self::HostRow($scope, $ip, self::$iIpOrg);
            }
            if ($iFamily === 4) {
                // IPv4Address reconciles by organization and IP. Never claim one IPv4 for two address spaces.
                $scopes = [];
                foreach (array_keys($aHosts) as $key) {
                    [$scope, $ip] = explode('/', $key, 2);
                    $scopes[$ip][$scope] = true;
                }
                foreach ($aHosts as $key => $row) {
                    if (count($scopes[$row['ip']]) > 1) {
                        $consumer = self::OptionalHostConsumer($key);
                        if (isset(self::$aNfsHosts[$key])) {
                            self::$aAmbiguousHosts[$key] = true;
                        }
                        if (
                            in_array(
                                $consumer,
                                ['managed NFS', 'application load balancer'],
                                true
                            ) && !isset($subnets[$key])
                        ) {
                            self::$aAmbiguousHosts[$key] = true;
                            unset($aHosts[$key]);
                            Diagnostics::Warning(
                                "Withholding $consumer IPv4 host $key requested in multiple address spaces."
                            );
                        }
                    }
                }
            }
            return $subnets;
        }

        /**
         * Check conflicting address spaces before assigning an existing TeemIP IPv4 host.
         *
         * @param string $sScope Public address space or the VDC UUID supplied by the consumer.
         * @param string $sIp Canonical host address from the provider observation.
         * @return void
         * @throws \RuntimeException If the same IPv4 host was observed in conflicting address spaces.
         */
        public static function AssertServiceHostScope(string $sScope, string $sIp): void
        {
            if (isset(self::$aAmbiguousHosts["$sScope/$sIp"])) {
                throw new RuntimeException(
                    "IPv4 host $sIp was observed in multiple address spaces, including $sScope."
                );
            }
        }

        /**
         * Identify a synchronized host in the organization or the Cloud's private address space.
         *
         * @param int $iCloudId Native Cloud ID for a private lookup, or zero for public addressing.
         * @param string $sHost Canonical host address to locate in TeemIP.
         * @param bool $bPrivate True for the VDC's private address space, false for public addressing.
         * @return int Unique native address ID in the selected address space.
         * @throws \RuntimeException If the host cannot be uniquely identified in the requested scope.
         */
        public static function HostId(int $iCloudId, string $sHost, bool $bPrivate): int
        {
            [$hostQuery] = TeemIpHostQueries::ForHost(self::$iIpOrg, $iCloudId, $sHost, $bPrivate);
            return NetworkLookup::Id($hostQuery);
        }

        /**
         * Resolve an eligible subnet or return zero for IPv4 after a complete lookup confirms no subnet.
         *
         * @param int $iCloudId Native Cloud ID for a private lookup, or zero for public addressing.
         * @param string $sIp Canonical host address from the provider observation.
         * @param bool $bPrivate True for the VDC's private address space, false for public addressing.
         * @return int Eligible native subnet ID, or zero when IPv4 placement is valid without a subnet.
         * @throws \RuntimeException If no permitted placement can be established unambiguously.
         */
        public static function SubnetId(int $iCloudId, string $sIp, bool $bPrivate): int
        {
            if (!str_contains($sIp, ':')) {
                $placement = self::$nics->ResolveHost(4, $iCloudId, $sIp, $bPrivate);
                return $placement['subnet_id'] ?? throw new RuntimeException(
                    "Cannot place IPv4 address $sIp: ".$placement['reason']
                );
            }
            [$hostQuery, $subnetQuery] = TeemIpHostQueries::ForHost(self::$iIpOrg, $iCloudId, $sIp, $bPrivate, true);
            // Zero is a valid subnet reference for a pre-existing public host outside a managed subnet.
            return NetworkLookup::Value($hostQuery, 'subnet_id') ?? NetworkLookup::Id($subnetQuery);
        }
    }

    /**
     * Stage IP addresses and resolve their network context after the Cloud import has run.
     *
     * Responsibilities:
     *  - Stage hosts for one address family and resolve their network context after Cloud and NIC placement.
     *
     * Notes:
     *  - Address organization and placement determine which hosts are eligible for synchronization.
     *
     * @since 0.3.0
     */
    abstract class NetworkIpCollector extends InventorySyncCollector
    {
        protected const FAMILY = 0;
        private static int $iIpOrg;
        private static string $sIpOrgName;
        private static int $iCustomerOrg;
        private static int $iProvider;
        /** @var array<array-key, mixed> */
        private static array $aInput = [];
        private ?int $chunkSize = null;
        /** @var array<array-key, mixed> */
        private array $aNicSubnets = [];
        /** @var array<string,int> */
        private array $aColumns = [];
        /** @var array<string,true> */
        private array $aSeen = [];
        /** @var array<array-key, mixed> */
        private array $aClouds = [];
        /** @var array<string,true> Reservation hosts accepted by CSV preparation for this run. */
        private array $aPlacedReservations = [];
        /** Whether a requested host could not be placed in its network context. */
        private bool $bPlacementIncomplete = false;

        /**
         * Bind the family's initial host requests and the native organization scope.
         *
         * @param list<array<array-key, mixed>> $aRows Canonical IP addresses with their provider network scope.
         * @param string $sName Scoped native synchronization source name.
         * @param int $iCustomerOrg Native customer organization ID for Cloud lookups.
         * @param int $iProvider Native organization ID of the IONOS provider.
         * @param int $iIpOrg Native organization ID that owns the TeemIP addresses.
         * @param string $sIpOrgName Exact organization name used to reconcile TeemIP IPv4 addresses.
         * @return void
         * @throws \RuntimeException If a source name or inventory snapshot is invalid.
         */
        public static function SetContext(
            array $aRows,
            string $sName,
            int $iCustomerOrg,
            int $iProvider,
            int $iIpOrg,
            string $sIpOrgName
        ): void {
            self::$aInput[static::FAMILY] = array_column($aRows, null, 'primary_key');
            parent::SetSnapshot([], $sName);
            self::$iIpOrg = $iIpOrg;
            self::$sIpOrgName = $sIpOrgName;
            self::$iCustomerOrg = $iCustomerOrg;
            self::$iProvider = $iProvider;
        }

        /**
         * Wait for NIC placement before adding verified NIC observations to the shared hosts.
         *
         * @param int $iMaxChunkSize Maximum number of rows per Base chunk, or zero for the Base default.
         * @return bool True after recording the chunk size for deferred staging.
         */
        protected function CollectSource($iMaxChunkSize = 0): bool
        {
            $this->chunkSize = (int) $iMaxChunkSize;
            return true;
        }

        /**
         * Merge verified NIC host requests, stage the rows and run native address synchronization.
         *
         * @param int $iMaxChunkSize Maximum number of rows per Base chunk, or zero for the Base default.
         * @return bool Result of the native host synchronization.
         * @throws \RuntimeException If the snapshot is stale or staging or native synchronization fails.
         */
        protected function SynchronizeSource($iMaxChunkSize = 0): bool
        {
            if ($this->chunkSize === null) {
                throw new RuntimeException('Shared host synchronization requires a fresh provider inventory.');
            }
            $rows = self::$aInput[static::FAMILY];
            $this->aNicSubnets = NetworkIpSources::IncludeNicHosts(static::FAMILY, $rows);
            if (static::FAMILY === 4) {
                foreach ($rows as $key => $row) {
                    $row['org_id'] = $row['ipconfig_id'] = self::$sIpOrgName;
                    $rows[$key] = $row;
                }
            }
            $this->SetPreparedRows(array_values($rows));
            if (!parent::CollectSource($this->chunkSize)) {
                throw new RuntimeException('Could not stage shared network hosts.');
            }
            try {
                $synchronized = parent::SynchronizeSource($iMaxChunkSize);
                if ($synchronized && $this->iSourceId !== null) {
                    foreach (array_keys($this->aPlacedReservations) as $ip) {
                        \BRIonosReservedIpv4StatusCollector::Placed($ip);
                    }
                }
                return $synchronized;
            } catch (RuntimeException $error) {
                if ($this->aNicSubnets === []) {
                    throw $error;
                }
                throw new RuntimeException(
                    "Shared IPv".static::FAMILY." host synchronization failed. "
                    .'NIC assignments for this run were preserved. Replay a complete inventory after'
                    .' resolving the native error.',
                    previous: $error
                );
            }
        }

        /**
         * Return the raw scope and host key until the Base resolves the subnet.
         *
         * @param array<string,mixed> $aRow Source column values indexed by attribute code.
         * @return string|null Address-space scope and host literal prior to native placement.
         */
        protected function ReplicaKey(array $aRow): ?string
        {
            $scope = explode('/', $aRow['primary_key'], 2)[0];
            return $scope.'/'.$aRow['ip'];
        }

        /**
         * Wait for a complete address-family inventory before first use.
         *
         * @return bool True when host placement and the family's source inventory are both complete.
         */
        protected function CanCreateSource(): bool
        {
            return !$this->bPlacementIncomplete && NetworkIpSources::Complete(static::FAMILY);
        }

        /**
         * Existing sources can import verified host observations independently of a rejected scope.
         *
         * @param list<array<string,mixed>> $aRows Validated synchronization rows for this source.
         * @return bool True for an accepted host row or a complete empty family snapshot.
         */
        protected function HasRowsToSynchronize(array $aRows): bool
        {
            if ($aRows === []) {
                return NetworkIpSources::Complete(static::FAMILY);
            }
            foreach ($aRows as $row) {
                if (
                    isset($this->aNicSubnets[$row['primary_key']]) || NetworkIpSources::AcceptsHost($row['primary_key'])
                ) {
                    return true;
                }
            }
            return false;
        }

        /**
         * Select the host definition for the concrete address family.
         *
         * @return string Path to the packaged native source definition.
         */
        public function GetSynchroDataSourceDefinitionFile(): string
        {
            return dirname(__DIR__).'/json/NatIpv'.static::FAMILY.'Collector.json';
        }

        /**
         * Resolve native subnet identities before uploading any chunks.
         *
         * @return bool True to process CSV references before native synchronization.
         */
        protected function MustProcessBeforeSynchro(): bool
        {
            return true;
        }

        /**
         * Start a fresh deduplication set shared across this run's CSV chunks.
         *
         * @return void
         */
        protected function InitProcessBeforeSynchro(): void
        {
            $this->aSeen = $this->aClouds = $this->aPlacedReservations = [];
            $this->bPlacementIncomplete = false;
        }

        /**
         * Give observations resolving to one TeemIP address a single native replica.
         *
         * @param array<int,mixed> $aLineData Ordered Base CSV header or data cells, updated in place.
         * @param int $iLineIndex CSV row index. Zero identifies the header.
         * @return void
         * @throws \IgnoredRowException If the host is a duplicate or an optional, reserved or VPN-only observation must
         *     be withheld.
         * @throws \RuntimeException If required placement fails or one IPv4 host has conflicting subnet assignments.
         */
        protected function ProcessLineBeforeSynchro(&$aLineData, $iLineIndex): void
        {
            if ($iLineIndex === 0) {
                $this->aColumns = array_flip($aLineData);
                return;
            }
            $org = self::$iIpOrg;
            $scope = explode('/', $aLineData[$this->aColumns['primary_key']], 2)[0];
            $ip = $aLineData[$this->aColumns['ip']];
            $key = "$scope/$ip";
            if (!isset($this->aNicSubnets[$key]) && !NetworkIpSources::AcceptsHost($key)) {
                throw new IgnoredRowException('The VPN inventories requesting this host failed reference validation.');
            }
            $subnet = $this->aNicSubnets[$key] ?? null;
            if ($subnet === null) {
                $private = $scope !== 'public';
                try {
                    $cloudId = $private ? ($this->aClouds[$scope] ??= NetworkLookup::Cloud(
                        self::$iCustomerOrg,
                        self::$iProvider,
                        $scope
                    )) : 0;
                    $subnet = NetworkIpSources::SubnetId($cloudId, $ip, $private);
                } catch (RuntimeException $error) {
                    $this->bPlacementIncomplete = true;
                    $consumer = NetworkIpSources::OptionalHostConsumer($key);
                    if ($consumer !== null) {
                        throw new IgnoredRowException(
                            "Cannot place $consumer host $ip in Cloud $scope. ".Diagnostics::Failure($error)
                        );
                    }
                    $block = NetworkIpSources::Reservation($scope, $ip);
                    if ($block === null) {
                        throw $error;
                    }
                    $message = "Cannot place IPv4 reservation $block member $ip. ".Diagnostics::Failure($error);
                    Diagnostics::Warning($message);
                    throw new IgnoredRowException($message);
                }
            }
            if (NetworkIpSources::Reservation($scope, $ip) !== null) {
                $this->aPlacedReservations[$ip] = true;
            }
            $key = static::FAMILY === 4 ? "$org/$ip" : "$org/$subnet/$ip";
            if (isset($this->aSeen[$key])) {
                if ($this->aSeen[$key] !== $subnet) {
                    throw new RuntimeException("Conflicting subnet assignments for IPv4 address $ip.");
                }
                throw new IgnoredRowException('Host already staged in the same TeemIP subnet.');
            }
            $this->aSeen[$key] = $subnet;
            if (isset($this->aNicSubnets["$scope/$ip"])) {
                $aLineData[$this->aColumns['ip']] = NicSync::HostText($ip);
            }
            $aLineData[$this->aColumns['subnet_id']] = static::FAMILY === 4 && $subnet === 0 ? '' : $subnet;
            $aLineData[$this->aColumns['primary_key']] = $key;
        }
    }
}

namespace {
    /**
     * Native TeemIP IPv4 host source.
     *
     * Responsibilities:
     *  - Stage shared IPv4 host observations in the configured TeemIP address organization.
     *
     * Notes:
     *  - This source serves network consumers beyond NAT gateways.
     *
     * @since 0.3.0
     */
    final class BRIonosNatIpv4Collector extends \BR\IonosCloud\Collector\NetworkIpCollector
    {
        protected const FAMILY = 4;
    }

    /**
     * Native TeemIP IPv6 host source.
     *
     * Responsibilities:
     *  - Stage shared IPv6 host observations in the configured TeemIP address organization.
     *
     * Notes:
     *  - This source serves network consumers beyond NAT gateways.
     *
     * @since 0.3.0
     */
    final class BRIonosNatIpv6Collector extends \BR\IonosCloud\Collector\NetworkIpCollector
    {
        protected const FAMILY = 6;
    }
}
