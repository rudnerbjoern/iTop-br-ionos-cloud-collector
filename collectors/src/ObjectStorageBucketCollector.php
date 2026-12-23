<?php

/**
 * Synchronize IONOS Object Storage buckets through owner-scoped native sources.
 *
 * @copyright   Copyright (C) 2026 Björn Rudner
 * @license     https://www.gnu.org/licenses/gpl-3.0.en.html
 */

declare(strict_types=1);

use BR\IonosCloud\Collector\ParentScopedCollector;
use BR\IonosCloud\Collector\S3BucketInventory;

require_once __DIR__.'/ParentScopedCollector.php';
require_once __DIR__.'/S3BucketInventory.php';

/**
 * Submit one full bucket snapshot for each fully observed user or contract.
 *
 * Responsibilities:
 * - Isolate source creation, native expiry and reactivation by owner.
 * - Reconcile the bucket name inside the provider organization and owner namespace.
 *
 * Notes:
 * - A missing owner snapshot never expires that owner's replicas.
 *
 * @since 0.3.0
 */
final class BRIonosObjectStorageBucketCollector extends ParentScopedCollector
{
    protected const SOURCE_LABEL = 'IONOS object storage buckets';
    protected const DATA_DIRECTORY = 'object-storage-buckets';
    protected const PARENT_PATTERN = '(?:contract|user)-[0-9a-f]{64}';

    /**
     * Project verified S3 observations into native rows and bind even complete empty owner snapshots.
     *
     * @param array<array-key, mixed> $aOwners Complete inventories returned by S3BucketInventory.
     * @param int $iOrg iTop organization owning the bucket CIs.
     * @param int $iProvider iTop organization representing IONOS.
     * @param string $sScope Organization and provider qualifier for native sources.
     * @return void
     */
    public static function SetOwners(array $aOwners, int $iOrg, int $iProvider, string $sScope): void
    {
        $groups = [];
        foreach ($aOwners as $key => $owner) {
            $groups[$key] = [];
            foreach ($owner['buckets'] as $bucket) {
                $groups[$key][] = [
                    'primary_key' => $bucket['name'], 'name' => $bucket['name'],
                    'org_id' => $iOrg, 'provider_id' => $iProvider, 'owner_type' => $owner['owner_type'],
                    'owner_identifier' => $owner['owner_identifier'],
                    'region' => $bucket['region'],
                    'status' => 'production',
                ];
            }
        }
        parent::BindParents($groups, $sScope);
    }

    /**
     * Keep each bucket in its own authoritative scope during native CSV validation.
     *
     * @param array<array-key, mixed> $aRow Native source row containing its ownership type, identifier and bucket name.
     * @return string|null Stable bucket name for the correct owner, or null for a mismatched scope.
     */
    protected function ReplicaKey(array $aRow): ?string
    {
        return S3BucketInventory::OwnerKey($aRow['owner_type'], $aRow['owner_identifier']) === $this->sParentId
            ? $aRow['name'] : null;
    }

    /**
     * Locate the packaged source used for both ownership models.
     *
     * @return string Absolute native JSON definition path.
     */
    public function GetSynchroDataSourceDefinitionFile(): string
    {
        return dirname(__DIR__).'/json/ObjectStorageBucketCollector.json';
    }
}
