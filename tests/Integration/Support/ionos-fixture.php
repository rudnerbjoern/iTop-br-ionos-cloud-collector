<?php

/**
 * Serve authenticated synthetic IONOS inventory and publish new observations between collector runs.
 *
 * @copyright   Copyright (C) 2026 Björn Rudner
 * @license     https://www.gnu.org/licenses/gpl-3.0.en.html
 */

declare(strict_types=1);

namespace BR\IonosCloud\Collector\Tests;

const SECOND_VDC = '22222222-0000-4000-8000-123456789abc';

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
        $s3Authorization = '';
        $host = '';
        while (($header = fgets($client)) !== false && trim($header) !== '') {
            if (stripos($header, 'Host:') === 0) {
                $host = strtolower(trim(substr($header, 5)));
            }
            if (stripos($header, 'Authorization: AWS4-HMAC-SHA256 ') === 0) {
                $s3Authorization = trim($header);
            }
            if (trim($header) === 'Authorization: Bearer '.getenv('IONOS_FIXTURE_TOKEN')) {
                $authenticated = true;
            }
        }
        $url = explode(' ', trim((string) $request))[1] ?? '';
        if (str_starts_with($url, '/s3-fixture/')) {
            $type = explode('/', $url)[2];
            $region = $type === 'contract' ? 'eu-central-3' : 'eu-central-2';
            $owner = $type === 'contract' ? '10000001' : 'example-canonical-user';
            $status = preg_match('~Credential=fixture-' . $type . '/[0-9]{8}/' . $region
                . '/s3/aws4_request,.*Signature=[a-f0-9]{64}~', $s3Authorization) ? 200 : 403;
            $name = 'fixture-' . $type . '-bucket';
            $body = '';
            if ($url === "/s3-fixture/$type/") {
                $body = "<ListAllMyBucketsResult><Owner><ID>$owner</ID></Owner><Buckets>"
                    . "<Bucket><Name>$name</Name></Bucket></Buckets></ListAllMyBucketsResult>";
            } elseif (str_starts_with($url, "/s3-fixture/$type/$name?location")) {
                if ($type === 'contract') {
                    $body = '<LocationConstraint>eu-central-4</LocationConstraint>';
                } else {
                    $status = 403;
                }
            } else {
                $status = 404;
            }
            fwrite($client, "HTTP/1.1 $status Fixture\r\nContent-Type: application/xml\r\nConnection: close\r\nContent-Length: "
                . strlen($body) . "\r\n\r\n" . $body);
            fclose($client);
            continue;
        }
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
        $advertisesNext = str_ends_with($path, '/balancednics') || str_ends_with($path, '/gpus')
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
            $pages[$path.'/'.$item['id'].'/gpus'] ??= ['status' => 200, 'items' => []];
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

/** Install the synthetic Compute and regional service endpoints used by this profile. */
function installFixtureReadPlan(string $directory, string $inputs): void
{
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
            '/datacenters/{datacenterId}/servers/{serverId}/gpus'=>['offset'=>false, 'depth'=>1, 'nextOffset'=>true],
            '/datacenters/{datacenterId}/servers/{serverId}/nics'=>$listOptions,
            '/datacenters/{datacenterId}/servers/{serverId}/nics/{nicId}/firewallrules'=>$listOptions,
            '/datacenters/{datacenterId}/servers/{serverId}/volumes'=>$listOptions]]];
    if (is_file("$inputs/nfs-only") || is_file("$inputs/source-lifecycle-only") || is_file("$inputs/tests/compiled-model.php")) {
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
    $fixturePlan['objectstoragemanagement'] = [
        'bases' => ['https://127.0.0.1:8443'], 'resources' => ['/regions' => ['offset' => true]],
        's3Endpoints' => [
            'contract' => ['base' => 'https://127.0.0.1:8443/s3-fixture/contract', 'region' => 'eu-central-3'],
            'user' => ['base' => 'https://127.0.0.1:8443/s3-fixture/user', 'region' => 'eu-central-2'],
        ],
    ];
    $fixturePlan['cert'] = [
        'bases' => ['https://127.0.0.1:8443'],
        'resources' => array_fill_keys(['/providers', '/auto-certificates', '/certificates'],
            ['offset' => true, 'syntheticNext' => true]),
    ];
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
}
