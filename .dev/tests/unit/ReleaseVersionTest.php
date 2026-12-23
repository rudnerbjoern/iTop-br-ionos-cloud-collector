<?php

/**
 * Validate release branches and candidate Collector versions.
 *
 * @copyright   Copyright (C) 2026 Björn Rudner
 * @license     https://www.gnu.org/licenses/gpl-3.0.en.html
 */

declare(strict_types=1);

namespace BR\IonosCloud\Collector\Tests\Unit\Packaging;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

require_once __DIR__.'/../../../scripts/prepare-release.php';

/**
 * Validate release branches and candidate Collector versions.
 *
 * @since 0.3.0
 */
final class ReleaseVersionTest extends TestCase
{
    /**
     * The release branch and VERSION use the same canonical spelling.
     *
     * @throws \PHPUnit\Framework\ExpectationFailedException If the result differs from the expected value.
     * @throws \RuntimeException If a required input or operation fails.
     */
    public function testAcceptsCanonicalBranches(): void
    {
        foreach (['0.0.0', '1.2.3'] as $version) {
            self::assertSame($version, ReleaseBranchVersion('release/'.$version));
        }
    }

    /** @return array<string, array{string}> Branches that cannot identify a collector release. */
    public static function InvalidReleaseBranches(): array
    {
        return [
            'missing' => [''],
            'missing patch' => ['release/1.2'],
            'ordinary branch' => ['main'],
            'leading zero' => ['release/01.2.3'],
            'tag prefix' => ['release/v1.2.3'],
            'prerelease' => ['release/1.2.3-rc1'],
        ];
    }

    /**
     * Reject malformed branch names before creating the release tag.
     *
     * @throws \RuntimeException If a required input or operation fails.
     */
    #[DataProvider('InvalidReleaseBranches')]
    public function testRejectsInvalidReleaseBranch(string $sBranch): void
    {
        $this->expectException(RuntimeException::class);
        ReleaseBranchVersion($sBranch);
    }

    /**
     * A valid next release is returned unchanged.
     *
     * @throws \PHPUnit\Framework\ExpectationFailedException If the result differs from the expected value.
     * @throws \RuntimeException If a required input or operation fails.
     */
    public function testAcceptsPatchRelease(): void
    {
        self::assertSame('1.2.4', NextReleaseVersion('1.2.3', '1.2.4'));
    }

    /** @return array<string, array{string}> Invalid candidates for a 1.2.3 release. */
    public static function InvalidReleaseVersions(): array
    {
        return [
            'missing patch' => ['1.2'],
            'leading zero' => ['1.02.4'],
            'same version' => ['1.2.3'],
            'older version' => ['1.2.2'],
        ];
    }

    /**
     * Only a newer, well-formed version is accepted for publication.
     *
     * @throws \RuntimeException If a required input or operation fails.
     */
    #[DataProvider('InvalidReleaseVersions')]
    public function testRejectsInvalidRelease(string $sCandidate): void
    {
        $this->expectException(RuntimeException::class);
        NextReleaseVersion('1.2.3', $sCandidate);
    }
}
