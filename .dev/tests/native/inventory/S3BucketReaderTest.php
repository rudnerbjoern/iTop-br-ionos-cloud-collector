<?php

/**
 * Verify S3 bucket ownership, list coverage and optional placement using synthetic XML.
 *
 * @copyright   Copyright (C) 2026 Björn Rudner
 * @license     https://www.gnu.org/licenses/gpl-3.0.en.html
 */

declare(strict_types=1);

namespace BR\IonosCloud\Collector\Tests\Unit\Inventory;

use BR\IonosCloud\Collector\InventoryError;
use BR\IonosCloud\Collector\S3BucketReader;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__.'/../../../../collectors/src/S3BucketReader.php';

/**
 * Verify S3 bucket ownership, list coverage and optional placement using synthetic XML.
 *
 * @since 0.3.0
 */
final class S3BucketReaderTest extends TestCase
{
    private static function Listing(string $sOwner, string $sItems, string $sExtra = ''): string
    {
        return '<ListAllMyBucketsResult xmlns="http://s3.amazonaws.com/doc/2006-03-01/">'
            ."<Owner><ID>$sOwner</ID></Owner><Buckets>$sItems</Buckets>$sExtra</ListAllMyBucketsResult>";
    }

    /**
     * @throws \BR\IonosCloud\Collector\InventoryError If inventory retrieval fails.
     * @throws \PHPUnit\Framework\ExpectationFailedException If the result differs from the expected value.
     * @throws \JsonException If JSON processing fails.
     * @throws \RuntimeException If the fixture is invalid.
     */
    public function testListedBucketsRemainVisibleWhenTheirLocationCannotBeRead(): void
    {
        $endpoint = 'https://s3.eu-central-3.ionoscloud.com';
        $list = self::Listing('10000000', '<Bucket><Name>archive-example</Name></Bucket>'
            .'<Bucket><Name>media-example</Name></Bucket>'
            .'<Bucket><Name>placed-example</Name><BucketRegion>eu-central-3</BucketRegion></Bucket>');
        $requests = [];
        $get = static function (string $url) use ($endpoint, $list, &$requests): string {
            $requests[] = $url;
            return match ($url) {
                "$endpoint/" => $list,
                "$endpoint/archive-example?location=" => '<LocationConstraint>eu-central-4</LocationConstraint>',
                "$endpoint/media-example?location=" => throw new InventoryError('s3_http_error_403', 403),
                default => self::fail('Unexpected fixture request.'),
            };
        };
        $actual = S3BucketReader::Read('contract', 'fixture', 'fixture', get: $get);
        self::assertSame(['owner_id' => '10000000', 'buckets' => [
            ['name' => 'archive-example', 'region' => 'eu-central-4'],
            ['name' => 'media-example', 'region' => null],
            ['name' => 'placed-example', 'region' => 'eu-central-3'],
        ]], $actual);
        self::assertSame(
            ["$endpoint/", "$endpoint/archive-example?location=", "$endpoint/media-example?location="],
            $requests
        );
    }

    /**
     * @throws \BR\IonosCloud\Collector\InventoryError If inventory retrieval fails.
     * @throws \PHPUnit\Framework\ExpectationFailedException If the result differs from the expected value.
     * @throws \JsonException If JSON processing fails.
     * @throws \RuntimeException If the fixture is invalid.
     */
    public function testWrongRegionRetriesLocationWithNewSigningRegionWithoutRepeatingTheList(): void
    {
        $requests = [];
        $get = static function (string $url, string $region) use (&$requests): string {
            $requests[] = [$url, $region];
            return match ($url) {
                'https://s3.eu-central-3.ionoscloud.com/' => self::Listing(
                    '10000000',
                    '<Bucket><Name>us-example</Name></Bucket>'
                ),
                'https://s3.eu-central-3.ionoscloud.com/us-example?location=' => throw new InventoryError(
                    's3_http_error_404',
                    404
                ),
                'https://s3.eu-central-4.ionoscloud.com/us-example?location=' => throw new InventoryError(
                    's3_http_error_301',
                    301
                ),
                'https://s3.us-central-1.ionoscloud.com/us-example?location=' =>
                    '<LocationConstraint>us-central-1</LocationConstraint>',
                default => self::fail('Unexpected fixture request.'),
            };
        };
        $actual = S3BucketReader::Read('contract', 'fixture', 'fixture', get: $get);
        self::assertSame([['name' => 'us-example', 'region' => 'us-central-1']], $actual['buckets']);
        self::assertSame(['eu-central-3', 'eu-central-3', 'eu-central-4', 'us-central-1'], array_column($requests, 1));
    }

    /**
     * @throws \BR\IonosCloud\Collector\InventoryError If inventory retrieval fails.
     * @throws \PHPUnit\Framework\ExpectationFailedException If the result differs from the expected value.
     * @throws \JsonException If JSON processing fails.
     * @throws \RuntimeException If the fixture is invalid.
     */
    public function testOwnerIdentityRemainsAvailableOnAnEmptyUserList(): void
    {
        $get = static function (string $url): string {
            self::assertSame('https://s3.eu-central-2.ionoscloud.com/', $url);
            return self::Listing('example-owner', '');
        };
        self::assertSame(
            ['owner_id' => 'example-owner', 'buckets' => []],
            S3BucketReader::Read('user', 'fixture', 'fixture', get: $get)
        );
    }

    /**
     * @return array<array-key,mixed>
     */
    public static function IncompleteLists(): array
    {
        return [
            'missing buckets container' => [
                '<ListAllMyBucketsResult><Owner><ID>1234</ID></Owner></ListAllMyBucketsResult>'
            ],
            'missing owner' => [self::Listing('', '')],
            'missing bucket name' => [self::Listing('1234', '<Bucket/>')],
            'unexpected bucket member' => [self::Listing('1234', '<Other/>')],
            'truncated list' => [self::Listing('1234', '', '<IsTruncated>true</IsTruncated>')],
            'unknown continuation' => [self::Listing('1234', '', '<ContinuationToken>example</ContinuationToken>')],
            'invalid response' => ['<ListAllMyBucketsResult>'],
            'error response' => ['<Error><Code>AccessDenied</Code></Error>'],
        ];
    }

    /**
     * @throws \BR\IonosCloud\Collector\InventoryError If inventory retrieval fails.
     * @throws \JsonException If JSON processing fails.
     * @throws \RuntimeException If the fixture is invalid.
     */
    #[DataProvider('incompleteLists')]
    public function testAnUnconfirmedListCannotBeUsedAsAnEmptyInventory(string $sBody): void
    {
        $this->expectException(InventoryError::class);
        S3BucketReader::Read('contract', 'fixture', 'fixture', get: static fn (): string => $sBody);
    }
}
