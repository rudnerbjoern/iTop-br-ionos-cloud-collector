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

require_once __DIR__.'/../../../../collectors/src/IonosApi.php';
require_once __DIR__.'/../../../../collectors/src/Inventory.php';

/**
 * Verify the public Certificate Manager inventory across issuance, renewal and partial reads.
 *
 * @since 0.3.0
 */
final class CertificateInventoryTest extends TestCase
{
    private const PROVIDER = 'a28ea9ca-14b6-46ce-ae6b-f416ab158b23';
    private const AUTOMATION = '1ca86d15-1ae9-4b13-9457-474349cf9407';
    private const FIRST = '3ddd57b2-ffbc-46e3-acaa-1b36a2ac5d13';
    private const SECOND = '9a6f18ab-4e8d-4c54-a83b-47dccd95d391';

    /**
     * @return array<string,mixed>
     */
    private function Issued(string $sId, ?string $automation, string $sUntil): array
    {
        return [
            'id' => $sId,
            'properties' => ['name' => 'Issued certificate', 'certificate' => 'excluded body',
                'certificateChain' => 'excluded chain', 'privateKey' => 'excluded material'],
            'metadata' => [
                'commonName' => 'service.example.org',
                'subjectAlternativeNames' => ['one.example.org', 'two.example.org'],
                'serialNumber' => '00:AB:9F',
                'autoCertificate' => $automation,
                'notBefore' => '2025-01-02T03:04:05.001+02:00',
                'notAfter' => $sUntil
            ],
        ];
    }

    /**
     * @return array<array-key,mixed>
     */
    private function Observations(): array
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
            '/certificates' => [$this->Issued(self::FIRST, self::AUTOMATION, '2025-02-01T00:00:00Z')],
        ];
    }

    /**
     * Exercise the real collector read plan and pagination with a single item per page.
     *
     * @param array<array-key,mixed> $aObservations
     * @return array<array-key,mixed>
     * @throws \BR\IonosCloud\Collector\InventoryError If inventory retrieval fails.
     * @throws \JsonException If JSON processing fails.
     * @throws \PHPUnit\Framework\AssertionFailedError If a required contract is violated.
     * @throws \RuntimeException If the fixture is invalid.
     */
    private function Report(array $aObservations, ?int $failCertificateOffset = null): array
    {
        $plans = json_decode(
            file_get_contents(__DIR__.'/../../../../collectors/resources.json') ?: self::fail('Missing resource plan.'),
            true,
            flags: JSON_THROW_ON_ERROR
        );
        $get = static function (
            string $base,
            string $path,
            array $query
        ) use (
            $aObservations,
            $failCertificateOffset
): array {
            $offset = $query['offset'];
            if ($path === '/certificates' && $offset === $failCertificateOffset) {
                throw new InventoryError('forbidden', 403);
            }
            $items = array_slice($aObservations[$path], $offset, $query['limit']);
            $page = ['id' => self::PROVIDER, 'type' => 'collection', 'href' => $base.$path,
                'offset' => $offset, 'limit' => $query['limit'], '_links' => []];
            return $items === [] ? $page : $page + ['items' => $items];
        };
        return (new Inventory($get, 1))->Collect(['cert' => $plans['cert']]);
    }

    /**
     * @throws \JsonException If JSON processing fails.
     * @throws \PHPUnit\Framework\ExpectationFailedException If the result differs from the expected value.
     * @throws \RuntimeException If the fixture is invalid.
     */
    public function testRenewalPreservesBothIssuesUnderOneAutomation(): void
    {
        $before = CertificateInventory::FromReport($this->Report($this->Observations()), 2, 8);
        $observations = $this->Observations();
        $observations['/certificates'][] = $this->Issued(self::SECOND, self::AUTOMATION, '2028-03-04T00:00:00Z');
        $report = $this->Report($observations);
        self::assertTrue($report['complete']);
        self::assertStringNotContainsString('excluded', json_encode($report, JSON_THROW_ON_ERROR));
        $after = CertificateInventory::FromReport($report, 2, 8);
        self::assertSame($before->aProviders, $after->aProviders);
        self::assertSame($before->aAutomations, $after->aAutomations);
        self::assertSame(self::PROVIDER, $after->aAutomations[0]['certificate_provider_id']);
        self::assertSame($before->aCertificates[0], $after->aCertificates[0]);
        self::assertSame([self::FIRST, self::SECOND], array_column($after->aCertificates, 'primary_key'));
        self::assertSame([self::AUTOMATION, self::AUTOMATION], array_column($after->aCertificates, 'automation_id'));
        self::assertSame('2025-01-02 01:04:05', $after->aCertificates[0]['valid_from']);
        self::assertSame('00:AB:9F', $after->aCertificates[0]['serial_number']);
        self::assertSame("one.example.org\ntwo.example.org", $after->aCertificates[0]['subject_alternative_names']);
        self::assertSame('production', $after->aCertificates[0]['status']);
    }

    /**
     * @throws \PHPUnit\Framework\ExpectationFailedException If the result differs from the expected value.
     * @throws \RuntimeException If the fixture is invalid.
     * @throws \JsonException If JSON processing fails.
     */
    public function testUploadAndPendingAutomationNeedNoIssuedCertificateLink(): void
    {
        $observations = $this->Observations();
        $observations['/certificates'] = [$this->Issued(self::FIRST, null, '2028-01-01T00:00:00Z')];
        $inventory = CertificateInventory::FromReport($this->Report($observations), 2, 8);
        self::assertSame('', $inventory->aCertificates[0]['automation_id']);
        $empty = CertificateInventory::FromReport(
            $this->Report(array_fill_keys(CertificateInventory::PATHS, [])),
            2,
            8
        );
        self::assertSame([], $empty->aCertificates);
    }

    /**
     * @throws \PHPUnit\Framework\Exception If a test assertion cannot be evaluated.
     * @throws \RuntimeException If the fixture is invalid.
     * @throws \JsonException If JSON processing fails.
     */
    public function testSecondPageFailureWithholdsTheEntireSnapshot(): void
    {
        $report = $this->Report($this->Observations(), 1);
        $issued = array_values(array_filter($report['scopes'], static fn ($s) => $s['path'] === '/certificates'))[0];
        self::assertSame('forbidden', $issued['status']);
        self::assertCount(1, $issued['items']);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Incomplete Certificate Manager inventory for /certificates');
        CertificateInventory::FromReport($report, 2, 8);
    }

    /**
     * @return iterable<array<mixed>>
     */
    public static function InvalidMetadata(): iterable
    {
        yield 'calendar overflow' => ['notAfter', '2025-02-30T00:00:00Z'];
        yield 'missing offset' => ['notBefore', '2025-01-02 03:04:05'];
        yield 'malformed serial' => ['serialNumber', 'not hexadecimal'];
        yield 'unexpected nested data' => ['subjectAlternativeNames', [['privateKey' => 'excluded material']]];
    }

    /**
     * @throws \JsonException If JSON processing fails.
     * @throws \PHPUnit\Framework\ExpectationFailedException If the result differs from the expected value.
     * @throws \RuntimeException If the fixture is invalid.
     */
    #[DataProvider('invalidMetadata')]
    public function testMalformedMetadataCannotReachTheSynchronizer(string $sField, mixed $Value): void
    {
        $observations = $this->Observations();
        $observations['/certificates'][0]['metadata'][$sField] = $Value;
        $report = $this->Report($observations);
        self::assertFalse($report['complete']);
        self::assertStringNotContainsString('excluded', json_encode($report, JSON_THROW_ON_ERROR));
        $this->expectException(RuntimeException::class);
        CertificateInventory::FromReport($report, 2, 8);
    }
}
