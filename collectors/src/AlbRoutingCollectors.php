<?php

/**
 * Synchronize application listeners, HTTP routing rules and target groups.
 *
 * @copyright   Copyright (C) 2026 Björn Rudner
 * @license     https://www.gnu.org/licenses/gpl-3.0.en.html
 */

declare(strict_types=1);

namespace BR\IonosCloud\Collector {
    require_once __DIR__ . '/AlbRoutingInventory.php';
    require_once __DIR__ . '/NetworkInventoryCollector.php';

    /**
     * Native source configuration for application load balancer routing.
     *
     * Responsibilities:
     *  - Bind forwarding rule, HTTP action and target member snapshots to their native sources.
     *
     * Notes:
     *  - A target group's membership is prepared separately from the group CI.
     */
    final class AlbRoutingSources
    {
        /**
         * Configure rules and member endpoints independently of their parent CI sources.
         *
         * @param array $rules Validated forwarding rules with their nested HTTP actions.
         * @param array $httpRules Projected HTTP actions, including their forwarding rule and target group references.
         * @param array $members Projected target group member rows.
         * @param string $scope Customer and provider scope appended to the native source name.
         * @param int $org Native organization ID owning the imported CIs.
         * @param int $provider Native organization ID of the cloud provider.
         * @param bool $ipam Whether to use TeemIP address references in place of literal addresses.
         * @return void
         */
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

    /**
     * Native source for application load balancer listeners.
     *
     * Responsibilities:
     *  - Resolve a forwarding rule's listener address on the owning application load balancer.
     *
     * Notes:
     *  - The provider rule ID identifies the rule under that balancer.
     */
    final class BRIonosAlbForwardingRuleCollector extends NetworkInventoryCollector
    {
        protected const DEFINITION = 'AlbForwardingRuleCollector';
        protected const PARENT = 'load_balancer_id';
        protected const IDENTITY = 'provider_resource_id';
        protected const COMPLETE_FULL_LOAD = true;

        /**
         * Select the reported address assignment under its own ALB in either deployment profile.
         *
         * @param array $row Forwarding rule row whose listener and balancer references are replaced in place.
         * @param int $cloud Native ID of the owning Cloud.
         * @param array $path Components of the provider-scoped replica key.
         * @return void
         * @throws \RuntimeException The listener address is invalid or its assignment cannot be resolved on the parent balancer.
         */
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

    /**
     * Native source for ordered HTTP actions on an application listener.
     *
     * Responsibilities:
     *  - Stage named HTTP actions and resolve their forwarding rule parent.
     *
     * Notes:
     *  - The case-preserved name and parent identify the action across position changes.
     */
    final class BRIonosAlbHttpRuleCollector extends NetworkInventoryCollector
    {
        protected const DEFINITION = 'AlbHttpRuleCollector';
        protected const PARENT = 'forwarding_rule_id';
        protected const IDENTITY = 'name';
        protected const COMPLETE_FULL_LOAD = true;

        /**
         * Parent and case-preserved name determine identity independently of application order.
         *
         * @param array $row HTTP action with its parent forwarding rule and case-preserved name.
         * @return string Parent replica key and a digest of the case-preserved HTTP rule name.
         */
        protected function replicaKey(array $row): ?string
        {
            return $row['forwarding_rule_id'] . '/' . hash('sha256', $row['name']);
        }

        /**
         * Native staging accepts SQL NULL for an unused integer and for unreported conditions.
         *
         * @param string $sAttCode Native attribute code being written to staging.
         * @return bool True if the Base should substitute its null marker for this attribute.
         */
        public function AttributeIsNullified($sAttCode): bool
        {
            return in_array($sAttCode, ['conditions', 'status_code'], true) || parent::AttributeIsNullified($sAttCode);
        }

        /**
         * Resolve the composite forwarding-rule parent after the listener source has run.
         *
         * @param array $row HTTP action row whose forwarding rule reference is replaced in place.
         * @param int $cloud Native ID of the owning Cloud.
         * @param array $path Components of the provider-scoped replica key.
         * @return void
         * @throws \RuntimeException The parent UUID is invalid or the native forwarding rule cannot be resolved.
         */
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

    /**
     * Native source for application load balancer target group endpoints.
     *
     * Responsibilities:
     *  - Stage group members and resolve private target hosts before a TeemIP full load.
     *
     * Notes:
     *  - Port is part of endpoint identity. A weight or maintenance change keeps the same member.
     */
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

        /**
         * Let iTop skip the maintenance field when the provider omits it.
         *
         * @param string $sAttCode Native attribute code being written to staging.
         * @return bool True when the maintenance setting or an inherited nullable field needs the null marker.
         */
        public function AttributeIsNullified($sAttCode): bool
        {
            return $sAttCode === 'maintenance_enabled' || parent::AttributeIsNullified($sAttCode);
        }

        /**
         * Separate native CSV attributes from the backend networks observed by the provider.
         *
         * @param array $rows Validated rows for this synchronization source.
         * @param string $name Full name of the native synchronization source.
         * @param int $org Native organization ID owning the imported CIs.
         * @param int $provider Native organization ID of the cloud provider.
         * @param bool $ipam Whether to use TeemIP address references in place of literal addresses.
         * @return void
         */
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

        /**
         * Use the installed literal or IPAM field in the source definition.
         *
         * @return string Path to the membership source definition for the installed address model.
         */
        public function GetSynchroDataSourceDefinitionFile(): string
        {
            return dirname(__DIR__) . '/json/AlbTargetGroupMemberCollector' . (self::$ipam ? 'TeemIp' : '') . '.json';
        }

        /**
         * One service endpoint per group; changes to weight or maintenance keep its identity.
         *
         * @param array $row Member row with its group, port and installed address representation.
         * @return string Target group, host and port combined into the member replica key.
         */
        protected function replicaKey(array $row): ?string
        {
            return $row['target_group_id'] . '/' . $row[self::$ipam ? 'ipaddress_id' : 'address'] . '/' . $row['port'];
        }

        /**
         * Resolve all placements before importing any chunk of this source with native deletion.
         *
         * @param int $iMaxChunkSize Maximum rows per CSV chunk. Zero requests an unbounded chunk.
         * @return bool True when unresolved member placement withholds the load, otherwise the native synchronization result.
         */
        protected function synchronizeSource($iMaxChunkSize = 0): bool
        {
            if (self::$ipam && !$this->prepareHosts()) {
                return true;
            }
            return parent::synchronizeSource($iMaxChunkSize);
        }

        /**
         * Keep the previous assignments when any member lacks a verified placement.
         *
         * @return bool True if every target member has a verified host placement.
         */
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

        /**
         * Reject an address positively assigned to a different LAN in the same VDC.
         *
         * @param string $scope Public address scope or VDC UUID and backend LAN number.
         * @param int $cloud Native ID of the owning Cloud.
         * @param string $ip Canonical host address from the provider inventory.
         * @param bool $private Whether the address must be checked in its VDC and backend LAN.
         * @return int ID of the verified TeemIP address object.
         * @throws \RuntimeException The host, backend LAN or subnet placement is missing, ambiguous or inconsistent.
         */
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

        /**
         * Replace the address in the raw CSV only in the bridge profile.
         *
         * @return bool True when native IP address references must replace text in the CSV.
         */
        protected function MustProcessBeforeSynchro(): bool
        {
            return self::$ipam;
        }

        /**
         * Use the exact host previously verified for this backend context.
         *
         * @param array $aLineData Ordered member CSV cells. The host column is replaced with the verified ID.
         * @param int $iLineIndex Zero-based row index in this chunk. Index zero is the header.
         * @return void
         */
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
