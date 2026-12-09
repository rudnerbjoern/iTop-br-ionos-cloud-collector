<?php

/**
 * Run the installed IONOS collector against the local iTop acceptance instance.
 *
 * @copyright   Copyright (C) 2026 Björn Rudner
 * @license     https://www.gnu.org/licenses/gpl-3.0.en.html
 */

declare(strict_types=1);

namespace BR\IonosCloud\Collector;

use Parameters;
use RuntimeException;

/**
 * Read literal environment assignments for the local preview. Matching outer quotes are stripped.
 *
 * @param string $file Path to a readable dotenv file.
 * @return array<string,string> Values keyed by variable name. Later assignments replace earlier ones.
 */
function readPreviewSettings(string $file): array
{
    $settings = [];
    foreach (file($file, FILE_IGNORE_NEW_LINES) as $line) {
        $line = trim(str_replace("\xEF\xBB\xBF", '', $line));
        if (preg_match('/^(?:export\s+)?([A-Za-z_][A-Za-z0-9_]*)\s*=\s*(.*)$/D', $line, $match)) {
            $value = trim($match[2]);
            if (strlen($value) >= 2 && in_array($value[0], ['"', "'"], true) && $value[0] === substr($value, -1)) {
                $value = substr($value, 1, -1);
            }
            $settings[$match[1]] = $value;
        }
    }
    return $settings;
}

/**
 * Recursively copy the checkout's runtime files into the preview installation.
 *
 * @param string $source Readable source directory.
 * @param string $destination Destination directory, created if needed.
 * @return void
 * @throws RuntimeException If a destination directory cannot be created or a file cannot be copied.
 * @throws \UnexpectedValueException If a source directory cannot be opened.
 */
function copyPreviewDirectory(string $source, string $destination): void
{
    if (!is_dir($destination) && !mkdir($destination) && !is_dir($destination)) {
        throw new RuntimeException("Cannot create preview directory $destination.");
    }
    foreach (new \FilesystemIterator($source) as $entry) {
        $target = $destination . '/' . $entry->getFilename();
        if ($entry->isDir()) {
            copyPreviewDirectory($entry->getPathname(), $target);
        } elseif (!copy($entry->getPathname(), $target)) {
            throw new RuntimeException("Cannot copy collector file to $target.");
        }
    }
}

$root = dirname(__DIR__);
try {
    if ($argc !== 1 || !is_readable($root . '/.env')) {
        throw new RuntimeException('Run without arguments and configure the repository-root .env.');
    }
    $env = readPreviewSettings($root . '/.env');
    foreach (['PREVIEW_BASE_PATH', 'ITOP_URL', 'IONOS_TOKEN', 'IONOS_ORG_ID', 'IONOS_PROVIDER_ID'] as $key) {
        if (($env[$key] ?? '') === '') {
            throw new RuntimeException("Set $key in .env.");
        }
    }
    if (!in_array(rtrim($env['ITOP_URL'], '/'), ['http://127.0.0.1:8081', 'http://localhost:8081'], true)) {
        throw new RuntimeException('ITOP_URL must point to the local acceptance instance on port 8081.');
    }
    chdir($root);
    $base = realpath($env['PREVIEW_BASE_PATH']);
    if ($base === false || !is_file($base . '/exec.php') || !is_file($base . '/collectors/main.php')) {
        throw new RuntimeException('Set PREVIEW_BASE_PATH to a Base installation containing the IONOS collector.');
    }
    if (!extension_loaded('curl') || !extension_loaded('openssl')) {
        throw new RuntimeException('Enable the PHP curl and openssl extensions.');
    }
    $login = $env['ITOP_LOGIN'] ?? '';
    $password = $env['ITOP_PASSWORD'] ?? '';
    $token = $env['ITOP_TOKEN'] ?? '';
    $owner = ($env['SYNCHRO_USER'] ?? '') ?: $login;
    if ($token === '' && ($login === '' || $password === '')) {
        throw new RuntimeException('Set ITOP_LOGIN and ITOP_PASSWORD, or ITOP_TOKEN, in .env.');
    }
    if ($owner === '') {
        throw new RuntimeException('Set SYNCHRO_USER to the iTop synchronization account in .env.');
    }

    require_once $base . '/core/parameters.class.inc.php';
    $parameters = new Parameters();
    foreach (['ITOP_URL', 'IONOS_ORG_ID', 'IONOS_PROVIDER_ID', 'IONOS_IP_ORG_ID', 'IONOS_CONTRACT_NUMBER'] as $key) {
        $parameters->Set(strtolower($key), $env[$key] ?? '');
    }
    $products = trim($env['IONOS_PRODUCTS'] ?? '');
    if ($products !== '') {
        $parameters->Set('ionos_products', $products);
    }
    $parameters->Set('itop_login', $login);
    $parameters->Set('itop_password', $password);
    $parameters->Set('itop_token', $token);
    $parameters->Set('synchro_user', $owner);
    $parameters->Set('ionos_token', $env['IONOS_TOKEN']);
    $parameters->Set('console_log_level', 7);
    $parameters->Set('syslog_log_level', -1);
    $parameters->Set('eventissue_log_level', -1);

    $private = realpath($root . '/.tmp');
    if ($private === false || !is_writable($private)) {
        throw new RuntimeException('The local .tmp directory must be writable.');
    }
    $config = tempnam($private, 'preview-');
    if ($config === false) {
        throw new RuntimeException('Cannot create temporary Base parameters.');
    }
    register_shutdown_function(
        /**
         * Remove the temporary Base parameter file when the preview process exits.
         *
         * @return void
         */
        static function () use ($config): void { unlink($config); }
    );
    if (dirname($config) !== $private || file_put_contents($config, $parameters->Dump()) === false) {
        throw new RuntimeException('Cannot write the temporary parameters under .tmp.');
    }
    copyPreviewDirectory($root . '/collectors', $base . '/collectors');
    if (!copy($root . '/VERSION', $base . '/collectors/VERSION')) {
        throw new RuntimeException('Cannot copy the collector VERSION to the preview installation.');
    }
    $argv[] = '--config_file=' . $config;
    chdir($base);
    // Base prints its merged XML at debug level. Keep preview credentials out of the console.
    $secrets = array_filter([$env['IONOS_TOKEN'], $token, $password], 'strlen');
    $redactions = [];
    foreach ($secrets as $secret) {
        $redactions[$secret] = '[redacted]';
        $redactions[htmlspecialchars($secret, ENT_XML1 | ENT_NOQUOTES, 'UTF-8')] = '[redacted]';
    }
    ob_start(static fn (string $output): string => strtr($output, $redactions), 1);
    require $base . '/exec.php';
} catch (RuntimeException $error) {
    fwrite(STDERR, $error->getMessage() . PHP_EOL);
    exit(1);
}
