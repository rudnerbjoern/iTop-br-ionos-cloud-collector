<?php

/**
 * Identify existing iTop synchronization sources for the configured IONOS scope.
 *
 * @copyright   Copyright (C) 2026 Björn Rudner
 * @license     https://www.gnu.org/licenses/gpl-3.0.en.html
 */

declare(strict_types=1);

namespace BR\IonosCloud\Collector;

use RuntimeException;

require_once __DIR__.'/CheckedTargetRead.php';

/**
 * Catalog of existing native sources in the current synchronization scope.
 *
 * Responsibilities:
 * - Read existing native source names and identify the parents of per-resource sources.
 *
 * Notes:
 * - Lookups use the complete source name in its configured scope.
 *
 * @since 0.3.0
 */
final class SourceDefinitions
{
    /** Default parent key in existing per-resource native source names. */
    public const UUID_PATTERN = '[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}';

    /** @var array<string,true> Source metadata read once from the configured iTop target. */
    private static array $aExisting = [];

    /**
     * Discover ordinary and per-parent definitions without creating sources or reading CI inventory.
     *
     * @param CheckedTargetRead $read Validated iTop query reader for source metadata.
     * @param string $sScope Organization and provider scope, optionally qualified by contract.
     * @return void
     * @throws RuntimeException If the scope is malformed or the native source metadata cannot be read completely.
     */
    public static function Load(CheckedTargetRead $read, string $sScope): void
    {
        if (!preg_match('/^org [1-9][0-9]* - provider [1-9][0-9]*(?: - contract [0-9]+)?$/D', $sScope)) {
            throw new RuntimeException('Invalid IONOS source scope.');
        }
        $rows = $read->Objects('SynchroDataSource', "SELECT SynchroDataSource WHERE name LIKE 'IONOS % - $sScope'"
            ." OR name LIKE 'IONOS % - $sScope - VDC %'", ['name']);
        self::$aExisting = array_fill_keys(array_column($rows, 'name'), true);
    }

    /**
     * Test the complete native name, including any parent identity.
     *
     * @param string $sName Complete iTop source name for this collector scope.
     * @return bool True if the native source was present in the last metadata read.
     */
    public static function Exists(string $sName): bool
    {
        return isset(self::$aExisting[$sName]);
    }

    /**
     * Extract the parent or owner identifiers named by existing per-parent synchronization sources.
     *
     * @param string $sPrefix Exact portion of the source name before the identifier.
     * @param string $sSuffix Optional exact portion of the source name after the identifier.
     * @param string $sIdPattern Trusted parent or owner key pattern declared by the collector.
     * @return list<string> Parent identities from existing definitions matching this exact source and scope.
     */
    public static function ParentIds(
        string $sPrefix,
        string $sSuffix = '',
        string $sIdPattern = self::UUID_PATTERN
    ): array {
        $pattern = '/^'.preg_quote($sPrefix, '/').'('.$sIdPattern.')'
            .preg_quote($sSuffix, '/').'$/D';
        $ids = [];
        foreach (array_keys(self::$aExisting) as $name) {
            if (preg_match($pattern, $name, $match)) {
                $ids[] = $match[1];
            }
        }
        return $ids;
    }
}
