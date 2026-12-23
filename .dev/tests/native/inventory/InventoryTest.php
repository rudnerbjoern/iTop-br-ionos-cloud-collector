<?php

/**
 * Exercise collection and projection with synthetic IONOS responses.
 *
 * @copyright   Copyright (C) 2026 Björn Rudner
 * @license     https://www.gnu.org/licenses/gpl-3.0.en.html
 */

declare(strict_types=1);

namespace BR\IonosCloud\Collector\Tests\Unit\Inventory;

use BR\IonosCloud\Collector\Inventory;
use BR\IonosCloud\Collector\InventoryError;
use BR\IonosCloud\Collector\Tests\Support\InventoryFixture;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__.'/../../../../collectors/src/Inventory.php';
require_once __DIR__.'/../../../../collectors/src/IonosApi.php';
require_once __DIR__.'/../../support/InventoryFixture.php';

/**
 * Exercise collection and projection with synthetic IONOS responses.
 *
 * @since 0.3.0
 */
final class InventoryTest extends TestCase
{
    /** Nested resources used to verify propagation of parent coverage. */
    private const NESTED_PLAN = ['compute' => [
        'bases' => ['https://example.invalid'],
        'resources' => [
            '/dc' => ['offset' => true],
            '/dc/{dcId}/vms' => ['offset' => false],
            '/dc/{dcId}/vms/{vmId}/nics' => ['offset' => false],
        ],
    ]];

    /**
     * A short page can precede the terminal empty page.
     *
     * @throws \PHPUnit\Framework\ExpectationFailedException If the result differs from the expected value.
     * @throws \BR\IonosCloud\Collector\InventoryError If inventory retrieval fails.
     * @throws \RuntimeException If the fixture is invalid.
     */
    public function testOffsetPaginationReadsEveryPage(): void
    {
        $pages = [
            0 => ['items' => [['id' => 'a'], ['id' => 'b']]],
            2 => ['items' => [['id' => 'c']]],
            3 => ['items' => []],
        ];
        $scope = InventoryFixture::CollectScope(static fn ($base, $path, $query) => $pages[$query['offset']]);

        self::assertTrue($scope['complete']);
        self::assertSame(3, $scope['pages']);
        self::assertSame(['a', 'b', 'c'], array_column($scope['items'], 'id'));
    }

    /**
     * Exported inventory only includes allowlisted properties.
     *
     * @throws \PHPUnit\Framework\ExpectationFailedException If the result differs from the expected value.
     * @throws \BR\IonosCloud\Collector\InventoryError If inventory retrieval fails.
     * @throws \RuntimeException If the fixture is invalid.
     */
    public function testProjectionOmitsPrivateProperties(): void
    {
        $scope = InventoryFixture::CollectScope(static fn () => ['items' => [
            ['id' => 'a', 'properties' => ['name' => 'VM', 'password' => 'test-only']],
        ]], ['offset' => false]);

        self::assertSame(['name' => 'VM'], $scope['items'][0]['attributes']);
    }

    /**
     * A forbidden request reports its HTTP status and incomplete coverage.
     *
     * @throws \PHPUnit\Framework\ExpectationFailedException If the result differs from the expected value.
     * @throws \BR\IonosCloud\Collector\InventoryError If inventory retrieval fails.
     * @throws \RuntimeException If the fixture is invalid.
     */
    public function testDeniedAccessMarksScopeAsIncomplete(): void
    {
        $scope = InventoryFixture::CollectScope(static fn () => throw new InventoryError('forbidden', 403));

        self::assertFalse($scope['complete']);
        self::assertSame('forbidden', $scope['status']);
        self::assertSame(403, $scope['http']);
    }

    /**
     * Rows already observed survive an error on the next page.
     *
     * @throws \PHPUnit\Framework\ExpectationFailedException If the result differs from the expected value.
     * @throws \BR\IonosCloud\Collector\InventoryError If inventory retrieval fails.
     * @throws \RuntimeException If the fixture is invalid.
     */
    public function testFailedLaterPageRetainsPartialInventory(): void
    {
        $scope = InventoryFixture::CollectScope(static fn ($base, $path, $query) => $query['offset'] === 0
            ? ['items' => [['id' => 'a'], ['id' => 'b']]]
            : throw new InventoryError('rate_limited', 429));

        self::assertFalse($scope['complete']);
        self::assertSame('rate_limited', $scope['status']);
        self::assertSame(1, $scope['pages']);
        self::assertSame(['a', 'b'], array_column($scope['items'], 'id'));
    }

    /**
     * Repeated IDs indicate that the endpoint ignored the requested offset.
     *
     * @throws \PHPUnit\Framework\ExpectationFailedException If the result differs from the expected value.
     * @throws \BR\IonosCloud\Collector\InventoryError If inventory retrieval fails.
     * @throws \RuntimeException If the fixture is invalid.
     */
    public function testRepeatedOffsetPageLeavesCoverageIncomplete(): void
    {
        $scope = InventoryFixture::CollectScope(static fn () => ['items' => [['id' => 'a'], ['id' => 'b']]]);

        self::assertFalse($scope['complete']);
        self::assertSame('missing_or_repeated_id', $scope['status']);
    }

    /**
     * Stopping at the configured page limit leaves the result incomplete.
     *
     * @throws \PHPUnit\Framework\ExpectationFailedException If the result differs from the expected value.
     * @throws \BR\IonosCloud\Collector\InventoryError If inventory retrieval fails.
     * @throws \RuntimeException If the fixture is invalid.
     */
    public function testPageLimitLeavesCoverageIncomplete(): void
    {
        $scope = InventoryFixture::CollectScope(static fn () => ['items' => [['id' => 'a']]], iMaxPages: 1);

        self::assertFalse($scope['complete']);
        self::assertSame('page_limit', $scope['status']);
    }

    /**
     * @return iterable<string,array{array<mixed>,array<mixed>,string,bool}> A response, options and expected coverage.
     */
    public static function CollectionResponses(): iterable
    {
        $offset = ['offset' => true];
        $synthetic = ['offset' => true, 'syntheticNext' => true];
        $empty = ['items' => [], 'offset' => 0, 'limit' => 2];
        yield 'empty collection' => [['items' => []], $offset, 'empty', true];
        yield 'unknown envelope' => [[], $offset, 'invalid_items', false];
        yield 'truncated total' => [['items' => [], 'totalCount' => 2], $offset, 'unresolved_continuation', false];
        yield 'unexpected continuation' => [
            ['items' => [], '_links' => ['next' => 'https://example.invalid/next']],
            $offset, 'unresolved_continuation', false,
        ];
        yield 'acknowledged synthetic next page' => [
            $empty + ['_links' => ['next' => '?offset=2']], $synthetic, 'empty', true,
        ];
        yield 'unexpected synthetic offset' => [
            $empty + ['_links' => ['next' => '?offset=20']], $synthetic, 'unresolved_continuation', false,
        ];
        yield 'foreign synthetic link' => [
            $empty + ['_links' => ['next' => 'https://other.invalid/items?offset=2']],
            $synthetic, 'unresolved_continuation', false,
        ];
        yield 'model catalog envelope' => [
            ['data' => [['id' => 'model']]], ['offset' => false, 'items' => 'data'], 'present', true,
        ];
    }

    /**
     * The envelope and continuation determine whether a response covers its scope.
     *
     * @param array<string,mixed> $aOptions
     * @param array<array-key,mixed> $aPage
     * @throws \PHPUnit\Framework\ExpectationFailedException If the result differs from the expected value.
     * @throws \BR\IonosCloud\Collector\InventoryError If inventory retrieval fails.
     * @throws \RuntimeException If the fixture is invalid.
     */
    #[DataProvider('collectionResponses')]
    public function testCollectionResponseCoverage(
        array $aPage,
        array $aOptions,
        string $sStatus,
        bool $bComplete
    ): void {
        $scope = InventoryFixture::CollectScope(static fn () => $aPage, $aOptions);

        self::assertSame($sStatus, $scope['status']);
        self::assertSame($bComplete, $scope['complete']);
    }

    /**
     * The collector decodes the next token without changing its opaque bytes.
     *
     * @throws \PHPUnit\Framework\ExpectationFailedException If the result differs from the expected value.
     * @throws \BR\IonosCloud\Collector\InventoryError If inventory retrieval fails.
     * @throws \RuntimeException If the fixture is invalid.
     */
    public function testOpaqueCursorReadsTheNextPage(): void
    {
        $scope = InventoryFixture::CollectScope(static function ($base, $path, $query): array {
            if (isset($query['pagination.token'])) {
                self::assertSame('next+part', $query['pagination.token']);
                return ['items' => [['id' => 'b']]];
            }
            return ['items' => [['id' => 'a']], '_links' => ['next' => $base.$path.'?pagination.token=next%2Bpart']];
        }, ['offset' => false, 'cursor' => 'pagination.token']);

        self::assertTrue($scope['complete']);
        self::assertSame(['a', 'b'], array_column($scope['items'], 'id'));
    }

    /**
     * A cursor URL on another origin is rejected before a second request.
     *
     * @throws \PHPUnit\Framework\ExpectationFailedException If the result differs from the expected value.
     * @throws \BR\IonosCloud\Collector\InventoryError If inventory retrieval fails.
     * @throws \RuntimeException If the fixture is invalid.
     */
    public function testForeignCursorIsNeverRequested(): void
    {
        $calls = 0;
        $scope = InventoryFixture::CollectScope(static function () use (&$calls): array {
            ++$calls;
            return ['items' => [['id' => 'a']], '_links' => ['next' => 'https://example.net/items?pagination.token=x']];
        }, ['offset' => false, 'cursor' => 'pagination.token']);

        self::assertSame('invalid_cursor_origin', $scope['status']);
        self::assertSame(1, $calls);
    }

    /**
     * Child scopes inherit incomplete coverage from the parent collection.
     *
     * @throws \BR\IonosCloud\Collector\InventoryError If inventory retrieval fails.
     * @throws \PHPUnit\Framework\ExpectationFailedException If the result differs from the expected value.
     * @throws \RuntimeException If the fixture is invalid.
     */
    public function testInaccessibleParentLeavesChildScopeIncomplete(): void
    {
        $inventory = new Inventory(static fn ($base, $path) => match ($path) {
            '/dc' => ['items' => [['id' => 'customer/a']], 'totalCount' => 1],
            '/dc/customer%2Fa/vms' => throw new InventoryError('forbidden', 403),
            default => self::fail("Unexpected path: $path"),
        });
        $report = $inventory->Collect(self::NESTED_PLAN);

        self::assertFalse($report['complete']);
        self::assertSame('parent_incomplete', $report['scopes'][2]['status']);
    }

    /**
     * A complete empty parent collection has no children to request.
     *
     * @throws \BR\IonosCloud\Collector\InventoryError If inventory retrieval fails.
     * @throws \PHPUnit\Framework\ExpectationFailedException If the result differs from the expected value.
     * @throws \RuntimeException If the fixture is invalid.
     */
    public function testEmptyParentsRequireNoChildRequests(): void
    {
        $inventory = new Inventory(static function ($base, $path): array {
            self::assertSame('/dc', $path);
            return ['items' => []];
        });
        $report = $inventory->Collect(self::NESTED_PLAN);

        self::assertTrue($report['complete']);
        self::assertSame('no_parents', $report['scopes'][2]['status']);
    }

    /**
     * A missing resource plan cannot produce a complete report.
     *
     * @throws \BR\IonosCloud\Collector\InventoryError If inventory retrieval fails.
     * @throws \RuntimeException If the fixture is invalid.
     */
    public function testEmptyPlanIsRejected(): void
    {
        $inventory = new Inventory(static fn () => self::fail('Unexpected fixture request.'));
        $this->expectException(InventoryError::class);
        $this->expectExceptionMessageMatches('/^empty_resource_plan$/D');
        $inventory->Collect([]);
    }

    /** @return iterable<string,array{list<array{id:string}>,bool}> Reference lists and expected completeness. */
    public static function EmbeddedReferences(): iterable
    {
        yield 'matching resource IDs' => [[['id' => 'lb']], true];
        yield 'missing resource ID' => [[], false];
    }

    /**
     * Unpaged load balancers can be corroborated by the parent datacenter.
     *
     * @param array<array-key,mixed> $aReferences
     * @throws \PHPUnit\Framework\ExpectationFailedException If the result differs from the expected value.
     * @throws \BR\IonosCloud\Collector\InventoryError If inventory retrieval fails.
     * @throws \RuntimeException If the fixture is invalid.
     */
    #[DataProvider('embeddedReferences')]
    public function testEmbeddedReferencesVerifyUnpagedList(array $aReferences, bool $bComplete): void
    {
        $scope = InventoryFixture::CollectScope(
            static fn ($base, $path) => $path === '/items'
            ? ['items' => [['id' => 'lb']]]
            : ['entities' => ['networkloadbalancers' => ['items' => $aReferences]]],
            ['offset' => true, 'verifyEmbedded' => 'networkloadbalancers']
        );

        self::assertSame($bComplete, $scope['complete']);
    }
}
