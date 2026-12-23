<?php

/**
 * Inject selected read-only target replies in the isolated installed NIC fixture.
 *
 * @copyright   Copyright (C) 2026 Björn Rudner
 * @license     https://www.gnu.org/licenses/gpl-3.0.en.html
 */

declare(strict_types=1);

$fixture = getenv('IONOS_NIC_FIXTURE_DIRECTORY');
$stateFile = $fixture.'/nic-target-state.json';
if (parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH) !== '/webservices/rest.php' || !is_file($stateFile)) {
    return false;
}
$state = json_decode(
    file_get_contents($stateFile) ?: throw new \RuntimeException('Missing JSON input.'),
    true,
    flags: JSON_THROW_ON_ERROR
);
$operation = json_decode($_POST['json_data'] ?? '', true);
if (($operation['operation'] ?? null) !== 'core/get') {
    return false;
}
$class = $operation['class'] ?? '';
$query = $operation['key'] ?? null;
$reply = null;
if (isset($state['modules'])) {
    if (
        str_starts_with($class, 'IPv6') || ($class === 'ModuleInstallation' && is_array($query)
            && ($query['name'] ?? '') === 'teemip-ipv6-mgmt')
    ) {
        file_put_contents($fixture.'/unexpected-nic-ipv6-read', $class);
        $reply = ['code' => 1, 'message' => 'IPv6 module unavailable in this fixture'];
    } elseif ($class === 'ModuleInstallation' && is_string($query) && str_contains($query, 'name IN')) {
        $reply = $state['modules'];
    }
} elseif (isset($state['fail_ipv4_blocks'])) {
    if ($class === 'IPv4Block') {
        $reply = ['code' => 1, 'message' => 'Fixture IPv4 block lookup failed'];
    }
} elseif ($class === 'IPv4Address' && is_string($query) && str_contains($query, "'".$state['host']."'")) {
    if (isset($state['candidates'])) {
        $objects = [];
        foreach ($state['candidates'] as $id => $subnet) {
            $objects["IPv4Address::$id"] = ['class' => 'IPv4Address', 'key' => $id,
                'code' => 0, 'fields' => ['subnet_id' => $subnet]];
        }
        $reply = ['code' => 0, 'message' => 'Found: '.count($objects), 'objects' => $objects];
    } else {
        $reply = $state['partial'] ? ['code' => 0, 'message' => 'Found: 2', 'objects' => []]
            : ['code' => 1, 'message' => 'Fixture host read failed'];
    }
}
if ($reply === null) {
    return false;
}
header('Content-Type: application/json');
echo json_encode($reply, JSON_THROW_ON_ERROR);
return true;
