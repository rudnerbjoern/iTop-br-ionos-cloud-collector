<?php

/**
 * Verify the four managed database backup mappings through the native service sources.
 *
 * @copyright   Copyright (C) 2026 Björn Rudner
 * @license     https://www.gnu.org/licenses/gpl-3.0.en.html
 */

declare(strict_types=1);

namespace BR\IonosCloud\Collector\Tests;

use DBObjectSearch;
use DBObjectSet;

/**
 * Exercise creation, changed settings, omitted values and recovery point churn on the same service CIs.
 *
 * @throws \OQLException If iTop cannot parse the fixture query.
 * @throws \JsonException If JSON processing fails.
 * @throws \RuntimeException If a fixture check fails.
 */
function VerifyDatabaseBackupImport(string $sDir, int $iOrg, int $iProvider): void
{
    $configPath = "$sDir/conf/params.local.xml";
    $settings = file_get_contents($configPath);
    $pages = file_get_contents("$sDir/pages.json");
    $engines = [
        'MariaDB' => [
            'mariadb',
            'mariadb',
            \BRIonosMariaDbServiceCollector::class,
            '743bcf94-65b8-42d7-a914-306b37ea2694'
        ],
        'PostgreSQL' => [
            'psql',
            'postgresql',
            \BRIonosPostgreSqlServiceCollector::class,
            '14b6f3a5-7060-4b54-abca-18575fdf8892'
        ],
        'MongoDB' => [
            'mongo',
            'mongodb',
            \BRIonosMongoDbServiceCollector::class,
            '478434b1-d9fa-486b-856a-0b667739a2d4'
        ],
        'Valkey' => [
            'inmemorydb',
            'in-memory-db',
            \BRIonosValkeyServiceCollector::class,
            'ee1b0c42-7cc8-449e-951a-a13c5ba15a62'
        ],
    ];
    $normalHours = '00:00, 08:00, 16:00';
    $storage = 'eu-central-2';
    $sources = [];
    $products = ['compute'];
    $bases = ['https://127.0.0.1:8443'];
    $deployRegion = One("SELECT Location WHERE org_id = :provider AND name = 'de/fra'", ['provider' => $iProvider]);
    foreach ($engines as [$product, $host, $source]) {
        $products[] = "dbaas/$product";
        $bases[] = "https://$host.de-fra.localhost:8443/v2";
        $sources[] = $source;
    }
    try {
        $config = FixtureXml($settings);
        $config->ionos_products = implode(',', $products);
        $config->ionos_api_bases = implode(',', $bases);
        EnableFixtureSources($config, $sDir, $sources);
        $config->asXML($configPath);
        $ids = [];
        foreach (['new', 'initial', 'updated', 'omitted', 'empty', 'replay'] as $phase) {
            foreach ($engines as $engine => [$product, $host, $source, $uuid]) {
                $base = "$host.de-fra.localhost:8443/v2";
                $properties = ['name' => "$engine backup configuration fixture"];
                $isSnapshot = in_array($engine, ['MongoDB', 'Valkey'], true);
                if (!in_array($phase, ['new', 'omitted'], true)) {
                    $policy = ['location' => $storage, 'retentionDays' => $phase === 'initial' ? 7 : 30];
                    if ($engine === 'Valkey') {
                        $policy['snapshotHours'] = match ($phase) {
                            'initial' => [16, 0, 8],
                            'updated' => [8, 0, 16, 0],
                            default => [],
                        };
                    }
                    $properties[$isSnapshot ? 'snapshot' : 'backup'] = $policy;
                }
                SetEndpoint($sDir, "$base/clusters", [['id' => $uuid, 'properties' => $properties]]);
                // The cluster response is identical in the last two runs; only the recovery point expires.
                $recoveryPath = $isSnapshot ? 'snapshots' : 'backups';
                $point = ['id' => '3714a791-6821-4f11-8613-a872541e52cb', 'properties' => ['clusterId' => $uuid]];
                SetEndpoint($sDir, "$base/$recoveryPath", $phase === 'empty' ? [$point] : []);
            }
            file_put_contents("$sDir/volume-requests", '');
            RunCollector($sDir, true);
            $requests = file_get_contents("$sDir/volume-requests") ?: throw new \RuntimeException('Missing trace.');
            Verify(
                !str_contains($requests, '/backups') && !str_contains($requests, '/snapshots'),
                'A database service import fetched recovery points.'
            );
            foreach ($engines as $engine => [, , , $uuid]) {
                $service = One(
                    'SELECT CloudDatabaseService WHERE org_id = :org'
                        .' AND provider_id = :provider AND provider_resource_id = :uuid'
                        .' AND engine = :engine',
                    ['org' => $iOrg, 'provider' => $iProvider, 'uuid' => $uuid, 'engine' => $engine]
                );
                $serviceId = (int) $service->GetKey();
                $ids[$engine] ??= $serviceId;
                Verify(
                    $ids[$engine] === $serviceId
                    && (int) $service->Get('location_id') === (int) $deployRegion->GetKey(),
                    "$engine identity or deployment location changed during $phase."
                );
                $expectedDays = match ($phase) {
                    'new' => '', 'initial' => '7', default => '30'
                };
                $expectedHours = '';
                if ($engine === 'Valkey' && $phase !== 'new') {
                    $expectedHours = in_array($phase, ['empty', 'replay'], true) ? 'No hours scheduled' : $normalHours;
                }
                Verify(
                    (string) $service->Get('backup_location') === ($phase === 'new' ? '' : $storage)
                    && (string) $service->Get('backup_retention_days') === $expectedDays
                    && (string) $service->Get('snapshot_hours_utc') === $expectedHours,
                    "Unexpected backup configuration on $engine during $phase."
                );
            }
            if ($phase === 'empty' || $phase === 'replay') {
                $inventory = (new DBObjectSet(
                    DBObjectSearch::FromOQL('SELECT FunctionalCI WHERE org_id = :org'),
                    [],
                    ['org' => $iOrg]
                ))->GetColumnAsArray('id');
                sort($inventory);
                if ($phase === 'empty') {
                    $beforeExpiry = $inventory;
                } else {
                    Verify(
                        isset($beforeExpiry) && $inventory === $beforeExpiry,
                        'Recovery point expiry changed the CI inventory.'
                    );
                }
            }
        }
        echo "Native backup configuration acceptance passed for MariaDB, PostgreSQL, MongoDB and Valkey.\n";
    } finally {
        file_put_contents($configPath, $settings);
        file_put_contents("$sDir/pages.json", $pages);
        if (is_file("$sDir/volume-requests")) {
            unlink("$sDir/volume-requests");
        }
    }
}
