<?php

/**
 * Map complete per-VDC LAN lists to the native synchronization columns for CloudLan.
 *
 * @copyright   Copyright (C) 2026 Björn Rudner
 * @license     https://www.gnu.org/licenses/gpl-3.0.en.html
 */

declare(strict_types=1);

namespace BR\IonosCloud\Collector;

use RuntimeException;

require_once __DIR__.'/VdcChildScopes.php';

/**
 * Map complete per-VDC LAN lists to the native synchronization columns for CloudLan.
 *
 * Responsibilities:
 * - Map LAN properties and use a consistent display name when the provider omits one.
 *
 * Notes:
 * - The Cloud external key is the VDC UUID. The LAN number is local to that VDC.
 *
 * @since 0.1.0
 */
final class LanSync
{
    /**
     * Return the provider's LAN name or the same fallback for every use of this LAN.
     *
     * @param string $sId LAN number used in the fallback label.
     * @param string $sName Display name reported by IONOS, possibly blank.
     * @return string Reported name, or LAN followed by the local LAN number if the name is blank.
     */
    public static function DisplayName(string $sId, string $sName): string
    {
        return trim($sName) === '' ? 'LAN '.$sId : $sName;
    }

    /**
     * Use the owning VDC's source UUID for the Cloud external key and its resolved customer for org_id.
     *
     * @param array<string,mixed> $aReport Compute inventory with one LAN collection per observed VDC.
     * @param list<array<string,mixed>> $aVdcs Validated VDC synchronization rows from the same inventory.
     * @param PrivateCrossConnectInventory|null $connections Enabled PCC source from the same run.
     * @param callable(string):void|null $reportError Report ambiguous membership while preserving the previous value.
     * @return list<array<string,string|int|null>> LAN rows ready for the Base CSV writer.
     * @throws \RuntimeException A LAN list or identity is invalid, or PCC membership is ambiguous and no reporter is
     *     supplied.
     */
    public static function Rows(
        array $aReport,
        array $aVdcs,
        ?PrivateCrossConnectInventory $connections = null,
        ?callable $reportError = null
    ): array {
        $collections = VdcChildScopes::Items($aReport, $aVdcs, 'lans');
        $rows = [];
        foreach ($aVdcs as $vdc) {
            $cloud = $vdc['provider_resource_id'];
            $seen = [];
            foreach ($collections[$cloud] as $item) {
                $id = $item['id'] ?? null;
                $name = $item['attributes']['name'] ?? '';
                $public = $item['attributes']['public'] ?? null;
                if (
                    !is_string($id) || trim($id) === '' || isset($seen[$id]) || !is_string($name) || !is_bool($public)
                ) {
                    throw new RuntimeException('An IONOS LAN has an invalid or duplicate ID, name or public flag.');
                }
                $seen[$id] = true;
                $row = [
                    'primary_key' => $cloud.'/'.$id,
                    'cloud_id' => $cloud,
                    'provider_resource_id' => $id,
                    'name' => self::DisplayName($id, $name),
                    'org_id' => $vdc['org_id'],
                    'public' => $public ? '1' : '0',
                    'status' => 'production',
                ];
                if ($connections !== null) {
                    try {
                        $row['cross_connect_id'] = $connections->Membership($row['primary_key'], $item['attributes']);
                    } catch (RuntimeException $error) {
                        if ($reportError === null) {
                            throw $error;
                        }
                        $reportError($error->getMessage());
                        $row['cross_connect_id'] = null;
                    }
                }
                $rows[] = $row;
            }
        }
        return $rows;
    }
}
