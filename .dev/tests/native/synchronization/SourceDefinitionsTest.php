<?php

/**
 * Target metadata controls first use, including refresh after manual source deletion.
 *
 * @copyright   Copyright (C) 2026 Björn Rudner
 * @license     https://www.gnu.org/licenses/gpl-3.0.en.html
 */

declare(strict_types=1);

namespace BR\IonosCloud\Collector\Tests\Unit\Synchronization;

use BR\IonosCloud\Collector\CheckedTargetRead;
use BR\IonosCloud\Collector\SourceDefinitions;
use BR\IonosCloud\Collector\Tests\Support\RestResponse;
use PHPUnit\Framework\TestCase;

require_once __DIR__.'/../../../../collectors/src/SourceDefinitions.php';
require_once __DIR__.'/../../support/RestResponse.php';

/**
 * Target metadata controls first use, including refresh after manual source deletion.
 *
 * @since 0.3.0
 */
final class SourceDefinitionsTest extends TestCase
{
    /**
     * Scope and UUID must both match when discovering existing parent-specific sources.
     *
     * @throws \PHPUnit\Framework\ExpectationFailedException If the result differs from the expected value.
     * @throws \RuntimeException If the fixture is invalid.
     */
    public function testSourceNamesBelongToTheirExactParentAndScope(): void
    {
        $scope = 'org 2 - provider 8 - contract 23';
        $uuid = 'cab6f893-b835-4446-bc75-f1ea2f4669bb';
        $prefix = 'IONOS NFS shares - ';
        $suffix = ' - '.$scope;
        $allocationPrefix = 'IONOS VDC IPv6'.$suffix.' - VDC ';
        $ordinary = 'IONOS VMs'.$suffix;
        $names = [$ordinary, $prefix.$uuid.$suffix, $allocationPrefix.$uuid,
            $prefix.'invalid'.$suffix, $allocationPrefix.$uuid.'-other'];
        $rows = [];
        foreach ($names as $index => $name) {
            $rows[$index + 1] = ['name' => $name];
        }
        SourceDefinitions::Load(
            new CheckedTargetRead(static function ($class, $query, $fields, $limit) use ($rows, $scope): array {
                self::assertSame(['SynchroDataSource', 'name', 0], [$class, $fields, $limit]);
                self::assertStringContainsString("LIKE 'IONOS % - $scope'", $query);
                self::assertStringContainsString("LIKE 'IONOS % - $scope - VDC %'", $query);
                return RestResponse::Rows($class, $rows);
            }),
            $scope
        );

        self::assertTrue(SourceDefinitions::Exists($ordinary));
        self::assertFalse(SourceDefinitions::Exists('IONOS VMs - org 2 - provider 8'));
        self::assertSame([$uuid], SourceDefinitions::ParentIds($prefix, $suffix));
        self::assertSame([$uuid], SourceDefinitions::ParentIds($allocationPrefix));

        SourceDefinitions::Load(new CheckedTargetRead(static fn () => [
            'code' => 0, 'message' => 'Found: 0', 'objects' => null,
        ]), $scope);
        self::assertFalse(SourceDefinitions::Exists($ordinary));
        self::assertSame([], SourceDefinitions::ParentIds($prefix, $suffix));
    }
}
