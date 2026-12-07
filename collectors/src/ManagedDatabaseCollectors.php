<?php

declare(strict_types=1);

namespace BR\IonosCloud\Collector {
    use IgnoredRowException;
    use RuntimeException;

    require_once __DIR__ . '/InventorySyncCollector.php';
    require_once __DIR__ . '/NetworkLookup.php';
    require_once __DIR__ . '/TeemIpHostQueries.php';
    require_once __DIR__ . '/VmInventory.php';
    require_once __DIR__ . '/NicSync.php';

    /** Project one managed service, its logical engine and its reported database. */
    abstract class ManagedDatabaseSources
    {
        protected const COLLECTORS = [];

        /** @var list<string> Partial API or target observations reported after independent rows synchronize. */
        private static array $errors = [];
        /** @var array<string,array<string,true>> Per-engine service observations rejected during parent resolution. */
        private static array $rejectedServices = [];
        private static string $lastSource = '';

        /**
         * @param list<array> $services Validated cluster observations for this engine.
         * @param array<string,string> $enabled Active launch sequence for optional network properties.
         */
        public static function setContext(array $services, string $scope, int $org, int $provider, bool $ipam, int $ipOrg, array $enabled): void
        {
            self::$rejectedServices[static::ENGINE] = [];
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
            }
        }

        /** Report partial provider coverage after the last enabled managed database source has run. */
        public static function reportErrorsAfter(string $lastSource, array $errors): void
        {
            self::$lastSource = $lastSource;
            self::$errors = $errors;
        }

        /** Keep an unresolved service and its dependent rows out of this synchronization. */
        public static function reject(string $engine, string $key, string $reason, bool $isService): void
        {
            if ($isService) {
                self::$rejectedServices[$engine][$key] = true;
            }
            self::$errors[] = "IONOS $engine $key: $reason";
        }

        /** Check whether the service observation survived its own source's parent lookup. */
        public static function acceptsService(string $engine, string $id): bool
        {
            return !isset(self::$rejectedServices[$engine][$id]);
        }

        /** Keep partial results visible to operators even when independent rows succeeded. */
        public static function checkErrors(string $source): void
        {
            if ($source === self::$lastSource && self::$errors !== []) {
                throw new RuntimeException(implode("\n", array_unique(self::$errors)));
            }
        }
    }

    /** Register the MariaDB sources for one customer and provider. */
    final class MariaDbSources extends ManagedDatabaseSources
    {
        public const ENGINE = 'MariaDB';
        protected const COLLECTORS = [
            'services' => \BRIonosMariaDbServiceCollector::class,
            'engines' => \BRIonosMariaDbServerCollector::class,
            'databases' => \BRIonosMariaDbSchemaCollector::class,
        ];
    }

    /** Register the PostgreSQL sources for one customer and provider. */
    final class PostgreSqlSources extends ManagedDatabaseSources
    {
        public const ENGINE = 'PostgreSQL';
        protected const COLLECTORS = [
            'services' => \BRIonosPostgreSqlServiceCollector::class,
            'engines' => \BRIonosPostgreSqlServerCollector::class,
            'databases' => \BRIonosPostgreSqlSchemaCollector::class,
        ];
    }

    /** Register the MongoDB sources for one customer and provider. */
    final class MongoDbSources extends ManagedDatabaseSources
    {
        public const ENGINE = 'MongoDB';
        protected const COLLECTORS = [
            'services' => \BRIonosMongoDbServiceCollector::class,
            'engines' => \BRIonosMongoDbServerCollector::class,
            'databases' => \BRIonosMongoDbSchemaCollector::class,
        ];
    }

    /** Register the Valkey sources for one customer and provider. */
    final class ValkeySources extends ManagedDatabaseSources
    {
        public const ENGINE = 'Valkey';
        protected const COLLECTORS = [
            'services' => \BRIonosValkeyServiceCollector::class,
            'engines' => \BRIonosValkeyServerCollector::class,
        ];
    }

    /** Resolve composite parent references after their prerequisite native sources have run. */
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

        /** Bind the source rows and the configured ownership of services and IP addresses. */
        public static function configure(array $rows, string $name, int $org, int $provider, bool $ipam, int $ipOrg): void
        {
            self::$org = $org;
            self::$provider = $provider;
            self::$ipam = $ipam;
            self::$ipOrg = $ipOrg;
            parent::setSnapshot($rows, $name);
        }

        /** Select the installed connection address representation for this source. */
        public function GetSynchroDataSourceDefinitionFile(): string
        {
            $variant = $this instanceof ManagedDatabaseServiceCollector && self::$ipam ? 'TeemIp' : '';
            return dirname(__DIR__) . '/json/' . static::DEFINITION . $variant . '.json';
        }

        /** Only the synchronization phase can resolve parents from preceding sources. */
        protected function MustProcessBeforeSynchro(): bool
        {
            return true;
        }

        /** Discard parent IDs before processing this run's Base CSV files. */
        protected function InitProcessBeforeSynchro(): void
        {
            $this->parents = [];
        }

        /** Translate scoped references in the Base CSV and defer only the affected rows on failure. */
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
                ManagedDatabaseSources::reject(static::ENGINE, $row['primary_key'], $reason, $this instanceof ManagedDatabaseServiceCollector);
                throw new IgnoredRowException('Deferring ' . static::ENGINE . ' row ' . $row['primary_key'] . ': ' . $reason);
            }
            $aLineData = array_values($row);
        }

        /** Resolve exactly one logical host in the configured customer, provider and engine. */
        protected function serviceId(string $id): int
        {
            if (VmInventory::uuid($id) !== $id || !ManagedDatabaseSources::acceptsService(static::ENGINE, $id)) {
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

        /** Resolve provider references for one validated source row. */
        abstract protected function resolve(array &$row): void;

        /** Return the Base result or report deferred scopes after valid rows have synchronized. */
        public function Synchronize($iMaxChunkSize = 0): bool
        {
            $result = parent::Synchronize($iMaxChunkSize);
            ManagedDatabaseSources::checkErrors(static::class);
            return $result;
        }
    }

    /** Import the cluster as a provider-neutral service CI. */
    abstract class ManagedDatabaseServiceCollector extends ManagedDatabaseCollector
    {
        protected const DEFINITION = 'ManagedDatabaseServiceCollector';

        /** Let the Base execute the native source even when a successful query returns no services. */
        protected function hasRowsToSynchronize(array $rows): bool
        {
            return true;
        }

        /** Use the immutable cluster UUID in this organization's provider source. */
        protected function replicaKey(array $row): ?string
        {
            return VmInventory::uuid($row['provider_resource_id']);
        }

        /** Preserve previously observed service properties when the provider omits them. */
        public function AttributeIsNullified($sAttCode): bool
        {
            return in_array($sAttCode, ['dns_name', 'cloud_lan_id', 'address', 'ipaddress_id', 'ionos_database_version', 'ionos_instance_count'], true)
                || parent::AttributeIsNullified($sAttCode);
        }

        /** Resolve the provider location and the independently observed service network properties. */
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

        /** Keep an unresolved optional LAN or IP from blocking the service and its other attributes. */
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
                ManagedDatabaseSources::reject(static::ENGINE, $row['primary_key'], 'Cannot resolve the observed VDC.', false);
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
                    ManagedDatabaseSources::reject(static::ENGINE, $row['primary_key'], "Cannot resolve LAN $reference.", false);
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
                ManagedDatabaseSources::reject(static::ENGINE, $row['primary_key'], 'Cannot uniquely resolve the observed TeemIP address.', false);
            }
        }
    }

    /** Import a single native DBServer hosted by each managed service. */
    abstract class ManagedDatabaseServerCollector extends ManagedDatabaseCollector
    {
        protected const DEFINITION = 'ManagedDatabaseServerCollector';

        /** The logical engine follows its cluster across renames and scaling. */
        protected function replicaKey(array $row): ?string
        {
            return VmInventory::uuid($row['system_id']);
        }

        /** An unknown database version preserves the server's previously assigned product. */
        public function AttributeIsNullified($sAttCode): bool
        {
            return $sAttCode === 'software_id' || parent::AttributeIsNullified($sAttCode);
        }

        /** Resolve the service and its version-qualified software product after their native imports. */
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
                    ManagedDatabaseSources::reject(static::ENGINE, $row['primary_key'], 'Cannot uniquely resolve the database software.', false);
                }
            }
        }
    }

    /** Import observed database schemas under their scoped native database server. */
    abstract class ManagedDatabaseSchemaCollector extends ManagedDatabaseCollector
    {
        /** The digest of the database identity identifies its replica within the observed cluster. */
        protected function replicaKey(array $row): ?string
        {
            $cluster = VmInventory::uuid($row['dbserver_id']);
            [$parent, $database] = array_pad(explode('/', $row['primary_key'], 2), 2, '');
            return $cluster !== null && $parent === $cluster && preg_match('/^[0-9a-f]{64}$/D', $database)
                ? $row['primary_key'] : null;
        }

        /** Resolve the required DBServer by the same customer and host used by the engine source. */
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

    /** Import the native database software catalog shared by all observed database services. */
    final class BRIonosDatabaseSoftwareCollector extends InventorySyncCollector
    {
        /** @var array<string,string> Configured vendor of each selected database engine. */
        private static array $vendors = [];

        /**
         * @param list<array> $services Validated cluster observations from the selected database engines.
         * @param callable(string):?string $mapVendor Native Base mapping from engine name to catalog vendor.
         */
        public static function setContext(array $services, callable $mapVendor, string $sourceName): void
        {
            self::$vendors = [];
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
        }

        /** Whether the engine has a matching vendor rule for catalog synchronization. */
        public static function hasVendor(string $engine): bool
        {
            return isset(self::$vendors[$engine]);
        }

        /** Return the scoped parent lookup for a specific observed product and configured vendor. */
        public static function parentQuery(string $engine, string $version): string
        {
            $vendor = addslashes(self::$vendors[$engine]);
            $name = addslashes($engine);
            $version = addslashes($version);
            return "SELECT Software WHERE type = 'DBServer' AND name = '$name' AND version = '$version' AND vendor = '$vendor'";
        }

        /** Keep the case-insensitive catalog identity bounded even with long vendor and version strings. */
        private static function productKey(string $name, string $version, string $vendor): string
        {
            return hash('sha256', mb_strtolower($name . "\0" . $version . "\0" . $vendor));
        }

        /** The fixed product type restricts this source to native DBServer products. */
        protected function replicaKey(array $row): ?string
        {
            return $row['type'] === 'DBServer' ? self::productKey($row['name'], $row['version'], $row['vendor']) : null;
        }

        /** Return the native software source definition distributed with the collector. */
        public function GetSynchroDataSourceDefinitionFile(): string
        {
            return dirname(__DIR__) . '/json/DatabaseSoftwareCollector.json';
        }

        /** Report partial cluster coverage when the catalog is the final enabled database source. */
        public function Synchronize($iMaxChunkSize = 0): bool
        {
            $result = parent::Synchronize($iMaxChunkSize);
            ManagedDatabaseSources::checkErrors(static::class);
            return $result;
        }
    }

    /** Synchronize the MariaDB service source. */
    final class BRIonosMariaDbServiceCollector extends ManagedDatabaseServiceCollector
    {
        protected const ENGINE = MariaDbSources::ENGINE;
    }

    /** Synchronize the MariaDB database server source. */
    final class BRIonosMariaDbServerCollector extends ManagedDatabaseServerCollector
    {
        protected const ENGINE = MariaDbSources::ENGINE;
    }

    /** Import the observed initial MariaDB database under its native database server. */
    final class BRIonosMariaDbSchemaCollector extends ManagedDatabaseSchemaCollector
    {
        protected const ENGINE = MariaDbSources::ENGINE;
        protected const DEFINITION = 'MariaDbSchemaCollector';
    }

    /** Synchronize the PostgreSQL service source. */
    final class BRIonosPostgreSqlServiceCollector extends ManagedDatabaseServiceCollector
    {
        protected const ENGINE = PostgreSqlSources::ENGINE;
    }

    /** Synchronize the PostgreSQL database server source. */
    final class BRIonosPostgreSqlServerCollector extends ManagedDatabaseServerCollector
    {
        protected const ENGINE = PostgreSqlSources::ENGINE;
    }

    /** Import the PostgreSQL database named in the current cluster credentials under its native server. */
    final class BRIonosPostgreSqlSchemaCollector extends ManagedDatabaseSchemaCollector
    {
        protected const ENGINE = PostgreSqlSources::ENGINE;
        protected const DEFINITION = 'PostgreSqlSchemaCollector';
    }

    /** Synchronize the MongoDB service source. */
    final class BRIonosMongoDbServiceCollector extends ManagedDatabaseServiceCollector
    {
        protected const ENGINE = MongoDbSources::ENGINE;
    }

    /** Synchronize the MongoDB database server source. */
    final class BRIonosMongoDbServerCollector extends ManagedDatabaseServerCollector
    {
        protected const ENGINE = MongoDbSources::ENGINE;
    }

    /** Import the MongoDB database named in the current cluster credentials under its native server. */
    final class BRIonosMongoDbSchemaCollector extends ManagedDatabaseSchemaCollector
    {
        protected const ENGINE = MongoDbSources::ENGINE;
        protected const DEFINITION = 'MongoDbSchemaCollector';
    }

    /** Synchronize the Valkey service source. */
    final class BRIonosValkeyServiceCollector extends ManagedDatabaseServiceCollector
    {
        protected const ENGINE = ValkeySources::ENGINE;
    }

    /** Synchronize the Valkey database server source. */
    final class BRIonosValkeyServerCollector extends ManagedDatabaseServerCollector
    {
        protected const ENGINE = ValkeySources::ENGINE;
    }
}
