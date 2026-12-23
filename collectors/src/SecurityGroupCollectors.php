<?php

/**
 * Synchronize IONOS security groups, firewall rules and direct group memberships.
 *
 * @copyright   Copyright (C) 2026 Björn Rudner
 * @license     https://www.gnu.org/licenses/gpl-3.0.en.html
 */

declare(strict_types=1);

namespace BR\IonosCloud\Collector {
    require_once __DIR__.'/CloudChildCollector.php';
    require_once __DIR__.'/SecurityGroupInventory.php';
    require_once __DIR__.'/ScopedStagingTable.php';

    /**
     * Native synchronization of observed security group relationships and firewall rules.
     *
     * Responsibilities:
     *  - Bind the complete inventory and verify both provider UUIDs of each replica.
     *
     * Notes:
     *  - iTop reconciles foreign keys using the provider UUIDs in the source row.
     *
     * @since 0.3.0
     */
    abstract class SecurityGroupChildCollector extends InventorySyncCollector
    {
        protected const COMPLETE_FULL_LOAD = true;
        protected const OWNER = 'security_group_id';
        protected const CHILD = 'provider_resource_id';

        /**
         * Assign the verified source rows for this run.
         *
         * @param list<array<string,mixed>> $aRows Rules or membership rows, after coverage checks.
         * @param string $sName Scope-qualified native source name.
         * @return void
         * @throws \RuntimeException If the source name or snapshot format is invalid.
         */
        public static function SetContext(array $aRows, string $sName): void
        {
            parent::SetSnapshot($aRows, $sName);
        }

        /**
         * Identify each rule or relationship under its actual owner.
         *
         * @param array<array-key, mixed> $aRow Native synchronization columns for one observed record.
         * @return string|null Owner and child UUID pair, or null for an invalid endpoint.
         */
        protected function ReplicaKey(array $aRow): ?string
        {
            $owner = VmInventory::Uuid($aRow[static::OWNER]);
            $child = VmInventory::Uuid($aRow[static::CHILD]);
            return $owner === null || $child === null ? null : "$owner/$child";
        }

        /**
         * Select the definition matching the concrete worker.
         *
         * @return string Absolute path of the packaged native source definition.
         */
        public function GetSynchroDataSourceDefinitionFile(): string
        {
            return dirname(__DIR__).'/json/'.substr(static::class, strlen('BRIonos')).'.json';
        }
    }

    /**
     * Common staging semantics for the two firewall rule sources.
     *
     * Responsibilities:
     *  - Preserve unreported numeric and enum fields during native synchronization.
     *
     * Notes:
     *  - A reported zero remains a valid ICMP value.
     *
     * @since 0.3.0
     */
    abstract class FirewallRuleCollector extends SecurityGroupChildCollector
    {
        /**
         * Stage the native null marker for a missing enum, port bound or ICMP field.
         *
         * @param string $sAttCode Attribute code from the native source definition.
         * @return bool Whether a missing value uses the native null marker.
         */
        public function AttributeIsNullified($sAttCode): bool
        {
            return in_array(
                $sAttCode,
                ['ip_version', 'port_range_start', 'port_range_end', 'icmp_type', 'icmp_code'],
                true
            )
                || parent::AttributeIsNullified($sAttCode);
        }
    }
}

namespace {
    use BR\IonosCloud\Collector\CloudChildCollector;
    use BR\IonosCloud\Collector\FirewallRuleCollector;
    use BR\IonosCloud\Collector\ScopedStagingTable;
    use BR\IonosCloud\Collector\SecurityGroupChildCollector;
    use BR\IonosCloud\Collector\VmInventory;

    /**
     * Native lifecycle source for security groups in a virtual datacenter.
     *
     * Responsibilities:
     *  - Publish provider-owned group attributes and resolve the owning Cloud.
     *
     * Notes:
     *  - A complete inventory drives obsolescence and reactivation through the native source.
     *
     * @since 0.3.0
     */
    final class BRIonosSecurityGroupCollector extends CloudChildCollector
    {
        protected const COMPLETE_FULL_LOAD = true;
        public const LABEL = 'IONOS security groups';

        /**
         * Keep the group replica stable across renames and membership changes.
         *
         * @param array<array-key, mixed> $aRow Group row carrying the VDC and group UUIDs.
         * @return string|null Group UUID or null if either identity is invalid.
         */
        protected function ReplicaKey(array $aRow): ?string
        {
            return self::IsVdcId($aRow['cloud_id']) ? VmInventory::Uuid($aRow['provider_resource_id']) : null;
        }

        /**
         * Locate the native group source shared by both installation profiles.
         *
         * @return string Absolute path of the group source definition.
         */
        public function GetSynchroDataSourceDefinitionFile(): string
        {
            return dirname(__DIR__).'/json/SecurityGroupCollector.json';
        }
    }

    /**
     * Native synchronization source for group-owned rules.
     *
     * Responsibilities:
     *  - Stage group-owned rules with provider UUIDs for native reconciliation.
     *
     * Notes:
     *  - Rules reference the group that defines them.
     *
     * @since 0.3.0
     */
    final class BRIonosSecurityGroupRuleCollector extends FirewallRuleCollector
    {
        public const LABEL = 'IONOS security group rules';
    }

    /**
     * Native synchronization source for per-interface rules.
     *
     * Responsibilities:
     *  - Stage per-interface rules with provider UUIDs for native reconciliation.
     *
     * Notes:
     *  - Each rule references its owning interface.
     *
     * @since 0.3.0
     */
    final class BRIonosNicFirewallRuleCollector extends FirewallRuleCollector
    {
        protected const OWNER = 'logicalinterface_id';
        public const LABEL = 'IONOS NIC firewall rules';
    }

    /**
     * Native synchronization source for VM group assignments.
     *
     * Responsibilities:
     *  - Stage VM group assignments with provider UUIDs for native reconciliation.
     *
     * Notes:
     *  - A VM assignment is independent of every interface on that VM.
     *
     * @since 0.3.0
     */
    final class BRIonosSecurityGroupVmCollector extends SecurityGroupChildCollector
    {
        use ScopedStagingTable;

        protected const CHILD = 'virtualmachine_id';
        public const LABEL = 'IONOS security group VM memberships';
    }

    /**
     * Native synchronization source for NIC group assignments.
     *
     * Responsibilities:
     *  - Stage NIC group assignments with provider UUIDs for native reconciliation.
     *
     * Notes:
     *  - Only explicitly reported NIC membership is eligible.
     *
     * @since 0.3.0
     */
    final class BRIonosSecurityGroupNicCollector extends SecurityGroupChildCollector
    {
        use ScopedStagingTable;

        protected const CHILD = 'logicalinterface_id';
        public const LABEL = 'IONOS security group NIC memberships';
    }
}
