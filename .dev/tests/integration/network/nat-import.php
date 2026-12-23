<?php

/**
 * Exercise native NAT synchronization through the real Base CLI on an installed iTop.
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
 * Test adoption, native replicas, scoped IPAM matches, retries and retention.
 *
 * @throws \OQLException If iTop cannot parse the fixture query.
 * @throws \JsonException If JSON processing fails.
 * @throws \RuntimeException If a fixture check fails.
 */
function VerifyNatImport(string $sDir, string $sUuid, int $iCloud, int $iLan, int $iOrg, bool $bBridge): void
{
    $natUuid = 'f0ea7840-01e1-428e-ac33-e33b99cd4971';
    $endpoint = "/datacenters/$sUuid/natgateways";
    $properties = [
        'name' => 'Fixture egress', 'publicIps' => ['203.0.113.10', '203.0.113.11'],
        'lans' => [['id' => 1, 'gatewayIps' => ['192.0.2.33/25']]],
    ];
    $retiredUuid = '9b23e5d2-7bcd-4a3b-9041-5b8a9cfe081f';
    $publish = static function (array $properties) use ($sDir, $endpoint, $natUuid, $retiredUuid): void {
        SetEndpoint($sDir, $endpoint, [
            ['id' => $natUuid, 'type' => 'natgateway', 'properties' => $properties],
            ['id' => $retiredUuid, 'type' => 'natgateway', 'properties' => [
                'name' => 'Retired gateway', 'publicIps' => ['203.0.113.15'], 'lans' => [],
            ]],
        ]);
    };
    SetPage($sDir, $sUuid, 'NAT inventory fixture', false, 200, null);
    SetLan($sDir, $sUuid, 'Fixture private LAN', false);

    $publicParent = 'SELECT CloudNatGatewayPublicAddress WHERE nat_gateway_id = :gateway';
    $field = $bBridge ? 'ipaddress_id' : 'address';
    foreach (['CloudNatGatewayPublicAddress', 'CloudNatGatewayLanAddress'] as $class) {
        Verify(
            MetaModel::IsValidAttCode($class, 'address') === !$bBridge
                && MetaModel::IsValidAttCode($class, 'ipaddress_id') === $bBridge,
            'Expected one active NAT address representation.'
        );
    }
    $addressLookup = "SELECT CloudNatGatewayLanAddress WHERE attachment_id = :attachment AND $field = :host";
    $publicLookup = $publicParent." AND $field = :host";
    $key = static fn (string $host) => $bBridge
        ? (int) One(
            'SELECT IPv4Address WHERE org_id = :org AND ip = :host',
            ['org' => $iOrg, 'host' => $host]
        )->GetKey()
        : $host;
    $gatewayLookup = 'SELECT CloudNatGateway WHERE cloud_id = :cloud AND provider_resource_id = :resource';
    if ($bBridge) {
        $publicBlock = CreateFixtureObject('IPv4Block', ['org_id' => $iOrg, 'name' => 'NAT public fixtures',
            'firstip' => '203.0.113.0', 'lastip' => '203.0.113.255']);
        $publicSubnet = CreateFixtureObject('IPv4Subnet', ['org_id' => $iOrg, 'name' => 'NAT public subnet',
            'ip' => '203.0.113.0', 'mask' => '255.255.255.0', 'block_id' => $publicBlock]);
        $publicIp = CreateFixtureObject(
            'IPv4Address',
            ['org_id' => $iOrg, 'ip' => '203.0.113.10', 'subnet_id' => $publicSubnet]
        );
        $block = One("SELECT IPv4Block WHERE org_id = :org AND name = 'Manual IPv4 block'", ['org' => $iOrg]);
        $privateSubnet = CreateFixtureObject('IPv4Subnet', ['org_id' => $iOrg, 'name' => 'NAT private subnet',
            'ip' => '192.0.2.0', 'mask' => '255.255.255.128', 'block_id' => $block->GetKey()]);
        $manual6 = One("SELECT IPv6Block WHERE org_id = :org AND name = 'Manual IPv6 block'", ['org' => $iOrg]);
        $v6Subnet = CreateFixtureObject('IPv6Subnet', ['org_id' => $iOrg, 'name' => 'NAT private IPv6 subnet',
            'ip' => '2001:db8:abcd:3412::', 'mask' => 64, 'block_id' => $manual6->GetKey()]);
        $properties['lans'][0]['gatewayIps'][] = '2001:db8:abcd:3412::1234/64';
        $v6Lookup = "SELECT IPv6Address WHERE org_id = :org AND ip_text = '2001:0db8:abcd:3412:0000:0000:0000:1234'";
        // The collector must create the private hosts and the second public host.
        CreateFixtureObject('IPv4Address', ['org_id' => $iOrg, 'ip' => '203.0.113.12', 'subnet_id' => $publicSubnet]);
        CreateFixtureObject('IPv4Address', ['org_id' => $iOrg, 'ip' => '203.0.113.13', 'subnet_id' => $publicSubnet]);
        $alternateIp = CreateFixtureObject(
            'IPv4Address',
            ['org_id' => $iOrg, 'ip' => '203.0.113.14', 'subnet_id' => $publicSubnet]
        );
    }
    $parent = MetaModel::GetObject('Cloud', $iCloud);
    $other = One(
        'SELECT Cloud WHERE provider_resource_id = :vdc AND org_id = :org AND provider_id = :provider',
        ['vdc' => SECOND_VDC, 'org' => $iOrg, 'provider' => $parent->Get('provider_id')]
    );
    SetEndpoint($sDir, '/datacenters/'.SECOND_VDC.'/natgateways', [['id' => $natUuid, 'type' => 'natgateway',
        'properties' => ['name' => 'Gateway in second VDC', 'publicIps' => [], 'lans' => []]]]);
    $reserved = CreateFixtureObject('CloudNatGateway', ['org_id' => $iOrg, 'cloud_id' => $iCloud,
        'provider_resource_id' => $natUuid, 'name' => 'Reserved NAT gateway']);
    $lockedFields = ['cloud_id', 'provider_resource_id', 'org_id', 'name'];
    VerifyFixtureFieldLocks(MetaModel::GetObject('CloudNatGateway', $reserved), $lockedFields, false);
    $publish($properties);
    RunCollector($sDir, true);
    foreach ([4, 6] as $family) {
        $hostSource = new DBObjectSet(DBObjectSearch::FromOQL('SELECT SynchroDataSource WHERE name = :name'), [], [
            'name' => "IONOS NAT IPv$family addresses - org $iOrg - provider ".$parent->Get('provider_id'),
        ]);
        Verify(
            $hostSource->Count() === (int) $bBridge,
            'Native TeemIP host sources must follow the installed modules.'
        );
    }
    $gateway = One($gatewayLookup, ['cloud' => $iCloud, 'resource' => $natUuid]);
    $gid = (int) $gateway->GetKey();
    VerifyFixtureFieldLocks($gateway, $lockedFields, true);
    Verify(
        $gid === $reserved && $gateway->Get('name') === $properties['name'],
        'Expected adoption of the reserved NAT gateway.'
    );
    $retired = One($gatewayLookup, ['cloud' => $iCloud, 'resource' => $retiredUuid]);
    $attachment = One(
        'SELECT CloudNatGatewayLan WHERE nat_gateway_id = :g AND cloud_lan_id = :l',
        ['g' => $gid, 'l' => $iLan]
    );
    $private = One($addressLookup, ['attachment' => $attachment->GetKey(), 'host' => $key('192.0.2.33')]);
    $public = One($publicLookup, ['gateway' => $gid, 'host' => $key('203.0.113.10')]);
    $secondGateway = One($gatewayLookup, ['cloud' => $other->GetKey(), 'resource' => $natUuid]);
    Verify(
        (int) $secondGateway->GetKey() !== $gid && $secondGateway->Get('name') === 'Gateway in second VDC',
        'Identical gateway UUIDs in two VDCs must resolve to separate CIs.'
    );
    VerifyNativeReplica('CloudNatGateway', (int) $secondGateway->GetKey(), SECOND_VDC."/$natUuid");
    $gatewayKey = "$sUuid/$natUuid";
    VerifyNativeReplica('CloudNatGateway', $gid, $gatewayKey);
    VerifyNativeReplica('CloudNatGatewayLan', (int) $attachment->GetKey(), "$gatewayKey/1");
    VerifyNativeReplica('CloudNatGatewayLanAddress', (int) $private->GetKey(), "$gatewayKey/1/192.0.2.33");
    VerifyNativeReplica('CloudNatGatewayPublicAddress', (int) $public->GetKey(), "$gatewayKey/203.0.113.10");
    Verify(
        $gateway->Get('public_addresses_list')->Count() === 2,
        'Expected both public addresses on the gateway.'
    );
    VerifyNatRuleImport(
        $sDir,
        $gatewayKey,
        "$sUuid/$retiredUuid",
        $gid,
        (int) $retired->GetKey(),
        (int) $public->GetKey(),
        $iOrg,
        $bBridge
    );
    if ($bBridge) {
        $v6 = One($v6Lookup, ['org' => $iOrg]);
        $v6Key = (int) $v6->GetKey();
        $v6Assignment = One($addressLookup, ['attachment' => $attachment->GetKey(), 'host' => $v6Key]);
        Verify(
            (int) $v6->Get('subnet_id') === $v6Subnet && (int) $v6Assignment->Get('ipaddress_id') === (int) $v6Key,
            'A discovered IPv6 host must be created and linked in the VDC subnet.'
        );
        $privateIp = $key('192.0.2.33');
        $createdIp = $key('203.0.113.11');
        VerifyNativeReplica('IPv4Address', (int) $privateIp, "$iOrg/192.0.2.33");
        VerifyNativeReplica('IPv4Address', (int) $createdIp, "$iOrg/203.0.113.11");
        VerifyNativeReplica('IPv6Address', $v6Key, "$iOrg/$v6Subnet/2001:db8:abcd:3412::1234");
        Verify(
            (int) $public->Get('ipaddress_id') === $publicIp && (int) $private->Get('ipaddress_id') === $privateIp
            && (int) MetaModel::GetObject('IPv4Address', $privateIp)->Get('subnet_id') === $privateSubnet
            && (int) MetaModel::GetObject('IPv4Address', $createdIp)->Get('subnet_id') === $publicSubnet,
            'Expected reuse of the public host and creation in the matching public and private subnets.'
        );
        $public->Set('ipaddress_id', $alternateIp);
        $public->DBUpdate();
    }
    $manual = CreateFixtureObject(
        'CloudNatGatewayPublicAddress',
        ['nat_gateway_id' => $gid, $field => $key('203.0.113.12')]
    );
    $adopted = CreateFixtureObject(
        'CloudNatGatewayPublicAddress',
        ['nat_gateway_id' => $gid, $field => $key('203.0.113.13')]
    );
    $properties['name'] = 'Renamed fixture gateway';
    $properties['publicIps'] = ['203.0.113.10','203.0.113.13'];
    $properties['lans'][0]['gatewayIps'][0] = '192.0.2.33/26';
    $publish($properties);
    RunCollector($sDir, true);
    RunCollector($sDir, true);
    $current = One($gatewayLookup, ['cloud' => $iCloud, 'resource' => $natUuid]);
    $updated = One($addressLookup, ['attachment' => $attachment->GetKey(), 'host' => $key('192.0.2.33')]);
    Verify(
        (int) $current->GetKey() === $gid && $current->Get('name') === $properties['name']
        && $updated->GetKey() === $private->GetKey(),
        'Expected an in-place rename and stable host assignment after a CIDR change.'
    );
    $survivor = One($publicLookup, ['gateway' => $gid, 'host' => $key('203.0.113.12')]);
    $manualReplicas = new DBObjectSet(DBObjectSearch::FromOQL(
        "SELECT SynchroReplica WHERE dest_class = 'CloudNatGatewayPublicAddress' AND dest_id = :id"
    ), [], ['id' => $manual]);
    Verify(
        (int) $survivor->GetKey() === $manual && $manualReplicas->Count() === 0
            && $current->Get('public_addresses_list')->Count() === 4,
        'An unrelated manual assignment must stay unmanaged.'
    );
    VerifyNativeReplica('CloudNatGatewayPublicAddress', $adopted, "$gatewayKey/203.0.113.13");
    if ($bBridge) {
        Verify(
            (int) One($v6Lookup, ['org' => $iOrg])->GetKey() === $v6Key
            && One(
                $addressLookup,
                ['attachment' => $attachment->GetKey(), 'host' => $v6Key]
            )->GetKey() === $v6Assignment->GetKey(),
            'Repeated imports must reuse the same IPv6 host and its LAN assignment.'
        );
        $public->Reload();
        Verify(
            (int) $public->Get('ipaddress_id') === $alternateIp,
            'A bound native replica must preserve a manually reassigned IP reference.'
        );
        Verify(
            (int) $updated->Get('ipaddress_id') === $privateIp,
            'Changing the reported prefix must keep the unique host associated with the VDC.'
        );
    }
    SetEndpoint($sDir, "/datacenters/".SECOND_VDC."/natgateways", [], 403);
    $properties['name'] = 'Incomplete inventory';
    $publish($properties);
    RunCollector($sDir, false);
    Verify(
        One($gatewayLookup, ['cloud' => $iCloud, 'resource' => $natUuid])->Get('name') === 'Renamed fixture gateway',
        'A forbidden NAT page must prevent changes based on the partial inventory.'
    );
    SetEndpoint($sDir, "/datacenters/".SECOND_VDC."/natgateways", []);
    SetEndpoint($sDir, $endpoint, []);
    RunCollector($sDir, true);
    Verify(
        MetaModel::GetObject('CloudNatGatewayPublicAddress', $manual, false) !== null
        && MetaModel::GetObject('CloudNatGateway', $gid, false) !== null,
        'A withdrawn gateway with a manual child must retain that assignment.'
    );
    Verify(
        MetaModel::GetObject('CloudNatGateway', $retired->GetKey(), false) !== null,
        'The native ignore policy must retain a gateway absent from the next inventory.'
    );
    if ($bBridge) {
        Verify(
            $key('203.0.113.11') === $createdIp && $key('192.0.2.33') === $privateIp,
            'The native NAT sources must retain shared IPAM hosts.'
        );
    }
    $privateSet = new DBObjectSet(
        DBObjectSearch::FromOQL($addressLookup),
        [],
        ['attachment' => $attachment->GetKey(), 'host' => $key('192.0.2.33')]
    );
    Verify(
        $privateSet->Count() === 1 && FetchFixture($privateSet)->GetKey() === $private->GetKey(),
        'An omitted private assignment must retain its identity.'
    );
    echo "Native NAT adoption, replica keys, rename, prefix changes, scoped IPs, retries and retention passed.\n";
}

/**
 * Verify scoped SNAT rules and failure handling through native synchronization in both profiles.
 *
 * @throws \OQLException If iTop cannot parse the fixture query.
 * @throws \JsonException If JSON processing fails.
 * @throws \RuntimeException If a fixture check fails.
 */
function VerifyNatRuleImport(
    string $sDir,
    string $sGatewayKey,
    string $sOtherKey,
    int $iGatewayId,
    int $iOtherId,
    int $iPublicId,
    int $iOrg,
    bool $bBridge
): void {
    $path = static function (string $key): string {
        [$vdc, $gateway] = explode('/', $key);
        return "/datacenters/$vdc/natgateways/$gateway/rules";
    };
    $id = '02379f88-aa48-41f0-a16f-8510f62d8bd9';
    $item = ['id' => $id, 'type' => 'natgateway-rule', 'properties' => [
        'name' => 'HTTPS egress', 'type' => 'SNAT', 'protocol' => 'TCP', 'sourceSubnet' => '192.0.2.0/25',
        'targetSubnet' => '198.51.100.192/26', 'targetPortRange' => ['start' => 0, 'end' => 443],
        'publicIp' => '203.0.113.10',
    ]];
    $other = $item;
    $other['properties']['publicIp'] = '203.0.113.15';
    unset($other['properties']['protocol'], $other['properties']['targetPortRange']);
    $lookup = static fn (int $gateway) => One(
        'SELECT CloudNatGatewayRule WHERE nat_gateway_id = :gateway AND provider_resource_id = :uuid',
        ['gateway' => $gateway, 'uuid' => $id]
    );
    $allocationCount = static fn (string $class) => (new DBObjectSet(
        DBObjectSearch::FromOQL("SELECT $class WHERE org_id = :org"),
        [],
        ['org' => $iOrg]
    ))->Count();
    if ($bBridge) {
        $addresses = $allocationCount('IPv4Address');
        $subnets = $allocationCount('IPv4Subnet');
    }
    SetEndpoint($sDir, $path($sGatewayKey), [$item]);
    SetEndpoint($sDir, $path($sOtherKey), [$other]);
    RunCollector($sDir, true);
    $rule = $lookup($iGatewayId);
    $ruleId = (int) $rule->GetKey();
    $sibling = $lookup($iOtherId);
    Verify(
        $ruleId !== (int) $sibling->GetKey() && $sibling->Get('protocol') === 'all'
        && $sibling->Get('destination_port_start') === null && $sibling->Get('destination_port_end') === null,
        'A rule UUID must be scoped by its gateway; an omitted protocol defaults to all.'
    );
    VerifyNativeReplica('CloudNatGatewayRule', $ruleId, "$sGatewayKey/$id");
    VerifyNativeReplica('CloudNatGatewayRule', (int) $sibling->GetKey(), "$sOtherKey/$id");
    VerifyFixtureFieldLocks($rule, ['provider_resource_id'], true);
    Verify(
        $rule->Get('rule_type') === 'snat' && $rule->Get('protocol') === 'tcp'
        && $rule->Get('source_cidr') === '192.0.2.0/25' && $rule->Get('destination_cidr') === '198.51.100.192/26'
        && (string) $rule->Get('destination_port_start') === '0' && (string) $rule->Get(
            'destination_port_end'
        ) === '443'
        && (int) $rule->Get('public_address_id') === $iPublicId,
        'Expected the observed rule and its existing translation address assignment.'
    );
    $rules = MetaModel::GetObject('CloudNatGateway', $iGatewayId)->Get('rules_list');
    Verify($rules->Count() === 1 && (int) $rules->Fetch()->GetKey() === $ruleId, 'The gateway must list its rule.');
    if ($bBridge) {
        Verify(
            $allocationCount('IPv4Address') === $addresses && $allocationCount('IPv4Subnet') === $subnets,
            'Rule filter CIDRs must not create IPAM hosts or subnets.'
        );
    }

    RunCollector($sDir, true);
    Verify((int) $lookup($iGatewayId)->GetKey() === $ruleId, 'Replaying the same rule must preserve its identity.');
    VerifyNativeReplica('CloudNatGatewayRule', $ruleId, "$sGatewayKey/$id");

    $item['properties']['name'] = 'TCP egress';
    $item['properties']['targetPortRange'] = ['start' => 80];
    unset($item['properties']['targetSubnet']);
    SetEndpoint($sDir, $path($sGatewayKey), [$item]);
    RunCollector($sDir, true);
    $renamed = $lookup($iGatewayId);
    Verify(
        (int) $renamed->GetKey() === $ruleId && $renamed->Get('name') === 'TCP egress'
        && $renamed->Get('protocol') === 'tcp' && (string) $renamed->Get('destination_cidr') === ''
        && (string) $renamed->Get('destination_port_start') === '80' && (string) $renamed->Get(
            'destination_port_end'
        ) === '443',
        'The same TCP rule must update its reported lower bound and preserve the omitted upper bound.'
    );

    $item['properties']['name'] = 'Incomplete rule refresh';
    VerifyNetworkSourceIsolation($sDir, explode('/', $sGatewayKey)[0], $path($sGatewayKey), $item);
    Verify(
        $lookup($iGatewayId)->Get('name') === 'TCP egress',
        'A truncated rule response must preserve the last confirmed settings.'
    );
    $item['properties']['publicIp'] = '203.0.113.15';
    SetEndpoint($sDir, $path($sGatewayKey), [$item]);
    RunCollector($sDir, false);
    Verify(
        (int) $lookup($iGatewayId)->Get('public_address_id') === $iPublicId,
        'A rule must never select a translation address belonging to another gateway.'
    );

    SetEndpoint($sDir, $path($sGatewayKey), []);
    SetEndpoint($sDir, $path($sOtherKey), []);
    RunCollector($sDir, true);
    Verify((int) $lookup($iGatewayId)->GetKey() === $ruleId, 'The source retains omitted rules.');
}

/**
 * A failed source preserves its CIs while independent later sources still finish before the CLI reports failure.
 *
 * @param array<string,mixed> $aRule
 * @throws \JsonException If JSON processing fails.
 * @throws \OQLException If iTop cannot parse the fixture query.
 * @throws \RuntimeException If a fixture check fails.
 */
function VerifyNetworkSourceIsolation(string $sDir, string $sVdc, string $sRulePath, array $aRule): void
{
    $configPath = "$sDir/conf/params.local.xml";
    $settings = file_get_contents($configPath);
    $pages = file_get_contents("$sDir/pages.json");
    $balancerId = '5162258f-8c03-48ca-9baa-e05c97e64b53';
    $vpnId = 'ec7aabbe-96ac-4285-a27d-dc881343033b';
    $databaseId = 'e86079af-fc05-4d40-8909-8b5a11f486ba';
    try {
        $config = FixtureXml($settings);
        $config->ionos_products = 'compute,vpn,dbaas/mariadb';
        $config->ionos_api_bases = 'https://127.0.0.1:8443,'
            .'https://vpn.de-txl.localhost:8443,'
            .'https://mariadb.de-txl.localhost:8443/v2';
        $config->asXML($configPath);
        SetEndpoint($sDir, "/datacenters/$sVdc/lans", [
            ['id' => '1', 'properties' => ['name' => 'Fixture private LAN', 'public' => false]],
            ['id' => '2', 'properties' => ['name' => 'Fixture listener LAN', 'public' => true]],
        ]);
        $balancer = ['id' => $balancerId, 'type' => 'networkloadbalancer',
            'properties' => ['name' => 'Independent listener', 'listenerLan' => 2, 'targetLan' => 1,
                'ips' => [], 'lbPrivateIps' => []]];
        $ipsec = ['id' => $vpnId, 'properties' => ['name' => 'Independent IPsec', 'version' => 'IKEv2',
            'tier' => 'STANDARD', 'gatewayIP' => '203.0.113.10',
            'connections' => [['datacenterId' => $sVdc, 'lanId' => '1', 'ipv4CIDR' => '192.0.2.33/25']]]];
        $publish = static function () use ($sDir, $sVdc, &$balancer, &$ipsec): void {
            SetEndpoint($sDir, "/datacenters/$sVdc/networkloadbalancers", [$balancer]);
            SetEndpoint($sDir, '/ipsecgateways', [$ipsec]);
        };
        $check = static function () use (&$balancer, &$ipsec): void {
            foreach (['CloudNetworkLoadBalancer' => $balancer, 'CloudIpsecGateway' => $ipsec] as $class => $item) {
                $ci = One("SELECT $class WHERE provider_resource_id = :uuid", ['uuid' => $item['id']]);
                Verify(
                    $ci->Get('name') === $item['properties']['name'],
                    "Expected $class to import despite the NAT failure."
                );
            }
        };
        $publish();
        SetEndpoint($sDir, '/wireguardgateways', []);
        SetEndpoint($sDir, 'mariadb.de-txl.localhost:8443/v2/clusters', []);
        SetEndpoint($sDir, $sRulePath, [$aRule], totalCount: 2);
        $output = RunCollector($sDir, false);
        Verify(str_contains($output, $sRulePath), 'The failed run must identify the incomplete NAT rule scope.');
        $check();

        SetEndpoint($sDir, $sRulePath, []);
        $natPath = '/datacenters/'.SECOND_VDC.'/natgateways';
        SetEndpoint($sDir, $natPath, [], 403);
        $balancer['properties']['name'] = 'Renamed during gateway failure';
        $ipsec['properties']['name'] = 'Renamed during gateway failure';
        $publish();
        $output = RunCollector($sDir, false);
        Verify(str_contains($output, $natPath), 'The failed run must identify the incomplete NAT gateway scope.');
        $check();

        SetEndpoint($sDir, $natPath, []);
        SetEndpoint($sDir, '/ipsecgateways', [], 403);
        PublishMariaDbCluster($sDir, 'de-txl', $databaseId, $sVdc, 'Database during VPN failure', '192.0.2.33');
        $output = RunCollector($sDir, false);
        Verify(str_contains($output, 'de-txl/ipsec'), 'The failed run must identify the incomplete VPN scope.');
        $service = One(
            "SELECT CloudDatabaseService WHERE engine = 'MariaDB' AND provider_resource_id = :id",
            ['id' => $databaseId]
        );
        Verify(
            $service->Get('name') === 'Database during VPN failure',
            'An incomplete VPN inventory must allow the later MariaDB service source to import.'
        );
    } finally {
        file_put_contents($configPath, $settings);
        file_put_contents("$sDir/pages.json", $pages);
    }
}
