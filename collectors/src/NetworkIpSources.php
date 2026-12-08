<?php

declare(strict_types=1);

namespace BR\IonosCloud\Collector {
    use IgnoredRowException;
    use RuntimeException;

    require_once __DIR__ . '/NetworkLookup.php';
    require_once __DIR__ . '/VpnTargetScopes.php';
    require_once __DIR__ . '/TeemIpHostQueries.php';
    require_once __DIR__ . '/InventorySyncCollector.php';
    require_once __DIR__ . '/ReservedIpv4StatusCollector.php';

    /** Prepare shared TeemIP hosts before gateway and load balancer sources reference their native IDs. */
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
        private static NicSync $nics;
        private static int $ipOrg;
        /** @var array<string,string> Reservation UUID indexed by its public IPv4 address. */
        private static array $reservations = [];

        /**
         * @param list<array> $gateways Validated NAT gateways.
         * @param list<array> $balancers Validated network load balancers.
         * @param list<array> $vpnGateways Validated VPN gateways and their regional API collections.
         * @param array<string,string> $enabled Configured launch flags by collector name.
         * @param int $customerOrg Owner of the Cloud used for private network placement.
         * @param int $ipOrg TeemIP address and subnet owner for both address families.
         * @param list<array> $nfsClusters Observed NFS cluster endpoints in their Cloud address space.
         * @param list<array> $databaseServices Observed database services with a scoped host address.
         * @param list<array> $albBalancers Application load balancers with their scoped listener and backend hosts.
         * @param list<array{scope:string, ip:string}> $albMemberHosts Public or VDC-scoped ALB member hosts.
         * @param list<array> $classicBalancers Classic balancer IPv4 endpoints in the current inventory.
         * @param list<array> $nlbTargets Validated target membership rows in their backend VDC address scope.
         * @param array $reservations Validated reservation blocks with tri-state usage by canonical public IPv4.
         */
        public static function setContext(
            array $gateways, array $balancers, string $sourceScope, int $customerOrg, int $provider, int $ipOrg, string $ipOrgName,
            bool $ipv6, array $enabled, array $vpnGateways, NicSync $nics, array $reservations = [], array $databaseServices = [], array $nlbTargets = [],
            array $classicBalancers = [], array $albBalancers = [], array $albMemberHosts = [], array $nfsClusters = []
        ): void {
            self::$nics = $nics;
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

        /** Identify hosts whose consumers can handle a missing scoped address independently. */
        public static function optionalHostConsumer(string $key): ?string
        {
            return self::$optionalHosts[$key] ?? null;
        }

        /** Return the owning block for placement diagnostics and final status reconciliation. */
        public static function reservation(string $scope, string $ip): ?string
        {
            return $scope === 'public' ? (self::$reservations[$ip] ?? null) : null;
        }

        /** Group repeated hosts by their source address space before resolving the TeemIP subnet. */
        private static function add(array &$hosts, string $scope, string $ip, int $ipOrg): void
        {
            $scope = strtolower($scope);
            $family = str_contains($ip, ':') ? 6 : 4;
            $key = "$scope/$ip";
            $hosts[$family][$key] = self::hostRow($scope, $ip, $ipOrg);
        }

        private static function hostRow(string $scope, string $ip, int $ipOrg): array
        {
            return [
                'primary_key' => "$scope/$ip", 'org_id' => $ipOrg, 'subnet_id' => $scope, 'ip' => $ip, 'status' => 'allocated',
            ];
        }

        /** A shared host remains eligible if any independently valid source observed it. */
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

        /** Include NICs whose host and subnet lookups completed after native interface placement. */
        public static function includeNicHosts(int $family, array &$hosts): array
        {
            $otherHosts = array_filter(array_keys($hosts), static fn (string $key): bool => self::acceptsHost($key)
                && !in_array(self::optionalHostConsumer($key), ['application load balancer', 'managed NFS'], true));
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

        /** Check conflicting address spaces before assigning an existing TeemIP IPv4 host. */
        public static function assertServiceHostScope(string $scope, string $ip): void
        {
            if (isset(self::$ambiguousHosts["$scope/$ip"])) {
                throw new RuntimeException("IPv4 host $ip was observed in multiple address spaces, including $scope.");
            }
        }

        /** Identify a synchronized host in the organization or the Cloud's private address space. */
        public static function hostId(int $cloudId, string $host, bool $private): int
        {
            [$hostQuery] = TeemIpHostQueries::forHost(self::$ipOrg, $cloudId, $host, $private);
            return NetworkLookup::id($hostQuery);
        }

        /** Resolve an eligible subnet or return zero for IPv4 after a complete lookup confirms no subnet. */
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

    /** Stage IP addresses and resolve their network context after the Cloud import has run. */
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

        /** @param list<array> $rows Canonical IP addresses with their provider network scope. */
        public static function setContext(array $rows, string $name, int $customerOrg, int $provider, int $ipOrg, string $ipOrgName): void
        {
            self::$input[static::FAMILY] = array_column($rows, null, 'primary_key');
            parent::setSnapshot([], $name);
            self::$ipOrg = $ipOrg;
            self::$ipOrgName = $ipOrgName;
            self::$customerOrg = $customerOrg;
            self::$provider = $provider;
        }

        /** Wait for NIC placement before adding verified NIC observations to the shared hosts. */
        protected function collectSource($iMaxChunkSize = 0): bool
        {
            $this->chunkSize = (int) $iMaxChunkSize;
            return true;
        }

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
                return parent::synchronizeSource($iMaxChunkSize);
            } catch (RuntimeException $error) {
                if ($this->nicSubnets === []) {
                    throw $error;
                }
                throw new RuntimeException("Shared IPv".static::FAMILY." host synchronization failed. "
                    . 'NIC assignments for this run were preserved. Replay a complete inventory after resolving the native error.',
                    previous: $error);
            }
        }

        /** Return the raw scope and host key until the Base resolves the subnet. */
        protected function replicaKey(array $row): ?string
        {
            $scope = explode('/', $row['primary_key'], 2)[0];
            return $scope . '/' . $row['ip'];
        }

        /** Skip native execution if only rejected VPN inventories requested this family's hosts. */
        protected function hasRowsToSynchronize(array $rows): bool
        {
            foreach ($rows as $row) {
                if (isset($this->nicSubnets[$row['primary_key']]) || NetworkIpSources::acceptsHost($row['primary_key'])) {
                    return true;
                }
            }
            return false;
        }

        /** Select the host definition for the concrete address family. */
        public function GetSynchroDataSourceDefinitionFile(): string
        {
            return dirname(__DIR__) . '/json/NatIpv' . static::FAMILY . 'Collector.json';
        }

        /** Resolve native subnet identities before uploading any chunks. */
        protected function MustProcessBeforeSynchro(): bool
        {
            return true;
        }

        /** Start a fresh deduplication set shared across this run's CSV chunks. */
        protected function InitProcessBeforeSynchro(): void
        {
            $this->seen = $this->clouds = [];
        }

        /** Give observations resolving to one TeemIP address a single native replica. */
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
                \BRIonosReservedIpv4StatusCollector::placed($ip);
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
    /** Native TeemIP IPv4 host source. */
    final class BRIonosNatIpv4Collector extends \BR\IonosCloud\Collector\NetworkIpCollector
    {
        protected const FAMILY = 4;
    }

    /** Native TeemIP IPv6 host source. */
    final class BRIonosNatIpv6Collector extends \BR\IonosCloud\Collector\NetworkIpCollector
    {
        protected const FAMILY = 6;
    }
}
