<?php

/**
 * Synchronize classic load balancers with the address field installed in this profile.
 *
 * @copyright   Copyright (C) 2026 Björn Rudner
 * @license     https://www.gnu.org/licenses/gpl-3.0.en.html
 */

declare(strict_types=1);

use BR\IonosCloud\Collector\CloudChildCollector;
use BR\IonosCloud\Collector\InventorySyncCollector;
use BR\IonosCloud\Collector\NetworkIpSources;
use BR\IonosCloud\Collector\IpFacts;
use BR\IonosCloud\Collector\ScopedStagingTable;
use BR\IonosCloud\Collector\VmInventory;

require_once __DIR__.'/CloudChildCollector.php';
require_once __DIR__.'/ClassicLoadBalancerInventory.php';
require_once __DIR__.'/ScopedStagingTable.php';

/**
 * Native source for Classic Load Balancer CIs.
 *
 * Responsibilities:
 * - Stage classic load balancers and select the address column installed in iTop.
 *
 * Notes:
 * - The balancer UUID remains the replica key across address changes.
 *
 * @since 0.3.0
 */
final class BRIonosClassicLoadBalancerCollector extends CloudChildCollector
{
    protected const COMPLETE_FULL_LOAD = true;
    private static bool $bIpam = false;
    /** @var array<string,int> */
    private array $aColumns = [];

    /**
     * Select one address representation for this installation.
     *
     * @param bool $bIpam Whether to use TeemIP address references in place of literal addresses.
     * @return void
     */
    public static function UseIpam(bool $bIpam): void
    {
        self::$bIpam = $bIpam;
    }

    /**
     * Replace the literal address column with the bridge field before Base validates the snapshot.
     *
     * @param list<array<string,mixed>> $aRows Classic load balancer rows carrying the provider VDC UUID.
     * @param string $sSourceName Full name of the native synchronization source.
     * @param Closure(string):int $resolveCloud Resolve a provider VDC UUID to its native Cloud ID.
     * @param string|null $error Coverage failure to report during synchronization, or null for a verified snapshot.
     * @return void
     * @throws \RuntimeException If a source name or inventory snapshot is invalid.
     */
    public static function SetContext(
        array $aRows,
        string $sSourceName,
        Closure $resolveCloud,
        ?string $error = null
    ): void {
        if (self::$bIpam) {
            foreach ($aRows as &$row) {
                $row['ip_address_id'] = $row['ip_address'];
                unset($row['ip_address']);
            }
            unset($row);
        }
        parent::SetContext($aRows, $sSourceName, $resolveCloud, $error);
    }

    /**
     * Use the provider UUID as the stable replica key.
     *
     * @param array<array-key, mixed> $aRow Classic load balancer row with the owning VDC and resource UUIDs.
     * @return string|null Balancer UUID, or null when the VDC or resource identity is invalid.
     */
    protected function ReplicaKey(array $aRow): ?string
    {
        return self::IsVdcId($aRow['cloud_id']) ? VmInventory::Uuid($aRow['provider_resource_id']) : null;
    }

    /**
     * Preserve earlier values for omitted properties. A confirmed empty IP clears the address.
     *
     * @param string $sAttCode Native attribute code being written to staging.
     * @return bool True for the IP, DHCP or inherited attributes that use the Base null marker.
     */
    public function AttributeIsNullified($sAttCode): bool
    {
        return in_array(
            $sAttCode,
            ['ip_address', 'ip_address_id', 'dhcp'],
            true
        ) || parent::AttributeIsNullified($sAttCode);
    }

    /**
     * Resolve the owning Cloud and the installed bridge's scoped IPv4 host before staging.
     *
     * @param array<array-key, mixed> $aLineData Ordered CSV cells, updated in place before native synchronization.
     * @param int $iLineIndex Zero-based row index in this chunk. Index zero is the header.
     * @return void
     * @throws \RuntimeException The Cloud or the required TeemIP address cannot be resolved unambiguously.
     */
    protected function ProcessLineBeforeSynchro(&$aLineData, $iLineIndex): void
    {
        parent::ProcessLineBeforeSynchro($aLineData, $iLineIndex);
        if (!self::$bIpam) {
            return;
        }
        if ($iLineIndex === 0) {
            $this->aColumns = array_flip($aLineData);
            return;
        }
        $column = $this->aColumns['ip_address_id'];
        $address = $aLineData[$column];
        if ($address !== '' && $address !== NULL_VALUE) {
            $aLineData[$column] = NetworkIpSources::HostId(
                (int) $aLineData[$this->aColumns['cloud_id']],
                $address,
                !IpFacts::IsPublic($address)
            );
        }
    }

    /**
     * Select the native source definition for the installed address representation.
     *
     * @return string Path to the plain or TeemIP classic balancer source definition.
     */
    public function GetSynchroDataSourceDefinitionFile(): string
    {
        $profile = self::$bIpam ? 'TeemIp' : '';
        return dirname(__DIR__).'/json/ClassicLoadBalancerCollector'.$profile.'.json';
    }
}

/**
 * Native membership source for Classic Load Balancer interfaces.
 *
 * Responsibilities:
 * - Stage pairs of balancer and NIC UUIDs for native reconciliation.
 *
 * Notes:
 * - The staging table name is scoped to the source. Changes to a NIC's display fields preserve membership identity.
 *
 * @since 0.3.0
 */
final class BRIonosClassicLoadBalancerNicCollector extends InventorySyncCollector
{
    use ScopedStagingTable;

    protected const COMPLETE_FULL_LOAD = true;

    /**
     * Bind only the verified membership snapshot to the native relationship source.
     *
     * @param list<array<string,mixed>> $aRows Verified pairs of balancer UUID and NIC UUID.
     * @param string $sName Full name of the native synchronization source.
     * @param string|null $error Coverage failure to report during synchronization, or null for a verified snapshot.
     * @return void
     * @throws \RuntimeException If a source name or inventory snapshot is invalid.
     */
    public static function SetContext(array $aRows, string $sName, ?string $error = null): void
    {
        parent::SetSnapshot($aRows, $sName, $error);
    }

    /**
     * Identify the membership independently of mutable NIC or balancer details.
     *
     * @param array<array-key, mixed> $aRow Attachment row with the load balancer and NIC UUIDs.
     * @return string|null Balancer and NIC UUID pair, or null when either identifier is invalid.
     */
    protected function ReplicaKey(array $aRow): ?string
    {
        $balancer = VmInventory::Uuid($aRow['load_balancer_id']);
        $nic = VmInventory::Uuid($aRow['logicalinterface_id']);
        return $balancer === null || $nic === null ? null : "$balancer/$nic";
    }

    /**
     * Locate the neutral many-to-many link source definition.
     *
     * @return string Path to the classic balancer NIC membership definition.
     */
    public function GetSynchroDataSourceDefinitionFile(): string
    {
        return dirname(__DIR__).'/json/ClassicLoadBalancerNicCollector.json';
    }
}
