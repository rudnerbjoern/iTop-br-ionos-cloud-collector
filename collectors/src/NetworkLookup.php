<?php

declare(strict_types=1);

namespace BR\IonosCloud\Collector;

use LookupTable;
use RuntimeException;

/** Resolve a single native reference using the Base lookup and the target's object IDs. */
final class NetworkLookup extends LookupTable
{
    /** Require exactly one native parent for an incoming reference. */
    public static function id(string $oql): int
    {
        $id = self::value($oql, 'id');
        if ($id === null || $id <= 0) {
            throw new RuntimeException("Cannot resolve a unique network reference for $oql.");
        }
        return $id;
    }

    /** Return the selected integer attribute from at most one target using the Base lookup. */
    public static function value(string $oql, string $attribute): ?int
    {
        $table = new self($oql, ['id'], true, false, $attribute);
        if (count($table->aData) > 1) {
            throw new RuntimeException("Ambiguous network reference for $oql.");
        }
        if ($table->aData === []) {
            return null;
        }
        return (int) reset($table->aData);
    }

    /** Find a VDC by provider resource ID inside its customer and provider scope. */
    public static function cloud(int $org, int $provider, string $uuid): int
    {
        if (!preg_match('/^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/iD', $uuid)) {
            throw new RuntimeException('Invalid VDC UUID in network inventory.');
        }
        return self::id("SELECT Cloud WHERE org_id = $org AND provider_id = $provider AND provider_resource_id = '$uuid'");
    }
}
