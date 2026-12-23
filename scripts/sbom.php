<?php

/**
 * Add shipped Collector components and external requirements to the CycloneDX document produced by Syft.
 *
 * @copyright   Copyright (C) 2026 Björn Rudner
 * @license     https://www.gnu.org/licenses/gpl-3.0.en.html
 */

declare(strict_types=1);

namespace BR\IonosCloud\Collector\Sbom;

use RuntimeException;

require_once __DIR__.'/release-version.php';

/**
 * Read required package evidence before inspecting or publishing it.
 * @throws RuntimeException If a required file cannot be read.
 */
function ReadSbomFile(string $sPath): string
{
    $contents = file_get_contents($sPath);
    if ($contents === false) {
        throw new RuntimeException('Cannot read package evidence: '.$sPath);
    }
    return $contents;
}

/**
 * Run a pinned binary without a shell and propagate scanner and validator failures.
 *
 * @param list<string> $aCommand Executable and its arguments.
 * @throws RuntimeException If the tool cannot complete successfully.
 */
function RunSbomTool(array $aCommand): void
{
    $aCommand[0] = realpath($aCommand[0]) ?: throw new RuntimeException('Missing SBOM tool.');
    $process = proc_open($aCommand, [STDIN, STDOUT, STDERR], $pipes);
    if (!is_resource($process) || proc_close($process) !== 0) {
        throw new RuntimeException(basename($aCommand[0]).' failed.');
    }
}

/**
 * Reject local paths, private endpoints and credentials without rewriting public links.
 *
 * @param array<string,mixed> $aBom
 * @throws \RuntimeException If a required input or operation fails.
 */
function CheckSbomPrivacy(array $aBom): void
{
    array_walk_recursive($aBom, static function ($value): void {
        if (!is_string($value)) {
            return;
        }
        $text = rawurldecode($value);
        $link = '~(?:[a-z][a-z0-9+.-]*:)?//[^\s<>"\']+~i';
        $plain = preg_replace($link, '', $text) ?? throw new RuntimeException('Invalid URL pattern.');
        $credential = '~(?:^|[?&;\s])(?:[\w-]*token|api[_-]?key|password|(?:x-amz-)?signature|secret)=[^&\s]~i';
        if (
            preg_match('~\bfile:/{1,3}|(?:^|[/\\\\])(?:itop-)?architecture-handbook(?:[./\\\\]|$)~i', $text)
            || preg_match('~(?:^|[\s=(])(?:[a-z]:[\\\\/]|\\\\\\\\|/(?!/|\s|$)|\.tmp/)~i', $plain)
            || preg_match('~(?:^|authorization:\s*)(?:bearer|basic)\s+[a-z0-9+/_=-]{8,}~i', $text)
            || preg_match($credential, $text)
        ) {
            throw new RuntimeException('Private reference, credential or local path in SBOM.');
        }
        preg_match_all($link, $text, $urls);
        foreach ($urls[0] as $url) {
            $parts = parse_url($url);
            $host = strtolower(trim($parts['host'] ?? '', '[].'));
            if (
                isset($parts['user']) || isset($parts['pass'])
                || preg_match('/(?:^|\.)(?:localhost|local|internal|intranet|lan|corp)$/', $host)
                || (filter_var($host, FILTER_VALIDATE_IP)
                    && !filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE))
            ) {
                throw new RuntimeException('Private endpoint or credentials in SBOM link.');
            }
        }
    });
}

/**
 * Index native edges once, translating only references for the bundle and merged lock evidence.
 *
 * @param array<string,string> $aAliases
 * @param list<array<string,mixed>> $aDependencies
 * @return array<string,array<string,mixed>>
 */
function SbomRelationships(array $aDependencies, array $aAliases): array
{
    $graph = [];
    foreach ($aDependencies as $row) {
        $ref = $aAliases[$row['ref']] ?? $row['ref'];
        $graph[$ref] ??= ['ref' => $ref];
        foreach (['dependsOn', 'provides'] as $field) {
            if (isset($row[$field])) {
                $graph[$ref][$field] ??= [];
                foreach ($row[$field] as $target) {
                    $graph[$ref][$field][] = $aAliases[$target] ?? $target;
                }
            }
        }
    }
    return $graph;
}

/**
 * Never silently overwrite a duplicate reference, including those outside the package list.
 *
 * @param array<string,mixed> $aBom
 * @throws \RuntimeException If a required input or operation fails.
 */
function CheckSbomReferences(array $aBom): void
{
    $seen = [];
    array_walk_recursive($aBom, static function ($value, $key) use (&$seen): void {
        if ($key === 'bom-ref') {
            if (!is_string($value) || $value === '' || isset($seen[$value])) {
                throw new RuntimeException('Duplicate or missing BOM reference.');
            }
            $seen[$value] = true;
        }
    });
}

/**
 * Merge declared requirements with scanner relationships and verify the resulting runtime graph.
 *
 * @param array<string,mixed> $aBom
 * @param array<string,list<string>> $aEdges
 * @throws \RuntimeException If a required input or operation fails.
 */
function CompleteSbomGraph(array &$aBom, array $aEdges): void
{
    CheckSbomReferences($aBom);
    $refs = ['bundle' => true];
    foreach ($aBom['components'] as $component) {
        if (empty($component['bom-ref'])) {
            throw new RuntimeException('Missing component reference.');
        }
        $refs[$component['bom-ref']] = true;
    }
    $graph = $aBom['dependencies'];
    foreach ($aEdges as $ref => $targets) {
        $graph[$ref] ??= ['ref' => $ref];
        $graph[$ref]['dependsOn'] = [...($graph[$ref]['dependsOn'] ?? []), ...$targets];
    }
    foreach ($graph as $ref => $row) {
        foreach (['dependsOn', 'provides'] as $field) {
            if (isset($row[$field])) {
                $graph[$ref][$field] = array_values(array_unique($row[$field]));
            }
        }
        foreach ([$ref, ...($row['dependsOn'] ?? []), ...($row['provides'] ?? [])] as $endpoint) {
            if (!isset($refs[$endpoint])) {
                throw new RuntimeException('Unknown dependency endpoint.');
            }
        }
    }
    $pending = ['bundle'];
    $seen = [];
    while ($pending) {
        $ref = array_pop($pending);
        if (!isset($seen[$ref])) {
            $seen[$ref] = true;
            array_push($pending, ...($graph[$ref]['dependsOn'] ?? []));
        }
    }
    foreach ($aBom['components'] as $component) {
        if ($component['type'] !== 'file' && !isset($seen[$component['bom-ref']])) {
            throw new RuntimeException('Unreachable dependency: '.$component['name']);
        }
    }
    $aBom['dependencies'] = array_values($graph);
}

/**
 * Keep installed Syft components by reference, using package manifests only to fill missing edges.
 *
 * @param array<mixed> $aManifest Composer metadata from the packaged revision.
 * @param array<mixed> $aLock Locked dependencies from the same revision.
 * @param array<string,list<string>> $aEdges Additional dependencies keyed by BOM reference.
 * @param array<string,mixed> $aBom
 * @return list<array<string,mixed>> Libraries, external requirements and their supporting file evidence.
 * @throws RuntimeException If the package evidence is ambiguous.
 * @throws \JsonException If JSON processing fails.
 */
function ShippedLibraries(
    string $sRoot,
    array &$aBom,
    array &$aEdges,
    array $aManifest,
    array $aLock
): array {
    $installedAt = ['bundle' => 'collectors/vendor/composer/installed.json'];
    $locked = array_column($aLock['packages'], 'version', 'name');
    $development = array_column($aLock['packages-dev'], 'version', 'name');
    CheckSbomReferences($aBom);
    $product = $aBom['metadata']['component']['bom-ref'] ?? throw new RuntimeException('Missing product reference.');
    $aliases = [$product => 'bundle'];
    $components = $packages = $requires = $owners = $declared = [];
    foreach ($aBom['components'] ?? [] as $component) {
        $directory = null;
        $ref = $component['bom-ref'] ?? throw new RuntimeException('Missing Syft component reference.');
        if (str_starts_with($ref, 'external:') || str_starts_with($ref, 'collector:') || $ref === 'bundle') {
            throw new RuntimeException('Conflicting scanner reference.');
        }
        if ($component['type'] === 'file') {
            $component['name'] = ltrim($component['name'], '/');
            $components[$ref] = $component;
            continue;
        }
        if (($component['version'] ?? '') === 'UNKNOWN') {
            unset($component['version']);
        }
        $component['properties'] ??= [];
        foreach ($component['properties'] as &$property) {
            if (str_starts_with($property['name'], 'syft:location:')) {
                $property['value'] = ltrim($property['value'], '/');
            }
        }
        unset($property);
        $properties = array_column($component['properties'], 'value', 'name');
        $catalog = $properties['syft:package:foundBy'] ?? '';
        $path = ltrim($properties['syft:location:0:path'] ?? '', '/');
        if ($path === '' || str_contains($path, '..') || !is_file("$sRoot/$path")) {
            throw new RuntimeException('Missing package evidence for '.$component['name']);
        }
        $owner = 'bundle';
        $name = $component['name'];
        if (isset($component['group']) && str_starts_with($component['group'], '@')) {
            $name = $component['group'].'/'.$name;
        }
        $key = ($properties['syft:package:type'] ?? '').':'.$name;
        if (in_array($catalog, ['php-composer-lock-cataloger', 'javascript-lock-cataloger'], true)) {
            $declared[$ref] = [$key, $component['version'] ?? null, $owner];
            continue;
        }
        $packages[$key][] = $ref;
        $owners[$ref] = $owner;
        if ($catalog === 'php-composer-installed-cataloger') {
            $installedAt[$ref] = $path;
            $installed = json_decode(ReadSbomFile("$sRoot/$path"), true, 512, JSON_THROW_ON_ERROR);
            $entries = array_filter(
                $installed['packages'] ?? $installed,
                static fn ($entry) => $entry['name'] === $name
                    && ltrim($entry['version'], 'v') === ltrim($component['version'] ?? '', 'v')
            );
            if (count($entries) !== 1 || isset($development[$name])) {
                throw new RuntimeException("Unexpected development or ambiguous Composer package: $name");
            }
            $entry = reset($entries);
            if ($path === 'collectors/vendor/composer/installed.json') {
                if (($locked[$name] ?? null) !== $entry['version']) {
                    throw new RuntimeException("Unexpected Composer package or version: $name");
                }
                unset($locked[$name]);
            }
            $directory = dirname("$sRoot/$path", 2).'/'.$name;
            if (!is_dir($directory) || str_contains($name, '..')) {
                throw new RuntimeException("Missing installed Composer package: $name");
            }
            $requires[$ref] = ['php-composer', $entry['require'] ?? []];
        } elseif ($catalog === 'javascript-package-cataloger') {
            $manifest = json_decode(ReadSbomFile("$sRoot/$path"), true, 512, JSON_THROW_ON_ERROR);
            $requires[$ref] = ['npm', $manifest['dependencies'] ?? []];
            $directory = dirname("$sRoot/$path");
        }
        if ($directory !== null) {
            $shipped = false;
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($directory)) as $file) {
                if ($file->isFile() && !in_array($file->getFilename(), ['package.json', 'composer.json'], true)) {
                    $shipped = true;
                    break;
                }
            }
            if (!$shipped) {
                throw new RuntimeException("No shipped files for $name");
            }
        }
        $component['properties'][] = ['name' => 'itop:delivery', 'value' => 'bundled'];
        $components[$ref] = $component;
    }

    // A lock entry is evidence about a version, not a second copy of the installed library.
    foreach ($declared as $ref => [$key, $version, $owner]) {
        $matches = [];
        foreach ($packages[$key] ?? [] as $candidate) {
            if (($components[$candidate]['version'] ?? null) === $version) {
                $matches[] = $candidate;
            }
        }
        if (count($matches) !== 1) {
            throw new RuntimeException("No unique installation evidence for lock entry $key $version.");
        }
        $aliases[$ref] = $matches[0];
    }
    $graph = SbomRelationships($aBom['dependencies'] ?? [], $aliases);
    $aBom['dependencies'] = $graph;

    if ($locked) {
        throw new RuntimeException('Missing Composer installation evidence: '.implode(', ', array_keys($locked)));
    }
    $requires['bundle'] = ['php-composer', $aManifest['require'] ?? []];
    foreach ($requires as $ref => [$type, $requirements]) {
        foreach ($requirements as $name => $constraint) {
            $key = "$type:$name";
            $candidates = $packages[$key] ?? [];
            $native = array_intersect($graph[$ref]['dependsOn'] ?? [], $candidates);
            if ($native) {
                continue;
            }
            $matches = $candidates;
            // Each Composer installation resolves its own tree. Prefer that evidence to guessing a range.
            if (count($matches) > 1 && isset($installedAt[$ref]) && $type === 'php-composer') {
                $local = array_filter(
                    $matches,
                    static fn ($id) => ($installedAt[$id] ?? null) === $installedAt[$ref]
                );
                $matches = $local ?: $matches;
            }
            if (count($matches) > 1 || preg_match('/^\d+\.\d+\.\d+$/D', $constraint)) {
                $matches = array_filter(
                    $matches,
                    static fn ($id) => ($components[$id]['version'] ?? null) === $constraint
                );
            }
            if (!$candidates) {
                $target = "external:$key";
                $components[$target] ??= [
                    'type' => 'library', 'bom-ref' => $target, 'name' => $name, 'scope' => 'required',
                    'properties' => [['name' => 'itop:delivery', 'value' => 'external']],
                ];
                $components[$target]['properties'][] = [
                    'name' => 'itop:dependency', 'value' => "$ref requires $key $constraint",
                ];
            } elseif (count($matches) === 1) {
                $target = reset($matches);
            } else {
                throw new RuntimeException("Ambiguous dependency for $ref: $key.");
            }
            if (!is_string($ref) || !is_string($target)) {
                throw new RuntimeException('Invalid dependency reference.');
            }
            $aEdges[$ref][] = $target;
        }
    }
    $linked = [];
    foreach ([...array_values($aEdges), ...array_column($graph, 'dependsOn')] as $targets) {
        foreach ($targets as $target) {
            $linked[$target] = true;
        }
    }
    foreach (array_diff_key($owners, $linked) as $ref => $owner) {
        if (!is_string($ref)) {
            throw new RuntimeException('Invalid component reference.');
        }
        $aEdges[$owner][] = $ref;
    }
    return array_values($components);
}

/**
 * Match the launch sequence to shipped PHP declarations without starting the Base or reading local settings.
 *
 * @return array<string,string> Collector class names mapped to their package-relative files.
 * @throws \RuntimeException If a required input or operation fails.
 */
function CollectorFiles(string $sRoot): array
{
    $xml = simplexml_load_file("$sRoot/collectors/params.distrib.xml", options: LIBXML_NONET);
    if (!$xml || !isset($xml->collectors_launch_sequence->collector)) {
        throw new RuntimeException('Missing collector launch sequence.');
    }
    $names = ['IonosCloudInventoryCollector'];
    foreach ($xml->collectors_launch_sequence->collector as $collector) {
        $names[] = (string) $collector->name;
    }
    $files = [];
    foreach (["$sRoot/collectors/main.php", ...(glob("$sRoot/collectors/src/*.php") ?: [])] as $path) {
        $tokens = \PhpToken::tokenize(ReadSbomFile($path));
        foreach ($tokens as $index => $token) {
            if (!$token->is(T_CLASS)) {
                continue;
            }
            $next = $index + 1;
            while (isset($tokens[$next]) && $tokens[$next]->isIgnorable()) {
                ++$next;
            }
            $class = $tokens[$next]->text ?? '';
            if (in_array($class, $names, true)) {
                if (isset($files[$class])) {
                    throw new RuntimeException("Duplicate collector declaration: $class");
                }
                $files[$class] = substr($path, strlen($sRoot) + 1);
            }
        }
    }
    if (count($files) !== count($names)) {
        $missing = array_diff($names, array_keys($files));
        throw new RuntimeException('Duplicate or missing collector: '.implode(', ', $missing));
    }
    ksort($files);
    return $files;
}

/**
 * Describe the separate Base and documented host and target requirements without claiming installed versions.
 *
 * @param array<string,mixed> $aManifest
 * @return list<array<string,mixed>>
 * @throws \RuntimeException If a required input or operation fails.
 */
function CollectorRequirements(array $aManifest): array
{
    $base = $aManifest['extra']['collector-base'] ?? [];
    $source = '~^https://codeload\.github\.com/Combodo/itop-data-collector-base/zip/[a-f0-9]{40}$~D';
    if (
        !preg_match($source, $base['url'] ?? '')
        || !preg_match('/^[a-f0-9]{64}$/D', $base['sha256'] ?? '')
    ) {
        throw new RuntimeException('Missing or invalid Base source pin.');
    }
    $version = ValidateVersion($base['version'] ?? '');
    $requirements = [];
    $constraints = [
        'itop-data-collector-base' => $version, 'php' => '>=8.3.0', 'ext-curl' => '', 'ext-json' => '',
        'ext-simplexml' => '', 'ext-dom' => '', 'itop' => '3.3', 'br-cloud-datamodel' => '>=0.4.0',
        'br-ionos-cloud-datamodel' => '>=0.4.0',
    ];
    foreach ($constraints as $name => $constraint) {
        $properties = [['name' => 'itop:delivery', 'value' => 'external']];
        if ($constraint !== '') {
            $properties[] = ['name' => 'itop:dependency', 'value' => $constraint];
        }
        $item = [
            'type' => 'library', 'bom-ref' => "external:$name", 'name' => $name,
            'scope' => $name === 'ext-dom' ? 'optional' : 'required', 'properties' => $properties,
        ];
        if ($name === 'itop-data-collector-base') {
            $item['type'] = 'framework';
            $item['publisher'] = 'Combodo';
            $item['licenses'] = [['license' => ['id' => 'AGPL-3.0-or-later']]];
            $item['externalReferences'] = [[
                'type' => 'distribution', 'url' => $base['url'],
                'hashes' => [['alg' => 'SHA-256', 'content' => $base['sha256']]],
            ]];
        }
        $requirements[] = $item;
    }
    return $requirements;
}

/**
 * Generate and validate the inventory of the exact ZIP produced by the package checks.
 *
 * @throws \JsonException If JSON processing fails.
 * @throws \RuntimeException If a required input or operation fails.
 */
function BuildSbom(string $sWork, string $sCommit, string $sScanner, string $sValidator, string $sName): void
{
    $start = hrtime(true);
    $sRoot = "$sWork/package";
    $sZip = "$sWork/$sName";
    $sOutput = "$sWork/result.json";
    $manifest = json_decode(ReadSbomFile("$sWork/project/composer.json"), true, 512, JSON_THROW_ON_ERROR);
    $lock = json_decode(ReadSbomFile("$sWork/project/composer.lock"), true, 512, JSON_THROW_ON_ERROR);
    $id = str_replace('/', '-', $manifest['name']);
    $version = ValidateVersion(trim(ReadSbomFile("$sRoot/VERSION")));
    if ($sName !== "$id-$version.zip" || !is_file($sZip)) {
        throw new RuntimeException('Unexpected Collector Module Package.');
    }
    $hash = hash_file('sha256', $sZip);
    if (trim(ReadSbomFile("$sZip.sha256")) !== "$hash  $sName") {
        throw new RuntimeException('Collector package checksum mismatch.');
    }
    RunSbomTool([
        $sScanner, 'scan', "dir:$sRoot", '--config', __DIR__.'/../.dev/syft.yaml', '--quiet',
        '--source-name', $id, '--source-version', $version, '-o', 'cyclonedx-json@1.7='.$sOutput,
    ]);
    $bom = json_decode(ReadSbomFile($sOutput), true, 512, JSON_THROW_ON_ERROR);
    $product = &$bom['metadata']['component'];
    if (
        $bom['specVersion'] !== '1.7' || $product['name'] !== $id || $product['version'] !== $version
        || !preg_match('/^[a-f0-9]{40}$/D', $sCommit)
    ) {
        throw new RuntimeException('Unexpected scan identity or revision.');
    }
    $aEdges = ['bundle' => []];
    $components = ShippedLibraries($sRoot, $bom, $aEdges, $manifest, $lock);
    $product['type'] = 'application';
    $product['bom-ref'] = 'bundle';
    $product['hashes'] = [['alg' => 'SHA-256', 'content' => $hash]];
    $product['pedigree'] = ['commits' => [['uid' => $sCommit]]];
    if (
        ($manifest['license'] ?? '') !== 'GPL-3.0-only'
        || !preg_match('/GNU GENERAL PUBLIC LICENSE\s+Version 3, 29 June 2007/', ReadSbomFile("$sRoot/LICENSE"))
    ) {
        throw new RuntimeException('Review collector licence evidence.');
    }
    $product['licenses'] = [['license' => ['id' => $manifest['license']]]];
    foreach (CollectorRequirements($manifest) as $requirement) {
        $components[] = $requirement;
        $aEdges['bundle'][] = $requirement['bom-ref'];
    }
    $files = CollectorFiles($sRoot);
    $files['scripts/inventory.php'] = 'scripts/inventory.php';
    foreach ($files as $name => $path) {
        $ref = "collector:$name";
        $aEdges['bundle'][] = $ref;
        if ($path !== 'scripts/inventory.php') {
            $aEdges[$ref][] = 'external:itop-data-collector-base';
        }
        $components[] = [
            'type' => $path === 'scripts/inventory.php' ? 'application' : 'library',
            'bom-ref' => $ref, 'name' => $name, 'version' => $version, 'licenses' => $product['licenses'],
            'properties' => [
                ['name' => 'itop:delivery', 'value' => 'bundled'],
                ['name' => 'itop:source', 'value' => $path],
            ],
        ];
    }
    $bom['components'] = $components;
    CompleteSbomGraph($bom, $aEdges);
    CheckSbomPrivacy($bom);
    $json = json_encode($bom, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
    if (file_put_contents($sOutput, $json."\n") === false) {
        throw new RuntimeException('Cannot write the CycloneDX document.');
    }
    $validation = hrtime(true);
    $validated = realpath($sOutput) ?: throw new RuntimeException('Missing CycloneDX output.');
    RunSbomTool([
        $sValidator, 'validate', '--input-file', $validated, '--input-format', 'json',
        '--input-version', 'v1_7', '--fail-on-errors',
    ]);
    if (ReadSbomFile($sOutput) !== $json."\n" || hash_file('sha256', $sZip) !== $hash) {
        throw new RuntimeException('Inventory or archive changed during validation.');
    }
    printf("Generation %.3f s, validation %.3f s\n", ($validation - $start) / 1e9, (hrtime(true) - $validation) / 1e9);
}

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    BuildSbom(...array_slice($argv, 1));
}
