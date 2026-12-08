<?php

declare(strict_types=1);

use BR\IonosCloud\Collector\CloudChildCollector;
use BR\IonosCloud\Collector\InventorySyncCollector;
use BR\IonosCloud\Collector\NetworkIpSources;
use BR\IonosCloud\Collector\IpFacts;
use BR\IonosCloud\Collector\VmInventory;

require_once __DIR__ . '/CloudChildCollector.php';
require_once __DIR__ . '/ClassicLoadBalancerInventory.php';

/** Synchronize classic load balancers with the address field installed in this profile. */
final class BRIonosClassicLoadBalancerCollector extends CloudChildCollector
{
    protected const COMPLETE_FULL_LOAD = true;
    private static bool $ipam = false;
    private array $columns = [];

    /** Select one address representation for this installation. */
    public static function useIpam(bool $ipam): void
    {
        self::$ipam = $ipam;
    }

    /** Replace the literal address column with the bridge field before Base validates the snapshot. */
    public static function setContext(array $rows, string $sourceName, Closure $resolveCloud, ?string $error = null): void
    {
        if (self::$ipam) {
            foreach ($rows as &$row) {
                $row['ip_address_id'] = $row['ip_address'];
                unset($row['ip_address']);
            }
            unset($row);
        }
        parent::setContext($rows, $sourceName, $resolveCloud, $error);
    }

    /** Use the provider UUID as the stable replica key. */
    protected function replicaKey(array $row): ?string
    {
        return self::isVdcId($row['cloud_id']) ? VmInventory::uuid($row['provider_resource_id']) : null;
    }

    /** Preserve earlier values for omitted properties. A confirmed empty IP clears the address. */
    public function AttributeIsNullified($sAttCode): bool
    {
        return in_array($sAttCode, ['ip_address', 'ip_address_id', 'dhcp'], true) || parent::AttributeIsNullified($sAttCode);
    }

    /** Resolve the owning Cloud and the installed bridge's scoped IPv4 host before staging. */
    protected function ProcessLineBeforeSynchro(&$aLineData, $iLineIndex): void
    {
        parent::ProcessLineBeforeSynchro($aLineData, $iLineIndex);
        if (!self::$ipam) {
            return;
        }
        if ($iLineIndex === 0) {
            $this->columns = array_flip($aLineData);
            return;
        }
        $column = $this->columns['ip_address_id'];
        $address = $aLineData[$column];
        if ($address !== '' && $address !== NULL_VALUE) {
            $aLineData[$column] = NetworkIpSources::hostId((int) $aLineData[$this->columns['cloud_id']], $address, !IpFacts::isPublic($address));
        }
    }

    /** Select the native source definition for the installed address representation. */
    public function GetSynchroDataSourceDefinitionFile(): string
    {
        $profile = self::$ipam ? 'TeemIp' : '';
        return dirname(__DIR__) . '/json/ClassicLoadBalancerCollector' . $profile . '.json';
    }
}

/** Submit observed UUID pairs for native iTop reconciliation after both CI sources succeed. */
final class BRIonosClassicLoadBalancerNicCollector extends InventorySyncCollector
{
    protected const COMPLETE_FULL_LOAD = true;

    /** Bind only the verified membership snapshot to the native relationship source. */
    public static function setContext(array $rows, string $name, ?string $error = null): void
    {
        parent::setSnapshot($rows, $name, $error);
    }

    /** Identify the membership independently of mutable NIC or balancer details. */
    protected function replicaKey(array $row): ?string
    {
        $balancer = VmInventory::uuid($row['load_balancer_id']);
        $nic = VmInventory::uuid($row['logicalinterface_id']);
        return $balancer === null || $nic === null ? null : "$balancer/$nic";
    }

    /** Give each new source a short staging table stem, scoped by its full native source name. */
    protected function CreateSynchroDataSource($aSourceDefinition, $sComment)
    {
        $aSourceDefinition['database_table_name'] .= '_' . substr(hash('sha256', $aSourceDefinition['name']), 0, 16);
        return parent::CreateSynchroDataSource($aSourceDefinition, $sComment);
    }

    /** Keep the existing staging table when Base updates a source's configuration. */
    protected function UpdateSynchroDataSource($aSourceDefinition, $sComment)
    {
        unset($aSourceDefinition['database_table_name']);
        return parent::UpdateSynchroDataSource($aSourceDefinition, $sComment);
    }

    /** Locate the neutral many-to-many link source definition. */
    public function GetSynchroDataSourceDefinitionFile(): string
    {
        return dirname(__DIR__) . '/json/ClassicLoadBalancerNicCollector.json';
    }
}
