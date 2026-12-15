<?php

declare(strict_types=1);

if (!in_array(array_slice($argv, 1), [[], ['HandbookCodingStandards'], ['CodingStandards']], true)) {
    fwrite(STDERR, 'Usage: php .dev/tests/run.php [HandbookCodingStandards]'.PHP_EOL);
    exit(2);
}
$rProcess = proc_open([PHP_BINARY, __DIR__.'/handbook/phpcs-rules.php'], [STDIN, STDOUT, STDERR], $aPipes);
$iStatus = is_resource($rProcess) ? proc_close($rProcess) : 1;
exit($iStatus >= 0 ? $iStatus : 1);
