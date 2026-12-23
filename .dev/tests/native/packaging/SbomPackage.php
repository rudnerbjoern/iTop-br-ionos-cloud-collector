<?php

/**
 * Exercise the real Collector ZIP and disposable Syft fixtures inside the SBOM command's working directory.
 *
 * @copyright   Copyright (C) 2026 Björn Rudner
 * @license     https://www.gnu.org/licenses/gpl-3.0.en.html
 */

declare(strict_types=1);

namespace BR\IonosCloud\Collector\Tests\Unit\Packaging;

use PharData;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;

use function BR\IonosCloud\Collector\Sbom\BuildSbom;
use function BR\IonosCloud\Collector\Sbom\ReadSbomFile;
use function BR\IonosCloud\Collector\Sbom\RunSbomTool;
use function BR\IonosCloud\Collector\Sbom\ShippedLibraries;

require_once __DIR__.'/../../../../scripts/sbom.php';

/**
 * Run only via composer test:sbom, which supplies the verified tools and disposable package.
 *
 * @since 0.3.0
 */
final class SbomPackage extends TestCase
{
    private const ROOT = __DIR__.'/../../../..';

    /**
     * Locate the tools already verified by the shell command.
     *
     * @throws \PHPUnit\Framework\ExpectationFailedException If the result differs from the expected value.
     * @throws \RuntimeException If the fixture is invalid.
     */
    protected function setUp(): void
    {
        $cwd = getcwd() ?: throw new RuntimeException('Missing directory.');
        self::assertSame(realpath(self::ROOT.'/.tmp'), dirname($cwd));
        self::assertFileExists('result.json');
    }

    /** Return the extracted scanner for this platform. */
    private static function Scanner(): string
    {
        return PHP_OS_FAMILY === 'Windows' ? 'syft.exe' : 'syft';
    }

    /**
     * Return the verified CycloneDX CLI for this platform.
     *
     * @throws \RuntimeException If the fixture is invalid.
     */
    private static function Validator(): string
    {
        $binary = PHP_OS_FAMILY === 'Windows' ? 'cyclonedx-win-x64.exe' : 'cyclonedx-linux-x64';
        return realpath(self::ROOT.'/.tmp/sbom-tools/'.$binary) ?: throw new RuntimeException('Missing validator.');
    }

    /**
     * Ignore only per-run values when comparing two validations of the same ZIP.
     *
     * @return array<array-key,mixed>
     * @throws \JsonException If JSON processing fails.
     * @throws \RuntimeException If the fixture is invalid.
     */
    private static function Inventory(): array
    {
        $bom = json_decode(ReadSbomFile('result.json'), true, flags: JSON_THROW_ON_ERROR);
        unset($bom['serialNumber'], $bom['metadata']['timestamp']);
        return $bom;
    }

    /**
     * Compare components to the actual archived launch sequence and verify the external Base boundary.
     *
     * @throws \JsonException If JSON processing fails.
     * @throws \PHPUnit\Framework\Exception If a test assertion cannot be evaluated.
     * @throws \UnexpectedValueException If a directory cannot be read.
     * @throws \RuntimeException If the fixture is invalid.
     */
    #[Test]
    public function Package(): void
    {
        $bom = self::Inventory();
        $product = $bom['metadata']['component'];
        $manifest = json_decode(ReadSbomFile('project/composer.json'), true, flags: JSON_THROW_ON_ERROR);
        $lock = json_decode(ReadSbomFile('project/composer.lock'), true, flags: JSON_THROW_ON_ERROR);
        $name = str_replace('/', '-', $manifest['name']);
        $version = trim(ReadSbomFile('package/VERSION'));
        $zip = "$name-$version.zip";
        $archive = new PharData($zip);
        self::assertSame('1.7', $bom['specVersion']);
        self::assertSame($name, $product['name']);
        self::assertSame($version, trim($archive['VERSION']->getContent()));
        self::assertSame($version, $product['version']);
        self::assertSame('GPL-3.0-only', $product['licenses'][0]['license']['id']);
        self::assertSame(hash_file('sha256', $zip), $product['hashes'][0]['content']);
        $commit = $product['pedigree']['commits'][0]['uid'];
        self::assertSame(trim(ReadSbomFile('revision')), $commit);
        $components = array_column($bom['components'], null, 'bom-ref');
        $graph = array_column($bom['dependencies'], 'dependsOn', 'ref');
        self::assertCount(count($bom['components']), $components);
        self::assertCount(count($bom['dependencies']), $graph);
        $base = $components['external:itop-data-collector-base'];
        self::assertSame('AGPL-3.0-or-later', $base['licenses'][0]['license']['id']);
        self::assertSame($manifest['extra']['collector-base']['version'], $base['properties'][1]['value']);
        self::assertSame('external', $base['properties'][0]['value']);
        self::assertArrayNotHasKey('version', $base);
        self::assertFalse(isset($archive['exec.php']));
        self::assertFalse(isset($archive['collectors/vendor/phpunit']));
        self::assertSame([], array_intersect(
            array_column($lock['packages-dev'], 'name'),
            array_column($components, 'name')
        ));
        $xml = simplexml_load_string($archive['collectors/params.distrib.xml']->getContent(), options: LIBXML_NONET);
        $expected = ['IonosCloudInventoryCollector', 'scripts/inventory.php'];
        self::assertNotFalse($xml);
        foreach ($xml->collectors_launch_sequence->collector as $entry) {
            $expected[] = (string) $entry->name;
        }
        $actual = [];
        foreach ($components as $ref => $item) {
            if (str_starts_with($ref, 'collector:')) {
                $actual[] = $item['name'];
                self::assertContains($ref, $graph['bundle']);
                self::assertTrue(isset($archive[$item['properties'][1]['value']]));
                if ($item['name'] !== 'scripts/inventory.php') {
                    self::assertContains($base['bom-ref'], $graph[$ref]);
                }
            }
        }
        self::assertEqualsCanonicalizing($expected, $actual);
        BuildSbom('.', $commit, self::Scanner(), self::Validator(), $zip);
        self::assertSame($bom, self::Inventory());
    }

    /**
     * Invalid CycloneDX must fail validation even when the JSON parses.
     *
     * @throws \PHPUnit\Framework\Exception If a test assertion cannot be evaluated.
     * @throws \RuntimeException If the fixture is invalid.
     */
    #[Test]
    public function SchemaFailure(): void
    {
        file_put_contents('invalid.json', '{"bomFormat":"CycloneDX","specVersion":"1.7","components":false}');
        $invalid = realpath('invalid.json');
        self::assertNotFalse($invalid);
        $process = proc_open([
            self::Validator(), 'validate', '--input-file', $invalid, '--input-format', 'json',
            '--input-version', 'v1_7', '--fail-on-errors',
        ], [STDIN, ['file', 'invalid.log', 'w'], STDERR], $pipes);
        self::assertIsResource($process);
        self::assertNotSame(0, proc_close($process));
        self::assertStringContainsString('Validation failed', ReadSbomFile('invalid.log'));
    }

    /**
     * Exercise real scanner metadata, then supply a native edge for a deliberately ambiguous requirement.
     *
     * @throws \JsonException If JSON processing fails.
     * @throws \PHPUnit\Framework\Exception If a test assertion cannot be evaluated.
     * @throws \RuntimeException If the fixture is invalid.
     */
    #[Test]
    public function Libraries(): void
    {
        $php = [
            ['name' => 'example/direct', 'version' => '1.2.0', 'require' => ['example/child' => '^2']],
            ['name' => 'example/child', 'version' => '2.0.0', 'license' => ['MIT']],
        ];
        $root = 'libraries';
        $base = "$root/collectors";
        mkdir("$base/vendor/composer", 0700, true);
        file_put_contents("$base/vendor/composer/installed.json", json_encode(['packages' => $php]));
        foreach ($php as $package) {
            $directory = "$base/vendor/".$package['name'];
            mkdir($directory, 0700, true);
            file_put_contents("$directory/composer.json", json_encode($package));
            file_put_contents("$directory/index.php", '<?php return 1;');
        }
        // A second Composer installation ships an older copy of the same transitive library.
        $other = "$base/copied/vendor";
        mkdir("$other/composer", 0700, true);
        mkdir("$other/example/child", 0700, true);
        $older = ['name' => 'example/child', 'version' => '1.0.0'];
        file_put_contents("$other/composer/installed.json", json_encode(['packages' => [$older]]));
        file_put_contents("$other/example/child/composer.json", json_encode($older));
        file_put_contents("$other/example/child/index.php", '<?php return 2;');
        $manifest = ['require' => ['example/direct' => '^1', 'ext-json' => '*']];
        $lock = ['packages' => $php, 'packages-dev' => [['name' => 'example/dev', 'version' => '1.0.0']]];
        $assets = [
            'direct' => ['name' => 'js-direct', 'version' => '1.0.0', 'dependencies' => ['js-child' => '2.1.0']],
            'one' => ['name' => 'js-child', 'version' => '1.0.0'],
            'two' => ['name' => 'js-child', 'version' => '2.1.0'],
            'unknown' => ['name' => 'js-unversioned'],
        ];
        foreach ($assets as $name => $package) {
            $directory = "$base/assets/$name";
            mkdir($directory, 0700, true);
            file_put_contents("$directory/package.json", json_encode($package));
            file_put_contents("$directory/index.js", 'export default 1;');
        }
        RunSbomTool([
            self::Scanner(), 'scan', "dir:$root", '--config', self::ROOT.'/.dev/syft.yaml', '--quiet',
            '--source-name', 'sample', '--source-version', '1.0.0', '-o', 'cyclonedx-json@1.7=libraries.json',
        ]);
        $source = json_decode(ReadSbomFile('libraries.json'), true, flags: JSON_THROW_ON_ERROR);
        $bom = $source;
        $edges = [];
        $items = ShippedLibraries($root, $bom, $edges, $manifest, $lock);
        $byName = array_column($items, null, 'name');
        $direct = $byName['example/direct']['bom-ref'];
        self::assertContains($direct, $edges['bundle']);
        $children = array_filter($items, static fn ($item) => $item['name'] === 'example/child');
        $phpVersions = array_column($children, null, 'version');
        self::assertCount(2, $phpVersions);
        self::assertSame([$phpVersions['2.0.0']['bom-ref']], $edges[$direct]);
        self::assertNotContains($phpVersions['2.0.0']['bom-ref'], $edges['bundle']);
        self::assertContains($phpVersions['1.0.0']['bom-ref'], $edges['bundle']);
        self::assertSame('MIT', $phpVersions['2.0.0']['licenses'][0]['license']['id']);
        self::assertArrayNotHasKey('example/dev', $byName);
        self::assertArrayNotHasKey('version', $byName['ext-json']);
        self::assertArrayNotHasKey('version', $byName['js-unversioned']);
        $children = array_filter($items, static fn ($item) => $item['name'] === 'js-child');
        $versions = array_column($children, 'bom-ref', 'version');
        self::assertCount(2, $versions);
        $js = $byName['js-direct']['bom-ref'];
        self::assertSame([$versions['2.1.0']], $edges[$js]);
        $assets['direct']['dependencies']['js-child'] = '*';
        file_put_contents("$base/assets/direct/package.json", json_encode($assets['direct']));
        $bom = $source;
        $bom['dependencies'][] = ['ref' => $js, 'dependsOn' => [$versions['1.0.0']]];
        $edges = [];
        ShippedLibraries($root, $bom, $edges, $manifest, $lock);
        self::assertSame([$versions['1.0.0']], $bom['dependencies'][$js]['dependsOn']);
        self::assertArrayNotHasKey($js, $edges);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Ambiguous dependency');
        ShippedLibraries($root, $source, $edges, $manifest, $lock);
    }
}
