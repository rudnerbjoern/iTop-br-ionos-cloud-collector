<?php

/**
 * Grant synchronization authority only to a complete, unbounded Base core/get result.
 *
 * @copyright   Copyright (C) 2026 Björn Rudner
 * @license     https://www.gnu.org/licenses/gpl-3.0.en.html
 */

declare(strict_types=1);

namespace BR\IonosCloud\Collector;

use Closure;
use RuntimeException;
use Throwable;

/**
 * Validation of native iTop query results.
 *
 * Responsibilities:
 * - Validate native query results and extract positive iTop object IDs.
 *
 * Notes:
 * - A lookup requiring one ID must return exactly one verified object.
 *
 * @since 0.3.0
 */
final class CheckedTargetRead
{
    /**
     * Bind the native query transport used for checked iTop lookups.
     *
     * @param Closure(string,string,string,int):mixed $get Base-compatible lookup accepting class, OQL, output fields
     *     and limit.
     * @return void
     */
    public function __construct(private readonly Closure $get)
    {
    }

    /**
     * Index validated objects by their positive native IDs.
     * The server reports the count independently of its serialized object map.
     *
     * @param string $sClass Native iTop class requested from the target.
     * @param string $sQuery OQL membership query passed to the target.
     * @param list<string> $aFields Required output attribute codes. An empty list requests IDs only.
     * @return array<int,array<array-key, mixed>> Field values indexed by native ID.
     * @throws \RuntimeException The target lookup fails, returns partial or malformed results, or disagrees with the
     *     reported count.
     */
    public function Objects(string $sClass, string $sQuery, array $aFields = []): array
    {
        try {
            $response = ($this->get)($sClass, $sQuery, implode(',', $aFields ?: ['id']), 0);
        } catch (Throwable) {
            throw new RuntimeException("Cannot read $sClass from iTop.");
        }
        $message = $response['message'] ?? null;
        if (
            !is_array($response) || ($response['code'] ?? null) !== 0 || !is_string($message)
            || !preg_match('/^Found: (0|[1-9][0-9]*)$/D', $message, $count)
            || !array_key_exists('objects', $response)
        ) {
            throw new RuntimeException("Incomplete $sClass lookup from iTop.");
        }
        $objects = $response['objects'];
        if ($objects === null && $count[1] === '0') {
            return [];
        }
        if (!is_array($objects) || (string) count($objects) !== $count[1]) {
            throw new RuntimeException("Mismatched $sClass lookup count from iTop.");
        }
        $rows = [];
        foreach ($objects as $key => $object) {
            if (
                !is_string($key) || !str_starts_with($key, "$sClass::")
                || !is_array($object) || ($object['code'] ?? null) !== 0 || ($object['class'] ?? null) !== $sClass
            ) {
                throw new RuntimeException("Invalid $sClass lookup object from iTop.");
            }
            $id = self::Id(substr($key, strlen($sClass) + 2));
            if (!array_key_exists('key', $object) || self::Id($object['key']) !== $id) {
                throw new RuntimeException("Mismatched $sClass lookup ID from iTop.");
            }
            $values = $object['fields'] ?? null;
            if (!is_array($values) || array_diff_key(array_flip($aFields), $values) || isset($rows[$id])) {
                throw new RuntimeException("Missing or repeated $sClass lookup fields from iTop.");
            }
            $rows[$id] = $values;
        }
        return $rows;
    }

    /**
     * Require a single verified target after a successfully completed lookup.
     *
     * @param string $sClass Native iTop class requested from the target.
     * @param string $sQuery OQL membership query passed to the target.
     * @param string $sDescription Name of the expected target used in lookup diagnostics.
     * @return int Positive native ID of the single matching record.
     * @throws \RuntimeException The lookup is incomplete or returns a number of matches other than one.
     */
    public function UniqueId(string $sClass, string $sQuery, string $sDescription): int
    {
        $objects = $this->Objects($sClass, $sQuery);
        if (count($objects) !== 1) {
            throw new RuntimeException("Cannot resolve a unique $sDescription (".count($objects).' candidates).');
        }
        return array_key_first($objects);
    }

    /**
     * Validate and normalize the representation of a native object key.
     *
     * @param mixed $Value Raw native ID returned by iTop.
     * @param bool $bAllowEmpty Allow null, an empty string, zero or "0" to represent an unassigned key.
     * @return int Positive native ID, or zero for an explicitly allowed empty key.
     * @throws \RuntimeException The input cannot represent a positive native ID and does not qualify as an allowed
     *     empty value.
     */
    public static function Id(mixed $Value, bool $bAllowEmpty = false): int
    {
        if ($bAllowEmpty && in_array($Value, [null, '', 0, '0'], true)) {
            return 0;
        }
        if (
            (!is_int($Value) && !is_string($Value))
            || !preg_match('/^[1-9][0-9]*$/D', (string) $Value) || (string) (int) $Value !== (string) $Value
        ) {
            throw new RuntimeException('Invalid native ID in iTop lookup.');
        }
        return (int) $Value;
    }
}
