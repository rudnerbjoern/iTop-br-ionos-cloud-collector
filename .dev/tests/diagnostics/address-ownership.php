<?php

/**
 * Compare staged IP references with the choices allowed by each bridge field.
 *
 * @copyright   Copyright (C) 2026 Björn Rudner
 * @license     https://www.gnu.org/licenses/gpl-3.0.en.html
 */

declare(strict_types=1);

use BR\IonosCloud\Collector\CheckedTargetRead;
use BR\IonosCloud\Collector\NetworkIpSources;
use BR\IonosCloud\Collector\NfsSources;
use BR\IonosCloud\Collector\NicSync;

require_once __DIR__.'/address-owner-target.php';
const VDC = '8c67b890-4656-4b79-b92d-25d5e60c583e';
const RESOURCE = '8b272811-dc1a-44c3-8db7-93566b99179d';
const RULE_ID = 'd90fe463-7ffe-42fb-9708-3ba9a6fb6bab';
const HOST_IP = '10.70.0.8';
const PUBLIC_IP = '198.51.100.8';
const NULL_VALUE = '<NULL>';

$src = dirname(__DIR__, 3).'/collectors/src';
foreach (
    ['CheckedTargetRead','NfsCollectors','NatCollectors','VpnCollectors','NlbCollectors','AlbCollectors',
    'AlbRoutingCollectors','ClassicLoadBalancerCollectors','ManagedDatabaseCollectors'] as $file
) {
    require_once "$src/$file.php";
}
$modelRoot = $argv[1] ?? dirname(__DIR__, 4).'/iTop-br-cloud-datamodel';
$fields = [];
foreach (['br-cloud-datamodel-bridge-for-teemip','br-cloud-datamodel-storage-bridge-for-teemip'] as $module) {
    $model = simplexml_load_file("$modelRoot/$module/datamodel.$module.xml", options: LIBXML_NONET);
    if (!$model) {
        throw new RuntimeException("Cannot load $module from $modelRoot");
    }
    foreach ($model->xpath('/itop_design/classes/class') ?: [] as $class) {
        $selector = 'fields/field[target_class="IPAddress" or target_class="IPv4Address"]';
        foreach ($class->xpath($selector) ?: [] as $field) {
            $fields[(string) $class['id']][(string) $field['id']] = $field;
        }
    }
}

/**
 * Run the Base pre-upload hook on the same header and value array that the CSV carries.
 *
 * @param array<string,mixed> $aRow
 * @return array<string,mixed>
 */
function ProcessCsv(Collector $source, array $aRow): array
{
    $header = array_keys($aRow);
    $values = array_values($aRow);
    $process = new ReflectionMethod($source, 'ProcessLineBeforeSynchro');
    $process->invokeArgs($source, [&$header, 0]);
    $process->invokeArgs($source, [&$values, 1]);
    return array_combine($header, $values);
}

/**
 * Return the source and its actual resolved address cell for each TeemIP service field.
 *
 * @throws \RuntimeException If a required input or operation fails.
 */
function AddressRows(int $iAddressOrg): Generator
{
    $nics = new NicSync(
        new CheckedTargetRead(static fn() => throw new LogicException('Unexpected NIC read')),
        [],
        null,
        10,
        8,
        $iAddressOrg,
        []
    );
    NetworkIpSources::SetContext([], [], 'test', 10, 8, $iAddressOrg, 'IPAM', false, [], [], $nics);
    $parent = [VDC, RESOURCE];
    foreach (
        [
        BRIonosNatGatewayPublicAddressCollector::class => $parent,
        BRIonosNatGatewayLanAddressCollector::class => [...$parent,'1'],
        BRIonosVpnIpsecGatewayCollector::class => [VDC],
        BRIonosVpnWireGuardGatewayCollector::class => [VDC],
        BRIonosVpnLanAddressCollector::class => [...$parent,'1'],
        BRIonosVpnInterfaceAddressCollector::class => $parent,
        BRIonosNlbListenerAddressCollector::class => [...$parent,'private'],
        BRIonosNlbBackendAddressCollector::class => $parent,
        BRIonosNlbRuleTargetCollector::class => [...$parent,RULE_ID],
        BRIonosAlbListenerAddressCollector::class => [...$parent,'private'],
        BRIonosAlbBackendAddressCollector::class => $parent,
        ] as $class => $path
    ) {
        $class::Configure([], 'test', 10, 8, true);
        $source = new $class();
        $field = count($path) === 1 ? 'public_endpoint_id' : 'ipaddress_id';
        $public = $field === 'public_endpoint_id' || $class === BRIonosNatGatewayPublicAddressCollector::class;
        $row = [$field => $public ? PUBLIC_IP : HOST_IP];
        (new ReflectionMethod($source, 'resolveReferences'))->invokeArgs($source, [&$row,55,$path]);
        if (!array_key_exists($field, $row)) {
            throw new RuntimeException("Missing address cell $field");
        }
        yield [$source, $field, $row[$field], $public ? 202 : 201];
    }

    $classic = new BRIonosClassicLoadBalancerCollector();
    $classic::UseIpam(true);
    $classic::SetContext([], 'test', static fn() => 55);
    $row = ProcessCsv($classic, ['cloud_id' => VDC,'ip_address_id' => HOST_IP]);
    yield [$classic,'ip_address_id',$row['ip_address_id'], 201];

    $member = new BRIonosAlbTargetGroupMemberCollector();
    $member::SetContext(
        [['primary_key' => 'member','ipaddress_id' => HOST_IP,'network' => VDC.'/1','warning' => null]],
        'test',
        10,
        8,
        true
    );
    if (!(new ReflectionMethod($member, 'prepareHosts'))->invoke($member)) {
        throw new RuntimeException('Target group member placement failed');
    }
    $row = ProcessCsv($member, ['primary_key' => 'member','ipaddress_id' => HOST_IP]);
    yield [$member,'ipaddress_id',$row['ipaddress_id'], 201];

    foreach (
        [BRIonosMariaDbServiceCollector::class,BRIonosPostgreSqlServiceCollector::class,
        BRIonosMongoDbServiceCollector::class,BRIonosValkeyServiceCollector::class] as $class
    ) {
        $class::Configure([], 'test', 10, 8, true, $iAddressOrg);
        $source = new $class();
        $row = ProcessCsv(
            $source,
            ['primary_key' => RESOURCE,'location_id' => 'de/fra','cloud_lan_id' => VDC.'/1','ipaddress_id' => HOST_IP]
        );
        yield [$source,'ipaddress_id',$row['ipaddress_id'], 201];
    }

    $nas = new BRIonosNfsClusterCollector();
    NfsSources::SetContext(
        [['primary_key' => RESOURCE,'cloud_id' => VDC,'cloud_lan_id' => '1','address' => HOST_IP]],
        [],
        'test',
        10,
        8,
        true,
        false,
        $iAddressOrg
    );
    $row = (new ReflectionMethod($nas, 'Fetch'))->invoke($nas);
    $row['ipaddress_id'] ??= NULL_VALUE;
    $row = ProcessCsv($nas, $row);
    yield [$nas,'ipaddress_id',$row['ipaddress_id'], 201];
}

$gaps = 0;
foreach (
    [
    'same owner control' => [10,false],
    'separate owner' => [20,false],
    'separate owner and duplicate' => [20,true]
    ] as $scenario => [$addressOrg,$duplicate]
) {
    InitializeOwnerFixture($addressOrg, $duplicate);
    echo "\n$scenario\nsource | staged host | address owner selectable | update policy\n";
    $checked = [];
    foreach (AddressRows($addressOrg) as [$source,$field,$cell,$expected]) {
        $definition = json_decode(
            file_get_contents($source->GetSynchroDataSourceDefinitionFile())
                ?: throw new RuntimeException('Missing source definition.'),
            true,
            flags: JSON_THROW_ON_ERROR
        );
        $class = $definition['scope_class'];
        $owner = in_array($class, ['CloudIpsecGateway','CloudWireGuardGateway'], true) ? 'CloudVpnGateway' : $class;
        $attribute = $fields[$owner][$field] ?? throw new RuntimeException("Missing bridge field $owner.$field");
        $checked[$owner][$field] = true;
        $filter = (string) $attribute->filter ?: 'SELECT '.(string) $attribute->target_class;
        $choices = DiagnosticLookupTable::Select(str_replace(':this->org_id', '10', $filter));
        $policy = array_column($definition['attribute_list'], null, 'attcode')[$field];
        $match = $policy['reconciliation_attcode'] ?: 'id';
        $hosts = $cell === NULL_VALUE ? [] : DiagnosticLookupTable::Select(
            "SELECT IPAddress WHERE $match = ".DiagnosticLookupTable::$db->quote((string) $cell)
        );
        $correct = array_keys($hosts) === [$expected];
        $selectable = isset($choices[$expected]);
        printf("%s | %s | %s | %s\n", get_class($source), $cell, $selectable ? 'yes' : 'no', $policy['update_policy']);
        if (isset($hosts[301])) {
            throw new RuntimeException("Address reconciliation includes the wrong organization for $class.$field");
        }
        if (!$correct || !$selectable) {
            if ($scenario === 'same owner control') {
                throw new RuntimeException("Unexpected control or ambiguous/wrong host for $class.$field");
            }
            $gaps++;
        }
    }
    foreach ($fields as $class => $attributes) {
        if (array_diff_key($attributes, $checked[$class] ?? [])) {
            throw new RuntimeException("Unexercised bridge address field in $class");
        }
    }
}
echo "\nCombinations with an unresolved reference or an excluded address owner: $gaps\n";
exit($gaps ? 2 : 0);
