<?php

/**
 * Group verified IONOS S3 listings by their reported owners.
 *
 * @copyright   Copyright (C) 2026 Björn Rudner
 * @license     https://www.gnu.org/licenses/gpl-3.0.en.html
 */

declare(strict_types=1);

namespace BR\IonosCloud\Collector;

require_once __DIR__.'/S3BucketReader.php';

/**
 * Prepare independent, complete bucket inventories for the configured S3 profiles.
 *
 * Responsibilities:
 * - Keep credentials out of snapshots, source names and diagnostics.
 * - Compare overlapping successful lists before treating an owner as fully observed.
 *
 * Notes:
 * - Only the API identifies the owner. Rotating a key does not change the source identity.
 *
 * @since 0.3.0
 */
final class S3BucketInventory
{
    /**
     * Collect each profile and return one verified listing per owner, including authoritative empty lists.
     *
     * @param mixed $Profiles Base XML array of owner types and S3 access/secret key pairs.
     * @param int $iTimeout IONOS request timeout in seconds.
     * @param callable(string):void $reportError Report a failed profile while continuing independent owners.
     * @param callable|null $read Optional reader for synthetic acceptance observations.
     * @return array<string,array{
     *     owner_type:string,
     *     owner_identifier:string,
     *     buckets:list<array{name:string,region:?string}>
     * }>
     *     Snapshots keyed by a filesystem-safe identifier derived from the owner.
     */
    public static function Observe(
        #[\SensitiveParameter] mixed $Profiles,
        int $iTimeout,
        callable $reportError,
        ?callable $read = null,
    ): array {
        if ($Profiles === null || $Profiles === '' || $Profiles === []) {
            return [];
        }
        if (!is_array($Profiles) || !array_is_list($Profiles)) {
            $reportError('Expected an array of credential entries in ionos_s3_credentials.');
            return [];
        }

        $read ??= S3BucketReader::Read(...);
        $owners = $conflicts = [];
        foreach ($Profiles as $index => $profile) {
            $type = $profile['owner_type'] ?? null;
            $access = $profile['access_key'] ?? null;
            $secret = $profile['secret_key'] ?? null;
            if (
                !in_array($type, ['contract', 'user'], true) || !is_string($access) || trim($access) === ''
                || !is_string($secret) || trim($secret) === ''
            ) {
                $reportError('Incomplete IONOS S3 credential entry '.($index + 1).'.');
                continue;
            }

            try {
                $listing = $read($type, $access, $secret, $iTimeout);
            } catch (InventoryError $error) {
                $reportError('Incomplete IONOS S3 '.$type.' listing for entry '.($index + 1).': '.$error->sReason.'.');
                continue;
            } catch (\Throwable) {
                $reportError('Failed to read IONOS S3 credential entry '.($index + 1).'.');
                continue;
            }
            $owner = $listing['owner_id'];
            $key = self::OwnerKey($type, $owner);
            if (isset($conflicts[$key])) {
                continue;
            }
            $buckets = array_column($listing['buckets'], null, 'name');
            ksort($buckets, SORT_STRING);
            if (isset($owners[$key])) {
                $previous = array_column($owners[$key]['buckets'], null, 'name');
                if (array_keys($previous) !== array_keys($buckets)) {
                    $conflicts[$key] = true;
                } else {
                    foreach ($buckets as $name => &$bucket) {
                        $known = $previous[$name]['region'];
                        if ($known !== null && $bucket['region'] !== null && $known !== $bucket['region']) {
                            $conflicts[$key] = true;
                            break;
                        }
                        $bucket['region'] ??= $known;
                    }
                    unset($bucket);
                }
                if (isset($conflicts[$key])) {
                    unset($owners[$key]);
                    $reportError(
                        'Conflicting IONOS S3 bucket lists for the same '.$type.' owner; preserving its records.'
                    );
                    continue;
                }
            }
            $owners[$key] = ['owner_type' => $type, 'owner_identifier' => $owner, 'buckets' => array_values($buckets)];
        }
        return $owners;
    }

    /**
     * Derive a stable native source qualifier and safe CSV directory name from the reported owner.
     *
     * @param string $sType Verified ownership model.
     * @param string $sOwner Authoritative owner identifier from ListBuckets.
     * @return string Owner type and a case-sensitive digest independent of credentials and region.
     */
    public static function OwnerKey(string $sType, string $sOwner): string
    {
        return $sType.'-'.hash('sha256', $sOwner);
    }
}
