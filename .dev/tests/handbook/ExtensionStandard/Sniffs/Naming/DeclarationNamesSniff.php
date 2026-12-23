<?php

/** Check declaration names without renaming framework callbacks. */

declare(strict_types=1);

namespace ExtensionStandard\Sniffs\Naming;

use PHP_CodeSniffer\Files\File;
use PHP_CodeSniffer\Sniffs\Sniff;
use PHP_CodeSniffer\Util\Tokens;
use SlevomatCodingStandard\Helpers\AttributeHelper;
use SlevomatCodingStandard\Helpers\ClassHelper;
use SlevomatCodingStandard\Helpers\DocCommentHelper;
use SlevomatCodingStandard\Helpers\NamespaceHelper;
use SlevomatCodingStandard\Helpers\PropertyHelper;

/**
 * Check declaration names against the project conventions.
 *
 * @since 0.3.0
 */
final class DeclarationNamesSniff implements Sniff
{
    /** @return array<int> */
    #[\Override]
    public function register(): array
    {
        return [T_FUNCTION, T_VARIABLE];
    }

    /**
     * @throws \PHP_CodeSniffer\Exceptions\RuntimeException If token inspection fails.
     */
    #[\Override]
    public function process(File $phpcsFile, int $stackPtr): void
    {
        $aTokens = $phpcsFile->getTokens();
        $bProperty = $aTokens[$stackPtr]['code'] === T_VARIABLE;
        if ($bProperty && !PropertyHelper::isProperty($phpcsFile, $stackPtr)) {
            return;
        }
        $bTestMethod = false;
        foreach ($aTokens[$stackPtr]['conditions'] as $iScope => $iKind) {
            if (!isset(Tokens::OO_SCOPE_TOKENS[$iKind])) {
                continue;
            }
            if ($iKind !== T_CLASS) {
                return;
            }
            if (
                AttributeHelper::hasAttribute($phpcsFile, $stackPtr, '\Override')
                || DocCommentHelper::hasInheritdocAnnotation($phpcsFile, $stackPtr)
                || $this->HasContract($phpcsFile, $iScope, $stackPtr, $bProperty, $bTestMethod)
            ) {
                return;
            }
        }

        if ($bProperty) {
            $aProperty = $phpcsFile->getMemberProperties($stackPtr);
            $this->CheckTypedName($phpcsFile, $stackPtr, $aProperty['type']);
            return;
        }

        $sName = $phpcsFile->getDeclarationName($stackPtr);
        if ($sName === '' || (strncmp($sName, '__', 2) === 0 && $sName !== '__construct')) {
            return;
        }
        if (
            !$bTestMethod && $sName !== '__construct'
            && preg_match('/^\p{Lu}[\p{L}\p{N}]*$/uD', $sName) !== 1
        ) {
            $phpcsFile->addError('Use PascalCase for a custom function or method.', $stackPtr, 'PascalCase');
        }

        foreach ($phpcsFile->getMethodParameters($stackPtr) as $aParameter) {
            if (!$aParameter['variable_length']) {
                $this->CheckTypedName($phpcsFile, $aParameter['token'], $aParameter['type_hint']);
            }
        }
    }

    // Inspect declared contracts without loading or executing project code.
    /**
     * @param array<int, true> $aVisited
     * @throws \PHP_CodeSniffer\Exceptions\RuntimeException If token inspection fails.
     */
    private function HasContract(
        File $oFile,
        int $iScope,
        int $iPosition,
        bool $bProperty,
        bool &$bTestMethod,
        array $aVisited = []
    ): bool {
        if (isset($aVisited[$iScope])) {
            return false;
        }
        $aVisited[$iScope] = true;
        $aTokens = $oFile->getTokens();
        $sName = $bProperty ? $aTokens[$iPosition]['content'] : $oFile->getDeclarationName($iPosition);
        $iHeaderEnd = $aTokens[$iScope]['scope_opener'];
        $iStart = $oFile->findNext([T_EXTENDS, T_IMPLEMENTS], $iScope + 1, $iHeaderEnd);
        if ($iStart === false) {
            return false;
        }
        // PHPCS tokenizes qualified names as single tokens, including aliased interface lists.
        while (($iStart = $oFile->findNext(Tokens::NAME_TOKENS, $iStart + 1, $iHeaderEnd)) !== false) {
            $sContract = NamespaceHelper::resolveClassName($oFile, $aTokens[$iStart]['content'], $iScope);
            if (!$bProperty && strcasecmp($sContract, '\PHPUnit\Framework\TestCase') === 0) {
                if (in_array($sName, ['setUp', 'tearDown', 'setUpBeforeClass', 'tearDownAfterClass'], true)) {
                    return true;
                }
                $aMethod = $oFile->getMethodProperties($iPosition);
                $bTestMethod = str_starts_with($sName, 'test') && $aMethod['scope'] === 'public'
                    && !$aMethod['is_static'] && str_ends_with($oFile->getFilename(), 'Test.php');
            }
            if (class_exists($sContract, false) || interface_exists($sContract, false)) {
                $oContract = new \ReflectionClass($sContract);
                if ($bProperty) {
                    $sField = substr($sName, 1);
                    if ($oContract->hasProperty($sField) && !$oContract->getProperty($sField)->isPrivate()) {
                        return true;
                    }
                } elseif ($oContract->hasMethod($sName) && !$oContract->getMethod($sName)->isPrivate()) {
                    return true;
                }
            }
            foreach (ClassHelper::getAllClassPointers($oFile) as $iIndex) {
                if (strcasecmp(ClassHelper::getFullyQualifiedName($oFile, $iIndex), $sContract) !== 0) {
                    continue;
                }
                if ($this->HasContract($oFile, $iIndex, $iPosition, $bProperty, $bTestMethod, $aVisited)) {
                    return true;
                }
                $iMember = $aTokens[$iIndex]['scope_opener'];
                $iEnd = $aTokens[$iIndex]['scope_closer'];
                $iToken = $bProperty ? T_VARIABLE : T_FUNCTION;
                while (($iMember = $oFile->findNext($iToken, $iMember + 1, $iEnd)) !== false) {
                    if (ClassHelper::getClassPointer($oFile, $iMember) !== $iIndex) {
                        continue;
                    }
                    if ($bProperty) {
                        if (!PropertyHelper::isProperty($oFile, $iMember) || $aTokens[$iMember]['content'] !== $sName) {
                            continue;
                        }
                        $aMember = $oFile->getMemberProperties($iMember);
                    } else {
                        if (strcasecmp($oFile->getDeclarationName($iMember), $sName) !== 0) {
                            continue;
                        }
                        $aMember = $oFile->getMethodProperties($iMember);
                    }
                    if ($aMember['scope'] !== 'private') {
                        return true;
                    }
                }
            }
        }
        return false;
    }

    private function CheckTypedName(File $oFile, int $iPosition, string $sType): void
    {
        $sVariable = substr($oFile->getTokens()[$iPosition]['content'], 1);
        $aPrefixes = [
            'array' => 'a',
            'int' => 'i',
            'object' => 'o',
            'string' => 's',
            'bool' => 'b',
            'float' => 'f',
            'mixed' => '',
        ];
        if (!isset($aPrefixes[$sType]) || strlen($sVariable) === 1) {
            return;
        }
        if (preg_match('/^'.$aPrefixes[$sType].'\p{Lu}[\p{L}\p{N}]*$/uD', $sVariable) !== 1) {
            $oFile->addError('Check the type prefix and PascalCase name.', $iPosition, 'TypePrefix');
        }
    }
}
