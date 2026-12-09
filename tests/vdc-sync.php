<?php

/**
 * Synchronize virtual datacenters and their LANs against an isolated iTop and a loopback IONOS fixture.
 *
 * @copyright   Copyright (C) 2026 Björn Rudner
 * @license     https://www.gnu.org/licenses/gpl-3.0.en.html
 */

declare(strict_types=1);

namespace BR\IonosCloud\Collector\Tests;

use Config;
use DBObjectSearch;
use DBObjectSet;
use MetaModel;
use RuntimeException;
use SimpleXMLElement;

require_once __DIR__ . '/nat-import.php';
require_once __DIR__ . '/pcc-import.php';
require_once __DIR__ . '/subnet-import.php';

const SECOND_VDC = '22222222-0000-4000-8000-123456789abc';

/** Fail the test without exposing connection credentials. */
function verify(bool $ok, string $message): void
{
    if (!$ok) {
        throw new RuntimeException($message);
    }
}

/** Age a replica on the disposable target relative to the database clock. */
function expireFixtureReplica(string $class, int $id, int $interval): void
{
    $replica = one('SELECT SynchroReplica WHERE dest_class = :class AND dest_id = :id', compact('class', 'id'));
    $cutoff = \SynchroExecution::GetDataBaseCurrentDateTime();
    $cutoff->modify('-'.($interval + 120).' seconds');
    $replica->Set('status_last_seen', $cutoff->format('Y-m-d H:i:s'));
    $replica->DBUpdate();
}

/** Verify the source binding and stable provider key in iTop's native replica table. */
function verifyNativeReplica(string $class, int $id, string $expectedKey): void
{
    $replica = one('SELECT SynchroReplica WHERE dest_class = :class AND dest_id = :id', ['class' => $class, 'id' => $id]);
    $source = MetaModel::GetObject('SynchroDataSource', $replica->Get('sync_source_id'));
    $data = $replica->LoadExtendedDataFromTable($source->GetDataTable());
    verify($source->Get('scope_class') === $class && $source->Get('reconciliation_policy') === 'use_attributes'
        && $source->Get('delete_policy') === 'ignore' && $replica->Get('status') === 'synchronized'
        && $data['primary_key'] === $expectedKey, "Unexpected native source, policy or replica key for $class.");
}

/** Serve pages over authenticated local TLS for the actual IONOS HTTP client. */
function serveIonos(string $directory): void
{
    $context = stream_context_create(['ssl' => ['local_cert' => "$directory/cert.pem", 'local_pk' => "$directory/key.pem"]]);
    $server = stream_socket_server('tls://127.0.0.1:8443', $error, $message, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, $context);
    verify(is_resource($server), 'Could not bind the IONOS fixture.');
    while (true) {
        $client = @stream_socket_accept($server, 60);
        if (!$client) {
            continue;
        }
        $request = fgets($client);
        $authenticated = false;
        $host = '';
        while (($header = fgets($client)) !== false && trim($header) !== '') {
            if (stripos($header, 'Host:') === 0) {
                $host = strtolower(trim(substr($header, 5)));
            }
            if (trim($header) === 'Authorization: Bearer '.getenv('IONOS_TOKEN')) {
                $authenticated = true;
            }
        }
        $url = explode(' ', trim((string) $request))[1] ?? '';
        parse_str(parse_url($url, PHP_URL_QUERY) ?: '', $query);
        // Keep provider JSON objects distinct from arrays through the fixture transport.
        $pages = (array) json_decode(file_get_contents("$directory/pages.json"), flags: JSON_THROW_ON_ERROR);
        $path = parse_url($url, PHP_URL_PATH);
        $response = (array) ($pages[$host.$path] ?? $pages[$path] ?? ['status' => 404, 'items' => []]);
        $embedded = $pages["$path/networkloadbalancers"] ?? null;
        if ($embedded !== null && ($query['depth'] ?? null) === '2') {
            $response = ['status' => 200, 'items' => [], 'entities' => ['networkloadbalancers' => [
                'items' => array_map(static fn ($item) => ['id' => $item->id], $embedded->items),
            ]]];
        }
        $offset = (int) ($query['offset'] ?? 0);
        if (is_file("$directory/volume-requests")) {
            file_put_contents("$directory/volume-requests", "$path $offset\n", FILE_APPEND);
        }
        if (str_starts_with($host, 'mariadb.') && is_file("$directory/mariadb-requests")) {
            file_put_contents("$directory/mariadb-requests", "$host$path $offset\n", FILE_APPEND);
        }
        if ($path === '/ipblocks' && is_file("$directory/reservation-offsets")) {
            file_put_contents("$directory/reservation-offsets", "$offset\n", FILE_APPEND);
        }
        $status = $authenticated ? ($offset > 0 ? ($response['pageTwoStatus'] ?? $response['status']) : $response['status']) : 403;
        $rows = str_ends_with($path, '/networkloadbalancers') ? $response['items']
            : array_slice($response['items'], $offset, isset($query['limit']) ? (int) $query['limit'] : null);
        $advertisesNext = str_ends_with($path, '/balancednics')
            || (str_contains($path, '/applicationloadbalancers/') && str_ends_with($path, '/forwardingrules'));
        if ($advertisesNext) {
            $rows = array_slice($response['items'], $offset, 1);
        }
        $payload = isset($response['entities']) ? ['entities' => $response['entities']]
            : ['items' => $rows, 'totalCount' => $response['totalCount'] ?? count($response['items'])];
        if ($advertisesNext && $offset + count($rows) < count($response['items'])) {
            $payload['_links']['next']['href'] = '?offset='.($offset + count($rows)).'&limit=1';
        }
        if (str_starts_with($host, 'mariadb.') || str_starts_with($host, 'postgresql.') || str_starts_with($host, 'mongodb.') || str_starts_with($host, 'in-memory-db.')) {
            $payload = ['items' => $rows];
            if (str_starts_with($path, '/v2/')) {
                $next = $offset + count($rows);
                $payload['_links'] = $next < count($response['items']) ? ['next' => "https://$host$path?offset=$next"] : [];
            } else {
                $payload['total'] = count($response['items']);
            }
        }
        $body = json_encode($payload, JSON_THROW_ON_ERROR);
        fwrite($client, "HTTP/1.1 $status Fixture\r\nContent-Type: application/json\r\nConnection: close\r\nContent-Length: ".strlen($body)."\r\n\r\n".$body);
        fclose($client);
    }
}

/** Start a local fixture service, without inheriting a console output stream. */
function startService(array $command)
{
    $process = proc_open($command, [
        0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w'],
    ], $pipes);
    verify(is_resource($process), 'Cannot start local fixture process.');
    return $process;
}

/** Read exact native source identities for the disposable installation. */
function fixtureSourceIds(): array
{
    $sources = new DBObjectSet(DBObjectSearch::FromOQL("SELECT SynchroDataSource WHERE name LIKE 'IONOS %'"));
    $ids = [];
    while ($source = $sources->Fetch()) {
        $name = $source->Get('name');
        verify(!isset($ids[$name]), "Duplicate source: $name");
        $ids[$name] = (int) $source->GetKey();
    }
    ksort($ids);
    return $ids;
}

/** Execute the Base CLI and check source identity and first use for every component fixture. */
function runCollector(string $directory, bool $expectSuccess, string ...$flags): string
{
    $before = fixtureSourceIds();
    $command = [PHP_BINARY, '-d', "curl.cainfo=$directory/cert.pem", "$directory/exec.php", ...$flags];
    $process = proc_open($command, [0=>['file','/dev/null','r'], 1=>['pipe','w'], 2=>['redirect',1]], $pipes, $directory);
    $output = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    $status = proc_close($process);
    $output = str_replace([getenv('ITOP_TEST_ADMIN_PASSWORD'), getenv('IONOS_TOKEN'), getenv('ITOP_TEST_DB_PASSWORD')], '[redacted]', $output);
    verify(($status === 0) === $expectSuccess, "Unexpected Base exit $status. ".substr($output, -3000));
    // The historical upgrade fixture first runs a pinned collector that predates first-use sources.
    if (is_dir(__DIR__.'/nat-upgrade-inputs') && !is_file("$directory/collectors/src/SourceDefinitions.php")) {
        return $output;
    }
    $after = fixtureSourceIds();
    verify(array_diff_assoc($before, $after) === [], 'The collector removed or replaced an existing synchronization source.');
    $created = array_diff_key($after, $before);
    if (in_array('--configure_only', $flags, true)) {
        verify($created === [], 'Configuration created a synchronization source.');
    } elseif ($status === 0) {
        foreach ($created as $name => $id) {
            $replicas = new DBObjectSet(DBObjectSearch::FromOQL('SELECT SynchroReplica WHERE sync_source_id = :source'), [], ['source' => $id]);
            verify($replicas->Count() > 0, "New source $name has no replicas after its first successful import.");
        }
    }
    return $output;
}

/** Return the sole object matching the supplied fixture criteria. */
function one(string $oql, array $parameters = [])
{
    $set = new DBObjectSet(DBObjectSearch::FromOQL($oql), [], $parameters);
    verify($set->Count() === 1, "Expected one object for $oql.");
    return $set->Fetch();
}

/** Return link IDs indexed by TeemIP object ID to check the list without relying on display order. */
function ipLinks(int $cloudId): array
{
    $set = new DBObjectSet(DBObjectSearch::FromOQL('SELECT lnkCloudToIPObject WHERE cloud_id = :cloud'), [], ['cloud' => $cloudId]);
    $links = [];
    while ($link = $set->Fetch()) {
        $key = (int) $link->Get('ipobject_id');
        verify(!isset($links[$key]), 'Duplicate TeemIP link.');
        $links[$key] = (int) $link->GetKey();
    }
    ksort($links);
    return $links;
}

/** Check link ownership recorded by the native iTop synchronization engine. */
function verifyAllocationReplica(int $linkId, bool $created, string $sourceName, string $key): void
{
    $replica = one('SELECT SynchroReplica WHERE dest_class = :class AND dest_id = :id', [
        'class' => 'lnkCloudToIPObject', 'id' => $linkId,
    ]);
    $source = MetaModel::GetObject('SynchroDataSource', $replica->Get('sync_source_id'));
    $row = $replica->LoadExtendedDataFromTable($source->GetDataTable());
    verify($source->Get('name') === $sourceName && $source->Get('scope_class') === 'lnkCloudToIPObject'
        && $row['primary_key'] === $key && $replica->Get('status') === 'synchronized'
        && (bool) $replica->Get('status_dest_creator') === $created,
        'Unexpected native VDC allocation link ownership or replica status.');
}

/** Place a native allocation replica just beyond the specified full-load interval. */
function ageAllocationReplica(int $linkId, int $period): void
{
    $replica = one('SELECT SynchroReplica WHERE dest_class = :class AND dest_id = :id', [
        'class' => 'lnkCloudToIPObject', 'id' => $linkId,
    ]);
    $seen = \SynchroExecution::GetDataBaseCurrentDateTime();
    $seen->modify('-'.($period + 60).' seconds');
    $replica->Set('status_last_seen', $seen->format('Y-m-d H:i:s'));
    $replica->DBUpdate();
}

/** Create a manual link whose identity must survive subsequent synchronizations. */
function manualIpLink(int $cloudId, int $objectId): int
{
    $link = MetaModel::NewObject('lnkCloudToIPObject');
    $link->Set('cloud_id', $cloudId);
    $link->Set('ipobject_id', $objectId);
    $link->DBInsert();
    return (int) $link->GetKey();
}

/** Return the unique native software entry suitable for a DBServer of this version. */
function databaseSoftwareId(string $name, string $version, string $vendor): int
{
    return (int) one("SELECT Software WHERE name = :name AND version = :version AND vendor = :vendor AND type = 'DBServer'",
        compact('name', 'version', 'vendor'))->GetKey();
}

/** Enable the specified database sources and their prerequisites in the distributed order. */
function enableDatabaseFixtureSources(SimpleXMLElement $config, string $dir, array $needed): void
{
    $sequence = $config->addChild('collectors_launch_sequence');
    $sequence->addAttribute('type', 'array');
    foreach (simplexml_load_file("$dir/collectors/params.distrib.xml")->collectors_launch_sequence->collector as $source) {
        $entry = $sequence->addChild('collector');
        $entry->addChild('name', (string) $source->name);
        $entry->addChild('rank', (string) $source->rank);
        $entry->addChild('enable', in_array((string) $source->name, $needed, true) ? 'yes' : 'no');
    }
}

/** Replace one endpoint between synchronous collection runs, retaining the other VDC's LAN response. */
function setEndpoint(string $directory, string $path, array $items, int $status = 200, ?int $pageTwoStatus = null, ?int $totalCount = null): void
{
    $file = "$directory/pages.json";
    $pages = is_file($file) ? (array) json_decode(file_get_contents($file), flags: JSON_THROW_ON_ERROR) : [];
    $pages[$path] = ['status' => $status, 'items' => $items, 'pageTwoStatus' => $pageTwoStatus, 'totalCount' => $totalCount];
    if ($path === '/datacenters') {
        foreach ($items as $item) {
            $id = is_object($item) ? $item->id : $item['id'];
            $pages["/datacenters/$id/securitygroups"] ??= ['status' => 200, 'items' => []];
            $pages["/datacenters/$id/loadbalancers"] ??= ['status' => 200, 'items' => []];
            $pages["/datacenters/$id/applicationloadbalancers"] ??= ['status' => 200, 'items' => []];
        }
    }
    foreach (['/wireguardgateways' => 'peers', '/ipsecgateways' => 'tunnels'] as $gatewayPath => $child) {
        if (str_ends_with($path, $gatewayPath)) {
            foreach ($items as $item) {
                $pages[$path.'/'.$item['id'].'/'.$child] ??= ['status' => 200, 'items' => []];
            }
        }
    }
    if (str_ends_with($path, '/nics')) {
        foreach ($items as $item) {
            $pages[$path.'/'.$item['id'].'/firewallrules'] ??= ['status' => 200, 'items' => []];
        }
    }
    if (str_ends_with($path, '/natgateways')) {
        foreach ($items as $item) {
            $pages[$path.'/'.$item['id'].'/rules'] ??= ['status' => 200, 'items' => []];
        }
    }
    if (str_ends_with($path, '/networkloadbalancers') || str_ends_with($path, '/applicationloadbalancers')) {
        foreach ($items as $item) {
            $pages[$path.'/'.$item['id'].'/forwardingrules'] ??= ['status' => 200, 'items' => []];
        }
    }
    if (str_ends_with($path, '/servers')) {
        foreach ($items as $item) {
            $pages[$path.'/'.$item['id'].'/nics'] ??= ['status' => 200, 'items' => []];
            $pages[$path.'/'.$item['id'].'/volumes'] ??= ['status' => 200, 'items' => []];
        }
    }
    file_put_contents($file, json_encode($pages, JSON_THROW_ON_ERROR));
}

/** Supply VDCs in two locations so LAN IDs can repeat across Clouds. */
function setPage(string $directory, string $uuid, string $name, bool $protection, int $status = 200,
    ?string $cidr = '2001:db8:abcd:1200::/56', string $otherName = 'Other VDC', ?string $otherCidr = null, string $otherLocation = 'de/fra/2'): void
{
    $item = ['id'=>$uuid, 'type'=>'datacenter', 'metadata'=>['state'=>'BUSY'],
        'properties'=>['name'=>$name, 'description'=>'Fixture VDC', 'location'=>'de/txl',
        'secAuthProtection'=>$protection, 'ipv6CidrBlock'=>$cidr]];
    $other = $item;
    $other['id'] = SECOND_VDC;
    $other['properties']['name'] = $otherName;
    $other['properties']['location'] = $otherLocation;
    $other['properties']['ipv6CidrBlock'] = $otherCidr;
    setEndpoint($directory, '/datacenters', [$item, $other], $status);
}

/** Set a LAN response with a scoped ID, optional provider name and native visibility flag. */
function setLan(string $directory, string $uuid, ?string $name, bool $public, int $status = 200): void
{
    $properties = ['public' => $public];
    if ($name !== null) {
        $properties['name'] = $name;
    }
    setEndpoint($directory, "/datacenters/$uuid/lans", [['id' => '1', 'type' => 'lan', 'properties' => $properties]], $status);
}

/** Exercise the native lifecycle of the last reported LAN in its VDC. */
function verifyLanLifecycle(string $directory, string $uuid, int $cloud, int $org, int $lan, int $otherLan): void
{
    $lookup = "SELECT SynchroReplica WHERE dest_class = 'CloudLan' AND dest_id = :id";
    $replica = one($lookup, ['id' => $lan]);
    $replicaId = (int) $replica->GetKey();
    $source = MetaModel::GetObject('SynchroDataSource', $replica->Get('sync_source_id'));
    $period = (int) $source->Get('full_load_periodicity');
    verify($period === 604800 && $source->Get('delete_policy') === 'update'
        && $source->Get('delete_policy_update') === 'status:obsolete', 'Expected native LAN retirement after the configured grace period.');
    $manual = natFixtureObject('CloudLan', ['name' => 'Manual LAN', 'org_id' => $org, 'cloud_id' => $cloud,
        'provider_resource_id' => '900']);
    $verifyManual = static function () use ($lookup, $manual): void {
        $replicas = new DBObjectSet(DBObjectSearch::FromOQL($lookup), [], ['id' => $manual]);
        verify(MetaModel::GetObject('CloudLan', $manual)->Get('status') === 'implementation' && $replicas->Count() === 0,
            'The manual LAN must keep its default implementation status without a synchronization replica.');
    };
    $verifyManual();
    runCollector($directory, true);
    $verifyManual();
    $reasons = [];
    verify((MetaModel::GetObject('CloudLan', $lan)->GetSynchroReplicaFlags('status', $reasons) & OPT_ATT_SLAVE) !== 0
        && (MetaModel::GetObject('CloudLan', $manual)->GetAttributeFlags('status') & (OPT_ATT_SLAVE | OPT_ATT_READONLY)) === 0,
        'Only the synchronized LAN must have a locked status.');
    $gateway = natFixtureObject('CloudNatGateway', ['name' => 'LAN lifecycle gateway', 'org_id' => $org, 'cloud_id' => $cloud,
        'provider_resource_id' => '578aeeec-aa54-424a-b70b-b71337b4acae']);
    $link = natFixtureObject('CloudNatGatewayLan', ['nat_gateway_id' => $gateway, 'cloud_lan_id' => $lan]);

    setEndpoint($directory, "/datacenters/$uuid/lans", []);
    runCollector($directory, true);
    verify(MetaModel::GetObject('CloudLan', $lan)->Get('status') === 'production', 'A recently seen LAN must stay in production.');
    $seen = \SynchroExecution::GetDataBaseCurrentDateTime();
    $seen->modify('-'.($period + 60).' seconds');
    $replica = one($lookup, ['id' => $lan]);
    $replica->Set('status_last_seen', $seen->format('Y-m-d H:i:s'));
    $replica->DBUpdate();

    setLan($directory, SECOND_VDC, null, true, 403);
    runCollector($directory, false);
    verify(MetaModel::GetObject('CloudLan', $lan)->Get('status') === 'production'
        && one($lookup, ['id' => $lan])->Get('status') === 'synchronized',
        'An incomplete LAN listing must preserve an expired replica and its CI.');

    setEndpoint($directory, '/datacenters/'.SECOND_VDC.'/lans', []);
    runCollector($directory, true);
    $retired = MetaModel::GetObject('CloudLan', $lan);
    $attachment = MetaModel::GetObject('CloudNatGatewayLan', $link);
    verify($retired->Get('status') === 'obsolete' && (int) $retired->Get('cloud_id') === $cloud
        && (string) $retired->Get('provider_resource_id') === '1' && one($lookup, ['id' => $lan])->Get('status') === 'obsolete'
        && (int) $attachment->Get('cloud_lan_id') === $lan && (int) $attachment->Get('nat_gateway_id') === $gateway,
        'A complete empty snapshot must retire the expired LAN on its original CI and preserve the NAT attachment.');
    verify(MetaModel::GetObject('CloudLan', $otherLan)->Get('status') === 'production', 'A recently seen LAN must keep its status.');
    $verifyManual();

    setLan($directory, $uuid, 'Renamed LAN', true);
    setLan($directory, SECOND_VDC, null, true);
    runCollector($directory, true);
    $returned = one("SELECT CloudLan WHERE cloud_id = :cloud AND provider_resource_id = '1'", ['cloud' => $cloud]);
    $replica = one($lookup, ['id' => $lan]);
    $attachment = MetaModel::GetObject('CloudNatGatewayLan', $link);
    verify((int) $returned->GetKey() === $lan && $returned->Get('status') === 'production'
        && (int) $replica->GetKey() === $replicaId && $replica->Get('status') === 'synchronized'
        && (int) $attachment->Get('cloud_lan_id') === $lan && (int) $attachment->Get('nat_gateway_id') === $gateway,
        'The unchanged provider row must reactivate the original LAN with its original replica and NAT relationship.');
    $verifyManual();
}

if (($argv[1] ?? '') === 'serve-ionos') {
    serveIonos($argv[2]);
    exit;
}

verify(getenv('ITOP_TEST_MODE') === '1' && getenv('ITOP_TEST_DB_HOST') === 'test-db'
    && getenv('ITOP_TEST_DB_NAME') === 'itop_test' && getenv('ITOP_TEST_DB_USER') === 'itop_test'
    && getenv('IONOS_TOKEN') === false, 'This fixture requires the isolated iTop runner with no live IONOS token.');
$root = '/var/www/html/';
require $root.'approot.inc.php';
require_once $root.'core/config.class.inc.php';
$itop = new Config($root.'conf/production/config-itop.php');
verify($itop->Get('db_host') === 'test-db' && $itop->Get('db_name') === 'itop_test' && $itop->Get('db_user') === 'itop_test',
    'iTop is not connected to the disposable database.');
require_once $root.'application/startup.inc.php';
if (($argv[1] ?? '') === 'verify-nat-upgrade-snapshot') {
    require_once __DIR__ . '/nat-upgrade.php';
    verifyUpgradedNatSnapshot($argv[2]);
    exit;
}

$admin = one("SELECT User WHERE login = 'admin'");
$rest = one("SELECT URP_Profiles WHERE name = 'REST Services User'");
$links = new DBObjectSet(DBObjectSearch::FromOQL('SELECT URP_UserProfile WHERE userid = :u AND profileid = :p'),
    [], ['u'=>$admin->GetKey(), 'p'=>$rest->GetKey()]);
if ($links->Count() === 0) {
    $link = MetaModel::NewObject('URP_UserProfile');
    $link->Set('userid', $admin->GetKey());
    $link->Set('profileid', $rest->GetKey());
    $link->DBInsert();
}

$inputs = '/extension/.dev';
$directory = sys_get_temp_dir().'/ionos-base-'.bin2hex(random_bytes(7));
verify(mkdir($directory, 0700) && mkdir("$directory/conf") && mkdir("$directory/collectors"), 'Cannot create private test directory.');
copy("$inputs/base/exec.php", "$directory/exec.php");
symlink("$inputs/base/core", "$directory/core");
copy("$inputs/base/conf/params.distrib.xml", "$directory/conf/params.distrib.xml");
$copy = startService(['cp', '-R', "$inputs/module/.", "$directory/collectors"]);
verify(proc_close($copy) === 0, 'Could not copy the collector package into the fixture.');
$listOptions = ['offset' => true, 'depth' => 1];
$fixturePlan = ['compute'=>['bases'=>['https://127.0.0.1:8443'],
    'resources'=>['/datacenters'=>$listOptions, '/datacenters/{datacenterId}/lans'=>$listOptions,
        '/datacenters/{datacenterId}/natgateways'=>['offset'=>false, 'depth'=>1],
        '/datacenters/{datacenterId}/natgateways/{natGatewayId}/rules'=>['offset'=>false, 'depth'=>1],
        '/targetgroups'=>$listOptions, '/datacenters/{datacenterId}/applicationloadbalancers'=>$listOptions,
        '/datacenters/{datacenterId}/applicationloadbalancers/{applicationLoadBalancerId}/forwardingrules'=>['offset'=>false, 'depth'=>1, 'nextOffset'=>true],
        '/datacenters/{datacenterId}/networkloadbalancers'=>$listOptions + ['verifyEmbedded' => 'networkloadbalancers'],
        '/datacenters/{datacenterId}/networkloadbalancers/{networkLoadBalancerId}/forwardingrules'=>['offset'=>false, 'depth'=>1],
        '/backupunits'=>['offset'=>false, 'depth'=>1],
        '/pccs'=>['offset'=>false, 'depth'=>1], '/ipblocks'=>$listOptions, '/images'=>['offset'=>false, 'depth'=>1],
        '/datacenters/{datacenterId}/loadbalancers'=>$listOptions,
        '/datacenters/{datacenterId}/loadbalancers/{loadbalancerId}/balancednics'=>['offset'=>false, 'depth'=>1, 'nextOffset'=>true],
        '/datacenters/{datacenterId}/securitygroups'=>$listOptions,
        '/datacenters/{datacenterId}/securitygroups/{securityGroupId}/rules'=>$listOptions,
        '/datacenters/{datacenterId}/volumes'=>$listOptions,
        '/datacenters/{datacenterId}/servers'=>$listOptions,
        '/datacenters/{datacenterId}/servers/{serverId}/nics'=>$listOptions,
        '/datacenters/{datacenterId}/servers/{serverId}/nics/{nicId}/firewallrules'=>$listOptions,
        '/datacenters/{datacenterId}/servers/{serverId}/volumes'=>$listOptions]]];
if (is_file("$inputs/nfs-only") || is_file("$inputs/source-lifecycle-only")) {
    $fixturePlan['nfs'] = ['bases' => ['https://nfs.de-fra.localhost:8443'], 'resources' => [
        '/clusters' => ['offset' => true, 'syntheticNext' => true],
        '/clusters/{clusterId}/shares' => ['offset' => true, 'syntheticNext' => true],
    ]];
}
$fixturePlan['vpn'] = ['bases' => ['https://vpn.de-txl.localhost:8443', 'https://vpn.de-fra.localhost:8443'], 'resources' => [
    '/ipsecgateways' => ['offset' => true], '/wireguardgateways' => ['offset' => true],
    '/ipsecgateways/{gatewayId}/tunnels' => ['offset' => true], '/wireguardgateways/{gatewayId}/peers' => ['offset' => true],
]];
foreach (['mariadb-v1' => '', 'dbaas/mariadb' => '/v2'] as $product => $version) {
    $fixturePlan[$product] = [
        'bases' => ["https://mariadb.de-txl.localhost:8443$version", "https://mariadb.de-fra.localhost:8443$version"],
        'resources' => ['/clusters' => ['offset' => true]],
    ];
}
$fixturePlan['dbaas/psql'] = [
    'bases' => ['https://postgresql.de-txl.localhost:8443/v2', 'https://postgresql.de-fra.localhost:8443/v2'],
    'resources' => ['/clusters' => ['offset' => true]],
];
$fixturePlan['dbaas/mongo'] = [
    'bases' => ['https://mongodb.de-fra.localhost:8443/v2'],
    'resources' => ['/clusters' => ['offset' => true]],
];
$fixturePlan['dbaas/inmemorydb'] = [
    'bases' => ['https://in-memory-db.de-fra.localhost:8443/v2'],
    'resources' => ['/clusters' => ['offset' => true]],
];
foreach (['dbaas/mariadb' => '/backups', 'dbaas/psql' => '/backups', 'dbaas/mongo' => '/snapshots', 'dbaas/inmemorydb' => '/snapshots'] as $product => $path) {
    $fixturePlan[$product]['resources'][$path] = ['offset' => true];
}
file_put_contents("$directory/collectors/resources.json", json_encode($fixturePlan, JSON_THROW_ON_ERROR));
$mode = trim(file_get_contents("$inputs/bridge-mode"));
$genericOnly = in_array($mode, ['Generic', 'GenericBridge'], true);
$modules = GetModulesInfo();
verify(isset($modules['br-cloud-datamodel']) && isset($modules['br-ionos-cloud-datamodel']) === !$genericOnly,
    'The installed cloud modules differ from the selected variant.');
verify(MetaModel::IsValidAttCode('Cloud', 'ionos_sec_auth_protection') === !$genericOnly,
    'The IONOS field must be installed exclusively by its add-on.');
$providers = new DBObjectSet(DBObjectSearch::FromOQL("SELECT Organization WHERE code = 'IONOS'"));
verify($providers->Count() === ($genericOnly ? 0 : 1), 'Unexpected IONOS sample data selection.');
if ($genericOnly) {
    $provider = MetaModel::NewObject('Organization');
    $provider->Set('name', 'Generic test provider');
    $provider->DBInsert();
} else {
    $provider = $providers->Fetch();
}
$customer = MetaModel::NewObject('Organization');
$customer->Set('name', 'VDC test customer '.basename($directory));
$customer->DBInsert();
$bridge = isset($modules['br-cloud-datamodel-bridge-for-teemip']);
$expectedBridge = in_array($mode, ['Bridge', 'GenericBridge'], true);
verify($bridge === $expectedBridge, 'Installed bridge differs from requested test configuration.');
verify(MetaModel::IsValidAttCode('Cloud', 'ip_objects_list') === $expectedBridge,
    'The neutral IP object list must follow TeemIP availability independently of the IONOS add-on.');
if ($bridge) {
    $customerBlocks = DBObjectSearch::FromOQL('SELECT IPv6Block WHERE org_id = :org');
    $customerScope = ['org' => $customer->GetKey()];
    verify((new DBObjectSet($customerBlocks, [], $customerScope))->Count() === 0,
        'The first import must start with an empty customer IPv6 address space.');
}
$xml = new SimpleXMLElement('<parameters/>');
$xml->itop_url = 'http://127.0.0.1:8082';
$xml->itop_login = 'admin';
$xml->itop_password = getenv('ITOP_TEST_ADMIN_PASSWORD');
$xml->ionos_products = 'compute';
$xml->ionos_org_id = (string) $customer->GetKey();
$xml->ionos_provider_id = (string) $provider->GetKey();
$xml->asXML("$directory/conf/params.local.xml");
putenv('IONOS_TOKEN='.bin2hex(random_bytes(24)));
$cert = startService(['openssl', 'req', '-x509', '-newkey', 'rsa:2048', '-nodes',
    '-keyout', "$directory/key.pem", '-out', "$directory/cert.pem", '-subj', '/CN=127.0.0.1',
    '-addext', 'subjectAltName=IP:127.0.0.1,DNS:vpn.de-txl.localhost,DNS:vpn.de-fra.localhost,DNS:mariadb.de-txl.localhost,DNS:mariadb.de-fra.localhost,DNS:postgresql.de-txl.localhost,DNS:postgresql.de-fra.localhost,DNS:mongodb.de-fra.localhost,DNS:in-memory-db.de-fra.localhost,DNS:nfs.de-fra.localhost', '-days', '1']);
verify(proc_close($cert) === 0, 'Could not create ephemeral TLS identity.');
putenv("IONOS_NIC_FIXTURE_DIRECTORY=$directory");
$web = startService([PHP_BINARY, '-S', '127.0.0.1:8082', '-t', $root, __DIR__ . '/nic-target-router.php']);
$ionos = startService([PHP_BINARY, __FILE__, 'serve-ionos', $directory]);
try {
    foreach ([8082, 8443] as $port) {
        for ($attempt = 0; $attempt < 100; ++$attempt) {
            $socket = @stream_socket_client("tcp://127.0.0.1:$port", $errno, $error, 0.1);
            if ($socket) {
                fclose($socket);
                break;
            }
            usleep(30000);
        }
        verify((bool) $socket, "Fixture service did not listen on $port.");
    }
    $uuid = bin2hex(random_bytes(4)).'-0000-4000-8000-123456789abc';
    $lookup = 'SELECT Cloud WHERE provider_id = :provider AND provider_resource_id = :uuid';
    $lanLookup = "SELECT CloudLan WHERE cloud_id = :cloud AND provider_resource_id = '1'";
    setPage($directory, $uuid, 'VDC before rename', true);
    setLan($directory, $uuid, 'Internal LAN', false);
    setLan($directory, SECOND_VDC, null, true);
    setEndpoint($directory, "/datacenters/$uuid/natgateways", []);
    setEndpoint($directory, "/datacenters/".SECOND_VDC."/natgateways", []);
    setEndpoint($directory, "/datacenters/$uuid/networkloadbalancers", []);
    setEndpoint($directory, "/datacenters/".SECOND_VDC."/networkloadbalancers", []);
    setEndpoint($directory, '/pccs', []);
    setEndpoint($directory, '/backupunits', []);
    setEndpoint($directory, '/targetgroups', []);
    setEndpoint($directory, '/ipblocks', []);
    setEndpoint($directory, '/images', []);
    setEndpoint($directory, "/datacenters/$uuid/volumes", []);
    setEndpoint($directory, "/datacenters/".SECOND_VDC."/volumes", []);
    setEndpoint($directory, "/datacenters/$uuid/servers", []);
    setEndpoint($directory, "/datacenters/".SECOND_VDC."/servers", []);
    if ($genericOnly) {
        $sourceSearch = DBObjectSearch::FromOQL('SELECT SynchroDataSource');
        $sourcesBefore = (new DBObjectSet($sourceSearch))->Count();
        foreach ([['--configure_only'], []] as $flags) {
            $output = runCollector($directory, false, ...$flags);
            verify(str_contains($output, 'br-ionos-cloud-datamodel'), 'Expected the collector to identify the missing IONOS module.');
            verify((new DBObjectSet($sourceSearch))->Count() === $sourcesBefore, 'The collector modified the source list on a generic-only target.');
        }
        $created = new DBObjectSet(DBObjectSearch::FromOQL($lookup), [], ['uuid' => $uuid, 'provider' => $provider->GetKey()]);
        verify($created->Count() === 0, 'The collector imported a Cloud on a generic-only target.');
        echo "Generic-only target rejected before synchronization.\n";
        return;
    }
    require_once __DIR__.'/database-backup-import.php';
    if (is_file("$inputs/database-backup-only")) {
        verifyDatabaseBackupImport($directory, (int) $customer->GetKey(), (int) $provider->GetKey());
        return;
    }
    if (is_file("$inputs/source-lifecycle-only")) {
        require_once __DIR__.'/source-lifecycle.php';
        verifySourceLifecycle($directory, $uuid, (int) $customer->GetKey(), (int) $provider->GetKey(), $bridge);
        return;
    }
    if (is_file("$inputs/nfs-only")) {
        require_once __DIR__.'/nfs-import.php';
        verifyNfsImport($directory, $uuid, $bridge);
        return;
    }
    if (is_file("$inputs/subnet-only")) {
        verifySubnetImport($directory, $uuid, (int) $customer->GetKey(), $bridge);
        return;
    }
    if (is_file("$inputs/alb-only")) {
        require_once __DIR__.'/alb-import.php';
        verifyAlbImport($directory, $uuid, (int) $customer->GetKey(), $bridge);
        return;
    }
    if (is_file("$inputs/security-groups-only")) {
        require_once __DIR__.'/security-group-import.php';
        verifySecurityGroupImport($directory, $uuid);
        return;
    }
    if (is_file("$inputs/classic-load-balancer-only")) {
        require_once __DIR__.'/classic-load-balancer-import.php';
        verifyClassicLoadBalancerImport($directory, $uuid, (int) $customer->GetKey(), $bridge);
        return;
    }
    if (is_file("$inputs/pcc-only")) {
        verifyCrossConnectImport($directory, $uuid, (int) $customer->GetKey(), (int) $provider->GetKey());
        echo "Private Cross Connect native synchronization passed.\n";
        return;
    }
    $foreignProvider = MetaModel::NewObject('Organization');
    $foreignProvider->Set('name', 'Other cloud provider');
    $foreignProvider->DBInsert();
    $foreignCloud = MetaModel::NewObject('Cloud');
    $foreignCloud->Set('name', 'Other provider same ID');
    $foreignCloud->Set('provider_id', $foreignProvider->GetKey());
    $foreignCloud->Set('org_id', $customer->GetKey());
    $foreignCloud->Set('provider_resource_id', $uuid);
    $foreignCloud->DBInsert();
    $configPath = "$directory/conf/params.local.xml";
    // Reversing any native prerequisite must be rejected before the Base configures sources.
    $outOfOrder = ['BRIonosNatGatewayCollector', 'BRIonosNicCollector'];
    if ($bridge) {
        $outOfOrder[] = 'BRIonosNicIpv4LinkCollector';
    }
    foreach ($outOfOrder as $name) {
        $invalid = simplexml_load_file($configPath);
        $sequence = $invalid->addChild('collectors_launch_sequence');
        $sequence->addAttribute('type', 'array');
        $early = $sequence->addChild('collector');
        $early->addChild('name', $name);
        $early->addChild('enable', 'yes');
        $early->addChild('rank', '0');
        $invalid->asXML($configPath);
        try {
            $failure = runCollector($directory, false, '--configure_only');
            verify(str_contains($failure, "prerequisites for $name"), "Invalid source order was not rejected for $name. ".substr($failure, -1000));
        } finally {
            $xml->asXML($configPath);
        }
    }
    if (is_file("$inputs/nlb-only") && !is_file("$inputs/nat-only") && !is_file("$inputs/vpn-only")) {
        enableDatabaseFixtureSources($xml, $directory, [
            'BRIonosVdcCollector', 'BRIonosPrivateCrossConnectCollector', 'BRIonosLanCollector',
            'BRIonosVdcIpv6BlockCollector', 'BRIonosVdcIpv6AllocationCollector',
            'BRIonosNatIpv4Collector', 'BRIonosNatIpv6Collector', 'BRIonosNatGatewayCollector',
            'BRIonosNatGatewayPublicAddressCollector', 'BRIonosNlbCollector',
            'BRIonosNlbListenerAddressCollector', 'BRIonosNlbBackendAddressCollector',
            'BRIonosNlbForwardingRuleCollector', 'BRIonosNlbRuleTargetCollector',
        ]);
        $xml->asXML($configPath);
    }
    runCollector($directory, true, '--configure_only');
    runCollector($directory, true);
    $source = one('SELECT SynchroDataSource WHERE name = :name', [
        'name' => 'IONOS VDCs - org '.$customer->GetKey().' - provider '.$provider->GetKey(),
    ]);
    $attributes = new DBObjectSet(DBObjectSearch::FromOQL(
        'SELECT SynchroAttribute WHERE sync_source_id = :source AND attcode = :field'
    ), [], ['source' => $source->GetKey(), 'field' => 'ip_objects_list']);
    verify($attributes->Count() === 0 || !(bool) $attributes->Fetch()->Get('update'),
        'The VDC source must never overwrite the entire Cloud IP list.');
    $csv = fopen("$directory/data/BRIonosVdcCollector-1.csv", 'rb');
    verify(is_resource($csv), 'Missing Base collection output.');
    $columns = fgetcsv($csv, 0, ';', '"', '\\');
    fclose($csv);
    verify(is_array($columns) && !in_array('ip_objects_list', $columns, true) && !in_array('ipv6_block_id', $columns, true),
        'The VDC CSV must leave individual TeemIP links to the allocation import.');
    $cloud = one($lookup, ['uuid'=>$uuid, 'provider'=>$provider->GetKey()]);
    $id = $cloud->GetKey();
    $otherCloud = one($lookup, ['uuid' => SECOND_VDC, 'provider' => $provider->GetKey()]);
    require_once __DIR__ . '/mariadb-import.php';
    require_once __DIR__ . '/postgresql-import.php';
    require_once __DIR__ . '/mongodb-import.php';
    if (is_file("$inputs/mongodb-only")) {
        verifyMongoDbImport($directory, $uuid, (int) $customer->GetKey(), (int) $provider->GetKey(), $bridge);
        return;
    }
    require_once __DIR__ . '/valkey-import.php';
    if (is_file("$inputs/valkey-only")) {
        verifyValkeyImport($directory, $uuid, (int) $customer->GetKey(), (int) $provider->GetKey(), $bridge);
        return;
    }
    if (is_file("$inputs/postgresql-only")) {
        verifyPostgreSqlImport($directory, $uuid, (int) $customer->GetKey(), (int) $provider->GetKey(), $bridge);
        return;
    }
    if (is_file("$inputs/mariadb-only")) {
        verifyMariaDbImport($directory, $uuid, (int) $id, (int) $otherCloud->GetKey(), (int) $customer->GetKey(), (int) $provider->GetKey(), $bridge);
        return;
    }
    require_once __DIR__ . '/volume-import.php';
    if (is_file("$inputs/volume-only")) {
        verifyVolumeImport($directory, $uuid, (int) $id);
        return;
    }
    require_once __DIR__ . '/reservation-import.php';
    if (is_file("$inputs/reservation-only")) {
        verifyReservationImport($directory, $uuid, (int) $id, (int) $customer->GetKey(), $bridge);
        if (!is_file("$inputs/nic-only")) {
            return;
        }
    }
    if (($argv[1] ?? '') === 'nic-only' || is_file("$inputs/nic-only")) {
        $xml->ionos_page_size = '1';
        $xml->asXML($configPath);
        require_once __DIR__ . '/vm-import.php';
        require_once __DIR__ . '/nic-import.php';
        verifyNicImport($directory, $uuid, (int) $id, (int) $otherCloud->GetKey(), (int) $customer->GetKey(),
            (int) $provider->GetKey(), $bridge);
        return;
    }
    if (($argv[1] ?? '') === 'vm-only' || is_file("$inputs/vm-only")) {
        $xml->ionos_page_size = '1';
        $xml->asXML($configPath);
        require_once __DIR__ . '/vm-import.php';
        verifyVmImport($directory, $uuid, (int) $id, (int) $otherCloud->GetKey(), (int) $customer->GetKey(), (int) $provider->GetKey());
        return;
    }
    $lan = one($lanLookup, ['cloud' => $id]);
    foreach (['cloud_id', 'provider_resource_id', 'org_id', 'public', 'name'] as $code) {
        $reasons = [];
        verify(($lan->GetSynchroReplicaFlags($code, $reasons) & OPT_ATT_SLAVE) !== 0,
            "The native LAN replica must lock CloudLan.$code.");
    }
    $otherLan = one($lanLookup, ['cloud' => $otherCloud->GetKey()]);
    $unrelated = one($lookup, ['uuid' => $uuid, 'provider' => $foreignProvider->GetKey()]);
    foreach (['provider_resource_id', 'provider_id', 'org_id', 'location_id', 'ionos_sec_auth_protection', 'name'] as $code) {
        $reasons = [];
        verify(($cloud->GetSynchroReplicaFlags($code, $reasons) & OPT_ATT_SLAVE) !== 0,
            "The native VDC replica must lock Cloud.$code.");
        verify(($unrelated->GetSynchroReplicaFlags($code, $reasons) & OPT_ATT_SLAVE) === 0,
            "An unmanaged Cloud must be free of synchronization locks on $code.");
    }
    verify($unrelated->Get('provider_resource_id') === $uuid
        && ($unrelated->GetAttributeFlags('provider_resource_id') & (OPT_ATT_SLAVE | OPT_ATT_READONLY)) === 0,
        'A manually entered provider resource ID must remain editable on an unmanaged Cloud.');
    verify($unrelated->GetKey() == $foreignCloud->GetKey() && $unrelated->Get('name') === 'Other provider same ID'
        && $unrelated->Get('cloud_network_resources_list')->Count() === 0, 'The collector modified a Cloud owned by another provider.');
    verify($lan->GetKey() != $otherLan->GetKey() && $lan->Get('name') === 'Internal LAN'
        && $otherLan->Get('name') === 'LAN 1', 'Scoped LAN IDs and fallback names must survive the first synchronization.');
    foreach ([[$cloud, $lan], [$otherCloud, $otherLan]] as [$parentCloud, $expectedLan]) {
        $linked = $parentCloud->Get('cloud_network_resources_list')->GetColumnAsArray('finalclass');
        verify($linked == [$expectedLan->GetKey() => 'CloudLan'],
            'The initial Cloud network resource list must show exactly its own imported LAN.');
    }
    verify((int) $lan->Get('org_id') === (int) $cloud->Get('org_id')
        && (int) $otherLan->Get('org_id') === (int) $otherCloud->Get('org_id'),
        'Each LAN must inherit its owning Cloud organization.');
    verify((int) $lan->Get('public') === 0 && (int) $otherLan->Get('public') === 1,
        'Public and private LAN visibility must match the source.');
    verify($cloud->Get('name') === 'VDC before rename' && $cloud->Get('ionos_sec_auth_protection') === 'yes'
        && (int)$cloud->Get('org_id') === (int)$customer->GetKey() && (int)$cloud->Get('provider_id') === (int)$provider->GetKey(),
        'First synchronization must create the VDC with the configured ownership and protection.');
    verify($cloud->Get('location_id') == one('SELECT Location WHERE name = :name AND org_id = :provider',
        ['name'=>'de/txl', 'provider'=>$provider->GetKey()])->GetKey(), 'Wrong provider location.');
    if (is_dir(__DIR__ . '/nat-upgrade-inputs')) {
        require_once __DIR__ . '/nat-upgrade.php';
        verifyNatUpgrade($root, $directory, $uuid, (int) $id, (int) $lan->GetKey(), (int) $customer->GetKey(), $bridge, $modules);
        return;
    }
    $allocationSources = new DBObjectSet(DBObjectSearch::FromOQL("SELECT SynchroDataSource WHERE scope_class = 'lnkCloudToIPObject'"));
    verify(($allocationSources->Count() > 0) === $bridge, 'Native VDC allocation sources must follow TeemIP availability.');
    if ($bridge) {
        $firstBlock = one('SELECT IPv6Block WHERE org_id = :org AND firstip_text = :first AND lastip_text = :last', [
            'org' => $customer->GetKey(), 'first' => '2001:0db8:abcd:1200:0000:0000:0000:0000',
            'last' => '2001:0db8:abcd:12ff:ffff:ffff:ffff:ffff',
        ]);
        $blockId = (int) $firstBlock->GetKey();
        $blockReplica = one("SELECT SynchroReplica WHERE dest_class = 'IPv6Block' AND dest_id = :id", ['id' => $blockId]);
        verify($blockReplica->Get('status') === 'synchronized' && (bool) $blockReplica->Get('status_dest_creator'),
            'The native IPv6 block source must create the reported /56 in the empty customer address space.');
        $initial = ipLinks((int) $id);
        verify(array_keys($initial) === [$blockId], 'The first import must link the newly synchronized block.');
        $allocationSourceName = 'IONOS VDC IPv6 - org '.$customer->GetKey().' - provider '.$provider->GetKey().' - VDC '.$uuid;
        verifyAllocationReplica($initial[$blockId], true, $allocationSourceName, "$uuid/$blockId");
        $defaultPeriod = 604800;
        $allocationScope = ['name' => $allocationSourceName];
        $sourceLookup = 'SELECT SynchroDataSource WHERE name = :name';
        verify((int) one($sourceLookup, $allocationScope)->Get('full_load_periodicity') === $defaultPeriod
            && (int) $source->Get('full_load_periodicity') === $defaultPeriod,
            'VDC and allocation sources must both use the default seven-day interval.');
        $foreignLinkId = manualIpLink((int) $foreignCloud->GetKey(), $blockId);
        $manual4 = MetaModel::NewObject('IPv4Block');
        $manual4->Set('name', 'Manual IPv4 block');
        $manual4->Set('org_id', $customer->GetKey());
        $manual4->Set('firstip', '192.0.2.0');
        $manual4->Set('lastip', '192.0.2.255');
        $manual4->DBInsert();
        $manual6 = MetaModel::NewObject('IPv6Block');
        $manual6->Set('name', 'Manual IPv6 block');
        $manual6->Set('org_id', $customer->GetKey());
        $manual6->Set('firstip', '2001:db8:abcd:3400::');
        $manual6->Set('lastip', '2001:db8:abcd:34ff:ffff:ffff:ffff:ffff');
        $manual6->DBInsert();
        $manual = [
            (int) $manual4->GetKey() => manualIpLink((int) $id, (int) $manual4->GetKey()),
            (int) $manual6->GetKey() => manualIpLink((int) $id, (int) $manual6->GetKey()),
        ];
        ksort($manual);
        $combined = $manual + $initial;
        ksort($combined);
    }
    $natOnly = is_file("$inputs/nat-only");
    $nlbOnly = is_file("$inputs/nlb-only");
    $vpnOnly = is_file("$inputs/vpn-only");
    if ($natOnly || $nlbOnly || $vpnOnly) {
        if ($natOnly) {
            verifyNatImport($directory, $uuid, (int) $id, (int) $lan->GetKey(), (int) $customer->GetKey(), $bridge);
        }
        if ($nlbOnly) {
            require_once __DIR__ . '/nlb-import.php';
            verifyNlbImport($directory, $uuid, (int) $id, (int) $lan->GetKey(), (int) $customer->GetKey(), $bridge);
        }
        if ($vpnOnly) {
            require_once __DIR__ . '/vpn-import.php';
            verifyVpnImport($directory, $uuid, (int) $id, (int) $otherCloud->GetKey(), (int) $customer->GetKey(), $bridge);
        }
        return;
    }
    $cloud->Set('status', 'implementation');
    $cloud->DBUpdate();
    setPage($directory, $uuid, 'VDC after rename', false);
    setLan($directory, $uuid, 'Renamed LAN', true);
    runCollector($directory, true);
    $renamed = one($lookup, ['uuid'=>$uuid, 'provider'=>$provider->GetKey()]);
    verify($renamed->GetKey() == $id && $renamed->Get('name') === 'VDC after rename'
        && $renamed->Get('ionos_sec_auth_protection') === 'no', 'A second run must update the same VDC.');
    verify($renamed->Get('status') === 'implementation', 'A synchronization changed the iTop lifecycle status.');
    $renamedLan = one($lanLookup, ['cloud' => $id]);
    verify($renamedLan->GetKey() == $lan->GetKey() && $renamedLan->Get('name') === 'Renamed LAN'
        && (int) $renamedLan->Get('public') === 1, 'Renaming a LAN must update the same CI and its public flag.');
    $secondLan = one($lanLookup, ['cloud' => $otherCloud->GetKey()]);
    verify($secondLan->GetKey() == $otherLan->GetKey() && $secondLan->Get('name') === 'LAN 1',
        'Renaming one LAN must preserve the LAN with the same provider ID in the other VDC.');
    if ($bridge) {
        verify(ipLinks((int) $id) === $combined && (new DBObjectSet($customerBlocks, [], $customerScope))->Count() === 2,
            'A repeat import must preserve both IPv6 blocks and every original link ID.');
    }
    setLan($directory, $uuid, 'Partial inventory', false);
    setLan($directory, SECOND_VDC, null, true, 403);
    runCollector($directory, false);
    verify(one($lanLookup, ['cloud' => $id])->Get('name') === 'Renamed LAN',
        'A failed LAN list must stop the import before writing observed LANs in other VDCs.');
    setLan($directory, $uuid, 'Renamed LAN', true);
    setLan($directory, SECOND_VDC, null, true);
    if (!is_file("$inputs/allocation-only")) {
        verifyLanLifecycle($directory, $uuid, (int) $id, (int) $customer->GetKey(), (int) $lan->GetKey(), (int) $otherLan->GetKey());
        if (is_file("$inputs/lan-only") || ($argv[1] ?? '') === 'lan-only') {
            echo "Native LAN retirement, incomplete inventory, relationship retention and reactivation passed.\n";
            return;
        }
    }
    setPage($directory, $uuid, 'Incomplete inventory', true, 403);
    runCollector($directory, false);
    verify(one($lookup, ['uuid'=>$uuid, 'provider'=>$provider->GetKey()])->Get('name') === 'VDC after rename', 'A failed source read changed the VDC.');
    if ($bridge) {
        setPage($directory, $uuid, 'Invalid IPv6 allocation', true, 200, '2001:db8:dead:ab01::/56');
        runCollector($directory, false);
        $unchanged = one($lookup, ['uuid'=>$uuid, 'provider'=>$provider->GetKey()]);
        verify(ipLinks((int) $id) === $combined && $unchanged->Get('name') === 'VDC after rename',
            'A misaligned IPv6 allocation must preserve the previous VDC and its links.');
        $pages = (array) json_decode(file_get_contents("$directory/pages.json"), flags: JSON_THROW_ON_ERROR);
        setEndpoint($directory, '/datacenters', [$pages['/datacenters']->items[1]]);
        runCollector($directory, true);
        verify(ipLinks((int) $id) === $combined, 'An absent VDC must retain all of its allocations.');

        $replacement = MetaModel::NewObject('IPv6Block');
        $replacement->Set('name', 'Replacement IPv6 block');
        $replacement->Set('org_id', $customer->GetKey());
        $replacement->Set('firstip', '2001:db8:abcd:5600::');
        $replacement->Set('lastip', '2001:db8:abcd:56ff:ffff:ffff:ffff:ffff');
        $replacement->DBInsert();
        setPage($directory, $uuid, 'VDC with replacement allocation', true, 200, '2001:db8:abcd:5600::/56',
            otherCidr: '2001:db8:abcd:1200::/56');
        runCollector($directory, true);
        $replaced = ipLinks((int) $id);
        $replacementId = (int) $replacement->GetKey();
        $adopted = one("SELECT SynchroReplica WHERE dest_class = 'IPv6Block' AND dest_id = :id", ['id' => $replacementId]);
        verify($adopted->Get('status') === 'synchronized' && !(bool) $adopted->Get('status_dest_creator'),
            'The native block source must reconcile the pre-existing replacement block.');
        verify(isset($replaced[$replacementId]) && array_diff_key($replaced, [$replacementId => true]) === $combined,
            'A new allocation must appear immediately while the previous allocation and manual links remain.');
        verifyAllocationReplica($replaced[$replacementId], true, $allocationSourceName, "$uuid/$replacementId");
        $otherLinks = ipLinks((int) $otherCloud->GetKey());
        verify(array_keys($otherLinks) === [$blockId], 'Both observed VDCs must receive their own reported allocation.');
        // The old allocation is older than two days but remains valid under the seven-day default.
        $overridePeriod = 172800;
        ageAllocationReplica($initial[$blockId], $overridePeriod);
        runCollector($directory, true);
        verify(ipLinks((int) $id) === $replaced, 'The old allocation must survive within the default interval.');
        $overrideConfig = simplexml_load_file($configPath);
        $overrideConfig->json_placeholders->full_load_interval = (string) $overridePeriod;
        $overrideConfig->asXML($configPath);
        try {
            runCollector($directory, true);
            verify((int) one($sourceLookup, $allocationScope)->Get('full_load_periodicity') === $overridePeriod
                && (int) one($sourceLookup, ['name' => $source->Get('name')])->Get('full_load_periodicity') === $overridePeriod,
                'Both sources must apply the configured full-load interval.');
            $afterExpiry = $replaced;
            unset($afterExpiry[$blockId]);
            verify(ipLinks((int) $id) === $afterExpiry, 'The shorter interval must retire only the expired imported link.');
        } finally {
            $xml->asXML($configPath);
        }
        setPage($directory, $uuid, 'VDC without allocation', true, 200, null, otherCidr: '2001:db8:abcd:1200::/56');
        runCollector($directory, true);
        $cleared = one($lookup, ['uuid' => $uuid, 'provider' => $provider->GetKey()]);
        verify(ipLinks((int) $otherCloud->GetKey()) === $otherLinks, 'Clearing one VDC must preserve the link of the other VDC.');
        verify(ipLinks((int) $id) === $afterExpiry && $cleared->Get('name') === 'VDC without allocation',
            'An explicitly empty allocation list must retain recently seen links until expiry.');
        ageAllocationReplica($replaced[$replacementId], $defaultPeriod);
        runCollector($directory, true);
        verify(ipLinks((int) $id) === $manual && ipLinks((int) $otherCloud->GetKey()) === $otherLinks,
            'An empty snapshot must remove only expired imported links in its own VDC.');
        setPage($directory, $uuid, 'VDC with allocation', true);
        runCollector($directory, true);
        $recurring = ipLinks((int) $id);
        verify(isset($recurring[$blockId]), 'A recurring allocation must recreate its link.');
        setPage($directory, $uuid, 'VDC matching manual allocation', true, 200, '2001:db8:abcd:3400::/56');
        runCollector($directory, true);
        verify(ipLinks((int) $id) === $recurring, 'Matching a manual link must retain the previous imported link within the interval.');
        $manualBlockId = (int) $manual6->GetKey();
        verifyAllocationReplica($manual[$manualBlockId], false, $allocationSourceName, "$uuid/$manualBlockId");
        ageAllocationReplica($recurring[$blockId], $defaultPeriod);
        ageAllocationReplica($manual[$manualBlockId], $defaultPeriod);
        setPage($directory, $uuid, 'VDC after manual match', true, 200, null);
        runCollector($directory, true);
        verify(ipLinks((int) $id) === $manual, 'A matching manual link must never become importer-owned.');
        $overrideConfig->json_placeholders->full_load_interval = '0';
        $overrideConfig->asXML($configPath);
        try {
            setPage($directory, $uuid, 'VDC with immediate allocation', true);
            runCollector($directory, true);
            verify(isset(ipLinks((int) $id)[$blockId]), 'An interval of zero must still import the allocation.');
            setPage($directory, $uuid, 'VDC with immediate withdrawal', true, 200, null);
            runCollector($directory, true);
            verify((int) one($sourceLookup, $allocationScope)->Get('full_load_periodicity') === 0
                && ipLinks((int) $id) === $manual,
                'An interval of zero must withdraw the reported link immediately and preserve manual links.');
        } finally {
            $xml->asXML($configPath);
        }
        verify(one('SELECT IPv6Block WHERE id = :id', ['id' => $replacementId])->Get('name') === 'Replacement IPv6 block',
            'A withdrawn allocation must retain the pre-existing IPv6 block with its manual name.');
        verify(ipLinks((int) $foreignCloud->GetKey()) === [$blockId => $foreignLinkId],
            'A Cloud with the same provider resource ID under a different provider must retain its original link.');
    }
    if (is_file("$inputs/allocation-only")) {
        echo 'VDC IPv6 allocation fixture passed '.($bridge ? 'with' : 'without')." TeemIP.\n";
        return;
    }
    verifySubnetImport($directory, $uuid, (int) $customer->GetKey(), $bridge);
    verifyReservationImport($directory, $uuid, (int) $id, (int) $customer->GetKey(), $bridge);
    verifyNatImport($directory, $uuid, (int) $id, (int) $lan->GetKey(), (int) $customer->GetKey(), $bridge);
    require_once __DIR__ . '/nlb-import.php';
    verifyNlbImport($directory, $uuid, (int) $id, (int) $lan->GetKey(), (int) $customer->GetKey(), $bridge);
    require_once __DIR__ . '/vpn-import.php';
    verifyVpnImport($directory, $uuid, (int) $id, (int) $otherCloud->GetKey(), (int) $customer->GetKey(), $bridge);
    $xml->ionos_page_size = '1';
    $xml->asXML($configPath);
    require_once __DIR__ . '/vm-import.php';
    require_once __DIR__ . '/nic-import.php';
    verifyNicImport($directory, $uuid, (int) $id, (int) $otherCloud->GetKey(), (int) $customer->GetKey(),
        (int) $provider->GetKey(), $bridge);
    verifyVolumeImport($directory, $uuid, (int) $id);
    // Apply the restored default configuration to the shared sources before the VM fixture checks it.
    runCollector($directory, true, '--configure_only');
    verifyVmImport($directory, $uuid, (int) $id, (int) $otherCloud->GetKey(), (int) $customer->GetKey(), (int) $provider->GetKey());
    verifyMariaDbImport($directory, $uuid, (int) $id, (int) $otherCloud->GetKey(), (int) $customer->GetKey(), (int) $provider->GetKey(), $bridge);
    verifyPostgreSqlImport($directory, $uuid, (int) $customer->GetKey(), (int) $provider->GetKey(), $bridge);
    verifyValkeyImport($directory, $uuid, (int) $customer->GetKey(), (int) $provider->GetKey(), $bridge);
    verifyMongoDbImport($directory, $uuid, (int) $customer->GetKey(), (int) $provider->GetKey(), $bridge);
    verifyDatabaseBackupImport($directory, (int) $customer->GetKey(), (int) $provider->GetKey());
    verifyCrossConnectImport($directory, $uuid, (int) $customer->GetKey(), (int) $provider->GetKey());
    echo 'VDC and LAN synchronization '.($bridge ? 'with' : 'without')." TeemIP: create, rename, scope and partial-read checks passed.\n";
} finally {
    foreach ([$web, $ionos] as $service) {
        proc_terminate($service);
        proc_close($service);
    }
}
