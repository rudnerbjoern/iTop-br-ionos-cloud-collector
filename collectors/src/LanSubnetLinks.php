<?php

/**
 * Resolve the two scoped parents of each LAN subnet assignment after native subnet synchronization.
 *
 * @copyright   Copyright (C) 2026 Björn Rudner
 * @license     https://www.gnu.org/licenses/gpl-3.0.en.html
 */

declare(strict_types=1);

namespace BR\IonosCloud\Collector;

use Closure;
use RuntimeException;

require_once __DIR__.'/CheckedTargetRead.php';
require_once __DIR__.'/TeemIpHostQueries.php';

/**
 * Resolution of native LAN and subnet endpoints for the bridge link sources.
 *
 * Responsibilities:
 * - Resolve LANs and their matching subnets and prepare one family's assignment rows.
 *
 * Notes:
 * - Subnet lookups use the configured address organization and the VDC's linked address space.
 *
 * @since 0.3.0
 */
final class LanSubnetLinks
{
    /**
     * Use customer-owned LANs and subnets from the configured IP address organization.
     *
     * @param int $iCustomer Native organization ID owning the Cloud LANs.
     * @param int $iIpOrg Native organization ID owning the TeemIP addresses and subnets.
     * @param Closure(string):int $resolveCloud Resolve a provider VDC UUID to its native Cloud ID.
     * @param CheckedTargetRead $read Validated native query reader for network objects and replica bindings.
     * @return void
     */
    public function __construct(
        private readonly int $iCustomer,
        private readonly int $iIpOrg,
        private readonly Closure $resolveCloud,
        private readonly CheckedTargetRead $read
    ) {
    }

    /**
     * Build one address family's full load from complete VDC/LAN pages.
     * An explicit null withdraws the prefix. Omission or uncertain placement preserves previous pairs.
     *
     * @param int $iFamily IP address family, either 4 or 6.
     * @param int $iSource Native source ID whose existing assignments may be retained.
     * @param array<string,list<array<array-key, mixed>>> $aLans Complete projected LANs grouped by VDC UUID.
     * @param array<string,array<int|string,array<string,mixed>>> $aPlacements IPv4 networks accepted by the preceding
     *     subnet source.
     * @param callable(string):void $warn Receives a diagnostic when a candidate cannot be placed.
     * @param callable(string):void $error Receives technical lookup failures while other LANs are considered.
     * @return list<array<array-key, mixed>> Native link rows.
     * @throws \RuntimeException A required Cloud, LAN or prior replica binding cannot be verified.
     */
    public function Rows(
        int $iFamily,
        int $iSource,
        array $aLans,
        array $aPlacements,
        callable $warn,
        callable $error
    ): array {
        $rows = $uncertain = [];
        $field = "ipv{$iFamily}CidrBlock";
        foreach ($aLans as $uuid => $items) {
            $cloud = null;
            foreach ($items as $item) {
                $id = CheckedTargetRead::Id($item['id'] ?? null);
                $properties = $item['attributes'];
                if (array_key_exists($field, $properties) && $properties[$field] === null) {
                    continue;
                }
                $cloud ??= ($this->resolveCloud)($uuid);
                $lan = $this->read->UniqueId('CloudLan', "SELECT CloudLan WHERE cloud_id = $cloud"
                    ." AND org_id = {$this->iCustomer} AND provider_resource_id = '$id'", "LAN $id in VDC $uuid");
                if (!array_key_exists($field, $properties)) {
                    $uncertain[$lan] = true;
                    continue;
                }
                try {
                    if ($iFamily === 4) {
                        $placed = $aPlacements[$uuid][$id] ?? null;
                        if ($placed === null) {
                            // The IPv4 subnet phase has already reported the placement problem.
                            $uncertain[$lan] = true;
                            continue;
                        }
                        $query = "SELECT IPv4Subnet WHERE org_id = {$this->iIpOrg} AND block_id = {$placed['block_id']}"
                            ." AND ip = '{$placed['ip']}' AND mask = '{$placed['mask']}'";
                    } else {
                        $query = $this->Ipv6Query($cloud, $properties[$field]);
                    }
                    $candidates = $this->read->Objects("IPv{$iFamily}Subnet", $query);
                    if (count($candidates) !== 1) {
                        $warn("LAN $id in VDC $uuid: IPv$iFamily prefix {$properties[$field]} has "
                            .count($candidates).' eligible subnets. Previous LAN assignments retained.');
                        $uncertain[$lan] = true;
                        continue;
                    }
                    $row = self::Row($lan, array_key_first($candidates));
                    $rows[$row['primary_key']] = $row;
                } catch (RuntimeException $exception) {
                    $uncertain[$lan] = true;
                    $error("Cannot resolve IPv$iFamily subnet for LAN $id in VDC $uuid: ".$exception->getMessage());
                }
            }
        }
        if ($iSource > 0 && $uncertain !== []) {
            $rows += $this->Retained($iSource, $uncertain);
        }
        return array_values($rows);
    }

    /**
     * Find only an existing exact IPv6 LAN network within the owning VDC's linked address space.
     *
     * @param int $iCloud Native ID of the owning Cloud.
     * @param mixed $Raw Reported IPv6 LAN prefix, expected to be an aligned /64.
     * @return string OQL selecting the matching /64 in the Cloud's linked address space.
     * @throws \RuntimeException The reported LAN prefix is not an aligned IPv6 /64.
     */
    private function Ipv6Query(int $iCloud, mixed $Raw): string
    {
        $host = IpFacts::Parse($Raw);
        if (
            $host === null || $host['family'] !== 6 || $host['prefix'] !== 64
            || ($bytes = inet_pton($host['address'])) === false
                || substr($bytes, 8) !== str_repeat("\0", 8)
        ) {
            throw new RuntimeException('Invalid IPv6 LAN network; expected an aligned /64.');
        }
        [, $literal] = TeemIpHostQueries::FieldAndValue($host);
        $scope = TeemIpHostQueries::SubnetScope($this->iIpOrg, $iCloud, true, 's');
        return "SELECT IPv6Subnet AS s WHERE $scope AND s.ip_text = '$literal' AND s.mask = '64'";
    }

    /**
     * Carry forward only this source's bound pairs for LANs whose provider assignment remains unknown.
     *
     * @param int $iSource Native source ID whose existing assignments may be retained.
     * @param array<array-key, mixed> $aUncertain Set of native LAN IDs whose reported assignment could not be verified.
     * @return array<string,array<array-key, mixed>> Previously bound pairs indexed by their link replica key.
     * @throws \RuntimeException A retained replica is bound to an invalid or conflicting link destination.
     */
    private function Retained(int $iSource, array $aUncertain): array
    {
        $rows = [];
        foreach (array_chunk(array_keys($aUncertain), 100) as $lans) {
            $lanIds = implode(',', $lans);
            $links = $this->read->Objects(
                'lnkCloudLanToIPSubnet',
                "SELECT lnkCloudLanToIPSubnet WHERE cloudlan_id IN ($lanIds)",
                ['cloudlan_id', 'ipsubnet_id']
            );
            foreach (array_chunk($links, 100, true) as $candidates) {
                $ids = implode(',', array_keys($candidates));
                $replicas = $this->read->Objects(
                    'SynchroReplica',
                    "SELECT SynchroReplica WHERE sync_source_id = $iSource"
                        ." AND dest_class = 'lnkCloudLanToIPSubnet' AND dest_id IN ($ids)"
                        ." AND status IN ('synchronized', 'modified')",
                    ['dest_id']
                );
                foreach ($replicas as $replica) {
                    $destination = CheckedTargetRead::Id($replica['dest_id']);
                    $link = $candidates[$destination] ?? throw new RuntimeException(
                        'Unexpected LAN subnet replica destination.'
                    );
                    $lan = CheckedTargetRead::Id($link['cloudlan_id']);
                    $row = self::Row($lan, CheckedTargetRead::Id($link['ipsubnet_id']));
                    if (!isset($aUncertain[$lan]) || isset($rows[$row['primary_key']])) {
                        throw new RuntimeException('Conflicting native LAN subnet replica.');
                    }
                    $rows[$row['primary_key']] = $row;
                }
            }
        }
        return $rows;
    }

    /**
     * Use the exact resolved endpoints as the native link and replica identity.
     *
     * @param int $iLan Native ID of the Cloud LAN.
     * @param int $iSubnet Native ID of the TeemIP subnet.
     * @return array{primary_key:string,cloudlan_id:int,ipsubnet_id:int} Native endpoint pair and its replica key.
     */
    private static function Row(int $iLan, int $iSubnet): array
    {
        return ['primary_key' => "$iLan/$iSubnet", 'cloudlan_id' => $iLan, 'ipsubnet_id' => $iSubnet];
    }
}
