<?php

/**
 * Keep unrelated provider failures out of successful native source projections.
 *
 * @copyright   Copyright (C) 2026 Björn Rudner
 * @license     https://www.gnu.org/licenses/gpl-3.0.en.html
 */

declare(strict_types=1);

namespace BR\IonosCloud\Collector\Tests\Unit\Synchronization;

use BR\IonosCloud\Collector\Ipv4Reservations;
use BR\IonosCloud\Collector\MariaDbInventory;
use BR\IonosCloud\Collector\SourceInventory;
use PHPUnit\Framework\TestCase;
use RuntimeException;

require_once __DIR__.'/../../../../collectors/src/SourceInventory.php';
require_once __DIR__.'/../../../../collectors/src/Run.php';

/**
 * Keep unrelated provider failures out of successful native source projections.
 *
 * @since 0.3.0
 */
final class SourceInventoryTest extends TestCase
{
    /**
     * A failed gateway collection leaves the VDC list available to independent sources.
     *
     * @throws \PHPUnit\Framework\ExpectationFailedException If the result differs from the expected value.
     * @throws \RuntimeException If the fixture is invalid.
     */
    public function testSelectsCompleteComputeInputs(): void
    {
        $base = ['product' => 'compute', 'items' => []];
        $datacenters = $base + ['template' => '/datacenters', 'complete' => true];
        $report = ['complete' => false, 'scopes' => [$datacenters, $base + [
            'template' => '/datacenters/{id}/natgateways', 'path' => '/datacenters/dc/natgateways',
            'complete' => false, 'status' => 'forbidden',
        ]]];
        self::assertSame(
            ['complete' => true, 'scopes' => [$datacenters]],
            SourceInventory::Compute($report, '/datacenters')
        );
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('/datacenters/dc/natgateways (forbidden)');
        SourceInventory::Compute($report, '/datacenters', '/datacenters/{id}/natgateways');
    }

    /**
     * An absent endpoint is different from the provider returning a complete list with zero items.
     *
     * @throws \RuntimeException If the fixture is invalid.
     */
    public function testRejectsMissingRequiredEndpoint(): void
    {
        $this->expectExceptionMessage('Missing IONOS inventory for /ipblocks.');
        SourceInventory::Compute(['scopes' => []], '/ipblocks');
    }

    /**
     * An unavailable gateway list preserves positive observations without authorizing unused status.
     *
     * @throws \PHPUnit\Framework\ExpectationFailedException If the result differs from the expected value.
     */
    public function testUnavailableNatInventoryPreservesReservationStatus(): void
    {
        $blocks = [['members' => ['203.0.113.1' => false, '203.0.113.2' => false]]];
        $balancers = [['listener_public' => true, 'listener_ips' => ['203.0.113.1']]];
        $usage = Ipv4Reservations::WithNetworkUsage($blocks, [], null, $balancers, []);
        self::assertSame(['203.0.113.1' => true, '203.0.113.2' => null], $usage[0]['members']);
        $usage = Ipv4Reservations::WithNetworkUsage($blocks, [], [], $balancers, []);
        self::assertFalse($usage[0]['members']['203.0.113.2']);
    }

    /**
     * Losing a cluster identity blocks native expiry, while a bad optional field preserves the cluster.
     *
     * @throws \PHPUnit\Framework\Exception If a test assertion cannot be evaluated.
     * @throws \RuntimeException If the fixture is invalid.
     */
    public function testDistinguishesDatabaseIdentityAndOptionalAttributeFailures(): void
    {
        $scope = [
            'product' => 'dbaas/mariadb',
            'template' => '/clusters',
            'base' => 'https://mariadb.de-fra.ionos.com/v2',
            'complete' => true,
            'items' => [
                ['id' => 'bad', 'attributes' => []],
                [
                    'id' => '81f93d60-cea5-420e-bf64-855144a2509b',
                    'attributes' => ['name' => 'Orders', 'version' => ['bad']]
                ],
            ]
        ];
        $gaps = $errors = [];
        $services = MariaDbInventory::Snapshot(
            ['scopes' => [$scope]],
            static function (string $error) use (&$errors): void {
                $errors[] = $error;
            },
            self::fail(...),
            null,
            static function (string $error) use (&$gaps): void {
                $gaps[] = $error;
            }
        );
        self::assertCount(1, $gaps);
        self::assertStringContainsString('UUID', $gaps[0]);
        self::assertCount(1, $errors);
        self::assertStringContainsString('version', $errors[0]);
        self::assertSame(['Orders'], array_column($services, 'name'));
    }
}
