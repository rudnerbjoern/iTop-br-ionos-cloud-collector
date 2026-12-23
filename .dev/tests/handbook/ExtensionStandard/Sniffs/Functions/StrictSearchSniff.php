<?php

/** Enforce strict comparison in array search calls. */

declare(strict_types=1);

namespace ExtensionStandard\Sniffs\Functions;

use PHP_CodeSniffer\Files\File;
use SlevomatCodingStandard\Helpers\TokenHelper;
use SlevomatCodingStandard\Sniffs\Functions\StrictCallSniff;

/**
 * Enforce strict comparison in array search calls.
 *
 * @since 0.3.0
 */
final class StrictSearchSniff extends StrictCallSniff
{
    #[\Override]
    public function process(File $phpcsFile, int $stringPointer): void
    {
        $aTokens = $phpcsFile->getTokens();
        $sFunction = strtolower(ltrim($aTokens[$stringPointer]['content'], '\\'));
        if (!in_array($sFunction, ['array_keys', 'array_search', 'in_array'], true)) {
            return;
        }

        $iPrevious = TokenHelper::findPreviousEffective($phpcsFile, $stringPointer - 1);
        if ($iPrevious !== null && $aTokens[$iPrevious]['code'] === T_NULLSAFE_OBJECT_OPERATOR) {
            return;
        }

        $iOpen = TokenHelper::findNextEffective($phpcsFile, $stringPointer + 1);
        $iClose = $aTokens[$iOpen]['parenthesis_closer'] ?? null;
        if ($iClose === null || $phpcsFile->findNext([T_PARAM_NAME, T_ELLIPSIS], $iOpen + 1, $iClose) !== false) {
            // Positional counting cannot resolve reordered arguments or unpacked values.
            return;
        }

        parent::process($phpcsFile, $stringPointer);
    }
}
