<?php

declare(strict_types=1);

namespace BR\IonosCloud\Collector;

use RuntimeException;
use Utils;

require_once __DIR__ . '/CheckedTargetRead.php';
require_once __DIR__ . '/TeemIpHostQueries.php';
require_once __DIR__ . '/VmInventory.php';

/** Resolve the NIC source and its per-family host and assignment sources in dependency order. */
final class NicSync
{
    private ?array $placed = null;
    private array $addressPlans = [];
    private array $linkSourceIds = [];

    /**
     * @param array|null $observations A complete NIC placement inventory, or null when it could not be established.
     * @param array<int,bool> $nativeLinks Enabled TeemIP assignment sources by family.
     */
    public function __construct(
        private readonly CheckedTargetRead $read,
        private readonly ?array $observations,
        private readonly ?string $inventoryError,
        private readonly int $org,
        private readonly int $provider,
        private readonly int $ipOrg,
        private readonly array $nativeLinks,
    ) {
    }

    public function setLinkSourceId(int $family, int $id): void
    {
        $this->linkSourceIds[$family] = $id;
    }

    /** Verify all placements and the source's native replica bindings before staging the first NIC. */
    public function placementRows(int $sourceId, bool $useIpam = false): ?array
    {
        if ($this->observations === null) {
            Utils::Log(LOG_WARNING, $this->inventoryError ?? 'NIC inventory unavailable.');
            return null;
        }
        try {
            $clouds = $vms = $lans = $placed = $rows = [];
            $prior = $this->priorInterfaces($sourceId);
            foreach ($this->observations as $id => $nic) {
                $cloud = $nic['cloud'];
                $server = $nic['server'];
                $number = $nic['lan'];
                $cloudId = $clouds[$cloud] ??= $this->read->uniqueId('Cloud', "SELECT Cloud WHERE org_id = {$this->org}"
                    . " AND provider_id = {$this->provider} AND provider_resource_id = '$cloud'", 'Cloud ' . $cloud);
                $vm = $vms[$cloudId][$server] ??= $this->read->uniqueId('VirtualMachine', 'SELECT VirtualMachine'
                    . " WHERE virtualhost_id = $cloudId AND org_id = {$this->org} AND provider_resource_id = '$server'",
                    "VM $server for NIC $id");
                $lan = $lans[$cloudId][$number] ??= $this->read->uniqueId('CloudLan', 'SELECT CloudLan'
                    . " WHERE cloud_id = $cloudId AND org_id = {$this->org} AND provider_resource_id = '$number'",
                    "LAN $number for NIC $id");
                $candidates = $this->read->objects('LogicalInterface', $this->interfaceQuery($id), [
                    'virtualmachine_id', 'cloud_lan_id',
                ]);
                $interfaceId = array_key_first($candidates);
                if (count($candidates) > 1 || ($interfaceId !== null
                        && CheckedTargetRead::id($candidates[$interfaceId]['virtualmachine_id']) !== $vm)
                    || (isset($prior[$id]) && $prior[$id] !== $interfaceId)) {
                    throw new RuntimeException("Conflicting prior placement for NIC $id on VM $server.");
                }
                if ($interfaceId !== null && $this->read->objects('SynchroReplica', 'SELECT SynchroReplica'
                        . " WHERE dest_class = 'LogicalInterface' AND dest_id = $interfaceId AND sync_source_id != $sourceId"
                        . " AND status IN ('synchronized', 'modified')") !== []) {
                    throw new RuntimeException("NIC $id is managed by another synchronization source.");
                }
                $placed[$id] = $nic + ['cloud_id' => $cloudId, 'virtualmachine_id' => $vm, 'cloud_lan_id' => $lan];
                $row = [
                    'primary_key' => $id, 'virtualmachine_id' => $vm, 'provider_resource_id' => $id, 'cloud_lan_id' => $lan,
                    'name' => $nic['name'], 'macaddress' => $nic['mac'],
                ];
                if (!$useIpam) {
                    $ipv4 = $nic['hosts'][4];
                    if ($ipv4 === null) {
                        Utils::Log(LOG_WARNING, "NIC $id has an omitted or malformed IPv4 host array.");
                    }
                    $row['ipaddress'] = $ipv4 === null ? null : (array_key_first($ipv4) ?? '');
                }
                $rows[] = $row;
            }
            $this->placed = $placed;
            return $rows;
        } catch (RuntimeException $error) {
            Utils::Log(LOG_WARNING, 'NIC placement unchanged. ' . $error->getMessage());
            return null;
        }
    }

    /** Read this NIC source's live destination bindings without inferring the staging key from a manual interface. */
    private function priorInterfaces(int $sourceId): array
    {
        if ($this->observations === []) {
            return [];
        }
        $replicas = $this->read->objects('SynchroReplica', "SELECT SynchroReplica WHERE sync_source_id = $sourceId"
            . " AND dest_class = 'LogicalInterface' AND dest_id > 0", ['dest_id']);
        $destinations = array_map(static fn (array $row): int => CheckedTargetRead::id($row['dest_id']), $replicas);
        $prior = [];
        foreach (array_chunk($destinations, 100) as $chunk) {
            $ids = implode(',', $chunk);
            $interfaces = $this->read->objects('LogicalInterface', "SELECT LogicalInterface WHERE id IN ($ids)",
                ['provider_resource_id']);
            if (count($interfaces) !== count($chunk)) {
                throw new RuntimeException('An existing NIC replica has a stale or inaccessible destination.');
            }
            foreach ($interfaces as $id => $fields) {
                $providerId = VmInventory::uuid($fields['provider_resource_id']);
                if ($providerId === null || isset($prior[$providerId]) || !in_array($id, $chunk, true)) {
                    throw new RuntimeException('An existing NIC replica has a conflicting destination identity.');
                }
                $prior[$providerId] = $id;
            }
        }
        return $prior;
    }

    private function interfaceQuery(string $providerId): string
    {
        return 'SELECT LogicalInterface AS nic JOIN VirtualMachine AS vm ON nic.virtualmachine_id = vm.id'
            . ' JOIN Cloud AS cloud ON vm.virtualhost_id = cloud.id'
            . " WHERE cloud.org_id = {$this->org} AND cloud.provider_id = {$this->provider}"
            . " AND nic.provider_resource_id = '$providerId'";
    }

    /** Provide NIC hosts to the shared TeemIP source only when the entire family's preparation is known. */
    public function hostRows(int $family, array $otherHosts): array
    {
        if (!$this->nativeLinks[$family]) {
            return [];
        }
        $addresses = $this->addresses($family);
        if ($addresses === null) {
            return [];
        }
        $requested = [];
        foreach ($otherHosts as $key) {
            [$scope, $ip] = explode('/', $key, 2);
            $requested[$ip][$scope] = true;
        }
        $rows = [];
        $otherSubnets = [];
        try {
            foreach ($addresses as &$address) {
                if (!isset($address['subnet_id'])) {
                    continue;
                }
                $scope = $address['scope'];
                $ip = $address['address'];
                if (!$address['host_exists']) {
                    foreach (array_keys($requested[$ip] ?? []) as $otherScope) {
                        if ($scope === $otherScope) {
                            continue;
                        }
                        $otherSubnets[$otherScope][$ip] ??= $this->pendingSubnet($family, $otherScope, $ip);
                        if ($otherSubnets[$otherScope][$ip] !== $address['subnet_id']) {
                            unset($address['subnet_id']);
                            $address['reason'] = 'another network source requested the host in a different address space';
                            $this->reportUnresolved($family, $address);
                            continue 2;
                        }
                    }
                }
                $rows["$scope/$ip"] = $address['subnet_id'];
            }
            unset($address);
            $this->addressPlans[$family] = $addresses;
            return $rows;
        } catch (RuntimeException $error) {
            Utils::Log(LOG_WARNING, "NIC IPv$family assignments unchanged. " . $error->getMessage());
            $this->addressPlans[$family] = null;
            return [];
        }
    }

    /** Recheck a shared NAT, NLB or VPN request before allowing a NIC to create the same host. */
    private function pendingSubnet(int $family, string $scope, string $ip): int
    {
        $private = $scope !== 'public';
        $cloudId = 0;
        if ($private) {
            if (VmInventory::uuid($scope) === null) {
                throw new RuntimeException('Invalid Cloud identity in a shared host request.');
            }
            $cloudId = $this->read->uniqueId('Cloud', "SELECT Cloud WHERE org_id = {$this->org}"
                . " AND provider_id = {$this->provider} AND provider_resource_id = '$scope'", 'shared host Cloud ' . $scope);
        }
        $resolved = $this->resolveHost($family, $cloudId, $ip, $private);
        return $resolved['subnet_id'] ?? -1;
    }

    /** Check all observed assignments for this family before supplying any rows to an affected source. */
    private function addresses(int $family): ?array
    {
        if (array_key_exists($family, $this->addressPlans)) {
            return $this->addressPlans[$family];
        }
        if ($this->placed === null) {
            return $this->addressPlans[$family] = null;
        }
        try {
            $addresses = $lookups = $newHostSubnets = [];
            foreach ($this->placed as $id => $nic) {
                if ($nic['hosts'][$family] === null) {
                    throw new RuntimeException("NIC $id has an omitted or malformed IPv$family host array.");
                }
            }
            foreach ($this->placed as $id => $nic) {
                foreach (array_keys($nic['hosts'][$family]) as $ip) {
                    $private = !$nic['public'] || !self::isPublic($ip);
                    $scope = $private ? strtolower($nic['cloud']) : 'public';
                    $row = ['nic' => $id, 'mac' => $nic['mac'], 'address' => $ip, 'scope' => $scope];
                    $row += $lookups[$scope][$ip] ??= $this->resolveHost($family, $nic['cloud_id'], $ip, $private);
                    if (isset($row['subnet_id']) && !$row['host_exists']) {
                        $newHostSubnets[$ip][$row['subnet_id']] = true;
                    }
                    $addresses[] = $row;
                }
            }
            foreach ($addresses as &$row) {
                $ip = $row['address'];
                if (isset($row['subnet_id']) && !$row['host_exists'] && count($newHostSubnets[$ip]) > 1) {
                    // TeemIP checks address uniqueness across the organization when it creates a host.
                    unset($row['subnet_id']);
                    $row['reason'] = 'host observed in different eligible TeemIP address spaces';
                }
                if (isset($row['reason'])) {
                    $this->reportUnresolved($family, $row);
                }
            }
            unset($row);
            return $this->addressPlans[$family] = $addresses;
        } catch (RuntimeException $error) {
            Utils::Log(LOG_WARNING, "NIC IPv$family assignments unchanged. " . $error->getMessage());
            return $this->addressPlans[$family] = null;
        }
    }

    private static function isPublic(string $ip): bool
    {
        $bytes = inet_pton($ip);
        $carrierPrivate = strlen($bytes) === 4 && ord($bytes[0]) === 100 && (ord($bytes[1]) & 0xc0) === 0x40;
        return !$carrierPrivate && filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false;
    }

    private function reportUnresolved(int $family, array $row): void
    {
        $prior = $this->priorLinks($family, $row['nic'], $row['address']);
        Utils::Log(LOG_WARNING, "NIC {$row['nic']} address {$row['address']}: {$row['reason']}. Last verified assignment: "
            . ($prior === [] ? 'none' : implode(', ', $prior)) . '.');
    }

    /** Resolve a shared host placement. Zero denotes a verified IPv4 address without a subnet. */
    public function resolveHost(int $family, int $cloud, string $ip, bool $private): array
    {
        [$hostQuery, $subnetQuery] = TeemIpHostQueries::forHost($this->ipOrg, $cloud, $ip, $private);
        $hosts = $this->read->objects("IPv{$family}Address", $hostQuery, ['subnet_id']);
        if (count($hosts) === 1) {
            $subnet = CheckedTargetRead::id(reset($hosts)['subnet_id'], !$private || $family === 4);
            if ($subnet !== 0 || $family !== 4) {
                return ['host_exists' => true, 'subnet_id' => $subnet];
            }
        }
        if (count($hosts) > 1) {
            return ['reason' => 'multiple eligible TeemIP hosts'];
        }
        $subnets = $this->read->objects("IPv{$family}Subnet", $subnetQuery);
        if (count($subnets) > 1 || ($family !== 4 && $subnets === [])) {
            return ['reason' => $subnets === [] ? 'no eligible TeemIP subnet' : 'multiple eligible TeemIP subnets'];
        }
        if ($private) {
            [$organizationHosts, $organizationSubnets] = TeemIpHostQueries::forHost($this->ipOrg, 0, $ip, false);
            if ($hosts === [] && $this->read->objects("IPv{$family}Address", $organizationHosts) !== []) {
                return ['reason' => 'host already exists outside the Cloud-linked TeemIP address space'];
            }
            // On insert TeemIP auto-selects a covering subnet anywhere in the organization.
            if ($subnets === [] && $this->read->objects('IPv4Subnet', $organizationSubnets) !== []) {
                return ['reason' => 'covering subnet exists outside the Cloud-linked TeemIP address space'];
            }
        }
        return ['host_exists' => $hosts !== [], 'subnet_id' => array_key_first($subnets) ?? 0];
    }

    /** Identify previous verified pairs only through this family's native replicas. */
    private function priorLinks(int $family, string $providerNicId, string $ip): array
    {
        $source = $this->linkSourceIds[$family];
        $links = $this->read->objects('lnkIPInterfaceToIPAddress',
            'SELECT lnkIPInterfaceToIPAddress WHERE ipinterface_id IN (' . $this->interfaceQuery($providerNicId) . ')',
            ['ipaddress_ip', 'ipaddress_id']);
        $matching = [];
        foreach ($links as $id => $link) {
            $address = IpFacts::parse($link['ipaddress_ip']);
            if ($address === null) {
                throw new RuntimeException("Cannot verify the address of native interface link $id.");
            }
            if ($address['family'] === $family && $address['address'] === $ip) {
                $matching[$id] = CheckedTargetRead::id($link['ipaddress_id']);
            }
        }
        if ($matching === []) {
            return [];
        }
        $ids = implode(',', array_keys($matching));
        $replicas = $this->read->objects('SynchroReplica', "SELECT SynchroReplica WHERE sync_source_id = $source"
            . " AND dest_class = 'lnkIPInterfaceToIPAddress' AND dest_id IN ($ids)"
            . " AND status IN ('synchronized', 'modified')", ['dest_id']);
        $result = [];
        foreach ($replicas as $replica) {
            $link = CheckedTargetRead::id($replica['dest_id']);
            if (!isset($matching[$link]) || isset($result[$link])) {
                throw new RuntimeException("Conflicting native replica for interface link $link.");
            }
            $result[$link] = "link $link to address {$matching[$link]}";
        }
        return $result;
    }

    /** Format a canonical host for TeemIP, which stores IPv6 friendly names in hexadecimal notation. */
    public static function hostText(string $address): string
    {
        if (!str_contains($address, ':') || !str_contains($address, '.')) {
            return $address;
        }
        // inet_ntop can render the final 32 bits of IPv6 as a dotted IPv4 address.
        $suffix = unpack('nhigh/nlow', substr(inet_pton($address), -4));
        $start = substr($address, 0, strrpos($address, ':') + 1);
        return $start . dechex($suffix['high']) . ':' . dechex($suffix['low']);
    }

    /** Stage provider values. iTop reconciles both external keys with its native link source. */
    public function linkRows(int $family): ?array
    {
        $addresses = $this->addressPlans[$family] ?? null;
        if ($addresses === null) {
            return null;
        }
        $rows = [];
        foreach ($addresses as $address) {
            if ($address['mac'] === null) {
                Utils::Log(LOG_WARNING, "NIC {$address['nic']} has no MAC address. NIC IPv$family assignments unchanged.");
                return null;
            }
            if (isset($address['subnet_id'])) {
                $rows[] = [
                    'primary_key' => $address['nic'] . '/' . $address['address'],
                    'ipinterface_id' => $address['mac'],
                    'ipaddress_id' => self::hostText($address['address']),
                ];
            }
        }
        return $rows;
    }
}
