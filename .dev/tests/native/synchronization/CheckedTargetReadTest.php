<?php

/**
 * Verify completeness checks for native iTop query results.
 *
 * @copyright   Copyright (C) 2026 Björn Rudner
 * @license     https://www.gnu.org/licenses/gpl-3.0.en.html
 */

declare(strict_types=1);

namespace BR\IonosCloud\Collector\Tests\Unit\Synchronization;

use BR\IonosCloud\Collector\CheckedTargetRead;
use BR\IonosCloud\Collector\Tests\Support\RestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

require_once __DIR__.'/../../../../collectors/src/CheckedTargetRead.php';
require_once __DIR__.'/../../support/RestResponse.php';

/**
 * Verify completeness checks for native iTop query results.
 *
 * @since 0.3.0
 */
final class CheckedTargetReadTest extends TestCase
{
    /**
     * @throws \PHPUnit\Framework\ExpectationFailedException If the result differs from the expected value.
     * @throws \RuntimeException If the fixture is invalid.
     */
    public function testDistinguishConfirmedEmptyAndMultipleCandidates(): void
    {
        $empty = new CheckedTargetRead(static fn () => ['code' => 0, 'message' => 'Found: 0', 'objects' => null]);
        self::assertSame([], $empty->Objects('Cloud', 'SELECT Cloud'));
        $objects = RestResponse::One('Cloud', 15)['objects'] + RestResponse::One('Cloud', 16)['objects'];
        $reader = new CheckedTargetRead(static function ($class, $query, $fields, $limit) use ($objects): array {
            self::assertSame(['Cloud', 'SELECT Cloud', 'id', 0], [$class, $query, $fields, $limit]);
            return ['code' => 0, 'message' => 'Found: 2', 'objects' => $objects];
        });
        self::assertSame([15, 16], array_keys($reader->Objects('Cloud', 'SELECT Cloud')));
        $this->expectExceptionMessage('2 candidates');
        $reader->UniqueId('Cloud', 'SELECT Cloud', 'test Cloud');
    }

    /**
     * Incomplete or ambiguous target responses cannot establish an absent reference.
     *
     * @return iterable<array<mixed>>
     */
    public static function InvalidReplies(): iterable
    {
        $good = RestResponse::One('Cloud', 15, ['provider_id' => '17']) + ['message' => 'Found: 1'];
        yield 'nonzero' => [array_replace($good, ['code' => 1])];
        yield 'no authority' => [array_replace($good, ['message' => ''])];
        yield 'truncated' => [array_replace($good, ['message' => 'Found: 2'])];
        yield 'missing collection' => [['code' => 0, 'message' => 'Found: 0']];
        yield 'missing row' => [array_replace($good, ['objects' => null])];
        $withoutKey = $good;
        unset($withoutKey['objects']['Cloud::15']['key']);
        yield 'missing native ID' => [$withoutKey];
        foreach (['code' => 4, 'class' => 'Organization', 'key' => '16', 'fields' => []] as $key => $value) {
            $changed = $good;
            $changed['objects']['Cloud::15'][$key] = $value;
            yield "invalid object $key" => [$changed];
        }
    }

    /**
     * @param array<string,mixed> $aReply
     * @throws \RuntimeException If the fixture is invalid.
     */
    #[DataProvider('invalidReplies')]
    public function testIncompleteRepliesCannotAuthorizeAbsence(array $aReply): void
    {
        $reader = new CheckedTargetRead(static fn () => $aReply);
        $this->expectException(RuntimeException::class);
        $reader->Objects('Cloud', 'SELECT Cloud', ['provider_id']);
    }

    /**
     * @throws \PHPUnit\Framework\ExpectationFailedException If the result differs from the expected value.
     * @throws \RuntimeException If the fixture is invalid.
     */
    public function testVerifiedTargetIdAndFields(): void
    {
        $reply = RestResponse::One('Cloud', 15, ['provider_id' => '17']) + ['message' => 'Found: 1'];
        $reader = new CheckedTargetRead(static fn () => $reply);
        self::assertSame([15 => ['provider_id' => '17']], $reader->Objects('Cloud', 'SELECT Cloud', ['provider_id']));
        self::assertSame(15, $reader->UniqueId('Cloud', 'SELECT Cloud', 'Cloud fixture'));
    }
}
