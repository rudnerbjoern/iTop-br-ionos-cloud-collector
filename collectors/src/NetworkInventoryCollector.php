<?php

/**
 * Resolve Cloud, LAN and optional TeemIP references before the Base uploads network inventory.
 *
 * @copyright   Copyright (C) 2026 Björn Rudner
 * @license     https://www.gnu.org/licenses/gpl-3.0.en.html
 */

declare(strict_types=1);

namespace BR\IonosCloud\Collector;

use RuntimeException;

require_once __DIR__.'/InventorySyncCollector.php';
require_once __DIR__.'/NetworkLookup.php';
require_once __DIR__.'/NetworkIpSources.php';

/**
 * Resolve Cloud, LAN and optional TeemIP references before the Base uploads network inventory.
 *
 * Responsibilities:
 * - Select the native source definition, build parent-scoped replica keys and resolve row references.
 *
 * Notes:
 * - Standalone and TeemIP installations can require different address columns.
 *
 * @since 0.3.0
 */
abstract class NetworkInventoryCollector extends InventorySyncCollector
{
    protected const DEFINITION = '';
    /** @var string */
    protected const PARENT = '';
    protected const IDENTITY = '';

    protected static int $iOrg;
    private static int $iProvider;
    protected static bool $bIpam;
    /** @var array<string,int> Resolved IDs for this source and synchronization pass. */
    protected array $aIds = [];
    /** @var list<string> CSV header for the current chunk. */
    private array $aHeaders = [];

    /**
     * Bind the validated rows and the target's address representation for this source.
     *
     * @param list<array<string,mixed>> $aRows Validated synchronization rows for this source.
     * @param string $sSource Scoped native synchronization source name.
     * @param int $iOrg Native organization ID of the customer that owns the cloud resources.
     * @param int $iProvider Native organization ID of the IONOS provider.
     * @param bool $bIpam True when the target uses TeemIP address references, false for literal addresses.
     * @param string|null $error Optional inventory failure that prevents staging these rows.
     * @return void
     * @throws \RuntimeException If a source name or inventory snapshot is invalid.
     */
    public static function Configure(
        array $aRows,
        string $sSource,
        int $iOrg,
        int $iProvider,
        bool $bIpam,
        ?string $error = null
    ): void {
        self::$iOrg = $iOrg;
        self::$iProvider = $iProvider;
        self::$bIpam = $bIpam;
        parent::SetSnapshot($aRows, $sSource, $error);
    }

    /**
     * Select the definition for the installed standalone or TeemIP model.
     *
     * @return string Path to the packaged native source definition.
     */
    public function GetSynchroDataSourceDefinitionFile(): string
    {
        $variant = self::$bIpam && static::IDENTITY === 'address' ? 'TeemIp' : '';
        return dirname(__DIR__).'/json/'.static::DEFINITION.$variant.'.json';
    }

    /**
     * Build the immutable source key from the provider parent and local identity.
     *
     * @param array<string,mixed> $aRow Source column values indexed by attribute code.
     * @return string|null Parent key and local resource or address identity, separated by a slash.
     */
    protected function ReplicaKey(array $aRow): ?string
    {
        $identity = self::$bIpam && static::IDENTITY === 'address' ? 'ipaddress_id' : static::IDENTITY;
        return $aRow[static::PARENT].'/'.$aRow[$identity];
    }

    /**
     * Upstream sources synchronize before the Base resolves these references.
     *
     * @return bool True to process CSV references before native synchronization.
     */
    protected function MustProcessBeforeSynchro(): bool
    {
        return true;
    }

    /**
     * Refresh reference data after the prerequisite sources have run.
     *
     * @return void
     */
    protected function InitProcessBeforeSynchro(): void
    {
        $this->aIds = [];
    }

    /**
     * Replace the provider keys with native IDs in the Base CSV's original column order.
     *
     * @param array<int,mixed> $aLineData Ordered Base CSV header or data cells, updated in place.
     * @param int $iLineIndex CSV row index. Zero identifies the header.
     * @return void
     * @throws \RuntimeException If the Cloud or a required native reference cannot be resolved.
     */
    protected function ProcessLineBeforeSynchro(&$aLineData, $iLineIndex): void
    {
        if ($iLineIndex === 0) {
            $this->aHeaders = array_values($aLineData);
            return;
        }
        $row = array_combine($this->aHeaders, $aLineData);
        $path = explode('/', $row[static::PARENT]);
        $vdc = $path[0];
        $cloud = $this->aIds[$vdc] ??= NetworkLookup::Cloud(self::$iOrg, self::$iProvider, $vdc);
        $this->ResolveReferences($row, $cloud, $path);
        $aLineData = array_values($row);
    }

    /**
     * Replace provider references in the CSV row with the values required by its native source.
     *
     * @param array<string,mixed> $aRow Source row, updated in place with reconciled references.
     * @param int $iCloud Native iTop ID of the owning Cloud.
     * @param list<string> $aPath Provider IDs from the VDC to the immediate parent.
     * @return void
     * @throws \RuntimeException If the concrete source cannot resolve a required parent or host.
     */
    abstract protected function ResolveReferences(array &$aRow, int $iCloud, array $aPath): void;

    /**
     * Resolve one provider resource of the given class within its owning Cloud and customer.
     *
     * @param string $sClass Native iTop resource class to query.
     * @param int $iCloud Native iTop ID of the owning Cloud.
     * @param string $sUuid Provider resource UUID.
     * @return int Native ID of the resource in its owning Cloud.
     * @throws \RuntimeException If the UUID is malformed or the resource cannot be uniquely identified.
     */
    protected function Resource(string $sClass, int $iCloud, string $sUuid): int
    {
        if (!self::IsVdcId($sUuid)) {
            throw new RuntimeException("Invalid provider resource UUID for $sClass.");
        }
        $org = self::$iOrg;
        return $this->aIds["$sClass/$iCloud/$sUuid"] ??= NetworkLookup::Id(
            "SELECT $sClass WHERE cloud_id = $iCloud AND org_id = $org AND provider_resource_id = '$sUuid'"
        );
    }

    /**
     * Resolve a numeric LAN identity within its owning Cloud and customer.
     *
     * @param int $iCloud Native iTop ID of the owning Cloud.
     * @param string $sLan Provider LAN number local to the owning VDC.
     * @return int Native CloudLan ID for this VDC-local LAN number.
     * @throws \RuntimeException If the LAN number is malformed or has no unique match in this Cloud.
     */
    protected function Lan(int $iCloud, string $sLan): int
    {
        if (!preg_match('/^[1-9][0-9]*$/D', $sLan)) {
            throw new RuntimeException('Invalid provider LAN number.');
        }
        $org = self::$iOrg;
        return $this->aIds["lan/$iCloud/$sLan"] ??= NetworkLookup::Id(
            "SELECT CloudLan WHERE cloud_id = $iCloud AND org_id = $org AND provider_resource_id = '$sLan'"
        );
    }

    /**
     * Resolve a host in its public or Cloud-scoped address space on a TeemIP target.
     *
     * @param array<string,mixed> $aRow Source row, updated in place with reconciled references.
     * @param int $iCloud Native iTop ID of the owning Cloud.
     * @param bool $bPrivate True for the VDC's private address space, false for public addressing.
     * @param string $sField Row attribute holding the host address to resolve.
     * @return void
     * @throws \RuntimeException If a supplied address has no unique eligible native host.
     */
    protected function ResolveHost(array &$aRow, int $iCloud, bool $bPrivate, string $sField = 'ipaddress_id'): void
    {
        if (isset($aRow[$sField])) {
            $host = $aRow[$sField];
            $key = 'ip/'.$iCloud.'/'.(int) $bPrivate.'/'.$host;
            $aRow[$sField] = $this->aIds[$key] ??= NetworkIpSources::HostId($iCloud, $host, $bPrivate);
        }
    }
}
