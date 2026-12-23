<?php

/**
 * Verify diagnostic confidentiality and native source failure propagation.
 *
 * @copyright   Copyright (C) 2026 Björn Rudner
 * @license     https://www.gnu.org/licenses/gpl-3.0.en.html
 */

declare(strict_types=1);

namespace BR\IonosCloud\Collector\Tests\Unit\Synchronization;

use BR\IonosCloud\Collector\Diagnostics;
use BR\IonosCloud\Collector\InventoryError;
use BR\IonosCloud\Collector\SourceFailures;
use BR\IonosCloud\Collector\SourceInventory;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use RuntimeException;

require_once __DIR__.'/../../../../collectors/src/IonosApi.php';
require_once __DIR__.'/../../../../collectors/src/SourceInventory.php';

/**
 * Verify diagnostic confidentiality and native source failure propagation.
 *
 * @since 0.3.0
 */
final class DiagnosticsTest extends TestCase
{
    protected function tearDown(): void
    {
        Diagnostics::Configure([]);
    }

    /**
     * Redact exact credentials even when a transport has escaped their punctuation.
     *
     * @throws \JsonException If JSON processing fails.
     * @throws \PHPUnit\Framework\ExpectationFailedException If the result differs from the expected value.
     */
    public function testEncodedValuesAndRequestHeaders(): void
    {
        $value = bin2hex(random_bytes(12)).' +<&/"';
        Diagnostics::Configure([$value, '']);
        foreach (
            [$value, rawurlencode($value), urlencode($value), htmlspecialchars($value, ENT_XML1 | ENT_NOQUOTES),
            substr(json_encode($value, JSON_THROW_ON_ERROR), 1, -1)] as $encoded
        ) {
            self::assertSame('HTTP 403 [redacted]', Diagnostics::Filter("HTTP 403 $encoded"));
        }
        self::assertSame(
            "Authorization: Bearer [redacted]\nHTTP 401",
            Diagnostics::Filter("Authorization: Bearer $value\nHTTP 401")
        );
        self::assertSame(
            'https://[redacted]@example.org/api?auth_token=[redacted]&page=2',
            Diagnostics::Filter('https://user:example@example.org/api?auth_token=example&page=2')
        );
    }

    /**
     * Preserve cloud scope and transport codes while excluding the remote response.
     *
     * @throws \PHPUnit\Framework\ExpectationFailedException If the result differs from the expected value.
     */
    public function testKeepTechnicalContext(): void
    {
        $context = 'IONOS VPN de-fra/ipsec: Incomplete inventory (transport_error_28, 0 pages read).';
        self::assertSame($context, Diagnostics::Failure(new RuntimeException($context)));
        self::assertSame('{"present":2,"forbidden":1}', Diagnostics::Filter('{"present":2,"forbidden":1}'));
        self::assertSame('[Error] [response omitted]', Diagnostics::Filter('[Error] {"private":"value"}'));
        self::assertSame('forbidden (HTTP 403)', Diagnostics::Failure(new InventoryError('forbidden', 403)));
        self::assertSame(
            'Invalid iTop REST response.',
            Diagnostics::Failure(new \Exception('rest.php replied: private'))
        );
        self::assertSame(
            'iTop transport failure (cURL 28).',
            Diagnostics::Failure(new \Exception("Problem opening URL: private\n    curl_init error code: 28"))
        );
        self::assertSame(
            'HTTP error 503 returned from URL: https://example.org/api [response omitted]',
            Diagnostics::Filter(
                "HTTP error 503 returned from URL: https://example.org/api\n    response: private\nmore"
            )
        );
    }

    /**
     * Both the Base log and the final failed run must explain which independent sources still ran.
     *
     * @throws \PHPUnit\Framework\ExpectationFailedException If the result differs from the expected value.
     * @throws \RuntimeException If the fixture is invalid.
     */
    #[RunInSeparateProcess]
    public function testOnlyDependentSourcesAreSkippedAndFailuresAreSafeBeforeLogging(): void
    {
        require_once __DIR__.'/../../support/CollectorBaseStubs.php';
        $secret = bin2hex(random_bytes(12));
        Diagnostics::Configure([$secret]);
        SourceFailures::Configure(['clusters' => [], 'shares' => ['clusters'], 'servers' => []]);
        SourceInventory::Prepare('clusters', static fn () => throw new RuntimeException("de-fra HTTP 403 $secret"));
        SourceFailures::Run('shares', 'collection', static fn () => self::fail('Dependent collection started.'));
        $ran = false;
        SourceFailures::Run('servers', 'collection', static function () use (&$ran): void {
            $ran = true;
        });
        self::assertTrue($ran);
        Diagnostics::Warning("partial response $secret");
        self::assertSame([
            [LOG_ERR, 'clusters: de-fra HTTP 403 [redacted]'],
            [LOG_ERR, 'shares: Skipping collection because clusters failed.'],
            [LOG_WARNING, 'partial response [redacted]'],
        ], \OfflineUtils::$aMessages);
        try {
            SourceFailures::Finish('servers');
            self::fail('A partial run must report failure.');
        } catch (RuntimeException $error) {
            self::assertSame("Incomplete IONOS run:\nclusters: de-fra HTTP 403 [redacted]\n"
                .'shares: Skipping collection because clusters failed.', $error->getMessage());
        }
    }
}
