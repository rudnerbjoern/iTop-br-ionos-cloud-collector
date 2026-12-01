<?php

declare(strict_types=1);

namespace BR\IonosCloud\Collector {
    use IgnoredRowException;
    use RuntimeException;

    require_once __DIR__ . '/NetworkLookup.php';
    require_once __DIR__ . '/VpnTargetScopes.php';
    require_once __DIR__ . '/TeemIpHostQueries.php';
    require_once __DIR__ . '/InventorySyncCollector.php';

    /** Prepare shared TeemIP hosts before gateway and load balancer sources reference their native IDs. */
    final class NetworkIpSources
    {
        /** @var array<string,array<string,true>> Regional VPN collections requesting a host absent from NAT/NLB inventory. */
        private static array $vpnOnly = [];
        private static NicSync $nics;
        private static int $org;

        /**
         * @param list<array> $gateways Validated NAT gateways.
         * @param list<array> $balancers Validated network load balancers.
         * @param list<array> $vpnGateways Validated VPN gateways and their regional API collections.
         * @param array<string,string> $enabled Configured launch flags by collector name.
         */
        public static function setContext(
            array $gateways, array $balancers, string $sourceScope, int $org, int $provider, bool $ipv6, array $enabled,
            array $vpnGateways, NicSync $nics
        ): void {
            self::$nics = $nics;
            self::$org = $org;
            $hosts = [4 => [], 6 => []];
            foreach ($gateways as $gateway) {
                foreach ($gateway['public_ips'] as $ip) {
                    self::add($hosts, 'public', $ip, $org);
                }
                foreach ($gateway['lans'] as $lan) {
                    foreach ($lan['addresses'] as $address) {
                        self::add($hosts, $gateway['cloud_resource_id'], $address['address'], $org);
                    }
                }
            }
            foreach ($balancers as $balancer) {
                $cloud = $balancer['cloud_resource_id'];
                if (($enabled['BRIonosNlbListenerAddressCollector'] ?? 'no') === 'yes') {
                    $scope = $balancer['listener_public'] ? 'public' : $cloud;
                    foreach (array_keys($balancer['listener_ips']) as $host) {
                        self::add($hosts, $scope, $host, $org);
                    }
                }
                if (($enabled['BRIonosNlbBackendAddressCollector'] ?? 'no') === 'yes') {
                    foreach (array_keys($balancer['backend_ips']) as $host) {
                        self::add($hosts, $cloud, $host, $org);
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
                        self::add($hosts, $scope, $ip, $org);
                    }
                }
            }
            \BRIonosNatIpv4Collector::setContext(array_values($hosts[4]), "IONOS NAT IPv4 addresses - $sourceScope", $provider);
            if ($ipv6) {
                \BRIonosNatIpv6Collector::setContext(array_values($hosts[6]), "IONOS NAT IPv6 addresses - $sourceScope", $provider);
            }
        }

        /** Group repeated hosts by their source address space before resolving the TeemIP subnet. */
        private static function add(array &$hosts, string $scope, string $ip, int $org): void
        {
            $scope = strtolower($scope);
            $family = str_contains($ip, ':') ? 6 : 4;
            $key = "$scope/$ip";
            $hosts[$family][$key] = self::hostRow($scope, $ip, $org);
        }

        private static function hostRow(string $scope, string $ip, int $org): array
        {
            return [
                'primary_key' => "$scope/$ip", 'org_id' => $org, 'subnet_id' => $scope, 'ip' => $ip, 'status' => 'allocated',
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
            $otherHosts = array_filter(array_keys($hosts), self::acceptsHost(...));
            $subnets = self::$nics->hostRows($family, $otherHosts);
            foreach (array_keys($subnets) as $key) {
                [$scope, $ip] = explode('/', $key, 2);
                $hosts[$key] ??= self::hostRow($scope, $ip, self::$org);
            }
            return $subnets;
        }

        /** Identify a synchronized host in the organization or the Cloud's private address space. */
        public static function hostId(int $org, int $cloudId, string $host, bool $private): int
        {
            [$hostQuery] = TeemIpHostQueries::forHost($org, $cloudId, $host, $private);
            return NetworkLookup::id($hostQuery);
        }

        /** Reuse an existing host's subnet, or require exactly one eligible subnet for a new host. */
        public static function subnetId(int $org, int $cloudId, string $ip, bool $private): int
        {
            [$hostQuery, $subnetQuery] = TeemIpHostQueries::forHost($org, $cloudId, $ip, $private, true);
            // Zero is a valid subnet reference for a pre-existing public host outside a managed subnet.
            return NetworkLookup::value($hostQuery, 'subnet_id') ?? NetworkLookup::id($subnetQuery);
        }
    }

    /** Stage IP addresses and resolve their network context after the Cloud import has run. */
    abstract class NetworkIpCollector extends InventorySyncCollector
    {
        protected const FAMILY = 0;
        private static int $provider;
        private static array $input = [];
        private ?int $chunkSize = null;
        private array $nicSubnets = [];
        private array $columns = [];
        private array $seen = [];
        private array $clouds = [];

        /** @param list<array> $rows Canonical IP addresses with their provider network scope. */
        public static function setContext(array $rows, string $name, int $provider): void
        {
            self::$input[static::FAMILY] = array_column($rows, null, 'primary_key');
            parent::setSnapshot([], $name);
            self::$provider = $provider;
        }

        /** Wait for NIC placement before adding verified NIC observations to the shared hosts. */
        public function Collect($iMaxChunkSize = 0): bool
        {
            $this->chunkSize = (int) $iMaxChunkSize;
            return true;
        }

        public function Synchronize($iMaxChunkSize = 0): bool
        {
            if ($this->chunkSize === null) {
                throw new RuntimeException('Shared host synchronization requires a fresh provider inventory.');
            }
            $rows = self::$input[static::FAMILY];
            $this->nicSubnets = NetworkIpSources::includeNicHosts(static::FAMILY, $rows);
            $this->setPreparedRows(array_values($rows));
            if (!parent::Collect($this->chunkSize)) {
                throw new RuntimeException('Could not stage shared network hosts.');
            }
            try {
                return parent::Synchronize($iMaxChunkSize);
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
            return $row['subnet_id'] . '/' . $row['ip'];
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
            return dirname(__DIR__) . '/NatIpv' . static::FAMILY . 'Collector.json';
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
            $org = (int) $aLineData[$this->columns['org_id']];
            $scope = $aLineData[$this->columns['subnet_id']];
            $ip = $aLineData[$this->columns['ip']];
            $key = "$scope/$ip";
            if (!isset($this->nicSubnets[$key]) && !NetworkIpSources::acceptsHost($key)) {
                throw new IgnoredRowException('The VPN inventories requesting this host failed reference validation.');
            }
            $subnet = $this->nicSubnets[$key] ?? null;
            if ($subnet === null) {
                $private = $scope !== 'public';
                $cloudId = $private ? ($this->clouds[$scope] ??= NetworkLookup::cloud($org, self::$provider, $scope)) : 0;
                $subnet = NetworkIpSources::subnetId($org, $cloudId, $ip, $private);
            }
            $key = "$org/$subnet/$ip";
            if (isset($this->seen[$key])) {
                throw new IgnoredRowException('Host already staged in the same TeemIP subnet.');
            }
            $this->seen[$key] = true;
            if (isset($this->nicSubnets["$scope/$ip"])) {
                $aLineData[$this->columns['ip']] = NicSync::hostText($ip);
            }
            $aLineData[$this->columns['subnet_id']] = $subnet;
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
