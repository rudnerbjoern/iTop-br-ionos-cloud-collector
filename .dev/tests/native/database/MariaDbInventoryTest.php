<?php

/**
 * Verify regional MariaDB cluster discovery and mapping using synthetic API pages.
 *
 * @copyright   Copyright (C) 2026 Björn Rudner
 * @license     https://www.gnu.org/licenses/gpl-3.0.en.html
 */

declare(strict_types=1);

namespace BR\IonosCloud\Collector\Tests\Unit\Database;

use BR\IonosCloud\Collector\Inventory;
use BR\IonosCloud\Collector\InventoryError;
use BR\IonosCloud\Collector\MariaDbInventory;
use BR\IonosCloud\Collector\Run;
use PHPUnit\Framework\TestCase;

require_once __DIR__.'/../../../../collectors/src/Run.php';

/**
 * Read synthetic API pages through the production inventory projection and scope mapper.
 *
 * @since 0.3.0
 */
final class MariaDbInventoryTest extends TestCase
{
    private const ID = '484c6aca-2892-4c3b-8eb4-a81be254fc38';
    private const OTHER = 'a15d11b5-efe4-457b-87a2-2fd8a41c1930';
    private const DC = '6100c54e-75e7-4558-a47d-8d28f05a1df6';
    private const FRA = 'https://mariadb.de-fra.ionos.com';
    private const TXL = 'https://mariadb.de-txl.ionos.com';

    /**
     * Build the version-specific properties and deliberately include fields excluded from inventory.
     *
     * @return array<string,mixed>
     */
    private static function Cluster(int $iVersion, string $sId, string $sName): array
    {
        $network = ['datacenterId' => self::DC, 'lanId' => '7'];
        $properties = $iVersion === 2
            ? ['name' => $sName, 'version' => '11.4', 'instances' => ['count' => 3],
                'connection' => $network + ['primaryInstanceAddress' => '2001:db8::7/64']]
            : ['displayName' => $sName, 'mariadbVersion' => '10.6', 'instances' => 3,
                'connections' => [$network + ['cidr' => '192.0.2.7/24']]];
        $properties['backup'] = ['location' => 'eu-central-2', 'retentionDays' => 30];
        $properties['credentials'] = ['password' => 'never-export-this'];
        return ['id' => $sId, 'properties' => $properties];
    }

    /**
     * Return a projected real-format scope as obtained through Inventory::collect().
     *
     * @param array<array-key,mixed> $aItems
     * @return array<array-key,mixed>
     * @throws \BR\IonosCloud\Collector\InventoryError If inventory retrieval fails.
     * @throws \RuntimeException If the fixture is invalid.
     */
    private static function Scope(int $iVersion, string $sBase, array $aItems): array
    {
        $product = $iVersion === 2 ? 'dbaas/mariadb' : 'mariadb-v1';
        $sBase .= $iVersion === 2 ? '/v2' : '';
        $page = $iVersion === 2 ? ['offset' => 0, 'limit' => 100, '_links' => []] : ['total' => count($aItems)];
        $reader = new Inventory(static fn () => ['items' => $aItems] + $page);
        return $reader->Collect(
            [$product => ['bases' => [$sBase], 'resources' => ['/clusters' => ['offset' => true]]]]
        )['scopes'][0];
    }

    /**
     * Collect diagnostics as well as output for a mixture of regional scopes.
     *
     * @param array<array-key,mixed> $aErrors
     * @param array<array-key,mixed> $aScopes
     * @param array<array-key,mixed> $aWarnings
     * @param list<array<mixed>>|null $lans
     * @return array<array-key,mixed>
     * @throws \RuntimeException If the fixture is invalid.
     */
    private static function Services(
        array $aScopes,
        array &$aErrors,
        ?array $lans = null,
        array &$aWarnings = []
    ): array {
        return MariaDbInventory::Snapshot(
            ['scopes' => $aScopes],
            static function (string $message) use (&$aErrors): void {
                $aErrors[] = $message;
            },
            static function (string $warning) use (&$aWarnings): void {
                $aWarnings[] = $warning;
            },
            $lans
        );
    }

    /**
     * The normal sync plan selects only cluster lists and only when a MariaDB source runs.
     *
     * @throws \BR\IonosCloud\Collector\InventoryError If inventory retrieval fails.
     * @throws \JsonException If JSON processing fails.
     * @throws \PHPUnit\Framework\Exception If a test assertion cannot be evaluated.
     * @throws \RuntimeException If the fixture is invalid.
     */
    public function testEnabledSelection(): void
    {
        $products = Run::SelectedProducts(['ionos_products' => 'compute,mariadb-v1,dbaas/mariadb,dbaas/psql']);
        self::assertSame(['compute'], array_keys(Run::SyncProducts($products, false)));
        $selected = Run::SyncProducts($products, false, bIncludeMariaDb: true);
        self::assertArrayNotHasKey('dbaas/psql', $selected);
        foreach (array_keys(MariaDbInventory::PRODUCTS) as $product) {
            self::assertSame(['/clusters'], array_keys($selected[$product]['resources']));
        }
    }

    /**
     * Same-region UUIDs reconcile across generations and the newer representation owns mutable properties.
     *
     * @throws \JsonException If JSON processing fails.
     * @throws \PHPUnit\Framework\Exception If a test assertion cannot be evaluated.
     * @throws \BR\IonosCloud\Collector\InventoryError If inventory retrieval fails.
     * @throws \RuntimeException If the fixture is invalid.
     */
    public function testBothGenerationsAndSameNameClusters(): void
    {
        $v1 = self::Scope(1, self::FRA, [self::Cluster(1, self::ID, 'Former billing')]);
        $v2 = self::Scope(2, self::FRA, [self::Cluster(2, self::ID, 'Billing')]);
        $berlin = self::Scope(1, self::TXL, [self::Cluster(1, self::OTHER, 'Billing')]);
        self::assertStringNotContainsString('never-export-this', json_encode([$v1, $v2], JSON_THROW_ON_ERROR));
        self::assertSame(3, $v2['items'][0]['attributes']['instances']['count']);
        foreach ([[$v1, $v2, $berlin], [$berlin, $v2, $v1]] as $scopes) {
            $errors = [];
            $byId = array_column(self::Services($scopes, $errors), null, 'provider_resource_id');
            self::assertSame([], $errors);
            self::assertCount(2, $byId);
            self::assertSame(
                ['provider_resource_id' => self::ID, 'name' => 'Billing', 'engine' => 'MariaDB',
                    'location' => 'de/fra',
                    'version' => '11.4',
                    'instances' => 3,
                    'dns_name' => null,
                    'databases' => [],
                    'connection' => ['cloud_id' => self::DC, 'lan_id' => '7', 'address' => '2001:db8::7'],
                    'backup_location' => 'eu-central-2', 'backup_retention_days' => 30, 'snapshot_hours_utc' => null],
                $byId[self::ID]
            );
            self::assertNull($byId[self::OTHER]['backup_retention_days']);
            self::assertNull($byId[self::OTHER]['backup_location']);
            self::assertSame('de/txl', $byId[self::OTHER]['location']);
            self::assertSame(3, $byId[self::OTHER]['instances']);
            self::assertSame('10.6', $byId[self::OTHER]['version']);
            self::assertSame('192.0.2.7', $byId[self::OTHER]['connection']['address']);
        }
    }

    /**
     * Prefer the reported v2 endpoint and admit only the initial database name from credentials.
     *
     * @throws \JsonException If JSON processing fails.
     * @throws \PHPUnit\Framework\ExpectationFailedException If the result differs from the expected value.
     * @throws \BR\IonosCloud\Collector\InventoryError If inventory retrieval fails.
     * @throws \RuntimeException If the fixture is invalid.
     */
    public function testDnsAndInitialDatabaseAcrossGenerations(): void
    {
        $legacy = self::Cluster(1, self::ID, 'Billing');
        $legacy['properties']['dnsName'] = 'legacy.db.example.org';
        $legacy['properties']['credentials']['database'] = 'Legacy_Unverified';
        $current = self::Cluster(2, self::ID, 'Billing');
        $current['metadata']['dnsName'] = 'billing.db.example.org';
        $current['properties']['credentials'] += ['database' => 'Billing_Ledger', 'username' => 'exclude-user'];
        $v1 = self::Scope(1, self::FRA, [$legacy]);
        $v2 = self::Scope(2, self::FRA, [$current]);
        $json = json_encode([$v1, $v2], JSON_THROW_ON_ERROR);
        foreach (
            [
            'credentials',
            'username',
            'password',
            'exclude-user',
            'never-export-this',
            'Legacy_Unverified'
            ] as $private
        ) {
            self::assertStringNotContainsString($private, $json);
        }
        $errors = [];
        $legacyRow = self::Services([$v1], $errors)[0];
        self::assertSame('legacy.db.example.org', $legacyRow['dns_name']);
        self::assertSame([], $legacyRow['databases']);
        $currentRow = self::Services([$v2, $v1], $errors)[0];
        self::assertSame('billing.db.example.org', $currentRow['dns_name']);
        self::assertSame([['id' => 'Billing_Ledger', 'name' => 'Billing_Ledger']], $currentRow['databases']);
        self::assertSame([], $errors);
    }

    /**
     * Absent or malformed optional values cannot produce a schema or erase a known endpoint.
     *
     * @throws \JsonException If JSON processing fails.
     * @throws \PHPUnit\Framework\Exception If a test assertion cannot be evaluated.
     * @throws \BR\IonosCloud\Collector\InventoryError If inventory retrieval fails.
     * @throws \RuntimeException If the fixture is invalid.
     */
    public function testMissingOrInvalidDnsAndInitialDatabase(): void
    {
        foreach (
            [
            [null, null],
            ['', ''],
            ['invalid endpoint', ['password' => 'exclude-secret']]
            ] as [$dns, $database]
        ) {
            $cluster = self::Cluster(2, self::ID, 'Billing');
            $cluster['metadata']['dnsName'] = $dns;
            $cluster['properties']['credentials']['database'] = $database;
            $scope = self::Scope(2, self::FRA, [$cluster]);
            self::assertStringNotContainsString('exclude-secret', json_encode($scope, JSON_THROW_ON_ERROR));
            $errors = [];
            $row = self::Services([$scope], $errors)[0];
            self::assertNull($row['dns_name']);
            self::assertSame([], $row['databases']);
            self::assertCount($dns === 'invalid endpoint' ? 1 : 0, $errors);
        }
    }

    /**
     * Missing and malformed measurements never acquire a guessed deployment size or version.
     *
     * @throws \PHPUnit\Framework\Exception If a test assertion cannot be evaluated.
     * @throws \BR\IonosCloud\Collector\InventoryError If inventory retrieval fails.
     * @throws \RuntimeException If the fixture is invalid.
     */
    public function testUnknownAndInvalidServiceMeasurements(): void
    {
        foreach ([1, 2] as $generation) {
            $cluster = self::Cluster($generation, self::ID, 'ERP');
            $version = $generation === 2 ? 'version' : 'mariadbVersion';
            unset($cluster['properties'][$version], $cluster['properties']['instances']);
            foreach ([null, false, '3', 0] as $value) {
                if ($value !== null) {
                    $cluster['properties'][$version] = '<NULL>';
                    $cluster['properties']['instances'] = $generation === 2 ? ['count' => $value] : $value;
                }
                $errors = [];
                $rows = self::Services([self::Scope($generation, self::FRA, [$cluster])], $errors);
                self::assertCount(1, $rows);
                self::assertNull($rows[0]['instances']);
                self::assertNull($rows[0]['version']);
                self::assertCount($value === null ? 0 : 2, $errors);
            }
        }
    }

    /**
     * One conflicting UUID cannot hide an unrelated observation in a complete collection.
     *
     * @throws \PHPUnit\Framework\Exception If a test assertion cannot be evaluated.
     * @throws \BR\IonosCloud\Collector\InventoryError If inventory retrieval fails.
     * @throws \RuntimeException If the fixture is invalid.
     */
    public function testConflictingOriginsAndRepeatedIds(): void
    {
        $fra = self::Scope(2, self::FRA, [self::Cluster(2, self::ID, 'Billing'), self::Cluster(2, self::OTHER, 'ERP')]);
        foreach (
            [self::Scope(1, self::TXL, [self::Cluster(1, self::ID, 'Billing')]),
            self::Scope(2, self::FRA, [self::Cluster(2, self::ID, 'Repeated')])] as $conflict
        ) {
            $errors = [];
            $rows = self::Services([$fra, $conflict], $errors);
            self::assertSame([self::OTHER], array_column($rows, 'provider_resource_id'));
            self::assertCount(1, $errors);
        }
    }

    /**
     * Distinguish VDC-local LAN numbers and retain only unambiguous endpoints.
     *
     * @throws \PHPUnit\Framework\Exception If a test assertion cannot be evaluated.
     * @throws \BR\IonosCloud\Collector\InventoryError If inventory retrieval fails.
     * @throws \RuntimeException If the fixture is invalid.
     */
    public function testOneConnectionPerService(): void
    {
        $network = ['datacenterId' => self::DC, 'lanId' => '7'];
        $first = $network + ['cidr' => '192.0.2.7/24'];
        $otherCloud = ['datacenterId' => self::OTHER, 'lanId' => '7', 'cidr' => '198.51.100.7/24'];
        $known = [
            ['cloud_id' => self::DC, 'provider_resource_id' => '7'],
            ['cloud_id' => self::OTHER, 'provider_resource_id' => '7']
        ];
        foreach (
            [
            'no connection' => [[], null, false],
            'one VDC-scoped LAN' => [
                [$otherCloud],
                ['cloud_id' => self::OTHER, 'lan_id' => '7', 'address' => '198.51.100.7'],
                false
            ],
            'unobserved LAN' => [[['datacenterId' => self::DC, 'lanId' => '8', 'cidr' => '192.0.2.7/24']],
                ['cloud_id' => self::DC, 'lan_id' => null, 'address' => '192.0.2.7'], true],
            'missing address' => [[$network], ['cloud_id' => self::DC, 'lan_id' => '7', 'address' => null], false],
            'invalid address' => [
                [$network + ['cidr' => 'unusable']],
                ['cloud_id' => self::DC, 'lan_id' => '7', 'address' => null],
                true
            ],
            'conflicting addresses' => [
                [$first, $network + ['cidr' => '192.0.2.99']],
                ['cloud_id' => self::DC, 'lan_id' => '7', 'address' => null],
                true
            ],
            'same number in distinct VDCs' => [[$first, $otherCloud], null, true],
            ] as $case => [$entries, $expected, $hasError]
        ) {
            $cluster = self::Cluster(1, self::ID, 'ERP');
            $cluster['properties']['connections'] = $entries;
            $errors = [];
            $out = self::Services([self::Scope(1, self::FRA, [$cluster])], $errors, $known);
            self::assertCount(1, $out, $case);
            self::assertSame($expected, $out[0]['connection'], $case);
            self::assertSame($hasError, $errors !== [], $case);
        }
    }

    /**
     * A failed page must stop collection before the native service source can run.
     *
     * @throws \BR\IonosCloud\Collector\InventoryError If inventory retrieval fails.
     * @throws \PHPUnit\Framework\ExpectationFailedException If the result differs from the expected value.
     * @throws \RuntimeException If the fixture is invalid.
     */
    public function testIncompletePageNeverContributesRows(): void
    {
        $plan = ['dbaas/mariadb' => ['bases' => [self::FRA.'/v2'], 'resources' => ['/clusters' => ['offset' => true]]]];
        $reader = new Inventory(static function ($base, $path, $query): array {
            if ($query['offset'] === 0) {
                return [
                    'items' => [self::Cluster(2, self::ID, 'Partial')],
                    '_links' => ['next' => '?offset=1&limit=1']
                ];
            }
            throw new InventoryError('http_error', 403);
        }, 1);
        $partial = $reader->Collect($plan)['scopes'][0];
        self::assertFalse($partial['complete']);
        $errors = [];
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('HTTP 403');
        self::Services([$partial, self::Scope(1, self::FRA, [self::Cluster(1, self::OTHER, 'Usable')])], $errors);
    }

    /**
     * Only an unavailable first v1 page with matching regional v2 coverage is a warning.
     *
     * @throws \PHPUnit\Framework\Exception If a test assertion cannot be evaluated.
     * @throws \BR\IonosCloud\Collector\InventoryError If inventory retrieval fails.
     * @throws \RuntimeException If the fixture is invalid.
     */
    public function testLegacyWarningRequiresMatchingCompleteRegion(): void
    {
        $v1 = self::Scope(1, self::FRA, []);
        $v2 = self::Scope(2, self::FRA, [self::Cluster(2, self::ID, 'Current')]);
        $berlin = self::Scope(2, self::TXL, []);
        foreach (
            [
            [404, 0, [$v2], true], [410, 0, [$v2], true],
            [404, 0, [$berlin], false], [404, 0, [], false],
            [404, 1, [$v2], false], [403, 0, [$v2], false], [503, 0, [$v2], false],
            ] as [$http, $pages, $current, $warn]
        ) {
            $failed = array_replace(
                $v1,
                ['complete' => false, 'http' => $http, 'pages' => $pages, 'status' => 'unavailable']
            );
            $errors = $warnings = [];
            try {
                $rows = self::Services([$failed, ...$current], $errors, null, $warnings);
                self::assertTrue($warn, 'An uncovered failed API list must abort collection.');
            } catch (\RuntimeException $error) {
                self::assertFalse($warn);
                self::assertStringContainsString("HTTP $http", $error->getMessage());
            }
            self::assertCount($warn ? 1 : 0, $warnings);
            if ($warn) {
                self::assertSame([self::ID], array_column($rows, 'provider_resource_id'));
                self::assertStringContainsString("HTTP $http", $warnings[0]);
            }
        }
    }

    /**
     * Read successive v2 pages to their terminal link envelope and support a documented empty collection.
     *
     * @throws \BR\IonosCloud\Collector\InventoryError If inventory retrieval fails.
     * @throws \PHPUnit\Framework\ExpectationFailedException If the result differs from the expected value.
     * @throws \RuntimeException If the fixture is invalid.
     */
    public function testRegionalPagination(): void
    {
        $plan = ['dbaas/mariadb' => ['bases' => [self::FRA.'/v2'], 'resources' => ['/clusters' => ['offset' => true]]]];
        $reader = new Inventory(static fn ($base, $path, $query) => match ($query['offset']) {
            0 => ['items' => [self::Cluster(2, self::ID, 'First')], '_links' => ['next' => '?offset=1&limit=1']],
            1 => ['items' => [self::Cluster(2, self::OTHER, 'Last')], '_links' => []],
            default => self::fail('Unexpected page offset.'),
        }, 1);
        $scope = $reader->Collect($plan)['scopes'][0];
        self::assertTrue($scope['complete']);
        self::assertSame(2, $scope['pages']);
        $empty = new Inventory(static fn () => ['id' => 'clusters', 'offset' => 0, 'limit' => 1, '_links' => []], 1);
        self::assertSame('empty', $empty->Collect($plan)['scopes'][0]['status']);
        $missing = new Inventory(static fn () => ['offset' => 0, 'limit' => 1], 1);
        self::assertFalse($missing->Collect($plan)['complete']);
    }
}
