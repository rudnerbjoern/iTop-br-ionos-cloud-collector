<?php

/**
 * Verify IPv4 reservation import and occupancy through native iTop synchronization.
 *
 * @copyright   Copyright (C) 2026 Björn Rudner
 * @license     https://www.gnu.org/licenses/gpl-3.0.en.html
 */

declare(strict_types=1);

namespace BR\IonosCloud\Collector\Tests;

use DBObjectSearch;
use DBObjectSet;
use MetaModel;

/**
 * Find each eligible host exactly once and check its occupancy after every native link source has run.
 *
 * @param array<array-key,mixed> $aStatuses
 * @return array<array-key,mixed>
 * @throws \OQLException If iTop cannot parse the fixture query.
 * @throws \RuntimeException If a fixture check fails.
 */
function ReservationHosts(int $iOrg, array $aStatuses): array
{
    $ids = [];
    foreach ($aStatuses as $ip => $status) {
        $host = One('SELECT IPv4Address WHERE org_id = :org AND ip = :ip', ['org' => $iOrg, 'ip' => $ip]);
        $actual = $host->Get('status');
        Verify($actual === $status, "Expected reservation member $ip to be $status, got $actual.");
        $ids[$ip] = (int) $host->GetKey();
    }
    return $ids;
}

/**
 * Synchronize two noncontiguous IONOS pools and exercise native TeemIP links through attach, replay and detach.
 *
 * @throws \OQLException If iTop cannot parse the fixture query.
 * @throws \JsonException If JSON processing fails.
 * @throws \RuntimeException If a fixture check fails.
 */
function VerifyReservationImport(string $sDirectory, string $sVdc, int $iCloud, int $iOrg, bool $bBridge): void
{
    $config = "$sDirectory/conf/params.local.xml";
    $previousConfig = file_get_contents($config);
    $previousPages = file_get_contents("$sDirectory/pages.json");
    $trace = "$sDirectory/reservation-offsets";
    file_put_contents($trace, '');
    try {
        $settings = FixtureXml($previousConfig);
        $settings->ionos_page_size = '1';
        $settings->asXML($config);
        if (!$bBridge) {
            SetEndpoint($sDirectory, '/ipblocks', [], 403);
            RunCollector($sDirectory, true);
            Verify(
                file_get_contents($trace) === '',
                'A target without TeemIP must not request the reservation inventory.'
            );
            echo "Bare target skipped TeemIP reservation inventory.\n";
            return;
        }

        $ipOrg = CreateFixtureObject('Organization', ['name' => 'IP address management fixture']);
        $settings->ionos_ip_org_id = (string) $ipOrg;
        $settings->asXML($config);
        $unused = '198.51.100.7';
        $moving = '198.51.100.53';
        $manualIp = '198.51.100.73';
        $consumed = '198.51.100.91';
        $unknown = '198.51.100.11';
        $gatewayIp = '198.51.100.200';
        $orphan = '198.51.100.245';
        $privateGateway = '10.87.4.1';
        $privateNic = '10.87.4.17';
        $block = CreateFixtureBlock($ipOrg, '198.51.100.0', '198.51.100.255', 'Public reservation fixture');
        $subnet = CreateFixtureSubnet($ipOrg, $block, '198.51.100.0', '255.255.255.128', 'Public reservation subnet');
        ManualIpLink($iCloud, $subnet);
        $gatewayHost = CreateFixtureObject(
            'IPv4Address',
            ['org_id' => $ipOrg, 'ip' => $gatewayIp, 'status' => 'allocated']
        );
        // Create a manually linked host before discovery to test ownership as occupancy changes.
        $manualHost = CreateFixtureObject(
            'IPv4Address',
            ['org_id' => $ipOrg, 'ip' => $manualIp, 'subnet_id' => $subnet]
        );
        $gatewayId = '578f31e8-bba9-4cca-9e57-8da06cf1d0e3';
        $server = '0b971068-5562-4c54-ba39-0d7b6f2082e2';
        $nic = 'b7fb0856-f968-4d35-9442-ac23f5011808';
        $servers = "/datacenters/$sVdc/servers";
        $nicPath = "$servers/$server/nics";
        $nicProperties = ['name' => 'Public reservation NIC', 'mac' => '02:00:5e:10:02:01', 'lan' => 1,
            'ips' => [$privateNic], 'ipv6Ips' => []];
        SetEndpoint($sDirectory, $servers, [VmServer($server, 'Public reservation VM')]);
        SetEndpoint($sDirectory, "/datacenters/$sVdc/lans", [
            ['id' => '1', 'type' => 'lan', 'properties' => ['name' => 'Public reservation LAN', 'public' => true]],
            ['id' => '2', 'type' => 'lan', 'properties' => ['name' => 'Private gateway LAN', 'public' => false]],
        ]);
        SetEndpoint($sDirectory, $nicPath, [NicObservation($nic, $nicProperties)]);
        SetEndpoint($sDirectory, "/datacenters/$sVdc/natgateways", [['id' => $gatewayId, 'type' => 'natgateway',
            'properties' => ['name' => 'Public reservation gateway', 'publicIps' => [$gatewayIp],
                'lans' => [['id' => 2, 'gatewayIps' => [$privateGateway.'/24']]]]]]);
        RunCollector($sDirectory, true);
        $vm = (int) VmByIdentity($iCloud, $server)->GetKey();
        $interface = (int) NicObject($nic)->GetKey();
        $manualNic = CreateFixtureObject(
            'LogicalInterface',
            ['name' => 'Manual reservation NIC', 'virtualmachine_id' => $vm,
                'macaddress' => '02:00:5e:10:02:02']
        );
        $manualLink = CreateFixtureObject(
            'lnkIPInterfaceToIPAddress',
            ['ipinterface_id' => $manualNic, 'ipaddress_id' => $manualHost]
        );
        $gateway = One(
            'SELECT CloudNatGateway WHERE cloud_id = :cloud AND provider_resource_id = :id',
            ['cloud' => $iCloud, 'id' => $gatewayId]
        );
        $gatewayLookup = static fn () => One(
            'SELECT CloudNatGatewayPublicAddress WHERE nat_gateway_id = :gid AND ipaddress_id = :ip',
            ['gid' => $gateway->GetKey(), 'ip' => $gatewayHost]
        );
        Verify(
            (int) $gateway->Get('org_id') === $iOrg && (int) MetaModel::GetObject(
                'VirtualMachine',
                $vm
            )->Get('org_id') === $iOrg,
            'Cloud resources must retain their customer organization when IP ownership differs.'
        );
        $gatewayLink = (int) $gatewayLookup()->GetKey();
        Verify(
            (int) MetaModel::GetObject('IPv4Address', $gatewayHost)->Get('subnet_id') === 0,
            'The existing gateway address must be outside a managed subnet.'
        );

        $addressSpace = static function () use ($ipOrg): array {
            $counts = [];
            foreach (['IPv4Block', 'IPv4Subnet', 'IPv4Range'] as $class) {
                $query = DBObjectSearch::FromOQL("SELECT $class WHERE org_id = :org");
                $counts[$class] = (new DBObjectSet($query, [], ['org' => $ipOrg]))->Count();
            }
            return $counts;
        };
        $existingAddressSpace = $addressSpace();
        Verify(
            $existingAddressSpace === ['IPv4Block' => 1, 'IPv4Subnet' => 1, 'IPv4Range' => 0],
            'Importing private addresses with a reported prefix must preserve the fixture address space.'
        );
        $pools = [
            ['id' => 'a17fd0fd-7b6a-4b2f-9f32-ce8649d15310', 'type' => 'ipblock', 'properties' => [
                'name' => 'Public reservation west', 'location' => 'de/txl', 'size' => 6,
                'ips' => [$unused, $moving, $manualIp, $consumed, $gatewayIp, $orphan],
                'ipConsumers' => [['ip' => $consumed, 'mac' => '02:00:5e:10:02:03', 'datacenterId' => $sVdc,
                    'serverId' => $server, 'nicId' => 'ebcce426-2c40-47a5-b141-70c5e7908200']],
            ]],
            ['id' => '87d5ea03-bc72-4867-a934-d6da73833b8d', 'type' => 'ipblock', 'properties' => [
                'name' => 'Public reservation east', 'location' => 'de/fra/2', 'size' => 1, 'ips' => [$unknown],
            ]],
        ];
        SetEndpoint($sDirectory, '/ipblocks', $pools);
        file_put_contents($trace, '');
        RunCollector($sDirectory, true);
        $offsets = file($trace, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES)
            ?: throw new \RuntimeException('Missing fixture log.');
        Verify(
            in_array('0', $offsets, true) && in_array('1', $offsets, true),
            'Both IONOS reservation pages must be read.'
        );
        $statuses = [$unused => 'reserved', $moving => 'reserved', $manualIp => 'reserved', $consumed => 'allocated',
            $gatewayIp => 'allocated', $unknown => 'unassigned', $orphan => 'reserved'];
        $ids = ReservationHosts($ipOrg, $statuses);
        Verify(
            (int) MetaModel::GetObject('IPv4Address', $ids[$orphan])->Get('subnet_id') === 0,
            'A new public reservation outside all subnets must be created with its confirmed occupancy.'
        );
        $privateHosts = [];
        foreach ([$privateGateway, $privateNic] as $ip) {
            $host = One('SELECT IPv4Address WHERE org_id = :org AND ip = :ip', ['org' => $ipOrg, 'ip' => $ip]);
            Verify(
                (int) $host->Get('subnet_id') === 0,
                'Private hosts outside all subnets must be created without subnet placement.'
            );
            $privateHosts[$ip] = (int) $host->GetKey();
        }
        $lanAssignment = static fn () => One(
            'SELECT CloudNatGatewayLanAddress AS a JOIN CloudNatGatewayLan AS l'
            .' ON a.attachment_id = l.id WHERE l.nat_gateway_id = :gateway AND a.ipaddress_id = :ip',
            ['gateway' => $gateway->GetKey(), 'ip' => $privateHosts[$privateGateway]]
        );
        $privateNatLink = (int) $lanAssignment()->GetKey();
        $privateNicLink = NicAddresses($interface)[$privateNic];
        Verify(
            (int) $lanAssignment()->Get('ipaddress_id') === $privateHosts[$privateGateway]
            && $privateNicLink['host'] === $privateHosts[$privateNic],
            'The NAT attachment must reference its private host and the NIC must link to the subnetless host.'
        );
        Verify(
            $ids[$gatewayIp] === $gatewayHost && $ids[$manualIp] === $manualHost,
            'Existing public hosts must be reused.'
        );
        $linksIntact = static function () use ($gatewayLookup, $gatewayLink, $manualNic, $manualIp, $manualLink): void {
            Verify(
                (int) $gatewayLookup()->GetKey() === $gatewayLink
                && NicAddresses($manualNic)[$manualIp]['id'] === $manualLink
                && FixtureReplicas('lnkIPInterfaceToIPAddress', $manualLink)->Count() === 0,
                'The existing gateway assignment and the unmanaged interface link must survive.'
            );
        };
        $linksIntact();

        $nicProperties['ips'] = [$privateNic, $moving];
        SetEndpoint($sDirectory, $nicPath, [NicObservation($nic, $nicProperties)]);
        RunCollector($sDirectory, true);
        $statuses[$moving] = 'allocated';
        Verify(
            ReservationHosts($ipOrg, $statuses) === $ids,
            'Attaching the NIC must keep reservation member identities.'
        );
        $attachment = NicAddresses($interface)[$moving];
        Verify($attachment['host'] === $ids[$moving], 'The NIC must reference the reserved host.');
        RunCollector($sDirectory, true);
        Verify(
            ReservationHosts($ipOrg, $statuses) === $ids && NicAddresses($interface)[$moving] === $attachment,
            'A replay must preserve host and native NIC link identities.'
        );
        $linksIntact();

        $nicProperties['ips'] = [$privateNic];
        SetEndpoint($sDirectory, $nicPath, [NicObservation($nic, $nicProperties)]);
        $firstPageChanged = $pools;
        $firstPageChanged[0]['properties']['ipConsumers'] = [];
        SetEndpoint($sDirectory, '/ipblocks', $firstPageChanged, pageTwoStatus: 403);
        ExpireFixtureReplica('lnkIPInterfaceToIPAddress', $attachment['id'], 604800);
        $failed = RunCollector($sDirectory, false);
        // The NIC list is complete even though reservation page two is unavailable.
        $statuses[$moving] = 'released';
        Verify(
            str_contains($failed, '/ipblocks') && ReservationHosts($ipOrg, $statuses) === $ids
                && !isset(NicAddresses($interface)[$moving]),
            'Reservation failure must preserve the hosts while the confirmed NIC detach releases its address.'
        );
        $linksIntact();

        $unknownConsumers = $pools;
        unset($unknownConsumers[0]['properties']['ipConsumers']);
        $unknownConsumers[1]['properties']['ipConsumers'] = [
            null,
            ['ip' => $unknown, 'k8sNodePoolUuid' => '55892862-6911-4d82-b61a-746f6189dc65'],
        ];
        SetEndpoint($sDirectory, '/ipblocks', $unknownConsumers);
        $nicProperties['ips'] = [$privateNic, $moving];
        SetEndpoint($sDirectory, $nicPath, [NicObservation($nic, $nicProperties)]);
        RunCollector($sDirectory, true);
        $statuses[$unknown] = 'allocated';
        $statuses[$moving] = 'allocated';
        $previousLink = $attachment['id'];
        $attachment = NicAddresses($interface)[$moving];
        Verify(
            ReservationHosts($ipOrg, $statuses) === $ids
            && $attachment['id'] !== $previousLink
            && $attachment['host'] === $ids[$moving],
            'Incomplete consumers must preserve known occupancy and links while allowing confirmed use.'
        );

        SetEndpoint($sDirectory, '/ipblocks', $pools);
        $nicProperties['ips'] = [$privateNic];
        SetEndpoint($sDirectory, $nicPath, [NicObservation($nic, $nicProperties)]);
        ExpireFixtureReplica('lnkIPInterfaceToIPAddress', $attachment['id'], 604800);
        RunCollector($sDirectory, true);
        $statuses[$moving] = 'reserved';
        Verify(
            !isset(NicAddresses($interface)[$moving]) && ReservationHosts($ipOrg, $statuses) === $ids,
            'The complete detach must leave the same host reserved after the native link phase.'
        );
        $linksIntact();
        Verify(
            $addressSpace() === $existingAddressSpace,
            'Public reservation membership must not create subnets, blocks or ranges.'
        );
        Verify(
            (int) $lanAssignment()->GetKey() === $privateNatLink
            && NicAddresses($interface)[$privateNic] === $privateNicLink,
            'Repeated imports must keep the original private NAT and NIC link identities.'
        );
        // Add the containing subnet after the address exists and verify that the host retains its identity.
        $addedSubnet = CreateFixtureSubnet($ipOrg, $block, '198.51.100.128', '255.255.255.128', 'Later public subnet');
        Verify(
            (int) MetaModel::GetObject('IPv4Address', $ids[$orphan])->Get('subnet_id') === $addedSubnet,
            'Creating a containing subnet in TeemIP must attach the existing public host without another import.'
        );
        RunCollector($sDirectory, true);
        Verify(
            ReservationHosts($ipOrg, $statuses) === $ids && (int) MetaModel::GetObject(
                'IPv4Address',
                $ids[$orphan]
            )->Get('subnet_id') === $addedSubnet,
            'Replay must preserve the public host, its status and the subnet assigned by TeemIP.'
        );
        echo "Two-page public IPv4 reservations, occupancy, link ownership, replay and partial inventory passed.\n";
    } finally {
        file_put_contents($config, $previousConfig);
        file_put_contents("$sDirectory/pages.json", $previousPages);
        unlink($trace);
    }
}
