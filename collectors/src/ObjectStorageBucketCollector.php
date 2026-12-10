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

require_once __DIR__ . '/ParentScopedCollector.php';
require_once __DIR__ . '/S3BucketInventory.php';

/**
 * Submit one full bucket snapshot for each fully observed user or contract.
 *
 * Responsibilities:
 *  - Isolate source creation, native expiry and reactivation by owner.
 *  - Reconcile the bucket name inside the provider organization and owner namespace.
 *
 * Notes:
 *  - A missing owner snapshot never expires that owner's replicas.
 */
final class BRIonosObjectStorageBucketCollector extends ParentScopedCollector
{
    protected const SOURCE_LABEL = 'IONOS object storage buckets';
    protected const DATA_DIRECTORY = 'object-storage-buckets';
    protected const PARENT_PATTERN = '(?:contract|user)-[0-9a-f]{64}';

    /**
     * Project verified S3 observations into native rows and bind even complete empty owner snapshots.
     *
     * @param array $owners Complete inventories returned by S3BucketInventory.
     * @param int $org iTop organization owning the bucket CIs.
     * @param int $provider iTop organization representing IONOS.
     * @param string $scope Organization and provider qualifier for native sources.
     * @return void
     */
    public static function setOwners(array $owners, int $org, int $provider, string $scope): void
    {
        $groups = [];
        foreach ($owners as $key => $owner) {
            $groups[$key] = [];
            foreach ($owner['buckets'] as $bucket) {
                $groups[$key][] = [
                    'primary_key' => $bucket['name'], 'name' => $bucket['name'],
                    'org_id' => $org, 'provider_id' => $provider, 'owner_type' => $owner['owner_type'],
                    'owner_identifier' => $owner['owner_identifier'], 'region' => $bucket['region'], 'status' => 'production',
                ];
            }
        }
        parent::bindParents($groups, $scope);
    }

    /**
     * Keep each bucket in its own authoritative scope during native CSV validation.
     *
     * @param array $row Native source row containing its ownership type, identifier and bucket name.
     * @return string|null Stable bucket name for the correct owner, or null for a mismatched scope.
     */
    protected function replicaKey(array $row): ?string
    {
        return S3BucketInventory::ownerKey($row['owner_type'], $row['owner_identifier']) === $this->parentId
            ? $row['name'] : null;
    }

    /**
     * Locate the packaged source used for both ownership models.
     *
     * @return string Absolute native JSON definition path.
     */
    public function GetSynchroDataSourceDefinitionFile(): string
    {
        return dirname(__DIR__) . '/json/ObjectStorageBucketCollector.json';
    }
}
