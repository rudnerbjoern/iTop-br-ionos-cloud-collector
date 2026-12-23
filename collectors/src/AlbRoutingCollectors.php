<?php

/**
 * Synchronize application listeners, HTTP routing rules and target groups.
 *
 * @copyright   Copyright (C) 2026 Björn Rudner
 * @license     https://www.gnu.org/licenses/gpl-3.0.en.html
 */

declare(strict_types=1);

namespace BR\IonosCloud\Collector {
    require_once __DIR__.'/AlbRoutingInventory.php';
    require_once __DIR__.'/NetworkInventoryCollector.php';

    /**
     * Native source configuration for application load balancer routing.
     *
     * Responsibilities:
     *  - Bind forwarding rule, HTTP action and target member snapshots to their native sources.
     *
     * Notes:
     *  - A target group's membership is prepared separately from the group CI.
     *
     * @since 0.3.0
     */
    final class AlbRoutingSources
    {
        /**
         * Configure rules and member endpoints independently of their parent CI sources.
         *
         * @param list<array<string,mixed>> $aRules Validated forwarding rules with their nested HTTP actions.
         * @param list<array<string,mixed>> $aHttpRules Projected HTTP actions, including their forwarding rule and
         * target group references.
         * @param list<array<string,mixed>> $aMembers Projected target group member rows.
         * @param string $sScope Customer and provider scope appended to the native source name.
         * @param int $iOrg Native organization ID owning the imported CIs.
         * @param int $iProvider Native organization ID of the cloud provider.
         * @param bool $bIpam Whether to use TeemIP address references in place of literal addresses.
         * @return void
         * @throws \RuntimeException If a source name or inventory snapshot is invalid.
         */
        public static function SetContext(
            array $aRules,
            array $aHttpRules,
            array $aMembers,
            string $sScope,
            int $iOrg,
            int $iProvider,
            bool $bIpam
        ): void {
            foreach ($aRules as &$rule) {
                unset($rule['httpRules']);
            }
            unset($rule);
            foreach ($aHttpRules as &$action) {
                $action['conditions_format'] = 'text';
                $action['redirect_location_format'] = 'text';
            }
            unset($action);
            \BRIonosAlbForwardingRuleCollector::Configure(
                $aRules,
                "IONOS ALB forwarding rules - $sScope",
                $iOrg,
                $iProvider,
                $bIpam
            );
            \BRIonosAlbHttpRuleCollector::Configure(
                $aHttpRules,
                "IONOS ALB HTTP rules - $sScope",
                $iOrg,
                $iProvider,
                $bIpam
            );
            \BRIonosAlbTargetGroupMemberCollector::SetContext(
                $aMembers,
                "IONOS ALB target group members - $sScope",
                $iOrg,
                $iProvider,
                $bIpam
            );
        }
    }
}

namespace {
    use BR\IonosCloud\Collector\Diagnostics;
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
     *
     * @since 0.3.0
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
         * @param array<array-key, mixed> $aRow Forwarding rule row whose listener and balancer references are replaced
         *     in place.
         * @param int $iCloud Native ID of the owning Cloud.
         * @param array<array-key, mixed> $aPath Components of the provider-scoped replica key.
         * @return void
         * @throws \RuntimeException The listener address is invalid or its assignment cannot be resolved on the parent
         *     balancer.
         */
        protected function ResolveReferences(array &$aRow, int $iCloud, array $aPath): void
        {
            $owner = $this->Resource('CloudApplicationLoadBalancer', $iCloud, $aPath[1]);
            $address = IpFacts::Parse($aRow['listener_address_id']);
            if ($address === null || $address['prefix'] !== null) {
                throw new RuntimeException('Invalid ALB listener address.');
            }
            $ip = $address['address'];
            $family = 'IPv'.$address['family'].'Address';
            [$field, $literal] = TeemIpHostQueries::FieldAndValue($address);
            $oql = self::$bIpam
                ? "SELECT CloudNetworkLoadBalancerListenerAddress AS a"
                    ." JOIN $family AS h ON a.ipaddress_id = h.id"
                    ." WHERE a.load_balancer_id = $owner AND h.$field = '$literal'"
                : "SELECT CloudNetworkLoadBalancerListenerAddress WHERE load_balancer_id = $owner AND address = '$ip'";
            $aRow['load_balancer_id'] = $owner;
            $aRow['listener_address_id'] = $this->aIds["listener/$owner/$ip"] ??= NetworkLookup::Id($oql);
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
     *
     * @since 0.3.0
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
         * @param array<array-key, mixed> $aRow HTTP action with its parent forwarding rule and case-preserved name.
         * @return string Parent replica key and a digest of the case-preserved HTTP rule name.
         */
        protected function ReplicaKey(array $aRow): string
        {
            return $aRow['forwarding_rule_id'].'/'.hash('sha256', $aRow['name']);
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
         * @param array<array-key, mixed> $aRow HTTP action row whose forwarding rule reference is replaced in place.
         * @param int $iCloud Native ID of the owning Cloud.
         * @param array<array-key, mixed> $aPath Components of the provider-scoped replica key.
         * @return void
         * @throws \RuntimeException The parent UUID is invalid or the native forwarding rule cannot be resolved.
         */
        protected function ResolveReferences(array &$aRow, int $iCloud, array $aPath): void
        {
            $owner = $this->Resource('CloudApplicationLoadBalancer', $iCloud, $aPath[1]);
            $uuid = $aPath[2] ?? '';
            if (!self::IsVdcId($uuid)) {
                throw new RuntimeException('Invalid parent UUID on ALB HTTP rule.');
            }
            $aRow['forwarding_rule_id'] = $this->aIds["rule/$owner/$uuid"] ??= NetworkLookup::Id(
                "SELECT CloudApplicationLoadBalancerForwardingRule"
                    ." WHERE load_balancer_id = $owner AND provider_resource_id = '$uuid'"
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
     *
     * @since 0.3.0
     */
    final class BRIonosAlbTargetGroupMemberCollector extends InventorySyncCollector
    {
        protected const COMPLETE_FULL_LOAD = true;
        private static bool $bIpam;
        private static int $iOrg;
        private static int $iProvider;
        /**
         * @var array<string,array<array-key, mixed>> Member observations indexed by immutable replica key for IPAM
         *     placement.
          */
        private static array $aMembers;
        /** @var array<string,int> Positive address IDs verified before any native member full load. */
        private array $aHostIds = [];
        /** @var array<string,int> */
        private array $aColumns = [];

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
         * @param list<array<string,mixed>> $aRows Validated rows for this synchronization source.
         * @param string $sName Full name of the native synchronization source.
         * @param int $iOrg Native organization ID owning the imported CIs.
         * @param int $iProvider Native organization ID of the cloud provider.
         * @param bool $bIpam Whether to use TeemIP address references in place of literal addresses.
         * @return void
         * @throws \RuntimeException If a source name or inventory snapshot is invalid.
         */
        public static function SetContext(array $aRows, string $sName, int $iOrg, int $iProvider, bool $bIpam): void
        {
            self::$iOrg = $iOrg;
            self::$iProvider = $iProvider;
            self::$bIpam = $bIpam;
            self::$aMembers = array_column($aRows, null, 'primary_key');
            foreach ($aRows as &$row) {
                unset($row['network'], $row['warning']);
            }
            unset($row);
            parent::SetSnapshot($aRows, $sName);
        }

        /**
         * Use the installed literal or IPAM field in the source definition.
         *
         * @return string Path to the membership source definition for the installed address model.
         */
        public function GetSynchroDataSourceDefinitionFile(): string
        {
            return dirname(__DIR__).'/json/AlbTargetGroupMemberCollector'.(self::$bIpam ? 'TeemIp' : '').'.json';
        }

        /**
         * One service endpoint per group; changes to weight or maintenance keep its identity.
         *
         * @param array<array-key, mixed> $aRow Member row with its group, port and installed address representation.
         * @return string Target group, host and port combined into the member replica key.
         */
        protected function ReplicaKey(array $aRow): string
        {
            return $aRow['target_group_id'].'/'.$aRow[self::$bIpam ? 'ipaddress_id' : 'address'].'/'.$aRow['port'];
        }

        /**
         * Resolve all placements before importing any chunk of this source with native deletion.
         *
         * @param int $iMaxChunkSize Maximum rows per CSV chunk. Zero requests an unbounded chunk.
         * @return bool True when unresolved member placement withholds the load, otherwise the native synchronization
         *     result.
         */
        protected function SynchronizeSource($iMaxChunkSize = 0): bool
        {
            if (self::$bIpam && !$this->PrepareHosts()) {
                return true;
            }
            return parent::SynchronizeSource($iMaxChunkSize);
        }

        /**
         * Keep the previous assignments when any member lacks a verified placement.
         *
         * @return bool True if every target member has a verified host placement.
         */
        private function PrepareHosts(): bool
        {
            $this->aHostIds = [];
            $clouds = $hosts = [];
            $complete = true;
            foreach (self::$aMembers as $key => $row) {
                try {
                    if ($row['warning'] !== null) {
                        throw new RuntimeException($row['warning']);
                    }
                    $scope = $row['network'];
                    $ip = $row['ipaddress_id'];
                    [$vdc] = explode('/', $scope, 2);
                    $private = $vdc !== 'public';
                    $cloud = $private ? ($clouds[$vdc] ??= NetworkLookup::Cloud(
                        self::$iOrg,
                        self::$iProvider,
                        $vdc
                    )) : 0;
                    $host = $hosts["$scope/$ip"] ??= $this->ResolveMemberHost($scope, $cloud, $ip, $private);
                    $this->aHostIds[$key] = $host;
                } catch (RuntimeException $error) {
                    Diagnostics::Warning("Preserving ALB target group assignments: group {$row['target_group_id']},"
                        ." IP {$row['ipaddress_id']}, port {$row['port']}: ".$error->getMessage());
                    $complete = false;
                }
            }
            return $complete;
        }

        /**
         * Reject an address positively assigned to a different LAN in the same VDC.
         *
         * @param string $sScope Public address scope or VDC UUID and backend LAN number.
         * @param int $iCloud Native ID of the owning Cloud.
         * @param string $sIp Canonical host address from the provider inventory.
         * @param bool $bPrivate Whether the address must be checked in its VDC and backend LAN.
         * @return int ID of the verified TeemIP address object.
         * @throws \RuntimeException The host, backend LAN or subnet placement is missing, ambiguous or inconsistent.
         */
        private function ResolveMemberHost(string $sScope, int $iCloud, string $sIp, bool $bPrivate): int
        {
            [$vdc] = explode('/', $sScope, 2);
            NetworkIpSources::AssertServiceHostScope($vdc, $sIp);
            $host = NetworkIpSources::HostId($iCloud, $sIp, $bPrivate);
            if (!$bPrivate) {
                return $host;
            }
            [, $lanNumber] = explode('/', $sScope, 2);
            if (!preg_match('/^[1-9][0-9]*$/D', $lanNumber)) {
                throw new RuntimeException('Invalid backend LAN number.');
            }
            $lan = NetworkLookup::Id(
                "SELECT CloudLan WHERE cloud_id = $iCloud AND provider_resource_id = '$lanNumber'"
            );
            $family = str_contains($sIp, ':') ? 'IPv6Address' : 'IPv4Address';
            $subnet = NetworkLookup::Value("SELECT $family WHERE id = $host", 'subnet_id');
            if ($subnet === null) {
                throw new RuntimeException('Cannot verify the target address subnet.');
            }
            if ($subnet !== 0) {
                $backend = "SELECT IPSubnet AS s JOIN lnkCloudLanToIPSubnet AS l ON l.ipsubnet_id ="
                    ." s.id WHERE l.cloudlan_id = $lan";
                $linked = 'SELECT IPSubnet AS sn JOIN lnkCloudLanToIPSubnet AS ls ON ls.ipsubnet_id = sn.id';
                NetworkLookup::Id("SELECT IPSubnet WHERE id = $subnet AND (id IN ($backend) OR id NOT IN ($linked))");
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
            return self::$bIpam;
        }

        /**
         * Use the exact host previously verified for this backend context.
         *
         * @param array<array-key, mixed> $aLineData Ordered member CSV cells. The host column is replaced with the
         *     verified ID.
         * @param int $iLineIndex Zero-based row index in this chunk. Index zero is the header.
         * @return void
         */
        protected function ProcessLineBeforeSynchro(&$aLineData, $iLineIndex): void
        {
            if ($iLineIndex === 0) {
                $this->aColumns = array_flip($aLineData);
                return;
            }
            $key = $aLineData[$this->aColumns['primary_key']];
            $aLineData[$this->aColumns['ipaddress_id']] = $this->aHostIds[$key];
        }
    }
}
