<?php

/**
 * Check Collector SBOM metadata and scanner relationships without downloading tools.
 *
 * @copyright   Copyright (C) 2026 Björn Rudner
 * @license     https://www.gnu.org/licenses/gpl-3.0.en.html
 */

declare(strict_types=1);

namespace BR\IonosCloud\Collector\Tests\Unit\Packaging;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

use function BR\IonosCloud\Collector\Sbom\CheckSbomPrivacy;
use function BR\IonosCloud\Collector\Sbom\CollectorRequirements;
use function BR\IonosCloud\Collector\Sbom\CompleteSbomGraph;
use function BR\IonosCloud\Collector\Sbom\SbomRelationships;
use function BR\IonosCloud\Collector\Sbom\ShippedLibraries;

require_once __DIR__.'/../../../../scripts/sbom.php';

/**
 * Test the local checks that do not require a packaged revision.
 *
 * @since 0.3.0
 */
final class SbomTest extends TestCase
{
    /**
     * Public source, vendor and licence URLs retain their original paths.
     *
     * @throws \PHPUnit\Framework\ExpectationFailedException If the result differs from the expected value.
     * @throws \RuntimeException If the fixture is invalid.
     */
    public function testPublicReferences(): void
    {
        $links = [
            'http://www.example.org/source.zip?path=/src/library', 'https://vendor.example.com/home/product',
            'https://github.com/example/library.git', 'https://spdx.org/licenses/MIT.html',
        ];
        $bom = ['externalReferences' => array_map(static fn ($url) => ['url' => $url], $links)];
        CheckSbomPrivacy($bom);
        self::assertSame($links, array_column($bom['externalReferences'], 'url'));
    }

    /** @return iterable<array{string}> Private endpoints, local paths and synthetic credentials. */
    public static function PrivateReferences(): iterable
    {
        $values = [
            'https://localhost/repo', 'http://192.168.10.1/source', 'https://[::1]/repo',
            'https://source.internal/module', 'https://user:pass@example.org/',
            'https://example.org/?access_token=test',
            'file:///local/package', '/home/example/code', 'C:\Users\example\repo', '\\\\server\share',
        ];
        foreach ($values as $value) {
            yield [$value];
        }
    }

    /**
     * Reject the entire document before publication.
     *
     * @throws \RuntimeException If the fixture is invalid.
     */
    #[DataProvider('PrivateReferences')]
    public function testConfidentialReference(string $sReference): void
    {
        $this->expectException(RuntimeException::class);
        CheckSbomPrivacy(['nested' => ['url' => $sReference]]);
    }

    /**
     * Merge both ends of native Syft relationships, preserving provides and eliminating duplicate edges.
     *
     * @throws \PHPUnit\Framework\ExpectationFailedException If the result differs from the expected value.
     * @throws \RuntimeException If the fixture is invalid.
     */
    public function testSyftGraph(): void
    {
        $native = SbomRelationships([
            ['ref' => 'product', 'dependsOn' => ['lock']],
            ['ref' => 'lock', 'dependsOn' => ['child'], 'provides' => ['child']],
            ['ref' => 'direct', 'dependsOn' => ['child']],
        ], ['product' => 'bundle', 'lock' => 'direct']);
        $bom = [
            'metadata' => ['component' => ['bom-ref' => 'bundle']],
            'components' => [['type' => 'library', 'bom-ref' => 'direct'], ['type' => 'library', 'bom-ref' => 'child']],
            'dependencies' => $native,
        ];
        CompleteSbomGraph($bom, ['bundle' => ['direct']]);
        self::assertSame([
            ['ref' => 'bundle', 'dependsOn' => ['direct']],
            ['ref' => 'direct', 'dependsOn' => ['child'], 'provides' => ['child']],
        ], $bom['dependencies']);
    }

    /** @return iterable<array{string,list<string>,string}> Broken references must fail closed. */
    public static function InvalidGraphs(): iterable
    {
        yield ['bundle', [], 'Duplicate'];
        yield ['library', ['missing'], 'Unknown dependency endpoint'];
        yield ['library', [], 'Unreachable dependency'];
    }

    /**
     * Validate uniqueness, endpoint integrity and reachability independently.
     *
     * @param list<string> $aTargets
     * @throws \RuntimeException If the fixture is invalid.
     */
    #[DataProvider('InvalidGraphs')]
    public function testBrokenGraph(string $sRef, array $aTargets, string $sReason): void
    {
        $bom = [
            'metadata' => ['component' => ['bom-ref' => 'bundle']],
            'components' => [['type' => 'library', 'bom-ref' => $sRef, 'name' => 'example']], 'dependencies' => [],
        ];
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage($sReason);
        CompleteSbomGraph($bom, ['bundle' => $aTargets]);
    }

    /**
     * Unknown provenance must not turn into a guessed Base version.
     *
     * @throws \RuntimeException If the fixture is invalid.
     */
    public function testMissingBase(): void
    {
        $this->expectException(RuntimeException::class);
        CollectorRequirements([]);
    }

    /**
     * Lock data alone cannot demonstrate that the library was shipped.
     *
     * @throws \RuntimeException If the fixture is invalid.
     * @throws \JsonException If JSON processing fails.
     */
    public function testMissingInstallation(): void
    {
        $bom = ['metadata' => ['component' => ['bom-ref' => 'source']]];
        $edges = [];
        $lock = ['packages' => [['name' => 'example/missing', 'version' => '1.0.0']], 'packages-dev' => []];
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Missing Composer installation evidence');
        ShippedLibraries(__DIR__, $bom, $edges, [], $lock);
    }
}
