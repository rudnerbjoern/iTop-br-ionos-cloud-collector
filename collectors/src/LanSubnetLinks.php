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

require_once __DIR__ . '/CheckedTargetRead.php';
require_once __DIR__ . '/TeemIpHostQueries.php';

/**
 * Resolution of native LAN and subnet endpoints for the bridge link sources.
 *
 * Responsibilities:
 *  - Resolve LANs and their matching subnets and prepare one family's assignment rows.
 *
 * Notes:
 *  - Subnet lookups use the configured address organization and the VDC's linked address space.
 */
final class LanSubnetLinks
{
    /**
     * Use customer-owned LANs and subnets from the configured IP address organization.
     *
     * @param int $customer Native organization ID owning the Cloud LANs.
     * @param int $ipOrg Native organization ID owning the TeemIP addresses and subnets.
     * @param Closure(string):int $resolveCloud Resolve a provider VDC UUID to its native Cloud ID.
     * @param CheckedTargetRead $read Validated native query reader for network objects and replica bindings.
     * @return void
     */
    public function __construct(private readonly int $customer, private readonly int $ipOrg,
        private readonly Closure $resolveCloud, private readonly CheckedTargetRead $read)
    {
    }

    /**
     * Build one address family's full load from complete VDC/LAN pages.
     * An explicit null withdraws the prefix. Omission or uncertain placement preserves previous pairs.
     *
     * @param int $family IP address family, either 4 or 6.
     * @param int $source Native source ID whose existing assignments may be retained.
     * @param array<string,list<array>> $lans Complete projected LANs grouped by VDC UUID.
     * @param array<string,array<string,array>> $placements IPv4 networks accepted by the preceding subnet source.
     * @param callable(string):void $warn Receives a diagnostic when a candidate cannot be placed.
     * @param callable(string):void $error Receives technical lookup failures while other LANs are considered.
     * @return list<array> Native link rows.
     * @throws \RuntimeException A required Cloud, LAN or prior replica binding cannot be verified.
     */
    public function rows(int $family, int $source, array $lans, array $placements, callable $warn, callable $error): array
    {
        $rows = $uncertain = [];
        $field = "ipv{$family}CidrBlock";
        foreach ($lans as $uuid => $items) {
            $cloud = null;
            foreach ($items as $item) {
                $id = CheckedTargetRead::id($item['id'] ?? null);
                $properties = $item['attributes'];
                if (array_key_exists($field, $properties) && $properties[$field] === null) {
                    continue;
                }
                $cloud ??= ($this->resolveCloud)($uuid);
                $lan = $this->read->uniqueId('CloudLan', "SELECT CloudLan WHERE cloud_id = $cloud"
                    . " AND org_id = {$this->customer} AND provider_resource_id = '$id'", "LAN $id in VDC $uuid");
                if (!array_key_exists($field, $properties)) {
                    $uncertain[$lan] = true;
                    continue;
                }
                try {
                    if ($family === 4) {
                        $placed = $placements[$uuid][$id] ?? null;
                        if ($placed === null) {
                            // The IPv4 subnet phase has already reported the placement problem.
                            $uncertain[$lan] = true;
                            continue;
                        }
                        $query = "SELECT IPv4Subnet WHERE org_id = {$this->ipOrg} AND block_id = {$placed['block_id']}"
                            . " AND ip = '{$placed['ip']}' AND mask = '{$placed['mask']}'";
                    } else {
                        $query = $this->ipv6Query($cloud, $properties[$field]);
                    }
                    $candidates = $this->read->objects("IPv{$family}Subnet", $query);
                    if (count($candidates) !== 1) {
                        $warn("LAN $id in VDC $uuid: IPv$family prefix {$properties[$field]} has "
                            . count($candidates) . ' eligible subnets. Previous LAN assignments retained.');
                        $uncertain[$lan] = true;
                        continue;
                    }
                    $row = self::row($lan, array_key_first($candidates));
                    $rows[$row['primary_key']] = $row;
                } catch (RuntimeException $exception) {
                    $uncertain[$lan] = true;
                    $error("Cannot resolve IPv$family subnet for LAN $id in VDC $uuid: " . $exception->getMessage());
                }
            }
        }
        if ($source > 0 && $uncertain !== []) {
            $rows += $this->retained($source, $uncertain);
        }
        return array_values($rows);
    }

    /**
     * Find only an existing exact IPv6 LAN network within the owning VDC's linked address space.
     *
     * @param int $cloud Native ID of the owning Cloud.
     * @param mixed $raw Reported IPv6 LAN prefix, expected to be an aligned /64.
     * @return string OQL selecting the matching /64 in the Cloud's linked address space.
     * @throws \RuntimeException The reported LAN prefix is not an aligned IPv6 /64.
     */
    private function ipv6Query(int $cloud, mixed $raw): string
    {
        $host = IpFacts::parse($raw);
        if ($host === null || $host['family'] !== 6 || $host['prefix'] !== 64
            || substr(inet_pton($host['address']), 8) !== str_repeat("\0", 8)) {
            throw new RuntimeException('Invalid IPv6 LAN network; expected an aligned /64.');
        }
        [, $literal] = TeemIpHostQueries::fieldAndValue($host);
        $scope = TeemIpHostQueries::subnetScope($this->ipOrg, $cloud, true, 's');
        return "SELECT IPv6Subnet AS s WHERE $scope AND s.ip_text = '$literal' AND s.mask = '64'";
    }

    /**
     * Carry forward only this source's bound pairs for LANs whose provider assignment remains unknown.
     *
     * @param int $source Native source ID whose existing assignments may be retained.
     * @param array $uncertain Set of native LAN IDs whose reported assignment could not be verified.
     * @return array<string,array> Previously bound pairs indexed by their link replica key.
     * @throws \RuntimeException A retained replica is bound to an invalid or conflicting link destination.
     */
    private function retained(int $source, array $uncertain): array
    {
        $rows = [];
        foreach (array_chunk(array_keys($uncertain), 100) as $lans) {
            $lanIds = implode(',', $lans);
            $links = $this->read->objects('lnkCloudLanToIPSubnet',
                "SELECT lnkCloudLanToIPSubnet WHERE cloudlan_id IN ($lanIds)", ['cloudlan_id', 'ipsubnet_id']);
            foreach (array_chunk($links, 100, true) as $candidates) {
                $ids = implode(',', array_keys($candidates));
                $replicas = $this->read->objects('SynchroReplica', "SELECT SynchroReplica WHERE sync_source_id = $source"
                    . " AND dest_class = 'lnkCloudLanToIPSubnet' AND dest_id IN ($ids)"
                    . " AND status IN ('synchronized', 'modified')", ['dest_id']);
                foreach ($replicas as $replica) {
                    $destination = CheckedTargetRead::id($replica['dest_id']);
                    $link = $candidates[$destination] ?? throw new RuntimeException('Unexpected LAN subnet replica destination.');
                    $lan = CheckedTargetRead::id($link['cloudlan_id']);
                    $row = self::row($lan, CheckedTargetRead::id($link['ipsubnet_id']));
                    if (!isset($uncertain[$lan]) || isset($rows[$row['primary_key']])) {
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
     * @param int $lan Native ID of the Cloud LAN.
     * @param int $subnet Native ID of the TeemIP subnet.
     * @return array{primary_key:string,cloudlan_id:int,ipsubnet_id:int} Native endpoint pair and its replica key.
     */
    private static function row(int $lan, int $subnet): array
    {
        return ['primary_key' => "$lan/$subnet", 'cloudlan_id' => $lan, 'ipsubnet_id' => $subnet];
    }
}
