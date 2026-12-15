<?php

declare(strict_types=1);

$sRoot = dirname(__DIR__, 3);
$sPhpcs = $sRoot.'/vendor/bin/phpcs';
if (!is_file($sPhpcs)) {
    fwrite(STDERR, "HandbookCodingStandards requires PHPCS. Run composer install.".PHP_EOL);
    exit(1);
}

// Use the project's ruleset to check the fixture as PHP, without linting the fixture during normal cs:check runs.
$sFixture = __DIR__.'/ExtensionStandard/declarations-and-searches.php.fixture';
$aExpected = [];
foreach (file($sFixture, FILE_IGNORE_NEW_LINES) as $iIndex => $sLine) {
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
if (!is_resource($rProcess)) {
    throw new RuntimeException('Could not start PHP_CodeSniffer.');
}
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
if ($iStatus === 0 || $aExpected === [] || $aExpected !== $aActual) {
    throw new RuntimeException('Unexpected PHPCS result (exit '.$iStatus.').'.PHP_EOL
        .'Expected: '.implode(', ', $aExpected).PHP_EOL.'Received: '.implode(', ', $aActual));
}
echo "PHPCS declaration naming and strict search cases passed.".PHP_EOL;
