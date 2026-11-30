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
    private array $interfaceIds = [];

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
        private readonly array $nativeLinks,
    ) {
    }

    public function setLinkSourceId(int $family, int $id): void
    {
        $this->linkSourceIds[$family] = $id;
    }

    /** Verify all placements and the source's native replica bindings before staging the first NIC. */
    public function placementRows(int $sourceId): ?array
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
                $rows[] = [
                    'primary_key' => $id, 'virtualmachine_id' => $vm, 'provider_resource_id' => $id, 'cloud_lan_id' => $lan,
                    'name' => $nic['name'], 'macaddress' => $nic['mac'],
                ];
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

    /** Verify the expected native NIC after the placement source has synchronized it. */
    private function interfaceId(string $id, array $nic, bool $refresh = false): int
    {
        if ($refresh || !isset($this->interfaceIds[$id])) {
            $objects = $this->read->objects('LogicalInterface', $this->interfaceQuery($id), [
                'virtualmachine_id', 'cloud_lan_id',
            ]);
            $key = array_key_first($objects);
            if (count($objects) !== 1 || CheckedTargetRead::id($objects[$key]['virtualmachine_id']) !== $nic['virtualmachine_id']
                || CheckedTargetRead::id($objects[$key]['cloud_lan_id']) !== $nic['cloud_lan_id']) {
                throw new RuntimeException("NIC $id does not have its verified VM and LAN placement.");
            }
            $this->interfaceIds[$id] = $key;
        }
        return $this->interfaceIds[$id];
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
                if ($address['host_id'] === null) {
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
                foreach ($nic['hosts'][$family] as $ip => $prefix) {
                    $interface = $this->interfaceId($id, $nic);
                    $row = ['nic' => $id, 'interface_id' => $interface, 'address' => $ip, 'prefix' => $prefix];
                    if ($this->nativeLinks[$family]) {
                        $private = !$nic['public'] || !self::isPublic($ip);
                        $scope = $private ? strtolower($nic['cloud']) : 'public';
                        $row += $lookups[$scope][$ip] ??= $this->resolveHost($family, $nic['cloud_id'], $ip, $private);
                        $row['scope'] = $scope;
                        if (isset($row['subnet_id']) && $row['host_id'] === null) {
                            $newHostSubnets[$ip][$row['subnet_id']] = true;
                        }
                    }
                    $addresses[] = $row;
                }
            }
            foreach ($addresses as &$row) {
                $ip = $row['address'];
                if (isset($row['subnet_id']) && $row['host_id'] === null && count($newHostSubnets[$ip]) > 1) {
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
        $prior = $this->priorLinks($family, $row['interface_id'], $row['address']);
        Utils::Log(LOG_WARNING, "NIC {$row['nic']} address {$row['address']}: {$row['reason']}. Last verified assignment: "
            . ($prior === [] ? 'none' : implode(', ', $prior)) . '.');
    }

    /** Reuse one exact scoped host, or allow creation only in a unique eligible subnet. */
    private function resolveHost(int $family, int $cloud, string $ip, bool $private): array
    {
        [$hostQuery, $subnetQuery] = TeemIpHostQueries::forHost($this->org, $cloud, $ip, $private);
        $hosts = $this->read->objects("IPv{$family}Address", $hostQuery, ['subnet_id']);
        if (count($hosts) === 1) {
            $id = array_key_first($hosts);
            return ['host_query' => $hostQuery, 'host_id' => $id,
                'subnet_id' => CheckedTargetRead::id($hosts[$id]['subnet_id'], !$private)];
        }
        if (count($hosts) > 1) {
            return ['reason' => 'multiple eligible TeemIP hosts'];
        }
        $subnets = $this->read->objects("IPv{$family}Subnet", $subnetQuery);
        if (count($subnets) !== 1) {
            return ['reason' => $subnets === [] ? 'no eligible TeemIP subnet' : 'multiple eligible TeemIP subnets'];
        }
        if ($private) {
            [$organizationHosts] = TeemIpHostQueries::forHost($this->org, 0, $ip, false);
            if ($this->read->objects("IPv{$family}Address", $organizationHosts) !== []) {
                return ['reason' => 'host already exists outside the Cloud-linked TeemIP address space'];
            }
        }
        return ['host_query' => $hostQuery, 'host_id' => null, 'subnet_id' => array_key_first($subnets)];
    }

    /** Identify previous verified pairs only through this family's native replicas. */
    private function priorLinks(int $family, int $interface, string $ip): array
    {
        $source = $this->linkSourceIds[$family];
        $links = $this->read->objects('lnkIPInterfaceToIPAddress',
            "SELECT lnkIPInterfaceToIPAddress WHERE ipinterface_id = $interface", ['ipaddress_ip', 'ipaddress_id']);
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

    /** Resolve the exact native host endpoints established by the shared host source. */
    public function linkRows(int $family): ?array
    {
        $addresses = $this->addresses($family);
        if ($addresses === null) {
            return null;
        }
        try {
            $rows = $checkedInterfaces = [];
            foreach ($addresses as $address) {
                if (!isset($address['subnet_id'])) {
                    continue;
                }
                $hosts = $this->read->objects("IPv{$family}Address", $address['host_query'], ['subnet_id']);
                $host = array_key_first($hosts);
                if (count($hosts) !== 1 || ($address['host_id'] !== null && $address['host_id'] !== $host)
                    || CheckedTargetRead::id($hosts[$host]['subnet_id'], true) !== $address['subnet_id']) {
                    throw new RuntimeException("TeemIP host verification changed for NIC {$address['nic']} address {$address['address']}.");
                }
                $nic = $address['interface_id'];
                $providerId = $address['nic'];
                $checkedInterfaces[$providerId] ??= $this->interfaceId($providerId, $this->placed[$providerId], true);
                if ($checkedInterfaces[$providerId] !== $nic) {
                    throw new RuntimeException("Native interface ID changed for NIC $providerId during host synchronization.");
                }
                $rows[] = ['primary_key' => "$nic/$host", 'ipinterface_id' => $nic, 'ipaddress_id' => $host,
                    'cloud_prefix_length' => (string) $address['prefix']];
            }
            return $rows;
        } catch (RuntimeException $error) {
            Utils::Log(LOG_WARNING, "NIC IPv$family assignments unchanged. " . $error->getMessage());
            $this->addressPlans[$family] = null;
            return null;
        }
    }

    /** Keep a single literal for each observed host without a resolved native assignment. */
    public function literalRows(int $family): ?array
    {
        $addresses = $this->addresses($family);
        if ($addresses === null) {
            return null;
        }
        $rows = [];
        foreach ($addresses as $address) {
            if (!isset($address['subnet_id'])) {
                $nic = $address['interface_id'];
                $ip = $address['address'];
                $rows[] = ['primary_key' => "$nic/ipv$family/$ip", 'interface_id' => $nic, 'family' => "ipv$family",
                    'address' => $ip, 'prefix_length' => (string) $address['prefix']];
            }
        }
        return $rows;
    }
}
