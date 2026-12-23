<?php

/**
 * Exercise Combodo's real CLI against a private HTTPS endpoint in the isolated Docker fixture.
 *
 * @copyright   Copyright (C) 2026 Björn Rudner
 * @license     https://www.gnu.org/licenses/gpl-3.0.en.html
 */

// See base-integration.md for the read-only inputs and writable memory filesystem.

declare(strict_types=1);

namespace BR\IonosCloud\Collector\Tests;

use RuntimeException;

/**
 * Fail the check with a diagnostic that is safe to show in CI.
 * @throws \RuntimeException If a fixture check fails.
 */
function Check(bool $bCondition, string $sMessage): void
{
    if (!$bCondition) {
        throw new RuntimeException($sMessage);
    }
}

/**
 * Run a command to completion and capture its combined diagnostics.
 *
 * @param list<string> $aCommand Arguments passed directly to the executable.
 * @return array{int,string} Exit status and console output.
 * @throws \RuntimeException If a fixture check fails.
 */
function Execute(array $aCommand): array
{
    $log = tmpfile();
    if (!is_resource($log)) {
        throw new \RuntimeException('Cannot capture fixture output.');
    }
    $process = proc_open(
        $aCommand,
        [0 => ['file', '/dev/null', 'r'], 1 => $log, 2 => $log],
        $pipes
    );
    if (!is_resource($process)) {
        throw new \RuntimeException('Cannot capture fixture output.');
    }
    $status = proc_close($process);
    rewind($log);
    $output = stream_get_contents($log);
    fclose($log);
    if ($output === false) {
        throw new \RuntimeException('Cannot read fixture output.');
    }
    return [$status, $output];
}

/**
 * Launch the actual release entry point using a fixture-only CA.
 * @return array{int,string} Exit status and console output.
 * @throws \RuntimeException If a fixture check fails.
 */
function RunBase(string ...$sArguments): array
{
    return Execute([PHP_BINARY, '-d', 'curl.cainfo=/work/cert.pem', '/work/exec.php', ...array_values($sArguments)]);
}

/**
 * Read each published snapshot from the isolated workspace.
 * @return list<array<string,mixed>> Decoded inventory reports.
 * @throws \JsonException If JSON processing fails.
 * @throws \RuntimeException If a fixture check fails.
 */
function Reports(): array
{
    $reports = [];
    foreach (glob('/work/.tmp/inventory/*/inventory.json') ?: [] as $file) {
        $reports[] = json_decode(
            file_get_contents($file) ?: throw new \RuntimeException('Missing JSON input.'),
            true,
            flags: JSON_THROW_ON_ERROR
        );
    }
    return $reports;
}

/**
 * Write the synthetic HTTP response which OpenSSL serves over loopback TLS.
 * @param array<string,mixed> $aPayload JSON response object.
 * @throws \JsonException If JSON processing fails.
 * @throws \RuntimeException If a fixture check fails.
 */
function Reply(int $iStatus, array $aPayload): void
{
    $body = json_encode($aPayload, JSON_THROW_ON_ERROR);
    $reason = $iStatus === 200 ? 'OK' : 'Forbidden';
    $response = "HTTP/1.1 $iStatus $reason\r\nContent-Type: application/json\r\nContent-Length: "
        .strlen($body)."\r\nConnection: close\r\n\r\n".$body;
    Check(file_put_contents('/work/inventory', $response) === strlen($response), 'Could not write fixture response.');
}

Check(
    getcwd() === '/work' && !file_exists('/work/exec.php') && is_file('/base/exec.php'),
    'Use the empty Docker fixture workspace.'
);
Check(getenv('IONOS_TOKEN') === false, 'Run the test without a host token.');
mkdir('/work/conf');
mkdir('/work/collectors');
symlink('/base/core', '/work/core');
copy('/base/exec.php', '/work/exec.php');
copy('/base/conf/params.distrib.xml', '/work/conf/params.distrib.xml');
copy('/module/main.php', '/work/collectors/main.php');
copy('/module/params.distrib.xml', '/work/collectors/params.distrib.xml');
mkdir('/work/collectors/src');
foreach (glob('/module/src/*.php') ?: [] as $file) {
    copy($file, '/work/collectors/src/'.basename($file));
}
$local = simplexml_load_file('/example.xml', options: LIBXML_NONET);
if ($local === false) {
    throw new RuntimeException('Invalid operator configuration example.');
}
$local->ionos_products = 'fixture';
$local->ionos_api_bases = 'https://127.0.0.1:8443';
$fixtureToken = bin2hex(random_bytes(24));
$local->ionos_token = $fixtureToken;
$local->ionos_timeout = '4';
$local->itop_url = 'https://cmdb.example.invalid';
$local->synchro_user = 'fixture-user';
$local->itop_login = 'fixture-user';
$local->itop_password = 'fixture-password';
$local->asXML('/work/conf/params.local.xml');
$runtime = realpath('/work');
Check($runtime !== false, 'Missing Base fixture directory.');
define('APPROOT', $runtime.'/');
require_once APPROOT.'core/parameters.class.inc.php';
require_once APPROOT.'core/utils.class.inc.php';
Check(\Utils::GetCredentials() === ['auth_user' => 'fixture-user', 'auth_pwd' => 'fixture-password']
    && \Utils::GetLoginMode() === 'form', 'Base password authentication settings did not resolve.');
$local->itop_token = 'fixture-itop-token';
$local->asXML('/work/conf/params.local.xml');
\Utils::LoadConfig();
Check(
    \Utils::GetCredentials() === ['auth_token' => 'fixture-itop-token'] && \Utils::GetLoginMode() === 'token'
    && \Utils::GetConfigurationValue('synchro_user') === 'fixture-user'
    && \Utils::GetConfigurationValue('itop_url') === 'https://cmdb.example.invalid',
    'Base token authentication or synchronization owner did not resolve.'
);
// Exercise Base's merged XML output with both authentication modes and nested S3 settings.
$profile = $local->ionos_s3_credentials->addChild('credential');
$profile->addChild('owner_type', 'contract');
$profile->addChild('access_key', bin2hex(random_bytes(16)));
$profile->addChild('secret_key', bin2hex(random_bytes(20)));
$local->asXML('/work/conf/params.local.xml');
[$code, $dump] = RunBase('--dump_config_only');
Check($code === 0 && str_contains($dump, '<ionos_timeout>4</ionos_timeout>')
    && str_contains($dump, '<owner_type>contract</owner_type>'), 'Missing technical configuration in Base dump.');
foreach (
    [$fixtureToken, (string) $local->itop_token, (string) $local->itop_password,
    (string) $profile->access_key, (string) $profile->secret_key] as $privateValue
) {
    Check(!str_contains($dump, $privateValue), 'A credential appeared in the merged configuration.');
}
unset($local->ionos_s3_credentials->credential);
$local->asXML('/work/conf/params.local.xml');
require_once APPROOT.'core/mappingtable.class.inc.php';
$vendors = new \MappingTable('db_software_vendor_mapping');
Check($vendors->MapValue('mariadb') === 'MariaDB'
    && $vendors->MapValue('PostgreSQL') === 'PostgreSQL Global Development Group'
    && $vendors->MapValue('unknown') === null, 'Unexpected database software vendor mapping.');
$osFamilies = new \MappingTable('os_family_mapping');
$osVersions = new \MappingTable('os_version_mapping');
foreach (
    [
    ['ubuntu-22.04-server-cloudimg-amd64', 'Ubuntu server', '22.04 LTS'],
    ['Ubuntu Server 24.04', 'Ubuntu server', '24.04 LTS'],
    ['ubuntu:22.04', 'Ubuntu', '22.04 LTS'],
    ['ubuntu:23.04', 'Ubuntu', '23.04'],
    ['ubuntu:latest', 'Ubuntu', null],
    ['WINDOWS2022', 'Windows server', '2022'],
    ['Windows Server 2022', 'Windows server', '2022'],
    ['Windows 11', 'Windows', '11'],
    ['Debian 11.5', 'Debian', '11.5'],
    ['RHEL 9', 'Red Hat', '9'],
    ['Oracle Linux 9.1', 'Oracle Linux', '9.1'],
    ['AlmaLinux 9', 'AlmaLinux', '9'],
    ['Rocky Linux 9', 'Rocky Linux', '9'],
    ['SLES 15', 'SUSE Linux Enterprise Server', '15'],
    ['LINUX', null, null],
    ] as [$input, $family, $version]
) {
    Check(
        $osFamilies->MapValue($input) === $family && $osVersions->MapValue($input) === $version,
        "Unexpected native OS catalog mapping for $input."
    );
}
file_put_contents('/work/collectors/resources.json', json_encode([
    'fixture' => ['bases' => ['https://127.0.0.1:8443', 'https://unselected.invalid'],
        'resources' => ['/inventory' => ['offset' => false]]],
], JSON_THROW_ON_ERROR));

[$status, $output] = Execute(['openssl', 'req', '-x509', '-newkey', 'rsa:2048', '-nodes',
    '-keyout', '/work/key.pem', '-out', '/work/cert.pem', '-subj', '/CN=127.0.0.1',
    '-addext', 'subjectAltName=IP:127.0.0.1', '-days', '1']);
Check($status === 0, 'Could not generate temporary loopback certificate.');
$server = proc_open(['openssl', 's_server', '-quiet', '-HTTP', '-accept', '127.0.0.1:8443',
    '-cert', '/work/cert.pem', '-key', '/work/key.pem'], [
        0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w'],
    ], $pipes);
if (!is_resource($server)) {
    throw new RuntimeException('Could not start the fixture server.');
}
try {
    for ($i = 0; $i < 100; ++$i) {
        $ready = @stream_socket_client('tcp://127.0.0.1:8443', $errno, $error, 0.1);
        if ($ready !== false) {
            fclose($ready);
            break;
        }
        usleep(20000);
    }
    if ($ready === false) {
        throw new \RuntimeException('Loopback fixture did not become ready.');
    }
    foreach ([[], ['--configure_only']] as $flags) {
        [$code, $output] = RunBase(...$flags);
        Check(
            $code !== 0 && str_contains($output, 'ionos_org_id'),
            'Synchronization requires an explicit customer and provider.'
        );
    }
    foreach (
        [
        ['--synchro_only'],
        ['--collect_only', '--synchro_only'],
        ['--collect_only', '--configure_only']
        ] as $flags
    ) {
        [$code, $output] = RunBase(...$flags);
        Check($code !== 0 && str_contains($output, 'fresh VDC sync'), 'Unsafe mode must fail before contacting iTop.');
    }
    Check(Reports() === [], 'A disabled mode produced an inventory report.');

    Reply(200, ['items' => [['id' => 'fixture-vdc', 'properties' => ['name' => 'Fixture datacenter']]]]);
    [$code, $output] = RunBase('--collect_only', '--console_log_level=7');
    Check(!str_contains($output, $fixtureToken) && !str_contains($output, (string) $local->itop_token)
        && !str_contains($output, (string) $local->itop_password), 'Debug output exposed a fixture credential.');
    Check($code === 0, 'Base collection failed: '.$output);
    $complete = Reports();
    Check(count($complete) === 1 && $complete[0]['complete'] === true
        && $complete[0]['apiBases'] === ['fixture' => ['https://127.0.0.1:8443']]
        && $complete[0]['scopes'][0]['items'][0]['id'] === 'fixture-vdc', 'Unexpected complete inventory.');

    Reply(403, ['error' => 'fixture access denied']);
    [$code, $output] = RunBase('--collect_only');
    $partial = array_values(array_filter(Reports(), static fn (array $report): bool => !$report['complete']));
    Check(
        $code !== 0 && count($partial) === 1 && $partial[0]['scopes'][0]['status'] === 'forbidden',
        'Base must propagate an incomplete inventory as a failure.'
    );
    Check(!str_contains($output, $fixtureToken), 'Failure output exposed the fixture token.');
    mkdir('/work/scripts');
    copy('/standalone.php', '/work/scripts/inventory.php');
    $cli = [PHP_BINARY, '-d', 'curl.cainfo=/work/cert.pem', '/work/scripts/inventory.php'];
    Reply(200, ['items' => []]);
    [$code] = Execute($cli);
    Check($code === 0 && count(Reports()) === 3, 'Standalone inventory did not use the deployment configuration.');
    $local->ionos_api_bases = 'https://outside-plan.invalid';
    $local->asXML('/work/conf/params.local.xml');
    [$code, $output] = Execute($cli);
    Check(
        $code === 1 && str_contains($output, 'unknown_api_base') && count(Reports()) === 3,
        'Out-of-plan endpoints must fail before making a request.'
    );
    echo "Combodo Base verified inventory, partial coverage and synchronization preconditions.\n";
} finally {
    proc_terminate($server);
    proc_close($server);
}
