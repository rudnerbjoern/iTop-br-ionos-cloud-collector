<?php

/**
 * Verify GPU card projection, per-server pagination and scope isolation.
 *
 * @copyright   Copyright (C) 2026 Björn Rudner
 * @license     https://www.gnu.org/licenses/gpl-3.0.en.html
 */

declare(strict_types=1);

namespace BR\IonosCloud\Collector\Tests\Unit\Compute;

use BR\IonosCloud\Collector\GpuInventory;
use BR\IonosCloud\Collector\Inventory;
use BR\IonosCloud\Collector\InventoryError;
use BR\IonosCloud\Collector\Run;
use BR\IonosCloud\Collector\VmInventory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__.'/../../../../collectors/src/Run.php';

/**
 * Verify GPU card projection, per-server pagination and scope isolation.
 *
 * @since 0.3.0
 */
final class GpuInventoryTest extends TestCase
{
    private const CLOUD = 'dd12e943-4081-458b-8bad-a8bf168452d1';
    private const A = '27a8b213-39b7-43ce-b0fb-04476c954506';
    private const B = '5dcc5968-1e1b-42ca-96ad-4b5447709d46';
    private const FIRST = 'd40affdc-438a-4a46-948d-62e2f5c9902f';
    private const SECOND = '04865258-0263-42f3-88c4-ab26fa23bf49';
    private const VMS = [
        ['provider_resource_id' => self::A, 'virtualhost_id' => self::CLOUD],
        ['provider_resource_id' => self::B, 'virtualhost_id' => self::CLOUD],
    ];

    /**
     * Read two servers through the distributed plan. The second explicitly has no cards.
     *
     * @return array<array-key,mixed>
     * @throws \BR\IonosCloud\Collector\InventoryError If inventory retrieval fails.
     * @throws \JsonException If JSON processing fails.
     * @throws \RuntimeException If the fixture is invalid.
     */
    private static function Observe(callable $gpuPage): array
    {
        $plan = Run::SyncProducts(Run::SelectedProducts(['ionos_products' => 'compute']), false, bIncludeGpus: true);
        $routes = ['/datacenters', VmInventory::TEMPLATE, GpuInventory::TEMPLATE];
        $compute = $plan['compute'] ?? self::fail('Missing Compute plan.');
        $plan['compute'] = $compute;
        $plan['compute']['resources'] = array_intersect_key($compute['resources'], array_flip($routes));
        $cloud = '/datacenters/'.self::CLOUD;
        $get = static fn ($base, $path, $query) => match ($path) {
            '/datacenters' => ['totalCount' => 1, 'items' => [['id' => self::CLOUD]]],
            "$cloud/servers" => ['totalCount' => 2, 'items' => [['id' => self::A], ['id' => self::B]]],
            "$cloud/servers/".self::B.'/gpus' => ['items' => []],
            "$cloud/servers/".self::A.'/gpus' => $gpuPage($base, $path, $query),
            default => self::fail('Unexpected fixture request.'),
        };
        return (new Inventory($get))->Collect($plan);
    }

    /**
     * Two distinct same-model cards survive a page boundary. Only reported properties enter inventory.
     *
     * @throws \JsonException If JSON processing fails.
     * @throws \PHPUnit\Framework\ExpectationFailedException If the result differs from the expected value.
     * @throws \BR\IonosCloud\Collector\InventoryError If inventory retrieval fails.
     * @throws \RuntimeException If the fixture is invalid.
     */
    public function testSameModelCardsAreDistinctAndEmptyVmIsAuthoritative(): void
    {
        $properties = ['vendor' => 'NVIDIA', 'model' => 'A100', 'ignored' => 'private sample'];
        $report = self::Observe(static function ($base, $path, $query) use ($properties): array {
            if (!isset($query['offset'])) {
                return ['items' => [['id' => strtoupper(self::FIRST), 'type' => 'gpu',
                    'properties' => $properties + ['name' => 'Accelerator', 'type' => 'passthrough']]],
                    '_links' => ['next' => "$base$path?offset=1&limit=1"]];
            }
            self::assertSame(['depth' => 1, 'limit' => 1, 'offset' => 1], $query);
            return ['items' => [['id' => self::SECOND, 'type' => 'gpu', 'properties' => $properties]]];
        });
        self::assertTrue($report['complete']);
        self::assertStringNotContainsString('private sample', json_encode($report, JSON_THROW_ON_ERROR));
        $groups = GpuInventory::ByServer($report, self::VMS, 2, self::fail(...));
        self::assertSame([self::FIRST, self::SECOND], array_column($groups[self::A], 'primary_key'));
        self::assertSame(['A100', 'A100'], array_column($groups[self::A], 'model'));
        self::assertSame(['passthrough', null], array_column($groups[self::A], 'attachment_mode'));
        self::assertSame('GPU '.self::SECOND, $groups[self::A][1]['name']);
        self::assertSame(self::A, $groups[self::A][0]['virtualmachine_id']);
        self::assertSame([], $groups[self::B]);
    }

    /**
     * @return array<array-key,mixed>
     */
    public static function IncompletePages(): array
    {
        $row = ['id' => self::FIRST, 'properties' => []];
        return [
            'omitted card list' => [static fn () => []],
            'missing UUID' => [static fn () => ['items' => [['properties' => []]]]],
            'malformed UUID' => [static fn () => ['items' => [['id' => 'invalid', 'properties' => []]]]],
            'repeated UUID' => [
                static fn () => ['items' => [$row, ['id' => strtoupper(self::FIRST), 'properties' => []]]]
            ],
            'invalid model' => [
                static fn () => ['items' => [['id' => self::FIRST, 'properties' => ['model' => ['unexpected']]]]]
            ],
            'missing second page' => [static fn ($base, $path, $query) => isset($query['offset'])
                ? throw new InventoryError('forbidden')
                : ['items' => [$row], '_links' => ['next' => "$base$path?offset=1&limit=1"]]],
        ];
    }

    /**
     * A partial or invalid list withholds only its VM, even after a valid first page.
     *
     * @throws \PHPUnit\Framework\Exception If a test assertion cannot be evaluated.
     * @throws \BR\IonosCloud\Collector\InventoryError If inventory retrieval fails.
     * @throws \JsonException If JSON processing fails.
     * @throws \RuntimeException If the fixture is invalid.
     */
    #[DataProvider('incompletePages')]
    public function testIncompleteVmWithholdsItsFullLoad(callable $gpuPage): void
    {
        $report = self::Observe($gpuPage);
        self::assertFalse($report['complete']);
        $errors = [];
        $groups = GpuInventory::ByServer($report, self::VMS, 2, static function ($message) use (&$errors) {
            $errors[] = $message;
        });
        self::assertSame([self::B => []], $groups);
        self::assertCount(1, $errors);
        self::assertStringContainsString(self::A, $errors[0]);
    }

    /**
     * @throws \BR\IonosCloud\Collector\InventoryError If inventory retrieval fails.
     * @throws \JsonException If JSON processing fails.
     * @throws \PHPUnit\Framework\Exception If a test assertion cannot be evaluated.
     * @throws \RuntimeException If the fixture is invalid.
     */
    public function testDisabledSourceDoesNotSelectGpuLists(): void
    {
        $plan = Run::SyncProducts(Run::SelectedProducts(['ionos_products' => 'compute']), false);
        self::assertArrayNotHasKey(GpuInventory::TEMPLATE, $plan['compute']['resources']);
    }
}
