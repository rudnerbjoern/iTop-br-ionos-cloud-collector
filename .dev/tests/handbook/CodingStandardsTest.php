<?php

/** Run the project coding rules on a fixture with known violations. */

declare(strict_types=1);

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Exercise the naming and strict comparison sniffs against annotated PHP tokens.
 *
 * @since 0.3.0
 */
final class CodingStandardsTest extends TestCase
{
    /**
     * @throws \JsonException If the tool output is invalid JSON.
     * @throws \PHPUnit\Framework\Exception If the test cannot verify the expected result.
     * @throws \RuntimeException If a required project input is missing or invalid.
     */
    #[Test]
    public function DeclarationNamesAndStrictSearch(): void
    {
        $sRoot = dirname(__DIR__, 3);
        $sPhpcs = $sRoot.'/vendor/bin/phpcs';
        self::assertFileExists($sPhpcs);
        // Lint the fixture as PHP only in this regression test.
        $sFixture = __DIR__.'/ExtensionStandard/declarations-and-searches.php.fixture';
        $aExpected = [];
        $aLines = file($sFixture, FILE_IGNORE_NEW_LINES) ?: throw new RuntimeException('Missing fixture.');
        foreach ($aLines as $iIndex => $sLine) {
            if (preg_match('~// expect (\S+)$~', $sLine, $aMatch) === 1) {
                $aExpected[] = ($iIndex + 1).': '.$aMatch[1];
            }
        }
        $aCommand = [
            PHP_BINARY, $sPhpcs, '--standard=phpcs.xml.dist', '--report=json',
            '--sniffs=ExtensionStandard.Functions.StrictSearch,ExtensionStandard.Naming.DeclarationNames',
            '--stdin-path=FixtureTest.php', '-',
        ];
        $rProcess = proc_open($aCommand, [['file', $sFixture, 'r'], ['pipe', 'w'], STDERR], $aPipes, $sRoot);
        self::assertIsResource($rProcess);
        $sReport = stream_get_contents($aPipes[1]);
        fclose($aPipes[1]);
        $iStatus = proc_close($rProcess);
        $aReport = json_decode($sReport, true, 512, JSON_THROW_ON_ERROR);
        $aActual = [];
        foreach ($aReport['files'] as $aFile) {
            foreach ($aFile['messages'] as $aMessage) {
                $aActual[] = $aMessage['line'].': '.$aMessage['source'];
            }
        }
        sort($aExpected);
        sort($aActual);
        self::assertNotSame(0, $iStatus);
        self::assertNotEmpty($aExpected);
        self::assertSame($aExpected, $aActual);
    }
}
