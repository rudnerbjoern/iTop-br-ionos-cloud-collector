<?php

declare(strict_types=1);

namespace BR\IonosCloud\Collector;

use Closure;
use RuntimeException;
use Throwable;

/** Grant synchronization authority only to a complete, unbounded Base core/get result. */
final class CheckedTargetRead
{
    public function __construct(private readonly Closure $get)
    {
    }

    /**
     * Index validated objects by their positive native IDs.
     * The server reports the count independently of its serialized object map.
     *
     * @param list<string> $fields Required output attribute codes.
     * @return array<int,array> Field values indexed by native ID.
     */
    public function objects(string $class, string $query, array $fields = []): array
    {
        try {
            $response = ($this->get)($class, $query, implode(',', $fields ?: ['id']), 0);
        } catch (Throwable) {
            throw new RuntimeException("Cannot read $class from iTop.");
        }
        $message = $response['message'] ?? null;
        if (!is_array($response) || ($response['code'] ?? null) !== 0 || !is_string($message)
            || !preg_match('/^Found: (0|[1-9][0-9]*)$/D', $message, $count)
            || !array_key_exists('objects', $response)) {
            throw new RuntimeException("Incomplete $class lookup from iTop.");
        }
        $objects = $response['objects'];
        if ($objects === null && $count[1] === '0') {
            return [];
        }
        if (!is_array($objects) || (string) count($objects) !== $count[1]) {
            throw new RuntimeException("Mismatched $class lookup count from iTop.");
        }
        $rows = [];
        foreach ($objects as $key => $object) {
            if (!is_string($key) || !str_starts_with($key, "$class::")
                || !is_array($object) || ($object['code'] ?? null) !== 0 || ($object['class'] ?? null) !== $class) {
                throw new RuntimeException("Invalid $class lookup object from iTop.");
            }
            $id = self::id(substr($key, strlen($class) + 2));
            if (!array_key_exists('key', $object) || self::id($object['key']) !== $id) {
                throw new RuntimeException("Mismatched $class lookup ID from iTop.");
            }
            $values = $object['fields'] ?? null;
            if (!is_array($values) || array_diff_key(array_flip($fields), $values) || isset($rows[$id])) {
                throw new RuntimeException("Missing or repeated $class lookup fields from iTop.");
            }
            $rows[$id] = $values;
        }
        return $rows;
    }

    /** Require a single verified target after a successfully completed lookup. */
    public function uniqueId(string $class, string $query, string $description): int
    {
        $objects = $this->objects($class, $query);
        if (count($objects) !== 1) {
            throw new RuntimeException("Cannot resolve a unique $description (" . count($objects) . ' candidates).');
        }
        return array_key_first($objects);
    }

    /** Validate and normalize the representation of a native object key. */
    public static function id(mixed $value, bool $allowEmpty = false): int
    {
        if ($allowEmpty && in_array($value, [null, '', 0, '0'], true)) {
            return 0;
        }
        if ((!is_int($value) && !is_string($value))
            || !preg_match('/^[1-9][0-9]*$/D', (string) $value) || (string) (int) $value !== (string) $value) {
            throw new RuntimeException('Invalid native ID in iTop lookup.');
        }
        return (int) $value;
    }
}
