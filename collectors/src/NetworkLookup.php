<?php

/**
 * Resolve a single native reference using the Base lookup and the target's object IDs.
 *
 * @copyright   Copyright (C) 2026 Björn Rudner
 * @license     https://www.gnu.org/licenses/gpl-3.0.en.html
 */

declare(strict_types=1);

namespace BR\IonosCloud\Collector;

use LookupTable;
use RuntimeException;

/**
 * Native target lookups for network inventory.
 *
 * Responsibilities:
 * - Resolve scoped Cloud and network references from native query results.
 *
 * Notes:
 * - A required parent must resolve to exactly one positive iTop ID.
 *
 * @since 0.3.0
 */
final class NetworkLookup extends LookupTable
{
    /**
     * Require exactly one native parent for an incoming reference.
     *
     * @param string $sOql OQL query selecting the required network reference.
     * @return int Unique positive native object ID.
     * @throws \RuntimeException If the lookup has no unique positive ID.
     */
    public static function Id(string $sOql): int
    {
        $id = self::Value($sOql, 'id');
        if ($id === null || $id <= 0) {
            throw new RuntimeException("Cannot resolve a unique network reference for $sOql.");
        }
        return $id;
    }

    /**
     * Return the selected integer attribute from at most one target using the Base lookup.
     *
     * @param string $sOql OQL query selecting the required network reference.
     * @param string $sAttribute Integer attribute to read from the matching object.
     * @return int|null Requested integer field, or null if the query matches no object.
     * @throws \RuntimeException If more than one object matches.
     */
    public static function Value(string $sOql, string $sAttribute): ?int
    {
        $table = new self($sOql, ['id'], true, false, $sAttribute);
        if (count($table->aData) > 1) {
            throw new RuntimeException("Ambiguous network reference for $sOql.");
        }
        if ($table->aData === []) {
            return null;
        }
        return (int) reset($table->aData);
    }

    /**
     * Find a VDC by provider resource ID inside its customer and provider scope.
     *
     * @param int $iOrg Native organization ID of the customer that owns the cloud resources.
     * @param int $iProvider Native organization ID of the IONOS provider.
     * @param string $sUuid Provider resource UUID.
     * @return int Unique native Cloud ID.
     * @throws \RuntimeException If the VDC UUID is invalid or the native lookup has no unique match.
     */
    public static function Cloud(int $iOrg, int $iProvider, string $sUuid): int
    {
        if (!preg_match('/^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/iD', $sUuid)) {
            throw new RuntimeException('Invalid VDC UUID in network inventory.');
        }
        return self::Id(
            "SELECT Cloud WHERE org_id = $iOrg AND provider_id = $iProvider AND provider_resource_id = '$sUuid'"
        );
    }
}
