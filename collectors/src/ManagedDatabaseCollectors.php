<?php

/**
 * Project one managed service, its logical engine and its reported database.
 *
 * @copyright   Copyright (C) 2026 Björn Rudner
 * @license     https://www.gnu.org/licenses/gpl-3.0.en.html
 */

declare(strict_types=1);

namespace BR\IonosCloud\Collector {
    use IgnoredRowException;
    use RuntimeException;

    require_once __DIR__ . '/InventorySyncCollector.php';
    require_once __DIR__ . '/NetworkLookup.php';
    require_once __DIR__ . '/TeemIpHostQueries.php';
    require_once __DIR__ . '/VmInventory.php';
    require_once __DIR__ . '/NicSync.php';

    /**
     * Engine-specific source configuration for managed database inventories.
     *
     * Responsibilities:
     *  - Bind each engine's observed services, hosted servers and supported database names to their sources.
     *
     * Notes:
     *  - The address organization and installed bridge determine which endpoint reference can be submitted.
     */
    abstract class ManagedDatabaseSources
    {
        protected const COLLECTORS = [];

        /**
         * Bind the observed services, hosted engines and database names to this engine's enabled sources.
         *
         * @param list<array> $services Validated cluster observations for this engine.
         * @param string $scope Organization and provider scope appended to native source names.
         * @param int $org Native organization ID of the customer that owns the cloud resources.
         * @param int $provider Native organization ID of the IONOS provider.
         * @param bool $ipam True when the target uses TeemIP address references, false for literal addresses.
         * @param int $ipOrg Native organization ID that owns the TeemIP addresses.
         * @param array<string,string> $enabled Configured launch flags indexed by collector name.
         * @return void
         */
        public static function setContext(array $services, string $scope, int $org, int $provider, bool $ipam, int $ipOrg, array $enabled): void
        {
            $rows = ['services' => [], 'engines' => [], 'databases' => []];
            $addressField = $ipam ? 'ipaddress_id' : 'address';
            foreach ($services as $service) {
                $id = $service['provider_resource_id'];
                $connection = $service['connection'];
                $host = $connection['address'] ?? null;
                if ($ipam && $host !== null) {
                    $source = str_contains($host, ':') ? 'BRIonosNatIpv6Collector' : 'BRIonosNatIpv4Collector';
                    if (($enabled[$source] ?? 'no') !== 'yes') {
                        $host = null;
                    }
                }
                $lan = ($enabled['BRIonosLanCollector'] ?? 'no') === 'yes' ? ($connection['lan_id'] ?? null) : null;
                $cloud = $lan !== null || ($ipam && $host !== null) ? ($connection['cloud_id'] ?? null) : null;
                $rows['services'][] = ['primary_key' => $id, 'provider_resource_id' => $id, 'name' => $service['name'],
                    'org_id' => $org, 'provider_id' => $provider, 'engine' => $service['engine'], 'status' => 'production',
                    'dns_name' => $service['dns_name'] ?? null, 'location_id' => $service['location'], 'ionos_database_version' => $service['version'],
                    'ionos_instance_count' => $service['instances'],
                    'backup_location' => $service['backup_location'] ?? null,
                    'backup_retention_days' => $service['backup_retention_days'] ?? null,
                    'snapshot_hours_utc' => $service['snapshot_hours_utc'] ?? null,
                    'cloud_lan_id' => $cloud === null ? null : $cloud . '/' . ($lan ?? ''),
                    $addressField => $host];
                $rows['engines'][] = ['primary_key' => $id, 'system_id' => $id, 'org_id' => $org, 'name' => $service['engine'],
                    'status' => 'active', 'software_id' => ($enabled['BRIonosDatabaseSoftwareCollector'] ?? 'no') === 'yes'
                        && \BRIonosDatabaseSoftwareCollector::hasVendor(static::ENGINE) ? $service['version'] : null];
                foreach ($service['databases'] ?? [] as $database) {
                    // Keep the case-sensitive database name within the native replica key limit.
                    $key = $id . '/' . hash('sha256', $database['id']);
                    $rows['databases'][] = ['primary_key' => $key, 'org_id' => $org, 'dbserver_id' => $id,
                        'name' => $database['name']];
                }
            }
            foreach (static::COLLECTORS as $label => $class) {
                $name = 'IONOS ' . static::ENGINE . " $label - $scope";
                $class::configure($rows[$label], $name, $org, $provider, $ipam, $ipOrg);
                if ($label === 'databases' && $services !== []) {
                    // A cluster may omit its provisioned database name. Only positive schema observations are usable.
                    $class::withholdEmptyLoad();
                }
            }
        }

        /**
         * Report an unavailable optional reference while preserving the other observed attributes.
         *
         * @param string $engine Database engine name reported for the cluster.
         * @param string $key Replica key identifying the affected observation.
         * @param string $reason Reason the observed reference could not be used.
         * @return void
         */
        public static function reportReference(string $engine, string $key, string $reason): void
        {
            SourceFailures::report("IONOS $engine $key: $reason");
        }
    }

    /**
     * Register the MariaDB sources for one customer and provider.
     *
     * Responsibilities:
     *  - Bind MariaDB inventory to its service and DBServer collectors and its schema collector.
     *
     * Notes:
     *  - The schema source receives the database name observed on its MariaDB cluster.
     */
    final class MariaDbSources extends ManagedDatabaseSources
    {
        public const ENGINE = 'MariaDB';
        protected const COLLECTORS = [
            'services' => \BRIonosMariaDbServiceCollector::class,
            'engines' => \BRIonosMariaDbServerCollector::class,
            'databases' => \BRIonosMariaDbSchemaCollector::class,
        ];
    }

    /**
     * Register the PostgreSQL sources for one customer and provider.
     *
     * Responsibilities:
     *  - Bind PostgreSQL inventory to its service and DBServer collectors and its schema collector.
     *
     * Notes:
     *  - The schema source receives the database name observed on its PostgreSQL cluster.
     */
    final class PostgreSqlSources extends ManagedDatabaseSources
    {
        public const ENGINE = 'PostgreSQL';
        protected const COLLECTORS = [
            'services' => \BRIonosPostgreSqlServiceCollector::class,
            'engines' => \BRIonosPostgreSqlServerCollector::class,
            'databases' => \BRIonosPostgreSqlSchemaCollector::class,
        ];
    }

    /**
     * Register the MongoDB sources for one customer and provider.
     *
     * Responsibilities:
     *  - Bind MongoDB inventory to its service and DBServer collectors and its schema collector.
     *
     * Notes:
     *  - The schema source receives the database name observed on its MongoDB cluster.
     */
    final class MongoDbSources extends ManagedDatabaseSources
    {
        public const ENGINE = 'MongoDB';
        protected const COLLECTORS = [
            'services' => \BRIonosMongoDbServiceCollector::class,
            'engines' => \BRIonosMongoDbServerCollector::class,
            'databases' => \BRIonosMongoDbSchemaCollector::class,
        ];
    }

    /**
     * Register the Valkey sources for one customer and provider.
     *
     * Responsibilities:
     *  - Bind Valkey inventory to its service and DBServer collectors.
     *
     * Notes:
     *  - Valkey uses service and server sources only.
     */
    final class ValkeySources extends ManagedDatabaseSources
    {
        public const ENGINE = 'Valkey';
        protected const COLLECTORS = [
            'services' => \BRIonosValkeyServiceCollector::class,
            'engines' => \BRIonosValkeyServerCollector::class,
        ];
    }

    /**
     * Resolve composite parent references after their prerequisite native sources have run.
     *
     * Responsibilities:
     *  - Select the installed source definition and resolve each row's prerequisite references.
     *
     * Notes:
     *  - Composite parents can be resolved during synchronization after their own sources have run.
     */
    abstract class ManagedDatabaseCollector extends InventorySyncCollector
    {
        protected const DEFINITION = '';
        protected static int $org;
        protected static int $provider;
        protected static int $ipOrg;
        protected static bool $ipam;
        /** @var list<string> Original Base CSV header, retained while resolving a chunk. */
        private array $headers = [];
        /** @var array<string,int> Scoped parent IDs resolved in this synchronization pass. */
        protected array $parents = [];

        /**
         * Bind the source rows and the configured ownership of services and IP addresses.
         *
         * @param list<array<string,mixed>> $rows Validated synchronization rows for this source.
         * @param string $name Scoped native synchronization source name.
         * @param int $org Native organization ID of the customer that owns the cloud resources.
         * @param int $provider Native organization ID of the IONOS provider.
         * @param bool $ipam True when the target uses TeemIP address references, false for literal addresses.
         * @param int $ipOrg Native organization ID that owns the TeemIP addresses.
         * @return void
         */
        public static function configure(array $rows, string $name, int $org, int $provider, bool $ipam, int $ipOrg): void
        {
            self::$org = $org;
            self::$provider = $provider;
            self::$ipam = $ipam;
            self::$ipOrg = $ipOrg;
            parent::setSnapshot($rows, $name);
        }

        /**
         * Select the installed connection address representation for this source.
         *
         * @return string Path to the packaged native source definition.
         */
        public function GetSynchroDataSourceDefinitionFile(): string
        {
            $variant = $this instanceof ManagedDatabaseServiceCollector && self::$ipam ? 'TeemIp' : '';
            return dirname(__DIR__) . '/json/' . static::DEFINITION . $variant . '.json';
        }

        /**
         * Only the synchronization phase can resolve parents from preceding sources.
         *
         * @return bool True to process CSV references before native synchronization.
         */
        protected function MustProcessBeforeSynchro(): bool
        {
            return true;
        }

        /**
         * Discard parent IDs before processing this run's Base CSV files.
         *
         * @return void
         */
        protected function InitProcessBeforeSynchro(): void
        {
            $this->parents = [];
        }

        /**
         * Translate scoped references in the Base CSV and defer only the affected rows on failure.
         *
         * @param list<mixed> $aLineData Ordered Base CSV header or data cells, updated in place.
         * @param int $iLineIndex CSV row index. Zero identifies the header.
         * @return void
         * @throws \RuntimeException If a required service reference fails and its full load must be stopped.
         * @throws \IgnoredRowException If a dependent engine or schema row must be deferred.
         */
        protected function ProcessLineBeforeSynchro(&$aLineData, $iLineIndex): void
        {
            if ($iLineIndex === 0) {
                $this->headers = $aLineData;
                return;
            }
            $row = array_combine($this->headers, $aLineData);
            try {
                $this->resolve($row);
            } catch (\Exception $error) {
                // The Base transport's exception can include a full HTTP response.
                $reason = $error instanceof RuntimeException ? $error->getMessage() : 'The iTop lookup failed.';
                if ($this instanceof ManagedDatabaseServiceCollector) {
                    // A missing service row could retire an existing cluster during the native full load.
                    throw new RuntimeException(static::ENGINE . ' service ' . $row['primary_key'] . ': ' . $reason, previous: $error);
                }
                ManagedDatabaseSources::reportReference(static::ENGINE, $row['primary_key'], $reason);
                throw new IgnoredRowException('Deferring ' . static::ENGINE . ' row ' . $row['primary_key'] . ': ' . $reason);
            }
            $aLineData = array_values($row);
        }

        /**
         * Resolve exactly one logical host in the configured customer, provider and engine.
         *
         * @param string $id Provider cluster UUID identifying the service.
         * @return int Positive iTop ID of the managed database service.
         * @throws \RuntimeException If the cluster UUID is invalid or the scoped service cannot be identified uniquely.
         */
        protected function serviceId(string $id): int
        {
            if (VmInventory::uuid($id) !== $id) {
                throw new RuntimeException('The managed service is unavailable.');
            }
            $org = self::$org;
            $provider = self::$provider;
            $engine = static::ENGINE;
            return $this->parents["service/$id"] ??= NetworkLookup::id(
                "SELECT CloudDatabaseService WHERE org_id = $org AND provider_id = $provider"
                . " AND engine = '$engine' AND provider_resource_id = '$id'"
            );
        }

        /**
         * Resolve provider references for one validated source row.
         *
         * @param array<string,mixed> $row Source row, updated in place with reconciled references.
         * @return void
         * @throws \RuntimeException If a required parent or location cannot be reconciled.
         */
        abstract protected function resolve(array &$row): void;
    }

    /**
     * Shared native source implementation for managed database service CIs.
     *
     * Responsibilities:
     *  - Stage the service and resolve its location, LAN and endpoint when available.
     *
     * Notes:
     *  - The cluster UUID is its stable replica key. Omitted optional properties preserve earlier observations.
     */
    abstract class ManagedDatabaseServiceCollector extends ManagedDatabaseCollector
    {
        protected const DEFINITION = 'ManagedDatabaseServiceCollector';

        /**
         * Use the immutable cluster UUID in this organization's provider source.
         *
         * @param array<string,mixed> $row Source column values indexed by attribute code.
         * @return string|null Canonical cluster UUID, or null for an invalid provider ID.
         */
        protected function replicaKey(array $row): ?string
        {
            return VmInventory::uuid($row['provider_resource_id']);
        }

        /**
         * Preserve previously observed service properties when the provider omits them.
         *
         * @param string $sAttCode Native synchronization attribute code to inspect.
         * @return bool Whether Base should emit its null marker for this attribute.
         */
        public function AttributeIsNullified($sAttCode): bool
        {
            return in_array($sAttCode, ['dns_name', 'cloud_lan_id', 'address', 'ipaddress_id', 'ionos_database_version', 'ionos_instance_count',
                'backup_location', 'backup_retention_days', 'snapshot_hours_utc'], true)
                || parent::AttributeIsNullified($sAttCode);
        }

        /**
         * Resolve the provider location and the independently observed service network properties.
         *
         * @param array<string,mixed> $row Source row, updated in place with reconciled references.
         * @return void
         * @throws \RuntimeException If the provider location code is invalid or fails to resolve uniquely.
         */
        protected function resolve(array &$row): void
        {
            $code = $row['location_id'];
            if (!preg_match('~^[a-z0-9-]+/[a-z0-9-]+$~D', $code)) {
                throw new RuntimeException('Invalid provider location code.');
            }
            $provider = self::$provider;
            $row['location_id'] = $this->parents["location/$code"] ??= NetworkLookup::id(
                "SELECT Location WHERE org_id = $provider AND name = '$code'"
            );
            $this->resolveConnection($row);
        }

        /**
         * Keep an unresolved optional LAN or IP from blocking the service and its other attributes.
         *
         * @param array<string,mixed> $row Source row, updated in place with reconciled references.
         * @return void
         */
        private function resolveConnection(array &$row): void
        {
            $reference = $row['cloud_lan_id'];
            $row['cloud_lan_id'] = NULL_VALUE;
            $ip = $row['ipaddress_id'] ?? NULL_VALUE;
            if (self::$ipam) {
                $row['ipaddress_id'] = NULL_VALUE;
            }
            if ($reference === NULL_VALUE) {
                return;
            }
            [$vdc, $lan] = array_pad(explode('/', $reference, 2), 2, '');
            $org = self::$org;
            try {
                $cloud = $this->parents["cloud/$vdc"] ??= NetworkLookup::cloud($org, self::$provider, $vdc);
            } catch (\Exception) {
                ManagedDatabaseSources::reportReference(static::ENGINE, $row['primary_key'], 'Cannot resolve the observed VDC.');
                return;
            }
            if ($lan !== '') {
                try {
                    if (!preg_match('/^[1-9][0-9]*$/D', $lan)) {
                        throw new RuntimeException('Invalid LAN identifier.');
                    }
                    $row['cloud_lan_id'] = $this->parents["lan/$vdc/$lan"] ??= NetworkLookup::id(
                        "SELECT CloudLan WHERE cloud_id = $cloud AND org_id = $org AND provider_resource_id = '$lan'"
                    );
                } catch (\Exception) {
                    ManagedDatabaseSources::reportReference(static::ENGINE, $row['primary_key'], "Cannot resolve LAN $reference.");
                }
            }
            if ($ip === NULL_VALUE) {
                return;
            }
            try {
                $host = NicSync::hostText($ip);
                [$scoped] = TeemIpHostQueries::forHost(self::$ipOrg, $cloud, $host, true);
                if (NetworkLookup::value("$scoped AND a.friendlyname = '$host'", 'org_id') !== self::$ipOrg
                    || NetworkLookup::value("SELECT IPAddress WHERE friendlyname = '$host'", 'org_id') !== self::$ipOrg) {
                    throw new RuntimeException('The host is unavailable or ambiguous.');
                }
                $row['ipaddress_id'] = $host;
            } catch (\Exception) {
                ManagedDatabaseSources::reportReference(static::ENGINE, $row['primary_key'], 'Cannot uniquely resolve the observed TeemIP address.');
            }
        }
    }

    /**
     * Shared native source implementation for hosted database engines.
     *
     * Responsibilities:
     *  - Stage one hosted DBServer and resolve its service and version-qualified software product.
     *
     * Notes:
     *  - A cluster rename or scaling event keeps the logical server identity.
     */
    abstract class ManagedDatabaseServerCollector extends ManagedDatabaseCollector
    {
        protected const DEFINITION = 'ManagedDatabaseServerCollector';

        /**
         * The logical engine follows its cluster across renames and scaling.
         *
         * @param array<string,mixed> $row Source column values indexed by attribute code.
         * @return string|null Canonical cluster UUID, or null for an invalid hosting service identifier.
         */
        protected function replicaKey(array $row): ?string
        {
            return VmInventory::uuid($row['system_id']);
        }

        /**
         * An unknown database version preserves the server's previously assigned product.
         *
         * @param string $sAttCode Native synchronization attribute code to inspect.
         * @return bool Whether Base should emit its null marker for this attribute.
         */
        public function AttributeIsNullified($sAttCode): bool
        {
            return $sAttCode === 'software_id' || parent::AttributeIsNullified($sAttCode);
        }

        /**
         * Resolve the service and its version-qualified software product after their native imports.
         *
         * @param array<string,mixed> $row Source row, updated in place with reconciled references.
         * @return void
         * @throws \RuntimeException If the required hosting service cannot be resolved.
         */
        protected function resolve(array &$row): void
        {
            $row['system_id'] = $this->serviceId($row['system_id']);
            $version = $row['software_id'];
            if ($version !== NULL_VALUE) {
                try {
                    $row['software_id'] = $this->parents["software/$version"]
                        ??= NetworkLookup::id(\BRIonosDatabaseSoftwareCollector::parentQuery(static::ENGINE, $version));
                } catch (\Exception) {
                    $row['software_id'] = NULL_VALUE;
                    ManagedDatabaseSources::reportReference(static::ENGINE, $row['primary_key'], 'Cannot uniquely resolve the database software.');
                }
            }
        }
    }

    /**
     * Shared native source implementation for cluster-scoped database schemas.
     *
     * Responsibilities:
     *  - Resolve the hosted DBServer and stage each observed schema under that server.
     *
     * Notes:
     *  - The cluster is part of schema identity so names can recur on different servers.
     */
    abstract class ManagedDatabaseSchemaCollector extends ManagedDatabaseCollector
    {
        /**
         * The digest of the database identity identifies its replica within the observed cluster.
         *
         * @param array<string,mixed> $row Source column values indexed by attribute code.
         * @return string|null Cluster UUID and schema digest, or null when the row's parent or digest is invalid.
         */
        protected function replicaKey(array $row): ?string
        {
            $cluster = VmInventory::uuid($row['dbserver_id']);
            [$parent, $database] = array_pad(explode('/', $row['primary_key'], 2), 2, '');
            return $cluster !== null && $parent === $cluster && preg_match('/^[0-9a-f]{64}$/D', $database)
                ? $row['primary_key'] : null;
        }

        /**
         * Resolve the required DBServer by the same customer and host used by the engine source.
         *
         * @param array<string,mixed> $row Source row, updated in place with reconciled references.
         * @return void
         * @throws \RuntimeException If the service or hosted DBServer cannot be resolved uniquely.
         */
        protected function resolve(array &$row): void
        {
            $service = $this->serviceId($row['dbserver_id']);
            $org = self::$org;
            $row['dbserver_id'] = $this->parents["server/$service"] ??= NetworkLookup::id(
                "SELECT DBServer WHERE org_id = $org AND system_id = $service"
            );
        }
    }
}

namespace {
    use BR\IonosCloud\Collector\InventorySyncCollector;
    use BR\IonosCloud\Collector\ManagedDatabaseSources;
    use BR\IonosCloud\Collector\ManagedDatabaseSchemaCollector;
    use BR\IonosCloud\Collector\ManagedDatabaseServerCollector;
    use BR\IonosCloud\Collector\ManagedDatabaseServiceCollector;
    use BR\IonosCloud\Collector\MariaDbSources;
    use BR\IonosCloud\Collector\PostgreSqlSources;
    use BR\IonosCloud\Collector\MongoDbSources;
    use BR\IonosCloud\Collector\ValkeySources;

    /**
     * Import the native database software catalog shared by all observed database services.
     *
     * Responsibilities:
     *  - Build a shared catalog of database software products from the selected engine inventories.
     *
     * Notes:
     *  - First use of the shared source requires complete coverage of the selected engines.
     */
    final class BRIonosDatabaseSoftwareCollector extends InventorySyncCollector
    {
        /** @var array<string,string> Configured vendor of each selected database engine. */
        private static array $vendors = [];
        /** Whether the selected engines all supplied their cluster inventories. */
        private static bool $complete = true;

        /**
         * Prepare distinct versioned database products for the native Software catalog.
         *
         * @param list<array> $services Validated cluster observations from the selected database engines.
         * @param callable(string):?string $mapVendor Native Base mapping from engine name to catalog vendor.
         * @param string $sourceName Scoped native synchronization source name.
         * @param bool $complete Whether the selected engines all returned a complete cluster inventory.
         * @return void
         * @throws \RuntimeException If a configured vendor is invalid for the native Software catalog.
         */
        public static function setContext(array $services, callable $mapVendor, string $sourceName, bool $complete = true): void
        {
            self::$vendors = [];
            self::$complete = $complete;
            foreach (array_unique(array_column($services, 'engine')) as $engine) {
                $vendor = $mapVendor($engine);
                if ($vendor === null) {
                    continue;
                }
                if (!is_string($vendor) || $vendor === '' || $vendor !== trim($vendor) || $vendor === '<NULL>'
                    || mb_strlen($vendor) > 255 || preg_match('/[\x00-\x1f\x7f]/', $vendor)) {
                    throw new RuntimeException("Invalid configured software vendor for $engine.");
                }
                self::$vendors[$engine] = $vendor;
            }
            $rows = [];
            foreach ($services as $service) {
                if ($service['version'] === null || !self::hasVendor($service['engine'])) {
                    continue;
                }
                $name = $service['engine'];
                $vendor = self::$vendors[$name];
                $version = $service['version'];
                $key = self::productKey($name, $version, $vendor);
                $rows[$key] = ['primary_key' => $key, 'name' => $name, 'version' => $version, 'vendor' => $vendor, 'type' => 'DBServer'];
            }
            parent::setSnapshot(array_values($rows), $sourceName);
            if (!$complete || $services !== []) {
                // A failed region, unknown version or unmapped vendor cannot confirm an empty software catalog.
                self::withholdEmptyLoad();
            }
        }

        /**
         * Keep an incomplete shared inventory from creating its first catalog source.
         *
         * @return bool True when all selected engine inventories were complete.
         */
        protected function canCreateSource(): bool
        {
            return self::$complete;
        }

        /**
         * Whether the engine has a matching vendor rule for catalog synchronization.
         *
         * @param string $engine Database engine name reported for the cluster.
         * @return bool True if the engine has a configured, validated vendor mapping.
         */
        public static function hasVendor(string $engine): bool
        {
            return isset(self::$vendors[$engine]);
        }

        /**
         * Return the scoped parent lookup for a specific observed product and configured vendor.
         *
         * @param string $engine Database engine name reported for the cluster.
         * @param string $version Observed database software version.
         * @return string OQL matching the DBServer software product by name, version and vendor.
         */
        public static function parentQuery(string $engine, string $version): string
        {
            $vendor = addslashes(self::$vendors[$engine]);
            $name = addslashes($engine);
            $version = addslashes($version);
            return "SELECT Software WHERE type = 'DBServer' AND name = '$name' AND version = '$version' AND vendor = '$vendor'";
        }

        /**
         * Keep the case-insensitive catalog identity bounded even with long vendor and version strings.
         *
         * @param string $name Software product name for the database engine.
         * @param string $version Observed database software version.
         * @param string $vendor Mapped software catalog vendor.
         * @return string SHA-256 digest of the normalized name, version and vendor.
         */
        private static function productKey(string $name, string $version, string $vendor): string
        {
            return hash('sha256', mb_strtolower($name . "\0" . $version . "\0" . $vendor));
        }

        /**
         * The fixed product type restricts this source to native DBServer products.
         *
         * @param array<string,mixed> $row Source column values indexed by attribute code.
         * @return string|null Product digest for DBServer software, or null for any other type.
         */
        protected function replicaKey(array $row): ?string
        {
            return $row['type'] === 'DBServer' ? self::productKey($row['name'], $row['version'], $row['vendor']) : null;
        }

        /**
         * Return the native software source definition distributed with the collector.
         *
         * @return string Path to the packaged native source definition.
         */
        public function GetSynchroDataSourceDefinitionFile(): string
        {
            return dirname(__DIR__) . '/json/DatabaseSoftwareCollector.json';
        }
    }

    /**
     * Synchronize the MariaDB service source.
     *
     * Responsibilities:
     *  - Stage each MariaDB cluster as a CloudDatabaseService.
     *
     * Notes:
     *  - The cluster UUID identifies the service across renames and scaling.
     */
    final class BRIonosMariaDbServiceCollector extends ManagedDatabaseServiceCollector
    {
        protected const ENGINE = MariaDbSources::ENGINE;
    }

    /**
     * Synchronize the MariaDB database server source.
     *
     * Responsibilities:
     *  - Stage the native DBServer hosted by each MariaDB service.
     *
     * Notes:
     *  - The hosting cluster scopes the engine. A version-qualified software reference is resolved when available.
     */
    final class BRIonosMariaDbServerCollector extends ManagedDatabaseServerCollector
    {
        protected const ENGINE = MariaDbSources::ENGINE;
    }

    /**
     * Import the observed initial MariaDB database under its native database server.
     *
     * Responsibilities:
     *  - Stage the database name reported for each MariaDB cluster.
     *
     * Notes:
     *  - The hosting DBServer scopes the schema so other clusters can use the same name.
     */
    final class BRIonosMariaDbSchemaCollector extends ManagedDatabaseSchemaCollector
    {
        protected const ENGINE = MariaDbSources::ENGINE;
        protected const DEFINITION = 'MariaDbSchemaCollector';
    }

    /**
     * Synchronize the PostgreSQL service source.
     *
     * Responsibilities:
     *  - Stage each PostgreSQL cluster as a CloudDatabaseService.
     *
     * Notes:
     *  - The cluster UUID identifies the service across renames and scaling.
     */
    final class BRIonosPostgreSqlServiceCollector extends ManagedDatabaseServiceCollector
    {
        protected const ENGINE = PostgreSqlSources::ENGINE;
    }

    /**
     * Synchronize the PostgreSQL database server source.
     *
     * Responsibilities:
     *  - Stage the native DBServer hosted by each PostgreSQL service.
     *
     * Notes:
     *  - The hosting cluster scopes the engine. A version-qualified software reference is resolved when available.
     */
    final class BRIonosPostgreSqlServerCollector extends ManagedDatabaseServerCollector
    {
        protected const ENGINE = PostgreSqlSources::ENGINE;
    }

    /**
     * Import the PostgreSQL database named in the current cluster credentials under its native server.
     *
     * Responsibilities:
     *  - Stage the database name reported for each PostgreSQL cluster.
     *
     * Notes:
     *  - The hosting DBServer scopes the schema so other clusters can use the same name.
     */
    final class BRIonosPostgreSqlSchemaCollector extends ManagedDatabaseSchemaCollector
    {
        protected const ENGINE = PostgreSqlSources::ENGINE;
        protected const DEFINITION = 'PostgreSqlSchemaCollector';
    }

    /**
     * Synchronize the MongoDB service source.
     *
     * Responsibilities:
     *  - Stage each MongoDB cluster as a CloudDatabaseService.
     *
     * Notes:
     *  - The cluster UUID identifies the service across renames and scaling.
     */
    final class BRIonosMongoDbServiceCollector extends ManagedDatabaseServiceCollector
    {
        protected const ENGINE = MongoDbSources::ENGINE;
    }

    /**
     * Synchronize the MongoDB database server source.
     *
     * Responsibilities:
     *  - Stage the native DBServer hosted by each MongoDB service.
     *
     * Notes:
     *  - The hosting cluster scopes the engine. A version-qualified software reference is resolved when available.
     */
    final class BRIonosMongoDbServerCollector extends ManagedDatabaseServerCollector
    {
        protected const ENGINE = MongoDbSources::ENGINE;
    }

    /**
     * Import the MongoDB database named in the current cluster credentials under its native server.
     *
     * Responsibilities:
     *  - Stage the database name reported for each MongoDB cluster.
     *
     * Notes:
     *  - The hosting DBServer scopes the schema so other clusters can use the same name.
     */
    final class BRIonosMongoDbSchemaCollector extends ManagedDatabaseSchemaCollector
    {
        protected const ENGINE = MongoDbSources::ENGINE;
        protected const DEFINITION = 'MongoDbSchemaCollector';
    }

    /**
     * Synchronize the Valkey service source.
     *
     * Responsibilities:
     *  - Stage each Valkey cluster as a CloudDatabaseService.
     *
     * Notes:
     *  - The cluster UUID identifies the service across renames and scaling.
     */
    final class BRIonosValkeyServiceCollector extends ManagedDatabaseServiceCollector
    {
        protected const ENGINE = ValkeySources::ENGINE;
    }

    /**
     * Synchronize the Valkey database server source.
     *
     * Responsibilities:
     *  - Stage the native DBServer hosted by each Valkey service.
     *
     * Notes:
     *  - The hosting cluster scopes the engine. A version-qualified software reference is resolved when available.
     */
    final class BRIonosValkeyServerCollector extends ManagedDatabaseServerCollector
    {
        protected const ENGINE = ValkeySources::ENGINE;
    }
}
