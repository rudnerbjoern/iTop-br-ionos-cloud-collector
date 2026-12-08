<?php

declare(strict_types=1);

namespace BR\IonosCloud\Collector {
    require_once __DIR__ . '/AlbRoutingInventory.php';
    require_once __DIR__ . '/NetworkInventoryCollector.php';

    /** Bind the validated snapshots to the corresponding native synchronization sources. */
    final class AlbRoutingSources
    {
        /** Configure rules and member endpoints independently of their parent CI sources. */
        public static function setContext(array $rules, array $httpRules, array $members, string $scope, int $org,
            int $provider, bool $ipam): void
        {
            foreach ($rules as &$rule) {
                unset($rule['httpRules']);
            }
            unset($rule);
            foreach ($httpRules as &$action) {
                $action['conditions_format'] = 'text';
                $action['redirect_location_format'] = 'text';
            }
            unset($action);
            \BRIonosAlbForwardingRuleCollector::configure($rules, "IONOS ALB forwarding rules - $scope", $org, $provider, $ipam);
            \BRIonosAlbHttpRuleCollector::configure($httpRules, "IONOS ALB HTTP rules - $scope", $org, $provider, $ipam);
            \BRIonosAlbTargetGroupMemberCollector::setContext($members, "IONOS ALB target group members - $scope", $org, $provider, $ipam);
        }
    }
}

namespace {
    use BR\IonosCloud\Collector\InventorySyncCollector;
    use BR\IonosCloud\Collector\IpFacts;
    use BR\IonosCloud\Collector\NetworkInventoryCollector;
    use BR\IonosCloud\Collector\NetworkIpSources;
    use BR\IonosCloud\Collector\NetworkLookup;
    use BR\IonosCloud\Collector\TeemIpHostQueries;

    /** Synchronize each listener through the same address assignments as a managed NLB. */
    final class BRIonosAlbForwardingRuleCollector extends NetworkInventoryCollector
    {
        protected const DEFINITION = 'AlbForwardingRuleCollector';
        protected const PARENT = 'load_balancer_id';
        protected const IDENTITY = 'provider_resource_id';
        protected const COMPLETE_FULL_LOAD = true;

        /** Select the reported address assignment under its own ALB in either deployment profile. */
        protected function resolveReferences(array &$row, int $cloud, array $path): void
        {
            $owner = $this->resource('CloudApplicationLoadBalancer', $cloud, $path[1]);
            $address = IpFacts::parse($row['listener_address_id']);
            if ($address === null || $address['prefix'] !== null) {
                throw new RuntimeException('Invalid ALB listener address.');
            }
            $ip = $address['address'];
            $family = 'IPv' . $address['family'] . 'Address';
            [$field, $literal] = TeemIpHostQueries::fieldAndValue($address);
            $oql = self::$ipam
                ? "SELECT CloudNetworkLoadBalancerListenerAddress AS a JOIN $family AS h ON a.ipaddress_id = h.id WHERE a.load_balancer_id = $owner AND h.$field = '$literal'"
                : "SELECT CloudNetworkLoadBalancerListenerAddress WHERE load_balancer_id = $owner AND address = '$ip'";
            $row['load_balancer_id'] = $owner;
            $row['listener_address_id'] = $this->ids["listener/$owner/$ip"] ??= NetworkLookup::id($oql);
        }
    }

    /** Synchronize named HTTP rules and allow native expiry of actions confirmed absent. */
    final class BRIonosAlbHttpRuleCollector extends NetworkInventoryCollector
    {
        protected const DEFINITION = 'AlbHttpRuleCollector';
        protected const PARENT = 'forwarding_rule_id';
        protected const IDENTITY = 'name';
        protected const COMPLETE_FULL_LOAD = true;

        /** Parent and case-preserved name determine identity independently of application order. */
        protected function replicaKey(array $row): ?string
        {
            return $row['forwarding_rule_id'] . '/' . hash('sha256', $row['name']);
        }

        /** Native staging accepts SQL NULL for an unused integer and for unreported conditions. */
        public function AttributeIsNullified($sAttCode): bool
        {
            return in_array($sAttCode, ['conditions', 'status_code'], true) || parent::AttributeIsNullified($sAttCode);
        }

        /** Resolve the composite forwarding-rule parent after the listener source has run. */
        protected function resolveReferences(array &$row, int $cloud, array $path): void
        {
            $owner = $this->resource('CloudApplicationLoadBalancer', $cloud, $path[1]);
            $uuid = $path[2] ?? '';
            if (!self::isVdcId($uuid)) {
                throw new RuntimeException('Invalid parent UUID on ALB HTTP rule.');
            }
            $row['forwarding_rule_id'] = $this->ids["rule/$owner/$uuid"] ??= NetworkLookup::id(
                "SELECT CloudApplicationLoadBalancerForwardingRule WHERE load_balancer_id = $owner AND provider_resource_id = '$uuid'"
            );
        }
    }

    /** Synchronize configured members after every private target has an unambiguous placement. */
    final class BRIonosAlbTargetGroupMemberCollector extends InventorySyncCollector
    {
        protected const COMPLETE_FULL_LOAD = true;
        private static bool $ipam;
        private static int $org;
        private static int $provider;
        /** @var array<string,array> Member observations indexed by immutable replica key for IPAM placement. */
        private static array $members;
        /** @var array<string,int> Positive address IDs verified before any native member full load. */
        private array $hostIds = [];
        private array $columns = [];

        /** Let iTop skip the maintenance field when the provider omits it. */
        public function AttributeIsNullified($sAttCode): bool
        {
            return $sAttCode === 'maintenance_enabled' || parent::AttributeIsNullified($sAttCode);
        }

        /** Separate native CSV attributes from the backend networks observed by the provider. */
        public static function setContext(array $rows, string $name, int $org, int $provider, bool $ipam): void
        {
            self::$org = $org;
            self::$provider = $provider;
            self::$ipam = $ipam;
            self::$members = array_column($rows, null, 'primary_key');
            foreach ($rows as &$row) {
                unset($row['network'], $row['warning']);
            }
            unset($row);
            parent::setSnapshot($rows, $name);
        }

        /** Use the installed literal or IPAM field in the source definition. */
        public function GetSynchroDataSourceDefinitionFile(): string
        {
            return dirname(__DIR__) . '/json/AlbTargetGroupMemberCollector' . (self::$ipam ? 'TeemIp' : '') . '.json';
        }

        /** One service endpoint per group; changes to weight or maintenance keep its identity. */
        protected function replicaKey(array $row): ?string
        {
            return $row['target_group_id'] . '/' . $row[self::$ipam ? 'ipaddress_id' : 'address'] . '/' . $row['port'];
        }

        /** Resolve all placements before importing any chunk of this source with native deletion. */
        protected function synchronizeSource($iMaxChunkSize = 0): bool
        {
            if (self::$ipam && !$this->prepareHosts()) {
                return true;
            }
            return parent::synchronizeSource($iMaxChunkSize);
        }

        /** Keep the previous assignments when any member lacks a verified placement. */
        private function prepareHosts(): bool
        {
            $this->hostIds = [];
            $clouds = $hosts = [];
            $complete = true;
            foreach (self::$members as $key => $row) {
                try {
                    if ($row['warning'] !== null) {
                        throw new RuntimeException($row['warning']);
                    }
                    $scope = $row['network'];
                    $ip = $row['ipaddress_id'];
                    [$vdc] = explode('/', $scope, 2);
                    $private = $vdc !== 'public';
                    $cloud = $private ? ($clouds[$vdc] ??= NetworkLookup::cloud(self::$org, self::$provider, $vdc)) : 0;
                    $host = $hosts["$scope/$ip"] ??= $this->resolveMemberHost($scope, $cloud, $ip, $private);
                    $this->hostIds[$key] = $host;
                } catch (RuntimeException $error) {
                    Utils::Log(LOG_WARNING, "Preserving ALB target group assignments: group {$row['target_group_id']},"
                        . " IP {$row['ipaddress_id']}, port {$row['port']}: " . $error->getMessage());
                    $complete = false;
                }
            }
            return $complete;
        }

        /** Reject an address positively assigned to a different LAN in the same VDC. */
        private function resolveMemberHost(string $scope, int $cloud, string $ip, bool $private): int
        {
            [$vdc] = explode('/', $scope, 2);
            NetworkIpSources::assertServiceHostScope($vdc, $ip);
            $host = NetworkIpSources::hostId($cloud, $ip, $private);
            if (!$private) {
                return $host;
            }
            [, $lanNumber] = explode('/', $scope, 2);
            if (!preg_match('/^[1-9][0-9]*$/D', $lanNumber)) {
                throw new RuntimeException('Invalid backend LAN number.');
            }
            $lan = NetworkLookup::id("SELECT CloudLan WHERE cloud_id = $cloud AND provider_resource_id = '$lanNumber'");
            $family = str_contains($ip, ':') ? 'IPv6Address' : 'IPv4Address';
            $subnet = NetworkLookup::value("SELECT $family WHERE id = $host", 'subnet_id');
            if ($subnet === null) {
                throw new RuntimeException('Cannot verify the target address subnet.');
            }
            if ($subnet !== 0) {
                $backend = "SELECT IPSubnet AS s JOIN lnkCloudLanToIPSubnet AS l ON l.ipsubnet_id = s.id WHERE l.cloudlan_id = $lan";
                $linked = 'SELECT IPSubnet AS sn JOIN lnkCloudLanToIPSubnet AS ls ON ls.ipsubnet_id = sn.id';
                NetworkLookup::id("SELECT IPSubnet WHERE id = $subnet AND (id IN ($backend) OR id NOT IN ($linked))");
            }
            return $host;
        }

        /** Replace the address in the raw CSV only in the bridge profile. */
        protected function MustProcessBeforeSynchro(): bool
        {
            return self::$ipam;
        }

        /** Use the exact host previously verified for this backend context. */
        protected function ProcessLineBeforeSynchro(&$aLineData, $iLineIndex): void
        {
            if ($iLineIndex === 0) {
                $this->columns = array_flip($aLineData);
                return;
            }
            $key = $aLineData[$this->columns['primary_key']];
            $aLineData[$this->columns['ipaddress_id']] = $this->hostIds[$key];
        }
    }
}
