<?php

/**
 * Build native iTop core/get responses for the offline collector tests.
 *
 * @copyright   Copyright (C) 2026 Björn Rudner
 * @license     https://www.gnu.org/licenses/gpl-3.0.en.html
 */

declare(strict_types=1);

namespace BR\IonosCloud\Collector\Tests\Support;

/**
 * Build native iTop core/get responses for the offline collector tests.
 *
 * @since 0.3.0
 */
final class RestResponse
{
    /**
     * Return a counted core/get reply, including the native empty-result representation.
     *
     * @param array<int,array<string,mixed>> $aRows Requested fields indexed by iTop object ID.
     * @return array{code:int,message:string,objects:array<string,mixed>|null}
     */
    public static function Rows(string $sClass, array $aRows): array
    {
        $objects = [];
        foreach ($aRows as $id => $fields) {
            $objects += self::One($sClass, $id, $fields)['objects'];
        }
        return ['code' => 0, 'message' => 'Found: '.count($objects), 'objects' => $objects ?: null];
    }

    /**
     * Return a successful reply containing a single iTop object.
     *
     * @param array<string,mixed> $aFields Requested output fields.
     * @return array{code:int,objects:array<string,array<string,mixed>>}
     */
    public static function One(string $sClass, int $iId, array $aFields = []): array
    {
        return ['code' => 0, 'objects' => ["$sClass::$iId" => [
            'class' => $sClass, 'key' => (string) $iId, 'code' => 0, 'fields' => $aFields,
        ]]];
    }
}
