<?php

/**
 * Verify native synchronization of VM interfaces and their IP address assignments.
 *
 * @copyright   Copyright (C) 2026 Björn Rudner
 * @license     https://www.gnu.org/licenses/gpl-3.0.en.html
 */

declare(strict_types=1);

namespace BR\IonosCloud\Collector\Tests;

use DBObjectSearch;
use DBObjectSet;
use MetaModel;

const NIC_SECOND_SERVER = 'a4d73e74-78ab-4c57-b420-fa8127e61002';
const NIC_OTHER_VDC_SERVER = 'a4d73e74-78ab-4c57-b420-fa8127e61003';
const NIC_C = '94743218-1b98-43ef-93ec-2b4576b39003';
const NIC_D = '94743218-1b98-43ef-93ec-2b4576b39004';
const NIC_SHARED = '10.77.20.11';
const NIC_MOVING = '10.77.20.12';
const NIC_LAST_USE = '10.77.20.13';
const NIC_CONTESTED = '10.77.24.15';
const NIC_TWO_SUBNETS = '10.77.24.17';
const NIC_IP6 = '2001:db8:dd18:1010::11';
const NIC_IP6_B = '2001:db8:dd18:1010::12';

/**
 * Check the source, provider key and owner of a native interface replica.
 *
 * @throws \OQLException If iTop cannot parse the fixture query.
 * @throws \RuntimeException If a fixture check fails.
 */
function VerifyNicReplica(string $sClass, int $iId, string $sKey, bool $bCreator, string $sSourceName): void
{
    $set = FixtureReplicas($sClass, $iId);
    Verify($set->Count() === 1, "Expected one native replica for $sClass.");
    $replica = FetchFixture($set);
    $source = MetaModel::GetObject('SynchroDataSource', (int) $replica->Get('sync_source_id'));
    $row = ReplicaData($replica, $source->GetDataTable());
    Verify(
        $source->Get('name') === $sSourceName && $source->Get('scope_class') === $sClass
        && $source->Get('delete_policy') === 'delete' && $replica->Get('status') === 'synchronized'
        && (bool) $replica->Get('status_dest_creator') === $bCreator && $row['primary_key'] === $sKey,
        "Unexpected native synchronization ownership or identity for $sClass."
    );
}

/**
 * Check raw values in iTop staging, the installed mapping and the replica bound to the native link.
 *
 * @throws \OQLException If iTop cannot parse the fixture query.
 * @throws \RuntimeException If a fixture check fails.
 */
function VerifyNicLinkInput(
    string $sScope,
    int $iFamily,
    int $iLink,
    string $sKey,
    string $sMac,
    string $sHost,
    bool $bCreated
): void {
    $class = 'lnkIPInterfaceToIPAddress';
    VerifyNicReplica($class, $iLink, $sKey, $bCreated, "IONOS NIC IPv$iFamily links - $sScope");
    $replica = FetchFixture(FixtureReplicas($class, $iLink));
    $source = MetaModel::GetObject('SynchroDataSource', (int) $replica->Get('sync_source_id'));
    $raw = ReplicaData($replica, $source->GetDataTable());
    Verify(
        $raw['ipinterface_id'] === $sMac && $raw['ipaddress_id'] === $sHost,
        'The staging row must contain the observed MAC and IP text for native link reconciliation.'
    );
    foreach (['ipinterface_id' => 'macaddress', 'ipaddress_id' => 'friendlyname'] as $field => $attribute) {
        $definition = One(
            'SELECT SynchroAttExtKey WHERE sync_source_id = :source AND attcode = :field',
            ['source' => $source->GetKey(), 'field' => $field]
        );
        Verify($definition->Get('reconciliation_attcode') === $attribute, "Unexpected native resolution for $field.");
    }
}

/**
 * Check that iTop rejected a staged ambiguous endpoint without binding a destination link.
 *
 * @throws \OQLException If iTop cannot parse the fixture query.
 * @throws \RuntimeException If a fixture check fails.
 */
function VerifyAmbiguousNicLink(string $sScope, string $sKey, string $sField, string $sAttribute, string $sValue): void
{
    $source = One('SELECT SynchroDataSource WHERE name = :name', ['name' => "IONOS NIC IPv4 links - $sScope"]);
    if (!$source instanceof \SynchroDataSource) {
        throw new \RuntimeException('Expected the NIC synchronization source.');
    }
    $replicas = new DBObjectSet(
        DBObjectSearch::FromOQL('SELECT SynchroReplica WHERE sync_source_id = :source'),
        [],
        ['source' => $source->GetKey()]
    );
    while ($replica = $replicas->Fetch()) {
        $raw = ReplicaData($replica, $source->GetDataTable());
        if ($raw['primary_key'] !== $sKey) {
            continue;
        }
        $endpoint = FixtureKeyTarget('lnkIPInterfaceToIPAddress', $sField);
        $search = new DBObjectSearch($endpoint);
        $search->AddCondition($sAttribute, $sValue, '=');
        $definition = One(
            'SELECT SynchroAttExtKey WHERE sync_source_id = :source AND attcode = :field',
            ['source' => $source->GetKey(), 'field' => $sField]
        );
        $error = (string) $replica->Get('status_last_error');
        Verify(
            (new DBObjectSet($search))->Count() > 1 && $raw[$sField] === $sValue
            && $definition->Get('reconciliation_attcode') === $sAttribute
            && $replica->Get('status') === 'new'
            && (int) $replica->Get('dest_id') === 0
            && str_contains($error, $sField),
            "Expected an unbound replica and a native error for ambiguous $endpoint.$sAttribute; got '$error'."
        );
        return;
    }
    throw new \RuntimeException("Missing native replica for $sKey.");
}

/**
 * Exercise provider pages and native synchronization from the installed Base CLI.
 *
 * @throws \JsonException If JSON processing fails.
 * @throws \OQLException If iTop cannot parse the fixture query.
 * @throws \RuntimeException If a fixture check fails.
 */
function VerifyNicImport(
    string $sDirectory,
    string $sVdc,
    int $iCloud,
    int $iOtherCloud,
    int $iOrg,
    int $iProvider,
    bool $bBridge
): void {
    $file = "$sDirectory/conf/params.local.xml";
    $previous = file_get_contents($file);
    $config = FixtureXml($previous);
    $period = 120;
    $config->json_placeholders->full_load_interval = (string) $period;
    $config->max_chunk_size = '1';
    $config->asXML($file);
    $servers = "/datacenters/$sVdc/servers";
    $otherServers = '/datacenters/'.SECOND_VDC.'/servers';
    $path = "$servers/".NIC_SERVER.'/nics';
    $secondPath = "$servers/".NIC_SECOND_SERVER.'/nics';
    $otherPath = "$otherServers/".NIC_OTHER_VDC_SERVER.'/nics';
    $observers = [VmServer(NIC_SERVER, 'NIC laboratory VM'), VmServer(NIC_SECOND_SERVER, 'NIC sibling VM')];
    $otherObservers = [VmServer(NIC_OTHER_VDC_SERVER, 'NIC VM in another VDC')];
    $scope = "org $iOrg - provider $iProvider";
    $addressClass = 'lnkIPInterfaceToIPAddress';
    $snapshot = static fn (int $id): array|string => $bBridge
        ? NicAddresses($id) : (string) MetaModel::GetObject('LogicalInterface', $id)->Get('ipaddress');
    $stateFile = "$sDirectory/nic-target-state.json";
    $a = ['name' => 'Fixture NIC', 'mac' => '02:00:00:18:00:01', 'lan' => 1,
        'ips' => [NIC_SHARED.'/24', NIC_SHARED, NIC_MOVING, NIC_LAST_USE, NIC_CONTESTED],
        'ipv6Ips' => ['2001:0DB8:DD18:1010:0:0:0:11/64', NIC_IP6, NIC_IP6_B],
        'ipv6CidrBlock' => '2001:db8:dd18:1010:1::/80'];
    $b = ['name' => '', 'mac' => '02:00:00:18:00:02', 'lan' => 2, 'ips' => [NIC_CONTESTED], 'ipv6Ips' => []];
    $c = [
        'name' => 'NIC in second VDC',
        'mac' => '02:00:00:18:00:03',
        'lan' => 1,
        'ips' => [NIC_SHARED],
        'ipv6Ips' => []
    ];
    $d = [
        'name' => 'NIC on a second active VM',
        'mac' => '02:00:00:18:00:04',
        'lan' => 1,
        'ips' => [NIC_SHARED],
        'ipv6Ips' => []
    ];
    $publish = static function (array $a, array $b, ?int $pageTwoStatus = null) use ($sDirectory, $path): void {
        SetEndpoint(
            $sDirectory,
            $path,
            [NicObservation(NIC_A, $a), NicObservation(NIC_B, $b)],
            pageTwoStatus: $pageTwoStatus
        );
    };
    try {
        foreach ([$sVdc, SECOND_VDC] as $datacenter) {
            SetEndpoint($sDirectory, "/datacenters/$datacenter/natgateways", []);
            SetEndpoint($sDirectory, "/datacenters/$datacenter/networkloadbalancers", []);
        }
        SetEndpoint($sDirectory, $servers, $observers);
        SetEndpoint($sDirectory, $otherServers, $otherObservers);
        SetEndpoint(
            $sDirectory,
            "/datacenters/$sVdc/lans",
            [
            ['id' => '1', 'properties' => ['name' => 'NIC internal LAN', 'public' => false]],
            ['id' => '2', 'properties' => ['name' => 'NIC alternate LAN', 'public' => false]],
            ]
        );
        SetLan($sDirectory, SECOND_VDC, 'NIC independent LAN', false);
        RunCollector($sDirectory, true);
        $vm = (int) VmByIdentity($iCloud, NIC_SERVER)->GetKey();
        $secondVm = (int) VmByIdentity($iCloud, NIC_SECOND_SERVER)->GetKey();
        $otherVm = (int) VmByIdentity($iOtherCloud, NIC_OTHER_VDC_SERVER)->GetKey();
        $lan = static fn (int $parent, string $number): \DBObject => One(
            'SELECT CloudLan WHERE cloud_id = :id AND provider_resource_id = :number',
            ['id' => $parent, 'number' => $number],
        );
        $lanOne = (int) $lan($iCloud, '1')->GetKey();
        $lanTwo = (int) $lan($iCloud, '2')->GetKey();
        $otherLan = (int) $lan($iOtherCloud, '1')->GetKey();
        // Reserve one interface for adoption and a second one whose manual identity must survive the import.
        $manual = CreateFixtureObject(
            'LogicalInterface',
            ['name' => $a['name'], 'virtualmachine_id' => $vm,
            'macaddress' => $a['mac']] + ($bBridge ? [] : ['ipaddress' => '192.0.2.44'])
        );
        $adopted = CreateFixtureObject(
            'LogicalInterface',
            ['name' => 'NIC reserved in advance', 'virtualmachine_id' => $vm,
            'provider_resource_id' => NIC_B, 'comment' => 'Preserved manual comment']
        );
        if ($bBridge) {
            $root = CreateFixtureBlock($iOrg, '10.77.0.0', '10.77.255.255', 'NIC address space');
            $good = CreateFixtureSubnet($iOrg, $root, '10.77.20.0', '255.255.254.0', 'NIC active subnet');
            $original = CreateFixtureSubnet($iOrg, $root, '10.77.24.0', '255.255.252.0', 'NIC original subnet');
            $outside = CreateFixtureBlock($iOrg, '10.77.20.0', '10.77.20.255', 'NIC other VDC address space', $root);
            $otherSubnet = CreateFixtureSubnet($iOrg, $outside, '10.77.20.0', '255.255.255.0', 'NIC other VDC subnet');
            $branch = CreateFixtureBlock($iOrg, '10.77.24.0', '10.77.25.255', 'NIC alternate address space', $root);
            // TeemIP chooses the smallest containing block and checks subnet overlap inside each block.
            $firstCandidate = CreateFixtureSubnet(
                $iOrg,
                $branch,
                '10.77.24.0',
                '255.255.254.0',
                'NIC alternate subnet'
            );
            foreach (
                [
                [$good, $root],
                [$original, $root],
                [$otherSubnet, $outside],
                [$firstCandidate, $branch]
                ] as [$subnet, $block]
            ) {
                Verify(
                    (int) MetaModel::GetObject('IPv4Subnet', $subnet)->Get('block_id') === $block,
                    'The fixture requires overlapping subnets allocated in different eligible blocks.'
                );
            }
            ManualIpLink($iCloud, $good);
            ManualIpLink($iCloud, $original);
            ManualIpLink($iOtherCloud, $otherSubnet);
            $sharedHost = CreateFixtureObject(
                'IPv4Address',
                ['org_id' => $iOrg, 'subnet_id' => $good,
                'ip' => NIC_SHARED, 'status' => 'allocated']
            );
            $contestedHost = CreateFixtureObject(
                'IPv4Address',
                ['org_id' => $iOrg, 'subnet_id' => $original, 'ip' => NIC_CONTESTED]
            );
            $adoptedLink = CreateFixtureObject(
                'lnkIPInterfaceToIPAddress',
                ['ipinterface_id' => $adopted, 'ipaddress_id' => $contestedHost]
            );
            $manualLink = CreateFixtureObject(
                'lnkIPInterfaceToIPAddress',
                ['ipinterface_id' => $manual, 'ipaddress_id' => $contestedHost]
            );
            $v6Block = CreateFixtureObject(
                'IPv6Block',
                ['org_id' => $iOrg, 'name' => 'NIC IPv6 block',
                'firstip' => '2001:db8:dd18:1000::', 'lastip' => '2001:db8:dd18:10ff:ffff:ffff:ffff:ffff']
            );
            $v6Subnet = CreateFixtureObject(
                'IPv6Subnet',
                ['org_id' => $iOrg, 'block_id' => $v6Block, 'name' => 'NIC IPv6 subnet',
                'ip' => '2001:db8:dd18:1010::', 'mask' => 64]
            );
            ManualIpLink($iCloud, $v6Subnet);
        }
        $publish($a, $b);
        SetEndpoint($sDirectory, $secondPath, [NicObservation(NIC_D, $d)]);
        SetEndpoint($sDirectory, $otherPath, [NicObservation(NIC_C, $c)]);
        if ($bBridge) {
            // The native external-key lookup sees all visible IP interfaces and IP addresses.
            $foreignOrg = CreateFixtureObject('Organization', ['name' => 'NIC ambiguity fixture']);
            $foreignBlock = CreateFixtureBlock(
                $foreignOrg,
                '10.77.20.0',
                '10.77.20.255',
                'Independent private IPv4 space'
            );
            $foreignSubnet = CreateFixtureSubnet(
                $foreignOrg,
                $foreignBlock,
                '10.77.20.0',
                '255.255.255.0',
                'Independent subnet'
            );
            $foreignHost = CreateFixtureObject(
                'IPv4Address',
                ['org_id' => $foreignOrg, 'subnet_id' => $foreignSubnet,
                'ip' => NIC_SHARED]
            );
            RunCollector($sDirectory, true);
            VerifyAmbiguousNicLink($scope, NIC_A.'/'.NIC_MOVING, 'ipinterface_id', 'macaddress', $a['mac']);
            VerifyAmbiguousNicLink($scope, NIC_D.'/'.NIC_SHARED, 'ipaddress_id', 'friendlyname', NIC_SHARED);
            Verify(
                array_keys(NicAddresses($manual)) === [NIC_CONTESTED],
                'An ambiguous MAC must preserve the separate manual assignment.'
            );
            $manualNic = MetaModel::GetObject('LogicalInterface', $manual);
            $manualNic->Set('macaddress', '02:00:00:18:00:aa');
            $manualNic->DBUpdate();
            MetaModel::GetObject('IPv4Address', $foreignHost)->DBDelete();
        }
        RunCollector($sDirectory, true);
        $aId = (int) NicObject(NIC_A)->GetKey();
        $bId = (int) NicObject(NIC_B)->GetKey();
        $cId = (int) NicObject(NIC_C)->GetKey();
        $dId = (int) NicObject(NIC_D)->GetKey();
        Verify(
            $bId === $adopted && $aId !== $manual && NicObject(NIC_B)->Get('name') === 'NIC '.NIC_B
            && NicObject(NIC_B)->Get('comment') === 'Preserved manual comment',
            'NIC name fallback/adoption changed.'
        );
        $placements = [
            [$aId, $vm, $lanOne],
            [$bId, $vm, $lanTwo],
            [$cId, $otherVm, $otherLan],
            [$dId, $secondVm, $lanOne]
        ];
        foreach ($placements as [$interface, $machine, $network]) {
            $object = MetaModel::GetObject('LogicalInterface', $interface);
            $vmInterfaces = MetaModel::GetObject('VirtualMachine', $machine)->Get(
                'logicalinterface_list'
            )->GetColumnAsArray('id');
            $lanInterfaces = MetaModel::GetObject('CloudLan', $network)->Get(
                'logical_interfaces_list'
            )->GetColumnAsArray('id');
            Verify(
                (int) $object->Get('virtualmachine_id') === $machine && (int) $object->Get('cloud_lan_id') === $network
                && (int) $object->Get('org_id') === $iOrg && in_array(
                    $interface,
                    array_map('intval', $vmInterfaces),
                    true
                )
                && in_array($interface, array_map('intval', $lanInterfaces), true),
                'Expected NIC navigation through VM and LAN.'
            );
            VerifyFixtureFieldLocks($object, ['provider_resource_id'], true);
        }
        VerifyNicReplica('LogicalInterface', $aId, NIC_A, true, "IONOS NICs - $scope");
        VerifyNicReplica('LogicalInterface', $bId, NIC_B, false, "IONOS NICs - $scope");
        // Keep the initial link and host IDs to distinguish a retained assignment from a delete-and-recreate.
        $initial = $snapshot($aId);
        if ($bBridge) {
            if (!is_array($initial)) {
                throw new \RuntimeException('Expected native NIC addresses.');
            }
            $expected = [NIC_SHARED, NIC_MOVING, NIC_LAST_USE, NIC_CONTESTED, NIC_IP6, NIC_IP6_B];
            sort($expected, SORT_STRING);
            Verify(
                array_keys($initial) === $expected,
                'The native IP list must expose the six distinct hosts and exclude the allocation.'
            );
            Verify(
                NicAddresses($cId) === [] && $initial[NIC_SHARED]['host'] === $sharedHost,
                'A private host must never resolve to the address object registered in another Cloud.'
            );
            VerifyNicLinkInput($scope, 4, $adoptedLink, NIC_B.'/'.NIC_CONTESTED, $b['mac'], NIC_CONTESTED, false);
            VerifyNicLinkInput($scope, 6, $initial[NIC_IP6]['id'], NIC_A.'/'.NIC_IP6, $a['mac'], NIC_IP6, true);
            $unclaimed = '10.77.20.14';
            $aRepeated = $a;
            $aRepeated['ips'][] = $unclaimed;
            $cRepeated = $c;
            $cRepeated['ips'][] = $unclaimed;
            $publish($aRepeated, $b);
            SetEndpoint($sDirectory, $otherPath, [NicObservation(NIC_C, $cRepeated)]);
            RunCollector($sDirectory, true);
            $unclaimedLookup = 'SELECT IPv4Address WHERE org_id = :org AND ip = :host';
            $unclaimedArgs = ['org' => $iOrg, 'host' => $unclaimed];
            $unclaimedObjects = new DBObjectSet(DBObjectSearch::FromOQL($unclaimedLookup), [], $unclaimedArgs);
            Verify(
                !isset(NicAddresses($aId)[$unclaimed]) && !isset(NicAddresses($cId)[$unclaimed])
                && $unclaimedObjects->Count() === 0,
                'Competing Cloud scopes must not create an ambiguous host or link.'
            );
            $natPath = "/datacenters/$sVdc/natgateways";
            SetEndpoint(
                $sDirectory,
                $natPath,
                [[
                'id' => '79c15726-cc56-4250-99c0-78fecd123456', 'type' => 'natgateway', 'properties' => [
                    'name' => 'NIC shared source fixture', 'publicIps' => [],
                    'lans' => [['id' => 1, 'gatewayIps' => [$unclaimed.'/24']]],
                ],
                ]]
            );
            $publish($a, $b);
            RunCollector($sDirectory, true);
            $natHost = One($unclaimedLookup, $unclaimedArgs);
            Verify(
                (int) $natHost->Get('subnet_id') === $good
                && !isset(NicAddresses($aId)[$unclaimed]) && !isset(NicAddresses($cId)[$unclaimed]),
                'A competing NAT request must create one host in its verified scope without'
                    .' cross-linking the other Cloud.'
            );
            SetEndpoint($sDirectory, $natPath, []);
            SetEndpoint($sDirectory, $otherPath, [NicObservation(NIC_C, $c)]);
        } else {
            Verify(
                $initial === NIC_SHARED && $snapshot($cId) === NIC_SHARED && $snapshot($bId) === NIC_CONTESTED,
                'Bare stores the first reported IPv4 in the native scalar of each NIC.'
            );
            Verify($snapshot($manual) === '192.0.2.44', 'A separate manual NIC must retain its scalar IPv4.');
        }
        $a['name'] = 'Renamed fixture NIC';
        $a['mac'] = '02:00:00:18:00:09';
        $a['lan'] = 2;
        $a['ips'] = [
            ...array_filter(array_reverse($a['ips']), static fn (string $ip): bool => $ip !== NIC_SHARED.'/24'),
        ];
        $a['ipv6Ips'] = array_reverse($a['ipv6Ips']);
        $a['ipv6Ips'][] = NIC_IP6_B.'/0';
        $publish($a, $b);
        RunCollector($sDirectory, true);
        Verify(
            (int) NicObject(NIC_A)->GetKey() === $aId && NicObject(NIC_A)->Get('name') === $a['name']
            && NicObject(NIC_A)->Get('macaddress') === $a['mac']
            && (int) NicObject(NIC_A)->Get('cloud_lan_id') === $lanTwo
            && $snapshot($aId) === ($bBridge ? $initial : NIC_CONTESTED),
            'Rename, MAC change and LAN move must keep the NIC. Reordering updates the Bare scalar and'
                .' preserves native link IDs.'
        );

        if ($bBridge) {
            VerifyNicLinkInput($scope, 6, $initial[NIC_IP6]['id'], NIC_A.'/'.NIC_IP6, $a['mac'], NIC_IP6, true);
            // Current TeemIP prohibits duplicate hosts on insert. Exercise a complete reply for pre-existing
            // duplicates.
            file_put_contents(
                $stateFile,
                json_encode(
                    ['host' => NIC_CONTESTED,
                    'candidates' => [$contestedHost => $original, $initial[NIC_LAST_USE]['host'] => $firstCandidate]],
                    JSON_THROW_ON_ERROR
                )
            );
            $output = RunCollector($sDirectory, true);
            $oldLink = $initial[NIC_CONTESTED]['id'];
            Verify(
                str_contains($output, 'NIC '.NIC_A.' address '.NIC_CONTESTED.': multiple eligible TeemIP hosts')
                && str_contains($output, "Last verified assignment: link $oldLink to address $contestedHost")
                && NicAddresses($aId)[NIC_CONTESTED]['id'] === $oldLink,
                'Ambiguity must report the prior verified assignment and allow its native withdrawal interval.'
            );
            ExpireFixtureReplica($addressClass, $oldLink, $period);
            ExpireFixtureReplica($addressClass, $adoptedLink, $period);
            RunCollector($sDirectory, true);
            Verify(
                !isset(NicAddresses($aId)[NIC_CONTESTED])
                && NicAddresses($aId)[NIC_SHARED] === $initial[NIC_SHARED]
                && NicAddresses($bId)[NIC_CONTESTED]['id'] === $adoptedLink && FixtureReplicas(
                    $addressClass,
                    $adoptedLink
                )->Count() === 0
                && MetaModel::GetObject($addressClass, $manualLink, false) !== null,
                'Ambiguity must withdraw only the source-created pair and preserve unrelated and adopted manual pairs.'
            );
            unlink($stateFile);
            $overlapScope = ManualIpLink($iCloud, $firstCandidate);
            $overlap = $a;
            $overlap['ips'][] = NIC_TWO_SUBNETS;
            $publish($overlap, $b);
            $output = RunCollector($sDirectory, true);
            Verify(
                str_contains($output, 'NIC '.NIC_A.' address '.NIC_TWO_SUBNETS.': multiple eligible TeemIP subnets')
                && !isset(NicAddresses($aId)[NIC_TWO_SUBNETS])
                && NicAddresses($aId)[NIC_SHARED] === $initial[NIC_SHARED],
                'An ambiguous subnet must be reported without creating an address assignment.'
            );
            RemoveFixtureIpLink($overlapScope);
            $publish($a, $b);
            RunCollector($sDirectory, true);
            $initial = NicAddresses($aId);
            RunCollector($sDirectory, true);
            Verify(
                NicAddresses($aId) === $initial && $initial[NIC_CONTESTED]['host'] === $contestedHost
                && NicAddresses($bId)[NIC_CONTESTED]['id'] === $adoptedLink,
                'Restored resolution must replay stable native links.'
            );
            $seen = [];
            foreach ([NIC_SHARED, NIC_LAST_USE] as $ip) {
                $seen[$ip] = ExpireFixtureReplica($addressClass, $initial[$ip]['id'], $period);
            }
            foreach ([false, true] as $partial) {
                file_put_contents(
                    $stateFile,
                    json_encode(['host' => NIC_LAST_USE, 'partial' => $partial], JSON_THROW_ON_ERROR)
                );
                $failure = RunCollector($sDirectory, true);
                foreach ($seen as $ip => $timestamp) {
                    Verify(
                        FetchFixture(FixtureReplicas($addressClass, $initial[$ip]['id']))->Get(
                            'status_last_seen'
                        ) === $timestamp,
                        'A failed host read must stop updates and expiry for the entire family source.'
                    );
                }
                Verify(
                    str_contains($failure, 'NIC IPv4 assignments unchanged') && NicAddresses($aId) === $initial,
                    'Failed or incomplete target reads must leave verified assignments in place.'
                );
            }
            unlink($stateFile);
        }

        if ($bBridge) {
            $lastUse = $initial[NIC_LAST_USE]['id'];
            ExpireFixtureReplica($addressClass, $lastUse, $period);
            ExpireFixtureReplica($addressClass, $initial[NIC_IP6]['id'], $period);
        }
        $unknown = $a;
        unset($unknown['ips']);
        $unknown['ipv6Ips'] = [];
        $publish($unknown, $b);
        RunCollector($sDirectory, true);
        // Incomplete interface or address inventory must preserve the last verified assignments, even after expiry.
        $after = $snapshot($aId);
        if ($bBridge) {
            if (!is_array($after)) {
                throw new \RuntimeException('Expected native address assignments.');
            }
            Verify(
                $after[NIC_LAST_USE]['id'] === $lastUse && !isset($after[NIC_IP6]) && isset($after[NIC_IP6_B]),
                'An omitted family must preserve aged data while an explicit empty array expires aged rows only.'
            );
        } else {
            Verify($after === NIC_CONTESTED, 'Missing IPv4 observations must preserve the previous scalar.');
        }
        $unknown['ips'] = (object) [];
        $unknown['ipv6Ips'] = [NIC_IP6_B.'/0'];
        $publish($unknown, $b);
        $output = RunCollector($sDirectory, true);
        if ($bBridge) {
            Verify(
                str_contains($output, 'omitted or malformed IPv4 host array'),
                'The native run must report an empty JSON object as a malformed family.'
            );
        }
        Verify($snapshot($aId) === $after, 'Malformed IPv4 must preserve the previous assignments.');

        ExpireFixtureReplica('LogicalInterface', $aId, $period);
        $publish($a, $b, 403);
        $failure = RunCollector($sDirectory, false);
        Verify(
            str_contains($failure, 'Incomplete NIC inventory') && (int) NicObject(NIC_A)->GetKey() === $aId
            && $snapshot($aId) === $after,
            'A failed second NIC page must preserve aged placements and assignments.'
        );
        $publish($a, $b);
        SetEndpoint($sDirectory, $servers, $observers, pageTwoStatus: 403);
        $failure = RunCollector($sDirectory, false);
        Verify(
            str_contains($failure, 'Incomplete IONOS server listing') && (int) NicObject(NIC_A)->GetKey() === $aId
            && $snapshot($aId) === $after,
            'Incomplete parents must preserve all previously verified NIC data.'
        );
        SetEndpoint($sDirectory, $servers, $observers);
        $conflict = CreateFixtureObject(
            'LogicalInterface',
            ['name' => 'Conflicting NIC reservation', 'virtualmachine_id' => $otherVm,
            'provider_resource_id' => NIC_A]
        );
        $failure = RunCollector($sDirectory, true);
        Verify(
            str_contains($failure, 'Conflicting prior placement for NIC '.NIC_A)
            && (int) MetaModel::GetObject('LogicalInterface', $aId)->Get('virtualmachine_id') === $vm,
            'Conflicting prior placement must leave the existing source-owned NIC untouched.'
        );
        MetaModel::GetObject('LogicalInterface', $conflict)->DBDelete();
        RunCollector($sDirectory, true);
        Verify(
            (int) NicObject(NIC_A)->GetKey() === $aId
            && ($bBridge ? NicAddresses($aId)[NIC_LAST_USE]['id'] === $lastUse : $snapshot($aId) === NIC_CONTESTED),
            'Replay after partial input must preserve the verified placement and address.'
        );

        $a['ips'] = array_values(array_filter($a['ips'], static fn (string $ip): bool => $ip !== NIC_MOVING));
        array_unshift($b['ips'], NIC_MOVING);
        if ($bBridge) {
            ExpireFixtureReplica($addressClass, $initial[NIC_MOVING]['id'], $period);
        }
        $publish($a, $b);
        RunCollector($sDirectory, true);
        $moved = $snapshot($bId);
        if ($bBridge) {
            if (!is_array($moved)) {
                throw new \RuntimeException('Expected native address assignments.');
            }
            Verify(
                !isset(NicAddresses($aId)[NIC_MOVING]) && $moved[NIC_MOVING]['host'] === $initial[NIC_MOVING]['host'],
                'Moving a host between NICs must expire its original assignment and retain the IP object.'
            );
            $lastHost = $initial[NIC_LAST_USE]['host'];
            foreach ([$sharedHost, $lastHost] as $host) {
                $ip = MetaModel::GetObject('IPAddress', $host);
                Verify(
                    $ip->Get('status') === 'allocated'
                    && ($ip->GetAttributeFlags('status') & (OPT_ATT_READONLY | OPT_ATT_SLAVE)) === 0,
                    'The native detachment test requires writable allocated addresses.'
                );
            }
            Verify(
                NicAddresses($dId)[NIC_SHARED]['host'] === $sharedHost,
                'Expected a second active VM using the shared address.'
            );
        } else {
            Verify($moved === NIC_MOVING, 'The newly first IPv4 must become the scalar on its receiving NIC.');
            $ipv6Only = $b;
            $ipv6Only['ips'] = [];
            $ipv6Only['ipv6Ips'] = [NIC_IP6];
            $publish($a, $ipv6Only);
            RunCollector($sDirectory, true);
            Verify($snapshot($bId) === '', 'An explicit empty IPv4 list clears the scalar even when IPv6 is present.');
        }
        SetEndpoint($sDirectory, $path, [NicObservation(NIC_B, $b)]);
        RunCollector($sDirectory, true);
        Verify(
            MetaModel::GetObject('LogicalInterface', $aId, false) !== null,
            'Disappearance retains the NIC before its full-load interval.'
        );
        ExpireFixtureReplica('LogicalInterface', $aId, $period);
        if ($bBridge) {
            ExpireFixtureReplica($addressClass, $lastUse, $period);
        }
        RunCollector($sDirectory, true);
        Verify(
            MetaModel::GetObject('LogicalInterface', $aId, false) === null && (int) NicObject(NIC_B)->GetKey() === $bId
            && (int) NicObject(NIC_D)->GetKey() === $dId && MetaModel::GetObject(
                'LogicalInterface',
                $manual,
                false
            ) !== null
            && (int) VmByIdentity($iCloud, NIC_SERVER)->GetKey() === $vm && VmByIdentity(
                $iCloud,
                NIC_SERVER
            )->Get('status') === 'production'
            && $snapshot($bId) === $moved,
            'Withdrawal must delete only the missing source-created NIC and its children.'
        );
        if ($bBridge) {
            Verify(
                MetaModel::GetObject($addressClass, $lastUse, false) === null && FixtureReplicas(
                    $addressClass,
                    $lastUse
                )->Count() === 0
                && MetaModel::GetObject('IPv4Address', $sharedHost)->Get('status') === 'allocated'
                && MetaModel::GetObject('IPv4Address', $lastHost)->Get('status') === 'released'
                && MetaModel::GetObject($addressClass, $manualLink, false) !== null,
                'Native detachment must retain both IP objects and release only the last-use address.'
            );
        }
        foreach ([[$path, $bId], [$secondPath, $dId], [$otherPath, $cId]] as [$endpoint, $interface]) {
            SetEndpoint($sDirectory, $endpoint, []);
            ExpireFixtureReplica('LogicalInterface', $interface, $period);
        }
        if ($bBridge) {
            ExpireFixtureReplica($addressClass, $moved[NIC_MOVING]['id'], $period);
        }
        RunCollector($sDirectory, true);
        RunCollector($sDirectory, true);
        Verify(
            FixtureReplicas('LogicalInterface', $bId)->Count() === 0 && (int) NicObject(NIC_B)->GetKey() === $bId
            && MetaModel::GetObject('LogicalInterface', $dId, false) === null
            && MetaModel::GetObject('LogicalInterface', $cId, false) === null,
            'Complete empty NIC inventory must remove the last source-created NIC and only the replica'
                .' of the reserved NIC.'
        );
        if ($bBridge) {
            Verify(
                !isset(NicAddresses($bId)[NIC_MOVING]) && NicAddresses($bId)[NIC_CONTESTED]['id'] === $adoptedLink
                && MetaModel::GetObject($addressClass, $manualLink, false) !== null,
                'Removing a reconciled NIC replica must preserve the NIC and all existing manual pairs.'
            );
        }
        $config->json_placeholders->full_load_interval = '0';
        $config->asXML($file);
        SetEndpoint($sDirectory, $secondPath, [NicObservation(NIC_D, array_replace($d, ['ips' => []]))]);
        RunCollector($sDirectory, true);
        $zero = (int) NicObject(NIC_D)->GetKey();
        SetEndpoint($sDirectory, $secondPath, []);
        RunCollector($sDirectory, true);
        Verify(
            MetaModel::GetObject('LogicalInterface', $zero, false) === null,
            'Zero interval must execute the native empty full load.'
        );
    } finally {
        file_put_contents($file, $previous);
        if (is_file($stateFile)) {
            unlink($stateFile);
        }
    }
    if ($bBridge) {
        VerifyNicWithoutIpv6($sDirectory, $iProvider);
    }
    echo "Native NIC placement, address authority, replay, ownership and withdrawals passed.\n";
}

/**
 * Exercise a Bridge capability reply without IPv6 Management while retaining real native IPv4 synchronization.
 *
 * @throws \JsonException If JSON processing fails.
 * @throws \OQLException If iTop cannot parse the fixture query.
 * @throws \RuntimeException If a fixture check fails.
 */
function VerifyNicWithoutIpv6(string $sDirectory, int $iProvider): void
{
    $configPath = "$sDirectory/conf/params.local.xml";
    $pagesPath = "$sDirectory/pages.json";
    $previous = file_get_contents($configPath);
    $previousPages = file_get_contents($pagesPath);
    $config = FixtureXml($previous);
    $org = CreateFixtureObject('Organization', ['name' => 'NIC fixture without IPv6']);
    $vdc = 'f97c6ba0-91a5-43d2-8b90-ba890a718000';
    $server = 'f97c6ba0-91a5-43d2-8b90-ba890a718001';
    $vdcPath = "/datacenters/$vdc";
    $records = [];
    $models = ["br-cloud-datamodel", "br-cloud-datamodel-bridge-for-teemip", "br-ionos-cloud-datamodel"];
    $installations = new DBObjectSet(
        DBObjectSearch::FromOQL(
            "SELECT ModuleInstallation WHERE name = 'datamodel'"
        ),
        ['id' => false]
    );
    $installed = FetchFixture($installations)->Get('installed');
    foreach ($models as $model) {
        $item = One(
            'SELECT ModuleInstallation WHERE name = :name AND installed = :installed',
            ['name' => $model, 'installed' => $installed]
        );
        $id = (int) $item->GetKey();
        $records["ModuleInstallation::$id"] = ['class' => 'ModuleInstallation', 'key' => $id, 'code' => 0,
            'fields' => ['name' => $model, 'version' => $item->Get('version')]];
    }
    $stateFile = "$sDirectory/nic-target-state.json";
    file_put_contents(
        $stateFile,
        json_encode(['modules' => ['code' => 0, 'message' => 'Found: 3', 'objects' => $records]], JSON_THROW_ON_ERROR)
    );
    try {
        $config->ionos_org_id = (string) $org;
        $config->asXML($configPath);
        // The native Cloud reconciliation identity uses the provider and VDC UUID across customers.
        SetEndpoint(
            $sDirectory,
            '/datacenters',
            [['id' => $vdc, 'properties' => [
            'name' => 'IPv4-only capability test VDC', 'location' => 'de/txl',
            'secAuthProtection' => false, 'ipv6CidrBlock' => null,
            ]]]
        );
        SetLan($sDirectory, $vdc, 'IPv4-only capability test LAN', false);
        SetEndpoint($sDirectory, "$vdcPath/natgateways", []);
        SetEndpoint($sDirectory, "$vdcPath/networkloadbalancers", []);
        SetEndpoint($sDirectory, "$vdcPath/volumes", []);
        SetEndpoint($sDirectory, "$vdcPath/servers", [VmServer($server, 'IPv4-only capability test VM')]);
        RunCollector($sDirectory, true);
        $cloud = One(
            'SELECT Cloud WHERE provider_resource_id = :id AND org_id = :org AND provider_id = :p',
            ['id' => $vdc, 'org' => $org, 'p' => $iProvider]
        );
        $block = CreateFixtureBlock($org, '10.78.0.0', '10.78.0.255', 'IPv4-only capability test block');
        $subnet = CreateFixtureSubnet($org, $block, '10.78.0.0', '255.255.255.0', 'IPv4-only capability test subnet');
        ManualIpLink((int) $cloud->GetKey(), $subnet);
        $path = "$vdcPath/servers/$server/nics";
        $uuid = '94743218-1b98-43ef-93ec-2b4576b39005';
        SetEndpoint(
            $sDirectory,
            $path,
            [NicObservation(
                $uuid,
                ['name' => 'NIC with no IPv6 capability', 'mac' => '02:00:00:18:00:05', 'lan' => 1,
                'ips' => ['10.78.0.20'], 'ipv6Ips' => [NIC_IP6.'/64'], 'ipv6CidrBlock' => '2001:db8:dd18:1010:1::/80']
            )]
        );
        RunCollector($sDirectory, true);
        $interface = (int) NicObject($uuid)->GetKey();
        $sources = new DBObjectSet(
            DBObjectSearch::FromOQL('SELECT SynchroDataSource WHERE name = :name OR name = :host'),
            [],
            ['name' => "IONOS NIC IPv6 links - org $org - provider $iProvider",
                'host' => "IONOS NAT IPv6 addresses - org $org - provider $iProvider"]
        );
        Verify(
            !is_file("$sDirectory/unexpected-nic-ipv6-read") && $sources->Count() === 0
            && array_keys(NicAddresses($interface)) === ['10.78.0.20'],
            'Bridge without advertised IPv6 must resolve IPv4 without making IPv6 native reads or sources.'
        );
    } finally {
        unlink($stateFile);
        file_put_contents($configPath, $previous);
        file_put_contents($pagesPath, $previousPages);
    }
}
