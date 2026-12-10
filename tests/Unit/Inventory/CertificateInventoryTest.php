<?php

/**
 * Verify the public Certificate Manager inventory across issuance, renewal and partial reads.
 *
 * @copyright   Copyright (C) 2026 Björn Rudner
 * @license     https://www.gnu.org/licenses/gpl-3.0.en.html
 */

declare(strict_types=1);

namespace BR\IonosCloud\Collector\Tests\Unit\Inventory;

use BR\IonosCloud\Collector\CertificateInventory;
use BR\IonosCloud\Collector\Inventory;
use BR\IonosCloud\Collector\InventoryError;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

require_once __DIR__ . '/../../../collectors/src/IonosApi.php';
require_once __DIR__ . '/../../../collectors/src/Inventory.php';

final class CertificateInventoryTest extends TestCase
{
    private const PROVIDER = 'a28ea9ca-14b6-46ce-ae6b-f416ab158b23';
    private const AUTOMATION = '1ca86d15-1ae9-4b13-9457-474349cf9407';
    private const FIRST = '3ddd57b2-ffbc-46e3-acaa-1b36a2ac5d13';
    private const SECOND = '9a6f18ab-4e8d-4c54-a83b-47dccd95d391';

    private function issued(string $id, ?string $automation, string $until): array
    {
        return [
            'id' => $id,
            'properties' => ['name' => 'Issued certificate', 'certificate' => 'excluded body',
                'certificateChain' => 'excluded chain', 'privateKey' => 'excluded material'],
            'metadata' => ['commonName' => 'service.example.org', 'subjectAlternativeNames' => ['one.example.org', 'two.example.org'],
                'serialNumber' => '00:AB:9F', 'autoCertificate' => $automation,
                'notBefore' => '2025-01-02T03:04:05.001+02:00', 'notAfter' => $until],
        ];
    }

    private function observations(): array
    {
        return [
            '/providers' => [['id' => self::PROVIDER, 'properties' => [
                'name' => 'Example issuer', 'email' => 'excluded@example.org',
                'externalAccountBinding' => ['keyId' => 'excluded identifier', 'keySecret' => 'excluded value'],
            ]]],
            '/auto-certificates' => [['id' => self::AUTOMATION, 'properties' => [
                'name' => 'Example renewal', 'commonName' => 'service.example.org',
                'provider' => self::PROVIDER, 'keyAlgorithm' => 'rsa2048',
            ]]],
            '/certificates' => [$this->issued(self::FIRST, self::AUTOMATION, '2025-02-01T00:00:00Z')],
        ];
    }

    /** Exercise the real collector read plan and pagination with a single item per page. */
    private function report(array $observations, ?int $failCertificateOffset = null): array
    {
        $plans = json_decode(file_get_contents(__DIR__ . '/../../../collectors/resources.json'), true, flags: JSON_THROW_ON_ERROR);
        $get = static function (string $base, string $path, array $query) use ($observations, $failCertificateOffset): array {
            $offset = $query['offset'];
            if ($path === '/certificates' && $offset === $failCertificateOffset) {
                throw new InventoryError('forbidden', 403);
            }
            $items = array_slice($observations[$path], $offset, $query['limit']);
            $page = ['id' => self::PROVIDER, 'type' => 'collection', 'href' => $base . $path,
                'offset' => $offset, 'limit' => $query['limit'], '_links' => []];
            return $items === [] ? $page : $page + ['items' => $items];
        };
        return (new Inventory($get, 1))->collect(['cert' => $plans['cert']]);
    }

    public function testRenewalPreservesBothIssuesUnderOneAutomation(): void
    {
        $before = CertificateInventory::fromReport($this->report($this->observations()), 2, 8);
        $observations = $this->observations();
        $observations['/certificates'][] = $this->issued(self::SECOND, self::AUTOMATION, '2028-03-04T00:00:00Z');
        $report = $this->report($observations);
        self::assertTrue($report['complete']);
        self::assertStringNotContainsString('excluded', json_encode($report, JSON_THROW_ON_ERROR));
        $after = CertificateInventory::fromReport($report, 2, 8);
        self::assertSame($before->providers, $after->providers);
        self::assertSame($before->automations, $after->automations);
        self::assertSame(self::PROVIDER, $after->automations[0]['certificate_provider_id']);
        self::assertSame($before->certificates[0], $after->certificates[0]);
        self::assertSame([self::FIRST, self::SECOND], array_column($after->certificates, 'primary_key'));
        self::assertSame([self::AUTOMATION, self::AUTOMATION], array_column($after->certificates, 'automation_id'));
        self::assertSame('2025-01-02 01:04:05', $after->certificates[0]['valid_from']);
        self::assertSame('00:AB:9F', $after->certificates[0]['serial_number']);
        self::assertSame("one.example.org\ntwo.example.org", $after->certificates[0]['subject_alternative_names']);
        self::assertSame('production', $after->certificates[0]['status']);
    }

    public function testUploadAndPendingAutomationNeedNoIssuedCertificateLink(): void
    {
        $observations = $this->observations();
        $observations['/certificates'] = [$this->issued(self::FIRST, null, '2028-01-01T00:00:00Z')];
        $inventory = CertificateInventory::fromReport($this->report($observations), 2, 8);
        self::assertSame('', $inventory->certificates[0]['automation_id']);
        $empty = CertificateInventory::fromReport($this->report(array_fill_keys(CertificateInventory::PATHS, [])), 2, 8);
        self::assertSame([], $empty->certificates);
    }

    public function testSecondPageFailureWithholdsTheEntireSnapshot(): void
    {
        $report = $this->report($this->observations(), 1);
        $issued = array_values(array_filter($report['scopes'], static fn ($s) => $s['path'] === '/certificates'))[0];
        self::assertSame('forbidden', $issued['status']);
        self::assertCount(1, $issued['items']);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Incomplete Certificate Manager inventory for /certificates');
        CertificateInventory::fromReport($report, 2, 8);
    }

    public static function invalidMetadata(): iterable
    {
        yield 'calendar overflow' => ['notAfter', '2025-02-30T00:00:00Z'];
        yield 'missing offset' => ['notBefore', '2025-01-02 03:04:05'];
        yield 'malformed serial' => ['serialNumber', 'not hexadecimal'];
        yield 'unexpected nested data' => ['subjectAlternativeNames', [['privateKey' => 'excluded material']]];
    }

    #[DataProvider('invalidMetadata')]
    public function testMalformedMetadataCannotReachTheSynchronizer(string $field, mixed $value): void
    {
        $observations = $this->observations();
        $observations['/certificates'][0]['metadata'][$field] = $value;
        $report = $this->report($observations);
        self::assertFalse($report['complete']);
        self::assertStringNotContainsString('excluded', json_encode($report, JSON_THROW_ON_ERROR));
        $this->expectException(RuntimeException::class);
        CertificateInventory::fromReport($report, 2, 8);
    }
}
