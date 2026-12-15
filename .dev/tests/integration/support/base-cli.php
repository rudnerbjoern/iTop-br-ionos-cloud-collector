<?php

/**
 * Run the real Base CLI and check source creation across the installed-target scenarios.
 *
 * @copyright   Copyright (C) 2026 Björn Rudner
 * @license     https://www.gnu.org/licenses/gpl-3.0.en.html
 */

declare(strict_types=1);

namespace BR\IonosCloud\Collector\Tests;

use DBObjectSearch;
use DBObjectSet;
use SimpleXMLElement;

/** Start a local fixture service, without inheriting a console output stream. */
function StartService(array $aCommand)
{
    $process = proc_open($aCommand, [
        0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w'],
    ], $pipes);
    Verify(is_resource($process), 'Cannot start local fixture process.');
    return $process;
}

/** Read exact native source identities for the disposable installation. */
function FixtureSourceIds(): array
{
    $sources = new DBObjectSet(DBObjectSearch::FromOQL("SELECT SynchroDataSource WHERE name LIKE 'IONOS %'"));
    $ids = [];
    while ($source = $sources->Fetch()) {
        $name = $source->Get('name');
        Verify(!isset($ids[$name]), "Duplicate source: $name");
        $ids[$name] = (int) $source->GetKey();
    }
    ksort($ids);
    return $ids;
}

/** Execute the Base CLI and check source identity and first use for every component fixture. */
function RunCollector(string $sDirectory, bool $bExpectSuccess, string ...$sFlags): string
{
    $before = FixtureSourceIds();
    $command = [PHP_BINARY, '-d', "curl.cainfo=$sDirectory/cert.pem", "$sDirectory/exec.php", ...$sFlags];
    $process = proc_open(
        $command,
        [0 => ['file','/dev/null','r'], 1 => ['pipe','w'], 2 => ['redirect',1]],
        $pipes,
        $sDirectory
    );
    $output = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    $status = proc_close($process);
    $output = str_replace(
        [getenv('ITOP_TEST_ADMIN_PASSWORD'), getenv('IONOS_FIXTURE_TOKEN'), getenv('ITOP_TEST_DB_PASSWORD')],
        '[redacted]',
        $output
    );
    Verify(($status === 0) === $bExpectSuccess, "Unexpected Base exit $status. ".substr($output, -3000));
    $after = FixtureSourceIds();
    Verify(
        array_diff_assoc($before, $after) === [],
        'The collector removed or replaced an existing synchronization source.'
    );
    $created = array_diff_key($after, $before);
    if (in_array('--configure_only', $sFlags, true)) {
        Verify($created === [], 'Configuration created a synchronization source.');
    } elseif ($status === 0) {
        foreach ($created as $name => $id) {
            $replicas = new DBObjectSet(
                DBObjectSearch::FromOQL('SELECT SynchroReplica WHERE sync_source_id = :source'),
                [],
                ['source' => $id]
            );
            Verify($replicas->Count() > 0, "New source $name has no replicas after its first successful import.");
        }
    }
    return $output;
}

/** Enable the selected sources and their prerequisites in the distributed order. */
function EnableFixtureSources(SimpleXMLElement $config, string $sDir, array $aNeeded): void
{
    $sequence = $config->addChild('collectors_launch_sequence');
    $sequence->addAttribute('type', 'array');
    foreach (
        simplexml_load_file(
            "$sDir/collectors/params.distrib.xml"
        )->collectors_launch_sequence->collector as $source
    ) {
        $entry = $sequence->addChild('collector');
        $entry->addChild('name', (string) $source->name);
        $entry->addChild('rank', (string) $source->rank);
        $entry->addChild('enable', in_array((string) $source->name, $aNeeded, true) ? 'yes' : 'no');
    }
}
