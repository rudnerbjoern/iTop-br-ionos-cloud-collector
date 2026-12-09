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

/** Find each eligible host exactly once and check its occupancy after every native link source has run. */
function reservationHosts(int $org, array $statuses): array
{
    $ids = [];
    foreach ($statuses as $ip => $status) {
        $host = one('SELECT IPv4Address WHERE org_id = :org AND ip = :ip', ['org' => $org, 'ip' => $ip]);
        $actual = $host->Get('status');
        verify($actual === $status, "Expected reservation member $ip to be $status, got $actual.");
        $ids[$ip] = (int) $host->GetKey();
    }
    return $ids;
}

/** Synchronize two noncontiguous IONOS pools and exercise native TeemIP links through attach, replay and detach. */
function verifyReservationImport(string $directory, string $vdc, int $cloud, int $org, bool $bridge): void
{
    $config = "$directory/conf/params.local.xml";
    $previousConfig = file_get_contents($config);
    $previousPages = file_get_contents("$directory/pages.json");
    $trace = "$directory/reservation-offsets";
    file_put_contents($trace, '');
    try {
        $settings = simplexml_load_string($previousConfig);
        $settings->ionos_page_size = '1';
        $settings->asXML($config);
        if (!$bridge) {
            setEndpoint($directory, '/ipblocks', [], 403);
            runCollector($directory, true);
            verify(file_get_contents($trace) === '', 'A target without TeemIP must not request the reservation inventory.');
            echo "Bare target skipped TeemIP reservation inventory.\n";
            return;
        }

        $ipOrg = createFixtureObject('Organization', ['name' => 'IP address management fixture']);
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
        $block = createFixtureBlock($ipOrg, '198.51.100.0', '198.51.100.255', 'Public reservation fixture');
        $subnet = createFixtureSubnet($ipOrg, $block, '198.51.100.0', '255.255.255.128', 'Public reservation subnet');
        manualIpLink($cloud, $subnet);
        $gatewayHost = createFixtureObject('IPv4Address', ['org_id' => $ipOrg, 'ip' => $gatewayIp, 'status' => 'allocated']);
        // Create a manually linked host before discovery to test ownership as occupancy changes.
        $manualHost = createFixtureObject('IPv4Address', ['org_id' => $ipOrg, 'ip' => $manualIp, 'subnet_id' => $subnet]);
        $gatewayId = '578f31e8-bba9-4cca-9e57-8da06cf1d0e3';
        $server = '0b971068-5562-4c54-ba39-0d7b6f2082e2';
        $nic = 'b7fb0856-f968-4d35-9442-ac23f5011808';
        $servers = "/datacenters/$vdc/servers";
        $nicPath = "$servers/$server/nics";
        $nicProperties = ['name' => 'Public reservation NIC', 'mac' => '02:00:5e:10:02:01', 'lan' => 1,
            'ips' => [$privateNic], 'ipv6Ips' => []];
        setEndpoint($directory, $servers, [vmServer($server, 'Public reservation VM')]);
        setEndpoint($directory, "/datacenters/$vdc/lans", [
            ['id' => '1', 'type' => 'lan', 'properties' => ['name' => 'Public reservation LAN', 'public' => true]],
            ['id' => '2', 'type' => 'lan', 'properties' => ['name' => 'Private gateway LAN', 'public' => false]],
        ]);
        setEndpoint($directory, $nicPath, [nicObservation($nic, $nicProperties)]);
        setEndpoint($directory, "/datacenters/$vdc/natgateways", [['id' => $gatewayId, 'type' => 'natgateway',
            'properties' => ['name' => 'Public reservation gateway', 'publicIps' => [$gatewayIp],
                'lans' => [['id' => 2, 'gatewayIps' => [$privateGateway.'/24']]]]]]);
        runCollector($directory, true);
        $vm = (int) vmByIdentity($cloud, $server)->GetKey();
        $interface = (int) nicObject($nic)->GetKey();
        $manualNic = createFixtureObject('LogicalInterface', ['name' => 'Manual reservation NIC', 'virtualmachine_id' => $vm,
            'macaddress' => '02:00:5e:10:02:02']);
        $manualLink = createFixtureObject('lnkIPInterfaceToIPAddress', ['ipinterface_id' => $manualNic, 'ipaddress_id' => $manualHost]);
        $gateway = one('SELECT CloudNatGateway WHERE cloud_id = :cloud AND provider_resource_id = :id',
            ['cloud' => $cloud, 'id' => $gatewayId]);
        $gatewayLookup = static fn () => one('SELECT CloudNatGatewayPublicAddress WHERE nat_gateway_id = :gid AND ipaddress_id = :ip',
            ['gid' => $gateway->GetKey(), 'ip' => $gatewayHost]);
        verify((int) $gateway->Get('org_id') === $org && (int) MetaModel::GetObject('VirtualMachine', $vm)->Get('org_id') === $org,
            'Cloud resources must retain their customer organization when IP ownership differs.');
        $gatewayLink = (int) $gatewayLookup()->GetKey();
        verify((int) MetaModel::GetObject('IPv4Address', $gatewayHost)->Get('subnet_id') === 0,
            'The existing gateway address must be outside a managed subnet.');

        $addressSpace = static function () use ($ipOrg): array {
            $counts = [];
            foreach (['IPv4Block', 'IPv4Subnet', 'IPv4Range'] as $class) {
                $query = DBObjectSearch::FromOQL("SELECT $class WHERE org_id = :org");
                $counts[$class] = (new DBObjectSet($query, [], ['org' => $ipOrg]))->Count();
            }
            return $counts;
        };
        $existingAddressSpace = $addressSpace();
        verify($existingAddressSpace === ['IPv4Block' => 1, 'IPv4Subnet' => 1, 'IPv4Range' => 0],
            'Importing private addresses with a reported prefix must preserve the fixture address space.');
        $pools = [
            ['id' => 'a17fd0fd-7b6a-4b2f-9f32-ce8649d15310', 'type' => 'ipblock', 'properties' => [
                'name' => 'Public reservation west', 'location' => 'de/txl', 'size' => 6,
                'ips' => [$unused, $moving, $manualIp, $consumed, $gatewayIp, $orphan],
                'ipConsumers' => [['ip' => $consumed, 'mac' => '02:00:5e:10:02:03', 'datacenterId' => $vdc,
                    'serverId' => $server, 'nicId' => 'ebcce426-2c40-47a5-b141-70c5e7908200']],
            ]],
            ['id' => '87d5ea03-bc72-4867-a934-d6da73833b8d', 'type' => 'ipblock', 'properties' => [
                'name' => 'Public reservation east', 'location' => 'de/fra/2', 'size' => 1, 'ips' => [$unknown],
            ]],
        ];
        setEndpoint($directory, '/ipblocks', $pools);
        file_put_contents($trace, '');
        runCollector($directory, true);
        $offsets = file($trace, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        verify(in_array('0', $offsets, true) && in_array('1', $offsets, true), 'Both IONOS reservation pages must be read.');
        $statuses = [$unused => 'reserved', $moving => 'reserved', $manualIp => 'reserved', $consumed => 'allocated',
            $gatewayIp => 'allocated', $unknown => 'unassigned', $orphan => 'reserved'];
        $ids = reservationHosts($ipOrg, $statuses);
        verify((int) MetaModel::GetObject('IPv4Address', $ids[$orphan])->Get('subnet_id') === 0,
            'A new public reservation outside all subnets must be created with its confirmed occupancy.');
        $privateHosts = [];
        foreach ([$privateGateway, $privateNic] as $ip) {
            $host = one('SELECT IPv4Address WHERE org_id = :org AND ip = :ip', ['org' => $ipOrg, 'ip' => $ip]);
            verify((int) $host->Get('subnet_id') === 0, 'Private hosts outside all subnets must be created without subnet placement.');
            $privateHosts[$ip] = (int) $host->GetKey();
        }
        $lanAssignment = static fn () => one('SELECT CloudNatGatewayLanAddress AS a JOIN CloudNatGatewayLan AS l'
            .' ON a.attachment_id = l.id WHERE l.nat_gateway_id = :gateway AND a.ipaddress_id = :ip',
            ['gateway' => $gateway->GetKey(), 'ip' => $privateHosts[$privateGateway]]);
        $privateNatLink = (int) $lanAssignment()->GetKey();
        $privateNicLink = nicAddresses($interface)[$privateNic];
        verify((int) $lanAssignment()->Get('ipaddress_id') === $privateHosts[$privateGateway] && $privateNicLink['host'] === $privateHosts[$privateNic],
            'The NAT attachment must reference its private host and the NIC must link to the subnetless host.');
        verify($ids[$gatewayIp] === $gatewayHost && $ids[$manualIp] === $manualHost, 'Existing public hosts must be reused.');
        $linksIntact = static function () use ($gatewayLookup, $gatewayLink, $manualNic, $manualIp, $manualLink): void {
            verify((int) $gatewayLookup()->GetKey() === $gatewayLink && nicAddresses($manualNic)[$manualIp]['id'] === $manualLink
                && fixtureReplicas('lnkIPInterfaceToIPAddress', $manualLink)->Count() === 0,
                'The existing gateway assignment and the unmanaged interface link must survive.');
        };
        $linksIntact();

        $nicProperties['ips'] = [$privateNic, $moving];
        setEndpoint($directory, $nicPath, [nicObservation($nic, $nicProperties)]);
        runCollector($directory, true);
        $statuses[$moving] = 'allocated';
        verify(reservationHosts($ipOrg, $statuses) === $ids, 'Attaching the NIC must keep reservation member identities.');
        $attachment = nicAddresses($interface)[$moving];
        verify($attachment['host'] === $ids[$moving], 'The NIC must reference the reserved host.');
        runCollector($directory, true);
        verify(reservationHosts($ipOrg, $statuses) === $ids && nicAddresses($interface)[$moving] === $attachment,
            'A replay must preserve host and native NIC link identities.');
        $linksIntact();

        $nicProperties['ips'] = [$privateNic];
        setEndpoint($directory, $nicPath, [nicObservation($nic, $nicProperties)]);
        $firstPageChanged = $pools;
        $firstPageChanged[0]['properties']['ipConsumers'] = [];
        setEndpoint($directory, '/ipblocks', $firstPageChanged, pageTwoStatus: 403);
        expireFixtureReplica('lnkIPInterfaceToIPAddress', $attachment['id'], 604800);
        $failed = runCollector($directory, false);
        // The NIC list is complete even though reservation page two is unavailable.
        $statuses[$moving] = 'released';
        verify(str_contains($failed, '/ipblocks') && reservationHosts($ipOrg, $statuses) === $ids
            && !isset(nicAddresses($interface)[$moving]), 'Reservation failure must preserve the hosts while the confirmed NIC detach releases its address.');
        $linksIntact();

        $unknownConsumers = $pools;
        unset($unknownConsumers[0]['properties']['ipConsumers']);
        $unknownConsumers[1]['properties']['ipConsumers'] = [
            null,
            ['ip' => $unknown, 'k8sNodePoolUuid' => '55892862-6911-4d82-b61a-746f6189dc65'],
        ];
        setEndpoint($directory, '/ipblocks', $unknownConsumers);
        $nicProperties['ips'] = [$privateNic, $moving];
        setEndpoint($directory, $nicPath, [nicObservation($nic, $nicProperties)]);
        runCollector($directory, true);
        $statuses[$unknown] = 'allocated';
        $statuses[$moving] = 'allocated';
        $previousLink = $attachment['id'];
        $attachment = nicAddresses($interface)[$moving];
        verify(reservationHosts($ipOrg, $statuses) === $ids && $attachment['id'] !== $previousLink && $attachment['host'] === $ids[$moving],
            'Incomplete consumers must preserve known occupancy and links while allowing confirmed use.');

        setEndpoint($directory, '/ipblocks', $pools);
        $nicProperties['ips'] = [$privateNic];
        setEndpoint($directory, $nicPath, [nicObservation($nic, $nicProperties)]);
        expireFixtureReplica('lnkIPInterfaceToIPAddress', $attachment['id'], 604800);
        runCollector($directory, true);
        $statuses[$moving] = 'reserved';
        verify(!isset(nicAddresses($interface)[$moving]) && reservationHosts($ipOrg, $statuses) === $ids,
            'The complete detach must leave the same host reserved after the native link phase.');
        $linksIntact();
        verify($addressSpace() === $existingAddressSpace, 'Public reservation membership must not create subnets, blocks or ranges.');
        verify((int) $lanAssignment()->GetKey() === $privateNatLink && nicAddresses($interface)[$privateNic] === $privateNicLink,
            'Repeated imports must keep the original private NAT and NIC link identities.');
        // Add the containing subnet after the address exists and verify that the host retains its identity.
        $addedSubnet = createFixtureSubnet($ipOrg, $block, '198.51.100.128', '255.255.255.128', 'Later public subnet');
        verify((int) MetaModel::GetObject('IPv4Address', $ids[$orphan])->Get('subnet_id') === $addedSubnet,
            'Creating a containing subnet in TeemIP must attach the existing public host without another import.');
        runCollector($directory, true);
        verify(reservationHosts($ipOrg, $statuses) === $ids && (int) MetaModel::GetObject('IPv4Address', $ids[$orphan])->Get('subnet_id') === $addedSubnet,
            'Replay must preserve the public host, its status and the subnet assigned by TeemIP.');
        echo "Two-page public IPv4 reservations, occupancy, link ownership, replay and partial inventory passed.\n";
    } finally {
        file_put_contents($config, $previousConfig);
        file_put_contents("$directory/pages.json", $previousPages);
        unlink($trace);
    }
}
