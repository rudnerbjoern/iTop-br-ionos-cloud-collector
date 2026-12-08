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

    require_once __DIR__ . '/NetworkLookup.php';
    require_once __DIR__ . '/VpnTargetScopes.php';
    require_once __DIR__ . '/TeemIpHostQueries.php';
    require_once __DIR__ . '/InventorySyncCollector.php';
    require_once __DIR__ . '/ReservedIpv4StatusCollector.php';

    /**
     * Prepare shared TeemIP hosts before gateway and load balancer sources reference their native IDs.
     *
     * Responsibilities:
     *  - Combine host observations from network resources and prepare the shared TeemIP address sources.
     *
     * Notes:
     *  - Optional consumer placement failures can be isolated from unrelated hosts.
     */
    final class NetworkIpSources
    {
        /** @var array<string,array<string,true>> Regional VPN collections requesting a host absent from NAT/NLB inventory. */
        private static array $vpnOnly = [];
        /** Consumer-specific hosts may fail placement without withholding other shared hosts. */
        private static array $optionalHosts = [];
        /** @var array<string,true> Scoped host requests withheld because another address space requested the same IPv4. */
        private static array $ambiguousHosts = [];
        /** @var array<string,true> NFS endpoints observed in the shared address inventory. */
        private static array $nfsHosts = [];
        /** @var array<int,bool> Provider coverage for the enabled consumers of each IP source. */
        private static array $complete = [4 => true, 6 => true];
        private static NicSync $nics;
        private static int $ipOrg;
        /** @var array<string,string> Reservation UUID indexed by its public IPv4 address. */
        private static array $reservations = [];

        /**
         * Combine scoped host observations and prepare the enabled IPv4 and IPv6 sources.
         *
         * @param list<array> $gateways Validated NAT gateways.
         * @param list<array> $balancers Validated network load balancers.
         * @param string $sourceScope Organization and provider scope appended to the source name.
         * @param int $customerOrg Owner of the Cloud used for private network placement.
         * @param int $provider Native organization ID of the IONOS provider.
         * @param int $ipOrg TeemIP address and subnet owner for both address families.
         * @param string $ipOrgName Exact organization name used to reconcile TeemIP IPv4 addresses.
         * @param bool $ipv6 Whether the target can synchronize IPv6 address objects.
         * @param array<string,string> $enabled Configured launch flags by collector name.
         * @param list<array> $vpnGateways Validated VPN gateways and their regional API collections.
         * @param NicSync $nics Shared VM interface placement and address resolver.
         * @param array $reservations Validated reservation blocks with tri-state usage by canonical public IPv4.
         * @param list<array> $databaseServices Observed database services with a scoped host address.
         * @param list<array> $nlbTargets Validated target membership rows in their backend VDC address scope.
         * @param list<array> $classicBalancers Classic balancer IPv4 endpoints in the current inventory.
         * @param list<array> $albBalancers Application load balancers with their scoped listener and backend hosts.
         * @param list<array{scope:string, ip:string}> $albMemberHosts Public or VDC-scoped ALB member hosts.
         * @param list<array> $nfsClusters Observed NFS cluster endpoints in their Cloud address space.
         * @param array<int,bool> $complete Completeness of the selected host inputs indexed by address family.
         * @return void
         * @throws \RuntimeException If the network inventory requires IPv6 management but it is disabled.
         */
        public static function setContext(
            array $gateways, array $balancers, string $sourceScope, int $customerOrg, int $provider, int $ipOrg, string $ipOrgName,
            bool $ipv6, array $enabled, array $vpnGateways, NicSync $nics, array $reservations = [], array $databaseServices = [], array $nlbTargets = [],
            array $classicBalancers = [], array $albBalancers = [], array $albMemberHosts = [], array $nfsClusters = [],
            array $complete = [4 => true, 6 => true]
        ): void {
            self::$nics = $nics;
            self::$complete = $complete;
            self::$ambiguousHosts = self::$nfsHosts = [];
            self::$ipOrg = $ipOrg;
            $hosts = [4 => [], 6 => []];
            foreach ($gateways as $gateway) {
                foreach ($gateway['public_ips'] as $ip) {
                    self::add($hosts, 'public', $ip, $ipOrg);
                }
                foreach ($gateway['lans'] as $lan) {
                    foreach ($lan['addresses'] as $address) {
                        self::add($hosts, $gateway['cloud_resource_id'], $address, $ipOrg);
                    }
                }
            }
            foreach ($balancers as $balancer) {
                $cloud = $balancer['cloud_resource_id'];
                if (($enabled['BRIonosNlbListenerAddressCollector'] ?? 'no') === 'yes') {
                    $scope = $balancer['listener_public'] ? 'public' : $cloud;
                    foreach ($balancer['listener_ips'] as $host) {
                        self::add($hosts, $scope, $host, $ipOrg);
                    }
                }
                if (($enabled['BRIonosNlbBackendAddressCollector'] ?? 'no') === 'yes') {
                    foreach ($balancer['backend_ips'] as $host) {
                        self::add($hosts, $cloud, $host, $ipOrg);
                    }
                }
            }
            if (!$ipv6 && $hosts[6] !== []) {
                throw new RuntimeException('IPv6 management is required for IPv6 network addresses.');
            }
            self::$vpnOnly = [];
            foreach ($vpnGateways as $gateway) {
                foreach (VpnTargetScopes::addresses($gateway, $enabled) as [$scope, $ip]) {
                    $scope = strtolower($scope);
                    $key = "$scope/$ip";
                    $family = str_contains($ip, ':') ? 6 : 4;
                    if (!isset($hosts[$family][$key]) || isset(self::$vpnOnly[$key])) {
                        self::$vpnOnly[$key][$gateway['scope']] = true;
                        self::add($hosts, $scope, $ip, $ipOrg);
                    }
                }
            }
            self::$optionalHosts = [];
            foreach ($databaseServices as $service) {
                $connection = $service['connection'];
                $host = $connection['address'] ?? null;
                if ($host === null || $connection['cloud_id'] === null) {
                    continue;
                }
                $family = str_contains($host, ':') ? 6 : 4;
                if ($family === 6 && !$ipv6) {
                    continue;
                }
                $scope = $connection['cloud_id'];
                $key = "$scope/$host";
                if (!isset($hosts[$family][$key])) {
                    self::$optionalHosts[$key] = 'managed database';
                    self::add($hosts, $scope, $host, $ipOrg);
                }
                unset(self::$vpnOnly[$key]);
            }
            foreach ($nfsClusters as $cluster) {
                $ip = $cluster['address'];
                if ($ip === null || (str_contains($ip, ':') && !$ipv6)) {
                    continue;
                }
                $scope = $cluster['cloud_id'];
                $key = "$scope/$ip";
                $family = str_contains($ip, ':') ? 6 : 4;
                self::$nfsHosts[$key] = true;
                if (!isset($hosts[$family][$key])) {
                    self::$optionalHosts[$key] = 'managed NFS';
                    self::add($hosts, $scope, $ip, $ipOrg);
                }
                unset(self::$vpnOnly[$key]);
            }
            foreach ($nlbTargets as $target) {
                [$cloud] = explode('/', $target['rule_id'], 2);
                $ip = $target['ipaddress_id'];
                $family = str_contains($ip, ':') ? 6 : 4;
                $key = "$cloud/$ip";
                if (!isset($hosts[$family][$key])) {
                    self::$optionalHosts[$key] = 'NLB target';
                    self::add($hosts, $cloud, $ip, $ipOrg);
                }
                unset(self::$vpnOnly[$key]);
            }
            foreach ($classicBalancers as $balancer) {
                $ip = $balancer['ip_address'];
                if ($ip === null || $ip === '') {
                    continue;
                }
                $scope = IpFacts::isPublic($ip) ? 'public' : $balancer['cloud_id'];
                $key = "$scope/$ip";
                if (!isset($hosts[4][$key])) {
                    self::$optionalHosts[$key] = 'classic load balancer';
                    self::add($hosts, $scope, $ip, $ipOrg);
                }
                unset(self::$vpnOnly[$key]);
            }
            foreach ($albBalancers as $balancer) {
                $cloud = $balancer['cloud_resource_id'];
                foreach (['listener_ips' => 'BRIonosAlbListenerAddressCollector', 'backend_ips' => 'BRIonosAlbBackendAddressCollector'] as $field => $source) {
                    if (isset($balancer['address_errors'][$field]) && ($enabled[$source] ?? 'no') === 'yes') {
                        self::$complete = [4 => false, 6 => false];
                    }
                }
                if (($enabled['BRIonosAlbListenerAddressCollector'] ?? 'no') === 'yes') {
                    $scope = $balancer['listener_public'] ? 'public' : $cloud;
                    foreach ($balancer['listener_ips'] as $ip) {
                        $albMemberHosts[] = ['scope' => $scope, 'ip' => $ip];
                    }
                }
                if (($enabled['BRIonosAlbBackendAddressCollector'] ?? 'no') === 'yes') {
                    foreach ($balancer['backend_ips'] as $ip) {
                        $albMemberHosts[] = ['scope' => $cloud, 'ip' => $ip];
                    }
                }
            }
            foreach ($albMemberHosts as ['scope' => $scope, 'ip' => $ip]) {
                $family = str_contains($ip, ':') ? 6 : 4;
                if ($family === 6 && !$ipv6) {
                    continue;
                }
                $key = "$scope/$ip";
                if (!isset($hosts[$family][$key])) {
                    self::$optionalHosts[$key] = 'application load balancer';
                    self::add($hosts, $scope, $ip, $ipOrg);
                }
                unset(self::$vpnOnly[$key]);
            }
            self::$reservations = [];
            $usage = [];
            foreach ($reservations as $uuid => $block) {
                foreach ($block['members'] as $ip => $used) {
                    self::$reservations[$ip] = $uuid;
                    $usage[$ip] = $used;
                    $key = "public/$ip";
                    unset(self::$vpnOnly[$key]);
                    unset(self::$optionalHosts[$key]);
                    $hosts[4][$key] = self::hostRow('public', $ip, $ipOrg);
                    $hosts[4][$key]['status'] = match ($used) {
                        true => 'allocated', false => 'reserved', null => 'unassigned',
                    };
                }
            }
            \BRIonosReservedIpv4StatusCollector::setContext($usage, $ipOrg, $ipOrgName, $sourceScope);
            \BRIonosNatIpv4Collector::setContext(array_values($hosts[4]), "IONOS NAT IPv4 addresses - $sourceScope", $customerOrg, $provider, $ipOrg, $ipOrgName);
            if ($ipv6) {
                \BRIonosNatIpv6Collector::setContext(array_values($hosts[6]), "IONOS NAT IPv6 addresses - $sourceScope", $customerOrg, $provider, $ipOrg, $ipOrgName);
            }
        }

        /**
         * Establish complete coverage before first use or a source-wide empty refresh.
         *
         * @param int $family IP address family, either 4 or 6.
         * @return bool True if all required host inputs, including NIC and VPN placement, are complete for this family.
         */
        public static function complete(int $family): bool
        {
            return self::$complete[$family] && ($family !== 4 || self::$ambiguousHosts === [])
                && self::$nics->hostCoverageComplete($family) && VpnTargetScopes::complete();
        }

        /**
         * Identify hosts whose consumers can handle a missing scoped address independently.
         *
         * @param string $key Address-space key formed from scope and canonical IP.
         * @return string|null Optional consumer name, or null if the host has no optional-only consumer recorded.
         */
        public static function optionalHostConsumer(string $key): ?string
        {
            return self::$optionalHosts[$key] ?? null;
        }

        /**
         * Return the owning block for placement diagnostics and final status reconciliation.
         *
         * @param string $scope Public address space or the VDC UUID supplied by the consumer.
         * @param string $ip Canonical host address from the provider observation.
         * @return string|null Block UUID for an observed public member, or null if the host is outside that reservation inventory.
         */
        public static function reservation(string $scope, string $ip): ?string
        {
            return $scope === 'public' ? (self::$reservations[$ip] ?? null) : null;
        }

        /**
         * Group repeated hosts by their source address space before resolving the TeemIP subnet.
         *
         * @param array<int,array<string,array>> $hosts Host rows grouped by address family and indexed by scope and host.
         * @param string $scope Public address space or the VDC UUID for a private host.
         * @param string $ip Canonical host address from the provider observation.
         * @param int $ipOrg Native organization ID that owns the TeemIP addresses.
         * @return void
         */
        private static function add(array &$hosts, string $scope, string $ip, int $ipOrg): void
        {
            $scope = strtolower($scope);
            $family = str_contains($ip, ':') ? 6 : 4;
            $key = "$scope/$ip";
            $hosts[$family][$key] = self::hostRow($scope, $ip, $ipOrg);
        }

        /**
         * Build a staged host row before TeemIP subnet placement.
         *
         * @param string $scope Public address space or the VDC UUID for a private host.
         * @param string $ip Canonical host address from the provider observation.
         * @param int $ipOrg Native organization ID that owns the TeemIP addresses.
         * @return array{primary_key:string,org_id:int,subnet_id:string,ip:string,status:string} Scoped replica key, address owner, unresolved subnet scope, canonical IP and initial status.
         */
        private static function hostRow(string $scope, string $ip, int $ipOrg): array
        {
            return [
                'primary_key' => "$scope/$ip", 'org_id' => $ipOrg, 'subnet_id' => $scope, 'ip' => $ip, 'status' => 'allocated',
            ];
        }

        /**
         * A shared host remains eligible if any independently valid source observed it.
         *
         * @param string $key Address-space key formed from scope and canonical IP.
         * @return bool True when an observation is independent of VPN validation or an observing VPN scope was accepted.
         */
        public static function acceptsHost(string $key): bool
        {
            if (!isset(self::$vpnOnly[$key])) {
                return true;
            }
            foreach (array_keys(self::$vpnOnly[$key]) as $collection) {
                if (VpnTargetScopes::accepts($collection)) {
                    return true;
                }
            }
            return false;
        }

        /**
         * Include NICs whose host and subnet lookups completed after native interface placement.
         *
         * @param int $family IP address family, either 4 or 6.
         * @param array<string,array> $hosts Host rows for the selected family; updated with verified NIC requests.
         * @return array<string,int> Subnet IDs for verified NIC hosts, keyed by scope and canonical IP.
         */
        public static function includeNicHosts(int $family, array &$hosts): array
        {
            $otherHosts = array_filter(
                array_keys($hosts),
                /**
                 * Select independent host requests that participate in NIC placement conflict checks.
                 *
                 * @param string $key Address-space scope and canonical host address.
                 * @return bool True if this accepted observation must constrain NIC placement.
                 */
                static fn (string $key): bool => self::acceptsHost($key)
                    && !in_array(self::optionalHostConsumer($key), ['application load balancer', 'managed NFS'], true)
            );
            $subnets = self::$nics->hostRows($family, $otherHosts);
            foreach (array_keys($subnets) as $key) {
                [$scope, $ip] = explode('/', $key, 2);
                $hosts[$key] ??= self::hostRow($scope, $ip, self::$ipOrg);
            }
            if ($family === 4) {
                // IPv4Address reconciles by organization and IP. Never claim one IPv4 for two address spaces.
                $scopes = [];
                foreach (array_keys($hosts) as $key) {
                    [$scope, $ip] = explode('/', $key, 2);
                    $scopes[$ip][$scope] = true;
                }
                foreach ($hosts as $key => $row) {
                    if (count($scopes[$row['ip']]) > 1) {
                        $consumer = self::optionalHostConsumer($key);
                        if (isset(self::$nfsHosts[$key])) {
                            self::$ambiguousHosts[$key] = true;
                        }
                        if (in_array($consumer, ['managed NFS', 'application load balancer'], true) && !isset($subnets[$key])) {
                            self::$ambiguousHosts[$key] = true;
                            unset($hosts[$key]);
                            \Utils::Log(LOG_WARNING, "Withholding $consumer IPv4 host $key requested in multiple address spaces.");
                        }
                    }
                }
            }
            return $subnets;
        }

        /**
         * Check conflicting address spaces before assigning an existing TeemIP IPv4 host.
         *
         * @param string $scope Public address space or the VDC UUID supplied by the consumer.
         * @param string $ip Canonical host address from the provider observation.
         * @return void
         * @throws \RuntimeException If the same IPv4 host was observed in conflicting address spaces.
         */
        public static function assertServiceHostScope(string $scope, string $ip): void
        {
            if (isset(self::$ambiguousHosts["$scope/$ip"])) {
                throw new RuntimeException("IPv4 host $ip was observed in multiple address spaces, including $scope.");
            }
        }

        /**
         * Identify a synchronized host in the organization or the Cloud's private address space.
         *
         * @param int $cloudId Native Cloud ID for a private lookup, or zero for public addressing.
         * @param string $host Canonical host address to locate in TeemIP.
         * @param bool $private True for the VDC's private address space, false for public addressing.
         * @return int Unique native address ID in the selected address space.
         * @throws \RuntimeException If the host cannot be uniquely identified in the requested scope.
         */
        public static function hostId(int $cloudId, string $host, bool $private): int
        {
            [$hostQuery] = TeemIpHostQueries::forHost(self::$ipOrg, $cloudId, $host, $private);
            return NetworkLookup::id($hostQuery);
        }

        /**
         * Resolve an eligible subnet or return zero for IPv4 after a complete lookup confirms no subnet.
         *
         * @param int $cloudId Native Cloud ID for a private lookup, or zero for public addressing.
         * @param string $ip Canonical host address from the provider observation.
         * @param bool $private True for the VDC's private address space, false for public addressing.
         * @return int Eligible native subnet ID, or zero when IPv4 placement is valid without a subnet.
         * @throws \RuntimeException If no permitted placement can be established unambiguously.
         */
        public static function subnetId(int $cloudId, string $ip, bool $private): int
        {
            if (!str_contains($ip, ':')) {
                $placement = self::$nics->resolveHost(4, $cloudId, $ip, $private);
                return $placement['subnet_id'] ?? throw new RuntimeException("Cannot place IPv4 address $ip: " . $placement['reason']);
            }
            [$hostQuery, $subnetQuery] = TeemIpHostQueries::forHost(self::$ipOrg, $cloudId, $ip, $private, true);
            // Zero is a valid subnet reference for a pre-existing public host outside a managed subnet.
            return NetworkLookup::value($hostQuery, 'subnet_id') ?? NetworkLookup::id($subnetQuery);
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
     */
    abstract class NetworkIpCollector extends InventorySyncCollector
    {
        protected const FAMILY = 0;
        private static int $ipOrg;
        private static string $ipOrgName;
        private static int $customerOrg;
        private static int $provider;
        private static array $input = [];
        private ?int $chunkSize = null;
        private array $nicSubnets = [];
        private array $columns = [];
        private array $seen = [];
        private array $clouds = [];
        /** @var array<string,true> Reservation hosts accepted by CSV preparation for this run. */
        private array $placedReservations = [];
        /** Whether a requested host could not be placed in its network context. */
        private bool $placementIncomplete = false;

        /**
         * Bind the family's initial host requests and the native organization scope.
         *
         * @param list<array> $rows Canonical IP addresses with their provider network scope.
         * @param string $name Scoped native synchronization source name.
         * @param int $customerOrg Native customer organization ID for Cloud lookups.
         * @param int $provider Native organization ID of the IONOS provider.
         * @param int $ipOrg Native organization ID that owns the TeemIP addresses.
         * @param string $ipOrgName Exact organization name used to reconcile TeemIP IPv4 addresses.
         * @return void
         */
        public static function setContext(array $rows, string $name, int $customerOrg, int $provider, int $ipOrg, string $ipOrgName): void
        {
            self::$input[static::FAMILY] = array_column($rows, null, 'primary_key');
            parent::setSnapshot([], $name);
            self::$ipOrg = $ipOrg;
            self::$ipOrgName = $ipOrgName;
            self::$customerOrg = $customerOrg;
            self::$provider = $provider;
        }

        /**
         * Wait for NIC placement before adding verified NIC observations to the shared hosts.
         *
         * @param int $iMaxChunkSize Maximum number of rows per Base chunk, or zero for the Base default.
         * @return bool True after recording the chunk size for deferred staging.
         */
        protected function collectSource($iMaxChunkSize = 0): bool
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
        protected function synchronizeSource($iMaxChunkSize = 0): bool
        {
            if ($this->chunkSize === null) {
                throw new RuntimeException('Shared host synchronization requires a fresh provider inventory.');
            }
            $rows = self::$input[static::FAMILY];
            $this->nicSubnets = NetworkIpSources::includeNicHosts(static::FAMILY, $rows);
            if (static::FAMILY === 4) {
                foreach ($rows as $key => $row) {
                    $row['org_id'] = $row['ipconfig_id'] = self::$ipOrgName;
                    $rows[$key] = $row;
                }
            }
            $this->setPreparedRows(array_values($rows));
            if (!parent::collectSource($this->chunkSize)) {
                throw new RuntimeException('Could not stage shared network hosts.');
            }
            try {
                $synchronized = parent::synchronizeSource($iMaxChunkSize);
                if ($synchronized && $this->iSourceId !== null) {
                    foreach (array_keys($this->placedReservations) as $ip) {
                        \BRIonosReservedIpv4StatusCollector::placed($ip);
                    }
                }
                return $synchronized;
            } catch (RuntimeException $error) {
                if ($this->nicSubnets === []) {
                    throw $error;
                }
                throw new RuntimeException("Shared IPv".static::FAMILY." host synchronization failed. "
                    . 'NIC assignments for this run were preserved. Replay a complete inventory after resolving the native error.',
                    previous: $error);
            }
        }

        /**
         * Return the raw scope and host key until the Base resolves the subnet.
         *
         * @param array<string,mixed> $row Source column values indexed by attribute code.
         * @return string|null Address-space scope and host literal prior to native placement.
         */
        protected function replicaKey(array $row): ?string
        {
            $scope = explode('/', $row['primary_key'], 2)[0];
            return $scope . '/' . $row['ip'];
        }

        /**
         * Wait for a complete address-family inventory before first use.
         *
         * @return bool True when host placement and the family's source inventory are both complete.
         */
        protected function canCreateSource(): bool
        {
            return !$this->placementIncomplete && NetworkIpSources::complete(static::FAMILY);
        }

        /**
         * Existing sources can import verified host observations independently of a rejected scope.
         *
         * @param list<array<string,mixed>> $rows Validated synchronization rows for this source.
         * @return bool True for an accepted host row or a complete empty family snapshot.
         */
        protected function hasRowsToSynchronize(array $rows): bool
        {
            if ($rows === []) {
                return NetworkIpSources::complete(static::FAMILY);
            }
            foreach ($rows as $row) {
                if (isset($this->nicSubnets[$row['primary_key']]) || NetworkIpSources::acceptsHost($row['primary_key'])) {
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
            return dirname(__DIR__) . '/json/NatIpv' . static::FAMILY . 'Collector.json';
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
            $this->seen = $this->clouds = $this->placedReservations = [];
            $this->placementIncomplete = false;
        }

        /**
         * Give observations resolving to one TeemIP address a single native replica.
         *
         * @param list<mixed> $aLineData Ordered Base CSV header or data cells, updated in place.
         * @param int $iLineIndex CSV row index. Zero identifies the header.
         * @return void
         * @throws \IgnoredRowException If the host is a duplicate or an optional, reserved or VPN-only observation must be withheld.
         * @throws \RuntimeException If required placement fails or one IPv4 host has conflicting subnet assignments.
         */
        protected function ProcessLineBeforeSynchro(&$aLineData, $iLineIndex): void
        {
            if ($iLineIndex === 0) {
                $this->columns = array_flip($aLineData);
                return;
            }
            $org = self::$ipOrg;
            $scope = explode('/', $aLineData[$this->columns['primary_key']], 2)[0];
            $ip = $aLineData[$this->columns['ip']];
            $key = "$scope/$ip";
            if (!isset($this->nicSubnets[$key]) && !NetworkIpSources::acceptsHost($key)) {
                throw new IgnoredRowException('The VPN inventories requesting this host failed reference validation.');
            }
            $subnet = $this->nicSubnets[$key] ?? null;
            if ($subnet === null) {
                $private = $scope !== 'public';
                try {
                    $cloudId = $private ? ($this->clouds[$scope] ??= NetworkLookup::cloud(self::$customerOrg, self::$provider, $scope)) : 0;
                    $subnet = NetworkIpSources::subnetId($cloudId, $ip, $private);
                } catch (RuntimeException $error) {
                    $this->placementIncomplete = true;
                    $consumer = NetworkIpSources::optionalHostConsumer($key);
                    if ($consumer !== null) {
                        throw new IgnoredRowException("Cannot place $consumer host $ip in Cloud $scope. " . $error->getMessage());
                    }
                    $block = NetworkIpSources::reservation($scope, $ip);
                    if ($block === null) {
                        throw $error;
                    }
                    $message = "Cannot place IPv4 reservation $block member $ip. " . $error->getMessage();
                    \Utils::Log(LOG_WARNING, $message);
                    throw new IgnoredRowException($message);
                }
            }
            if (NetworkIpSources::reservation($scope, $ip) !== null) {
                $this->placedReservations[$ip] = true;
            }
            $key = static::FAMILY === 4 ? "$org/$ip" : "$org/$subnet/$ip";
            if (isset($this->seen[$key])) {
                if ($this->seen[$key] !== $subnet) {
                    throw new RuntimeException("Conflicting subnet assignments for IPv4 address $ip.");
                }
                throw new IgnoredRowException('Host already staged in the same TeemIP subnet.');
            }
            $this->seen[$key] = $subnet;
            if (isset($this->nicSubnets["$scope/$ip"])) {
                $aLineData[$this->columns['ip']] = NicSync::hostText($ip);
            }
            $aLineData[$this->columns['subnet_id']] = static::FAMILY === 4 && $subnet === 0 ? '' : $subnet;
            $aLineData[$this->columns['primary_key']] = $key;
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
     */
    final class BRIonosNatIpv6Collector extends \BR\IonosCloud\Collector\NetworkIpCollector
    {
        protected const FAMILY = 6;
    }
}
