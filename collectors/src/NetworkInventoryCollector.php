<?php

declare(strict_types=1);

namespace BR\IonosCloud\Collector;

use RuntimeException;

require_once __DIR__ . '/InventorySyncCollector.php';
require_once __DIR__ . '/NetworkLookup.php';
require_once __DIR__ . '/NetworkIpSources.php';

/** Resolve Cloud, LAN and optional TeemIP references before the Base uploads network inventory. */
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

    /** Bind the validated rows and the target's address representation for this source. */
    public static function configure(array $rows, string $source, int $org, int $provider, bool $ipam, ?string $error = null): void
    {
        self::$org = $org;
        self::$provider = $provider;
        self::$ipam = $ipam;
        parent::setSnapshot($rows, $source, $error);
    }

    /** Select the definition for the installed standalone or TeemIP model. */
    public function GetSynchroDataSourceDefinitionFile(): string
    {
        $variant = self::$ipam && static::IDENTITY === 'address' ? 'TeemIp' : '';
        return dirname(__DIR__) . '/json/' . static::DEFINITION . $variant . '.json';
    }

    /** Build the immutable source key from the provider parent and local identity. */
    protected function replicaKey(array $row): ?string
    {
        $identity = self::$ipam && static::IDENTITY === 'address' ? 'ipaddress_id' : static::IDENTITY;
        return $row[static::PARENT] . '/' . $row[$identity];
    }

    /** Upstream sources synchronize before the Base resolves these references. */
    protected function MustProcessBeforeSynchro(): bool
    {
        return true;
    }

    /** Refresh reference data after the prerequisite sources have run. */
    protected function InitProcessBeforeSynchro(): void
    {
        $this->ids = [];
    }

    /** Replace the provider keys with native IDs in the Base CSV's original column order. */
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

    /** @param list<string> $path Provider IDs from the VDC to the immediate parent. */
    abstract protected function resolveReferences(array &$row, int $cloud, array $path): void;

    /** Resolve one provider resource of the given class within its owning Cloud and customer. */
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

    /** Resolve a numeric LAN identity within its owning Cloud and customer. */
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

    /** Resolve a host in its public or Cloud-scoped address space on a TeemIP target. */
    protected function resolveHost(array &$row, int $cloud, bool $private, string $field = 'ipaddress_id'): void
    {
        if (isset($row[$field])) {
            $host = $row[$field];
            $key = 'ip/' . $cloud . '/' . (int) $private . '/' . $host;
            $row[$field] = $this->ids[$key] ??= NetworkIpSources::hostId($cloud, $host, $private);
        }
    }
}
