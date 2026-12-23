<?php

/**
 * Verify bucket inventory ownership, source identity and withdrawal policies.
 *
 * @copyright   Copyright (C) 2026 Björn Rudner
 * @license     https://www.gnu.org/licenses/gpl-3.0.en.html
 */

declare(strict_types=1);

namespace BR\IonosCloud\Collector\Tests\Unit\Storage;

use BR\IonosCloud\Collector\InventoryError;
use BR\IonosCloud\Collector\S3BucketInventory;
use BR\IonosCloud\Collector\Tests\Support\CollectorFiles;
use PHPUnit\Framework\TestCase;

require_once __DIR__.'/../../support/CollectorFiles.php';
require_once __DIR__.'/../../../../collectors/src/S3BucketInventory.php';

/**
 * Complete empty observations affect exactly one owner; overlapping credentials share one identity.
 *
 * @since 0.3.0
 */
final class S3BucketInventoryTest extends TestCase
{
    /**
     * A removed credential, an unavailable owner and a complete empty owner have distinct results.
     *
     * @throws \PHPUnit\Framework\Exception If a test assertion cannot be evaluated.
     */
    public function testSeparatesOwnershipAndRetainsUnavailableScopes(): void
    {
        $errors = [];
        $report = static function (string $message) use (&$errors): void {
            $errors[] = $message;
        };
        $profiles = [
            self::Profile('contract', 'one'), self::Profile('contract', 'two'),
            self::Profile('user', 'empty'), self::Profile('user', 'denied'),
        ];
        $read = static fn ($type, $key) => match ($key) {
            'denied' => throw new InventoryError('forbidden', 403),
            'empty' => ['owner_id' => 'example-owner', 'buckets' => []],
            default => ['owner_id' => 'example-owner', 'buckets' => [
                ['name' => 'example-archive', 'region' => $key === 'two' ? 'eu-central-3' : null]]],
        };
        $owners = S3BucketInventory::Observe($profiles, 10, $report, $read);
        $contract = S3BucketInventory::OwnerKey('contract', 'example-owner');
        $user = S3BucketInventory::OwnerKey('user', 'example-owner');
        self::assertSame(['contract', 'user'], array_column($owners, 'owner_type'));
        self::assertSame([['name' => 'example-archive', 'region' => 'eu-central-3']], $owners[$contract]['buckets']);
        self::assertSame([], $owners[$user]['buckets']);
        self::assertCount(1, $errors);
        self::assertSame(
            [$contract => $owners[$contract]],
            S3BucketInventory::Observe([$profiles[1]], 10, $report, $read)
        );
        self::assertSame([], S3BucketInventory::Observe([], 10, $report, $read));
    }

    /**
     * Inconsistent complete responses withhold that owner, including a third otherwise matching response.
     *
     * @throws \PHPUnit\Framework\Exception If a test assertion cannot be evaluated.
     */
    public function testWithholdsConflictingObservations(): void
    {
        $errors = [];
        $profiles = [self::Profile('user', 'a'), self::Profile('user', 'b'), self::Profile('user', 'c')];
        $owners = S3BucketInventory::Observe($profiles, 5, static function ($error) use (&$errors) {
            $errors[] = $error;
        }, static fn ($type, $key) => ['owner_id' => 'user-a', 'buckets' => $key === 'b' ? [] : [
            ['name' => 'example-data', 'region' => null]]]);
        self::assertSame([], $owners);
        self::assertCount(1, $errors);
    }

    /**
     * Names reconcile within their customer, provider and authority, with native disappearance and reactivation.
     *
     * @throws \PHPUnit\Framework\ExpectationFailedException If the result differs from the expected value.
     * @throws \JsonException If JSON processing fails.
     * @throws \RuntimeException If the fixture is invalid.
     */
    public function testNativeSourceUsesScopedIdentityAndVmLifecycle(): void
    {
        $definition = CollectorFiles::Source('ObjectStorageBucketCollector');
        $managed = array_column($definition['attribute_list'], null, 'attcode');
        $keys = array_keys(array_filter($managed, static fn ($field) => $field['reconcile'] === '1'));
        self::assertEqualsCanonicalizing(['name', 'provider_id', 'org_id', 'owner_type', 'owner_identifier'], $keys);
        self::assertSame(['master_locked'], array_values(array_unique(array_column($managed, 'update_policy'))));
        self::assertSame('CloudObjectStorageBucket', $definition['scope_class']);
        self::assertSame('update', $definition['delete_policy']);
        self::assertSame('status:obsolete', $definition['delete_policy_update']);
        self::assertSame('$full_load_interval$', $definition['full_load_periodicity']);
    }

    /**
     * Build an inert test profile consumed only by the injected reader.
     *
     * @return array<string,mixed>
     */
    private static function Profile(string $sType, string $sKey): array
    {
        return ['owner_type' => $sType, 'access_key' => $sKey, 'secret_key' => 'unused'];
    }
}
