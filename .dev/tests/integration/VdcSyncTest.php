<?php

/** Exercise the real collector against the isolated iTop and loopback provider fixtures. */

declare(strict_types=1);

namespace BR\IonosCloud\Collector\Tests;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Keep iTop startup and the collector runtime outside the PHPUnit process.
 *
 * @since 0.3.0
 */
final class VdcSyncTest extends TestCase
{
    /**
     * Report probe failures and require completion of the combined profile when requested.
     *
     * @throws \PHPUnit\Framework\Exception If a test assertion cannot be evaluated.
     */
    #[Test]
    public function SynchronizeInventory(): void
    {
        $sProbe = dirname(__DIR__).'/vdc-sync.php';
        self::assertFileExists($sProbe);
        $rProcess = proc_open([PHP_BINARY, $sProbe], [STDIN, ['pipe', 'w'], STDERR], $aPipes);
        self::assertIsResource($rProcess);
        $sOutput = stream_get_contents($aPipes[1]);
        fclose($aPipes[1]);
        self::assertSame(0, proc_close($rProcess), (string) $sOutput);
        if (is_file('/extension/.dev/combined-acceptance')) {
            self::assertFileExists(__DIR__.'/InstalledExtensionTest.php');
            self::assertIsString($sOutput);
            $message = 'provider model and one native collector synchronization passed.';
            self::assertStringContainsString($message, $sOutput);
        }
    }
}
