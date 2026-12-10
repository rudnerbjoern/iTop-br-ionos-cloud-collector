<?php

/**
 * Run a local, read-only IONOS inventory and return its coverage status.
 *
 * @copyright   Copyright (C) 2026 Björn Rudner
 * @license     https://www.gnu.org/licenses/gpl-3.0.en.html
 */

declare(strict_types=1);

use BR\IonosCloud\Collector\InventoryError;
use BR\IonosCloud\Collector\Run;

require_once dirname(__DIR__) . '/collectors/src/Run.php';

try {
    $root = dirname(__DIR__);
    $config = [];
    foreach ([$root . '/collectors/params.distrib.xml', $root . '/conf/params.local.xml'] as $file) {
        if (!is_file($file)) {
            continue;
        }
        $xml = simplexml_load_file($file, SimpleXMLElement::class, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        if ($xml === false || $xml->getName() !== 'parameters') {
            throw new InventoryError('invalid_configuration');
        }
        foreach ($xml->children() as $key=>$value) {
            if ($key === 'ionos_s3_credentials') {
                $config[$key] = [];
                foreach ($value->credential as $profile) {
                    $config[$key][] = ['owner_type' => (string) $profile->owner_type,
                        'access_key' => (string) $profile->access_key, 'secret_key' => (string) $profile->secret_key];
                }
            } elseif (str_starts_with($key,'ionos_')) {
                $config[$key] = (string)$value;
            }
        }
    }
    exit(Run::execute($root,$config) ? 0 : 2);
} catch (Throwable $error) {
    fwrite(STDERR,'Inventory failed: ' . ($error instanceof InventoryError ? $error->reason : 'local_error') . "\n");
    exit(1);
}
