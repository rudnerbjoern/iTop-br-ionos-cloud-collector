<?php

/** Provision a synthetic Base archive offline in a private working tree. */

declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\Test;

/**
 * Protect local Collector settings and the verified runtime during refresh.
 *
 * @since 0.3.0
 */
final class ProvisioningTest extends TestCase
{
    private string $sProject;

    /**
     * @throws \JsonException If JSON processing fails.
     * @throws \UnexpectedValueException If a directory cannot be read.
     * @throws \PHPUnit\Framework\Exception If a test assertion cannot be evaluated.
     */
    protected function setUp(): void
    {
        $sRoot = dirname(__DIR__, 3);
        $this->sProject = $sRoot.'/.tmp/provision-'.bin2hex(random_bytes(8));
        mkdir($this->sProject.'/.dev/ci', 0700, true);
        copy($sRoot.'/.dev/ci/verify.sh', $this->sProject.'/.dev/ci/verify.sh');
        mkdir($this->sProject.'/collectors');
        file_put_contents($this->sProject.'/VERSION', '0.3.0');
        file_put_contents($this->sProject.'/collectors/main.php', '<?php // First registration');
        file_put_contents($this->sProject.'/composer.lock', '{"packages":[]}');

        // Exercise the local ZIP path without installing or executing a real Base.
        $sZip = $this->sProject.'/base.zip';
        // A subprocess releases Phar's archive handle before Windows removes the fixture.
        $sBuild = <<<'PHP'
            $archive = new PharData($argv[1]);
            $archive['exec.php'] = '<?php';
            $archive['core/base.php'] = '<?php';
            $archive['conf/params.distrib.xml'] = '<config/>';
            PHP;
        $builder = proc_open([PHP_BINARY, '-r', $sBuild, $sZip], [STDIN, STDOUT, STDERR], $pipes);
        self::assertIsResource($builder);
        self::assertSame(0, proc_close($builder));
        $aPin = [
            'version' => '1.0.0',
            'url' => 'https://example.org/base.zip',
            'sha256' => hash_file('sha256', $sZip),
        ];
        file_put_contents(
            $this->sProject.'/composer.json',
            json_encode(['extra' => ['collector-base' => $aPin]], JSON_THROW_ON_ERROR)
        );
    }

    /**
     * Remove this test's private tree after closing all directory handles.
     *
     * @throws \PHPUnit\Framework\ExpectationFailedException If the result differs from the expected value.
     */
    protected function tearDown(): void
    {
        $this->RemoveFixture($this->sProject);
    }

    /**
     * Delete only files created below this scenario's temporary root.
     *
     * @throws \PHPUnit\Framework\ExpectationFailedException If the result differs from the expected value.
     */
    private function RemoveFixture(string $sDirectory): void
    {
        $entries = scandir($sDirectory);
        self::assertNotFalse($entries);
        foreach (array_diff($entries, ['.', '..']) as $entry) {
            $path = $sDirectory.'/'.$entry;
            if (is_dir($path) && !is_link($path)) {
                $this->RemoveFixture($path);
            } else {
                unlink($path);
            }
        }
        // Windows can keep a scanned archive pending deletion after unlink succeeds.
        for ($i = 0; $i < 50 && scandir($sDirectory) !== ['.', '..']; $i++) {
            usleep(100000);
        }
        self::assertTrue(rmdir($sDirectory));
    }

    /**
     * @throws \PHPUnit\Framework\Exception If a test assertion cannot be evaluated.
     */
    private function Provision(bool $bExpectSuccess = true): void
    {
        $rProcess = proc_open(
            ['bash', '../../.dev/ci/provision.sh', 'base.zip'],
            [STDIN, ['pipe', 'w'], ['pipe', 'w']],
            $aPipes,
            $this->sProject,
            ['LC_ALL' => 'C'] + getenv()
        );
        self::assertIsResource($rProcess);
        $sOutput = stream_get_contents($aPipes[1]).stream_get_contents($aPipes[2]);
        fclose($aPipes[1]);
        fclose($aPipes[2]);
        $iStatus = proc_close($rProcess);
        if ($bExpectSuccess) {
            self::assertSame(0, $iStatus, $sOutput);
        } else {
            self::assertNotSame(0, $iStatus, $sOutput);
            self::assertStringContainsString('base.zip: FAILED', $sOutput);
        }
    }

    /**
     * @throws \PHPUnit\Framework\ExpectationFailedException If the result differs from the expected value.
     * @throws \PHPUnit\Framework\Exception If a test assertion cannot be evaluated.
     */
    #[Test]
    public function RefreshReplacesCollectorCodeAndPreservesInstanceSettings(): void
    {
        $this->Provision();
        $sRuntime = $this->sProject.'/.dev/runtime';
        $sSettings = $sRuntime.'/conf/params.local.xml';
        file_put_contents($sSettings, '<config><limit>10</limit></config>');
        file_put_contents($this->sProject.'/collectors/main.php', '<?php // Updated registration');
        $this->Provision();
        self::assertFileEquals($this->sProject.'/collectors/main.php', $sRuntime.'/collectors/main.php');
        self::assertStringEqualsFile($sSettings, '<config><limit>10</limit></config>');
        self::assertFileEquals($this->sProject.'/VERSION', $sRuntime.'/collectors/VERSION');
        self::assertFileDoesNotExist($this->sProject.'/.dev/collector-base/collectors/main.php');
    }

    /**
     * @throws \PHPUnit\Framework\ExpectationFailedException If the result differs from the expected value.
     * @throws \PHPUnit\Framework\Exception If a test assertion cannot be evaluated.
     */
    #[Test]
    public function ChangedArchiveIsRejectedBeforeReplacingTheRuntime(): void
    {
        $this->Provision();
        file_put_contents($this->sProject.'/base.zip', 'changed', FILE_APPEND);
        file_put_contents($this->sProject.'/collectors/main.php', '<?php // Unverified update');
        $this->Provision(false);
        $sRegistration = $this->sProject.'/.dev/runtime/collectors/main.php';
        self::assertStringEqualsFile($sRegistration, '<?php // First registration');
    }
}
