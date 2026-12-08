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

require_once __DIR__ . '/InventorySyncCollector.php';
require_once __DIR__ . '/NetworkLookup.php';
require_once __DIR__ . '/NetworkIpSources.php';

/**
 * Resolve Cloud, LAN and optional TeemIP references before the Base uploads network inventory.
 *
 * Responsibilities:
 *  - Select the native source definition, build parent-scoped replica keys and resolve row references.
 *
 * Notes:
 *  - Standalone and TeemIP installations can require different address columns.
 */
abstract class NetworkInventoryCollector extends InventorySyncCollector
{
    protected const DEFINITION = '';
    protected const PARENT = '';
    protected const IDENTITY = '';

    protected static int $org;
    private static int $provider;
    protected static bool $ipam;
    /** @var array<string,int> Resolved IDs for this source and synchronization pass. */
    protected array $ids = [];
    /** @var list<string> CSV header for the current chunk. */
    private array $headers = [];

    /**
     * Bind the validated rows and the target's address representation for this source.
     *
     * @param list<array<string,mixed>> $rows Validated synchronization rows for this source.
     * @param string $source Scoped native synchronization source name.
     * @param int $org Native organization ID of the customer that owns the cloud resources.
     * @param int $provider Native organization ID of the IONOS provider.
     * @param bool $ipam True when the target uses TeemIP address references, false for literal addresses.
     * @param string|null $error Optional inventory failure that prevents staging these rows.
     * @return void
     */
    public static function configure(array $rows, string $source, int $org, int $provider, bool $ipam, ?string $error = null): void
    {
        self::$org = $org;
        self::$provider = $provider;
        self::$ipam = $ipam;
        parent::setSnapshot($rows, $source, $error);
    }

    /**
     * Select the definition for the installed standalone or TeemIP model.
     *
     * @return string Path to the packaged native source definition.
     */
    public function GetSynchroDataSourceDefinitionFile(): string
    {
        $variant = self::$ipam && static::IDENTITY === 'address' ? 'TeemIp' : '';
        return dirname(__DIR__) . '/json/' . static::DEFINITION . $variant . '.json';
    }

    /**
     * Build the immutable source key from the provider parent and local identity.
     *
     * @param array<string,mixed> $row Source column values indexed by attribute code.
     * @return string|null Parent key and local resource or address identity, separated by a slash.
     */
    protected function replicaKey(array $row): ?string
    {
        $identity = self::$ipam && static::IDENTITY === 'address' ? 'ipaddress_id' : static::IDENTITY;
        return $row[static::PARENT] . '/' . $row[$identity];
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
        $this->ids = [];
    }

    /**
     * Replace the provider keys with native IDs in the Base CSV's original column order.
     *
     * @param list<mixed> $aLineData Ordered Base CSV header or data cells, updated in place.
     * @param int $iLineIndex CSV row index. Zero identifies the header.
     * @return void
     * @throws \RuntimeException If the Cloud or a required native reference cannot be resolved.
     */
    protected function ProcessLineBeforeSynchro(&$aLineData, $iLineIndex): void
    {
        if ($iLineIndex === 0) {
            $this->headers = $aLineData;
            return;
        }
        $row = array_combine($this->headers, $aLineData);
        $path = explode('/', $row[static::PARENT]);
        $vdc = $path[0];
        $cloud = $this->ids[$vdc] ??= NetworkLookup::cloud(self::$org, self::$provider, $vdc);
        $this->resolveReferences($row, $cloud, $path);
        $aLineData = array_values($row);
    }

    /**
     * Replace provider references in the CSV row with the values required by its native source.
     *
     * @param array<string,mixed> $row Source row, updated in place with reconciled references.
     * @param int $cloud Native iTop ID of the owning Cloud.
     * @param list<string> $path Provider IDs from the VDC to the immediate parent.
     * @return void
     * @throws \RuntimeException If the concrete source cannot resolve a required parent or host.
     */
    abstract protected function resolveReferences(array &$row, int $cloud, array $path): void;

    /**
     * Resolve one provider resource of the given class within its owning Cloud and customer.
     *
     * @param string $class Native iTop resource class to query.
     * @param int $cloud Native iTop ID of the owning Cloud.
     * @param string $uuid Provider resource UUID.
     * @return int Native ID of the resource in its owning Cloud.
     * @throws \RuntimeException If the UUID is malformed or the resource cannot be uniquely identified.
     */
    protected function resource(string $class, int $cloud, string $uuid): int
    {
        if (!self::isVdcId($uuid)) {
            throw new RuntimeException("Invalid provider resource UUID for $class.");
        }
        $org = self::$org;
        return $this->ids["$class/$cloud/$uuid"] ??= NetworkLookup::id(
            "SELECT $class WHERE cloud_id = $cloud AND org_id = $org AND provider_resource_id = '$uuid'"
        );
    }

    /**
     * Resolve a numeric LAN identity within its owning Cloud and customer.
     *
     * @param int $cloud Native iTop ID of the owning Cloud.
     * @param string $lan Provider LAN number local to the owning VDC.
     * @return int Native CloudLan ID for this VDC-local LAN number.
     * @throws \RuntimeException If the LAN number is malformed or has no unique match in this Cloud.
     */
    protected function lan(int $cloud, string $lan): int
    {
        if (!preg_match('/^[1-9][0-9]*$/D', $lan)) {
            throw new RuntimeException('Invalid provider LAN number.');
        }
        $org = self::$org;
        return $this->ids["lan/$cloud/$lan"] ??= NetworkLookup::id(
            "SELECT CloudLan WHERE cloud_id = $cloud AND org_id = $org AND provider_resource_id = '$lan'"
        );
    }

    /**
     * Resolve a host in its public or Cloud-scoped address space on a TeemIP target.
     *
     * @param array<string,mixed> $row Source row, updated in place with reconciled references.
     * @param int $cloud Native iTop ID of the owning Cloud.
     * @param bool $private True for the VDC's private address space, false for public addressing.
     * @param string $field Row attribute holding the host address to resolve.
     * @return void
     * @throws \RuntimeException If a supplied address has no unique eligible native host.
     */
    protected function resolveHost(array &$row, int $cloud, bool $private, string $field = 'ipaddress_id'): void
    {
        if (isset($row[$field])) {
            $host = $row[$field];
            $key = 'ip/' . $cloud . '/' . (int) $private . '/' . $host;
            $row[$field] = $this->ids[$key] ??= NetworkIpSources::hostId($cloud, $host, $private);
        }
    }
}
