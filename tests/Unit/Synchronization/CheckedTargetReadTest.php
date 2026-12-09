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

require_once __DIR__ . '/../../../collectors/src/CheckedTargetRead.php';
require_once __DIR__ . '/../../Support/RestResponse.php';

final class CheckedTargetReadTest extends TestCase
{
    public function testDistinguishConfirmedEmptyAndMultipleCandidates(): void
    {
        $empty = new CheckedTargetRead(static fn () => ['code' => 0, 'message' => 'Found: 0', 'objects' => null]);
        self::assertSame([], $empty->objects('Cloud', 'SELECT Cloud'));
        $objects = RestResponse::one('Cloud', 15)['objects'] + RestResponse::one('Cloud', 16)['objects'];
        $reader = new CheckedTargetRead(static function ($class, $query, $fields, $limit) use ($objects): array {
            self::assertSame(['Cloud', 'SELECT Cloud', 'id', 0], [$class, $query, $fields, $limit]);
            return ['code' => 0, 'message' => 'Found: 2', 'objects' => $objects];
        });
        self::assertSame([15, 16], array_keys($reader->objects('Cloud', 'SELECT Cloud')));
        $this->expectExceptionMessage('2 candidates');
        $reader->uniqueId('Cloud', 'SELECT Cloud', 'test Cloud');
    }

    /** Incomplete or ambiguous target responses cannot establish an absent reference. */
    public static function invalidReplies(): iterable
    {
        $good = RestResponse::one('Cloud', 15, ['provider_id' => '17']) + ['message' => 'Found: 1'];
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

    #[DataProvider('invalidReplies')]
    public function testIncompleteRepliesCannotAuthorizeAbsence(array $reply): void
    {
        $reader = new CheckedTargetRead(static fn () => $reply);
        $this->expectException(RuntimeException::class);
        $reader->objects('Cloud', 'SELECT Cloud', ['provider_id']);
    }

    public function testVerifiedTargetIdAndFields(): void
    {
        $reply = RestResponse::one('Cloud', 15, ['provider_id' => '17']) + ['message' => 'Found: 1'];
        $reader = new CheckedTargetRead(static fn () => $reply);
        self::assertSame([15 => ['provider_id' => '17']], $reader->objects('Cloud', 'SELECT Cloud', ['provider_id']));
        self::assertSame(15, $reader->uniqueId('Cloud', 'SELECT Cloud', 'Cloud fixture'));
    }
}
