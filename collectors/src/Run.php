<?php

/**
 * Configure and run a shared IONOS inventory for collection and synchronization.
 *
 * @copyright   Copyright (C) 2026 Björn Rudner
 * @license     https://www.gnu.org/licenses/gpl-3.0.en.html
 */

declare(strict_types=1);

namespace BR\IonosCloud\Collector;

require_once __DIR__ . '/IonosApi.php';
require_once __DIR__ . '/Inventory.php';
require_once __DIR__ . '/Summary.php';
require_once __DIR__ . '/VmBootImages.php';
require_once __DIR__ . '/NicInventory.php';
require_once __DIR__ . '/VolumeInventory.php';
require_once __DIR__ . '/ClassicLoadBalancerInventory.php';
require_once __DIR__ . '/SecurityGroupInventory.php';
require_once __DIR__ . '/NatInventory.php';
require_once __DIR__ . '/AlbInventory.php';
require_once __DIR__ . '/AlbRoutingInventory.php';
require_once __DIR__ . '/NlbForwardingInventory.php';
require_once __DIR__ . '/VpnConnectionInventory.php';

/**
 * Inventory entry point shared by the standalone CLI and Combodo Base.
 *
 * Responsibilities:
 *  - Select the products and endpoints required for the run.
 *  - Collect the shared inventory and persist its coverage report.
 *
 * Notes:
 *  - The synchronization path can restrict reads to the endpoints needed by enabled collectors.
 */
final class Run
{
    /**
     * Collect the selected product inventory and write its local coverage and JSON reports.
     *
     * @param string $root Private installation or checkout containing local configuration and output.
     * @param array<string,mixed> $config Settings from the collector parameter files, including the IONOS credential.
     * @return bool True only when all selected scopes were read completely.
     * @throws InventoryError On invalid configuration or persistence failure.
     * @throws \JsonException If the resource catalog cannot be decoded or the report cannot be encoded.
     * @throws \Random\RandomException If the random report directory suffix cannot be generated.
     */
    public static function execute(string $root, #[\SensitiveParameter] array $config): bool
    {
        $report = self::read($config);
        return self::save($root, $report);
    }

    /**
     * Return the resource plans whose products and API bases match the operator configuration.
     *
     * @param array<string,mixed> $config Collector settings selecting products and API bases, with "all" as the default for either.
     * @return array<string,array> Resource plans keyed by product with only the selected bases.
     * @throws InventoryError If a requested product or API base is unknown.
     * @throws \JsonException If the packaged resource catalog contains invalid JSON.
     */
    public static function selectedProducts(array $config): array
    {
        $all = json_decode(file_get_contents(__DIR__ . '/../resources.json'), true, flags: JSON_THROW_ON_ERROR);
        $selection = trim((string)($config['ionos_products'] ?? 'all'));
        $products = $all;
        if ($selection !== 'all') {
            $names = array_map('trim',explode(',',$selection));
            if (array_diff($names,array_keys($all))) {
                throw new InventoryError('unknown_product');
            }
            $products = array_intersect_key($all,array_flip($names));
        }
        $baseSelection = trim((string) ($config['ionos_api_bases'] ?? 'all'));
        if ($baseSelection !== 'all') {
            $requested = array_map('trim', explode(',', $baseSelection));
            $known = array_merge(...array_values(array_column($products, 'bases')));
            if (array_diff($requested, $known)) {
                throw new InventoryError('unknown_api_base');
            }
            foreach ($products as $product => $plan) {
                $bases = array_values(array_intersect($plan['bases'], $requested));
                if ($bases) {
                    $products[$product]['bases'] = $bases;
                } else {
                    unset($products[$product]);
                }
            }
        }
        return $products;
    }

    /**
     * Collect inventory, optionally narrowing it to the endpoints used for synchronization.
     *
     * @param array<string,mixed> $config Inventory configuration shared by both entry points.
     * @param bool $syncOnly Restrict API reads to enabled synchronization inputs when true, or use the full selection when false.
     * @param bool $includeOs Read boot-image evidence when OS synchronization is enabled.
     * @param array|null $selectedProducts Plans previously selected from the packaged resource catalog.
     * @param bool $includeReservations Read contract IPv4 reservations for TeemIP synchronization.
     * @param bool $includeVolumes Read attached and detached volumes for their own CI source.
     * @param bool $includeAttachments Read the volume memberships of every observed server.
     * @param bool $includeMariaDb Read the selected regional MariaDB cluster lists.
     * @param bool $includePostgreSql Read selected PostgreSQL cluster lists.
     * @param bool $includeMongoDb Read selected MongoDB v2 cluster lists.
     * @param bool $includeValkey Read selected Valkey v2 cluster lists.
     * @param bool $includeNatRules Read the rule list of each observed NAT gateway.
     * @param bool $includeCrossConnects Read private cross connects for the CI and LAN memberships.
     * @param bool $includeNlbRules Read the forwarding rules and embedded targets of observed balancers.
     * @param bool $includeClassicBalancers Read classic load balancers for the CI source.
     * @param bool $includeClassicMemberships Read balanced NICs for each classic balancer.
     * @param bool $includeAlbs Read application load balancer network configuration.
     * @param bool $includeAlbRules Include listeners and ordered HTTP actions.
     * @param bool $includeTargetGroups Read contract-wide groups and their observed members.
     * @param bool $includeNfs Read managed NFS clusters on the selected regional API bases.
     * @param bool $includeNfsShares Read the share lists of those clusters.
     * @param list<string> $vpnConnectionProtocols VPN protocols whose gateway child lists are enabled.
     * @param list<string> $securitySources Enabled security group, membership and firewall rule sources.
     * @param bool $includeBackupUnits Read contract-wide units for volume provisioning assignments.
     * @param bool $includeCertificates Read the three related Certificate Manager lists.
     * @param bool $includeGpus Read attached GPU cards for each observed server.
     * @return array<string,mixed> Snapshot including selection and completeness evidence.
     * @throws InventoryError If product selection, timeout, credentials or collection configuration are invalid.
     * @throws \JsonException If the packaged resource catalog cannot be decoded.
     */
    public static function read(
        #[\SensitiveParameter] array $config,
        bool $syncOnly = false,
        bool $includeOs = true,
        ?array $selectedProducts = null,
        bool $includeReservations = false,
        bool $includeVolumes = false,
        bool $includeAttachments = false,
        bool $includeMariaDb = false,
        bool $includePostgreSql = false,
        bool $includeMongoDb = false,
        bool $includeValkey = false,
        bool $includeNatRules = false,
        bool $includeCrossConnects = false,
        bool $includeNlbRules = false,
        bool $includeClassicBalancers = false,
        bool $includeClassicMemberships = false,
        bool $includeAlbs = false,
        bool $includeAlbRules = false,
        bool $includeTargetGroups = false,
        bool $includeNfs = false,
        bool $includeNfsShares = false,
        array $vpnConnectionProtocols = [],
        array $securitySources = [],
        bool $includeBackupUnits = false,
        bool $includeCertificates = false,
        bool $includeGpus = false,
    ): array {
        $products = $selectedProducts ?? self::selectedProducts($config);
        if ($syncOnly) {
            $products = self::syncProducts($products, $includeOs, $includeReservations, $includeVolumes, $includeAttachments,
                $includeMariaDb, $includePostgreSql, $includeMongoDb, $includeValkey, $includeNatRules, $includeCrossConnects, $includeNlbRules,
                $includeClassicBalancers, $includeClassicMemberships, $includeAlbs, $includeAlbRules, $includeTargetGroups,
                $includeNfs, $includeNfsShares, $vpnConnectionProtocols, $securitySources, $includeBackupUnits, $includeCertificates, $includeGpus);
        }
        $pageSize = (int)($config['ionos_page_size'] ?? 100);
        $timeout = (int)($config['ionos_timeout'] ?? 20);
        if ($timeout < 1 || $timeout > 120) {
            throw new InventoryError('invalid_timeout');
        }
        $token = (string) ($config['ionos_token'] ?? '');
        if ($token === '') {
            throw new InventoryError('token_missing');
        }
        $contract = trim((string)($config['ionos_contract_number'] ?? ''));
        $api = new IonosApi($token, array_merge(...array_values(array_column($products, 'bases'))), $timeout, $contract);
        $inventory = new Inventory($api->get(...), $pageSize, (int)($config['ionos_max_pages'] ?? 500));
        $started = gmdate(DATE_ATOM);
        $report = $inventory->collect($products);
        if (!$syncOnly && isset($products['objectstoragemanagement']) && !empty($config['ionos_s3_credentials'])) {
            require_once __DIR__ . '/S3BucketInventory.php';
            $owners = S3BucketInventory::observe($config['ionos_s3_credentials'], $timeout,
                /**
                 * Record a redacted coverage error while preserving other owners' observations.
                 *
                 * @param string $message Explanation supplied by the credential-safe inventory reader.
                 */
                static function (string $message) use (&$report): void {
                    $report['complete'] = false;
                    $report['scopes'][] = ['product' => 'objectstoragemanagement', 'template' => 'S3 ListBuckets', 'path' => '/', 'status' => 'incomplete',
                        'complete' => false, 'pages' => 0, 'items' => [], 'detail' => $message];
                });
            foreach ($owners as $owner) {
                $report['scopes'][] = ['product' => 'objectstoragemanagement', 'template' => 'S3 ListBuckets', 'path' => '/', 'status' => 'ok',
                    'complete' => true, 'pages' => 1, 'owner_type' => $owner['owner_type'],
                    'owner_identifier' => $owner['owner_identifier'], 'items' => $owner['buckets']];
            }
            $report['finishedAt'] = gmdate(DATE_ATOM);
        }
        $report['startedAt'] = $started;
        $report['products'] = array_keys($products);
        $report['apiBases'] = array_map(
            /**
             * Record the API bases selected for one inventory product.
             *
             * @param array{bases:list<string>} $plan Selected product resource plan.
             * @return list<string> API bases included in the inventory report.
             */
            static fn (array $plan): array => $plan['bases'],
            $products
        );
        $report['cloudApiContract'] = $contract === '' ? null : $contract;
        $report['planSha256'] = hash_file('sha256', __DIR__ . '/../resources.json');
        return $report;
    }

    /**
     * Select the provider endpoints used by an enabled synchronization phase.
     *
     * @param array<string,array> $products Selected product resource plans keyed by product name.
     * @param bool $includeOs Read boot-image evidence when OS synchronization is enabled.
     * @param bool $includeReservations Read contract IPv4 reservations for TeemIP synchronization.
     * @param bool $includeVolumes Read attached and detached volumes for their own CI source.
     * @param bool $includeAttachments Read the volume memberships of every observed server.
     * @param bool $includeMariaDb Read the selected regional MariaDB cluster lists.
     * @param bool $includePostgreSql Read selected PostgreSQL cluster lists.
     * @param bool $includeMongoDb Read selected MongoDB v2 cluster lists.
     * @param bool $includeValkey Read selected Valkey v2 cluster lists.
     * @param bool $includeNatRules Read the rule list of each observed NAT gateway.
     * @param bool $includeCrossConnects Read private cross connects for the CI and LAN memberships.
     * @param bool $includeNlbRules Read the forwarding rules and embedded targets of observed balancers.
     * @param bool $includeClassicBalancers Read classic load balancers for the CI source.
     * @param bool $includeClassicMemberships Read balanced NICs for each classic balancer.
     * @param bool $includeAlbs Read application load balancer network configuration.
     * @param bool $includeAlbRules Include listeners and ordered HTTP actions.
     * @param bool $includeTargetGroups Read contract-wide groups and their observed members.
     * @param bool $includeNfs Read managed NFS clusters on the selected regional API bases.
     * @param bool $includeNfsShares Read the share lists of those clusters.
     * @param list<string> $vpnConnectionProtocols VPN protocols whose gateway child lists are enabled.
     * @param list<string> $securitySources Enabled security group, membership and firewall rule sources.
     * @param bool $includeBackupUnits Read contract-wide units for volume provisioning assignments.
     * @param bool $includeCertificates Read the three related Certificate Manager lists.
     * @param bool $includeGpus Read attached GPU cards for each observed server.
     * @return array<string,array> Product plans narrowed to the requested sources and their prerequisites.
     * @throws InventoryError If the compute selection lacks a required route or has other than one API base.
     */
    public static function syncProducts(array $products, bool $includeOs, bool $includeReservations = false,
        bool $includeVolumes = false, bool $includeAttachments = false, bool $includeMariaDb = false,
        bool $includePostgreSql = false, bool $includeMongoDb = false, bool $includeValkey = false,
        bool $includeNatRules = false, bool $includeCrossConnects = false, bool $includeNlbRules = false,
        bool $includeClassicBalancers = false, bool $includeClassicMemberships = false,
        bool $includeAlbs = false, bool $includeAlbRules = false, bool $includeTargetGroups = false,
        bool $includeNfs = false, bool $includeNfsShares = false, array $vpnConnectionProtocols = [],
        array $securitySources = [], bool $includeBackupUnits = false, bool $includeCertificates = false,
        bool $includeGpus = false): array
    {
        $compute = $products['compute'] ?? [];
        $paths = ['/datacenters', '/datacenters/{datacenterId}/lans', '/datacenters/{datacenterId}/natgateways',
            '/datacenters/{datacenterId}/networkloadbalancers', VmInventory::TEMPLATE, NicInventory::TEMPLATE];
        if (array_intersect($securitySources, ['groups', 'groupRules', 'vmMemberships', 'nicMemberships'])) {
            $paths[] = SecurityGroupInventory::GROUPS;
        }
        if (in_array('groupRules', $securitySources, true)) {
            $paths[] = SecurityGroupInventory::GROUP_RULES;
        }
        if (in_array('nicRules', $securitySources, true)) {
            $paths[] = SecurityGroupInventory::NIC_RULES;
        }
        if ($includeAlbs || $includeAlbRules || $includeReservations) {
            $paths[] = AlbInventory::BALANCERS;
        }
        if ($includeAlbRules) {
            $paths[] = AlbRoutingInventory::RULES;
        }
        if ($includeTargetGroups) {
            $paths[] = AlbInventory::GROUPS;
        }
        if ($includeClassicBalancers || $includeClassicMemberships || $includeReservations) {
            $paths[] = ClassicLoadBalancerInventory::BALANCERS;
        }
        if ($includeClassicMemberships) {
            $paths[] = ClassicLoadBalancerInventory::MEMBERSHIPS;
        }
        if ($includeGpus) {
            $paths[] = GpuInventory::TEMPLATE;
        }
        if ($includeBackupUnits) {
            $paths[] = '/backupunits';
        }
        if ($includeCrossConnects) {
            $paths[] = '/pccs';
        }
        if ($includeNatRules) {
            $paths[] = NatInventory::RULES;
        }
        if ($includeNlbRules) {
            $paths[] = NlbForwardingInventory::RULES;
        }
        if ($includeReservations) {
            $paths[] = Ipv4Reservations::TEMPLATE;
        }
        if ($includeOs) {
            $paths[] = VmBootImages::IMAGES;
        }
        if ($includeOs || $includeVolumes || $includeAttachments) {
            $paths[] = VmBootImages::VOLUMES;
        }
        if ($includeAttachments) {
            $paths[] = VolumeInventory::ATTACHMENTS;
        }
        if (count($compute['bases'] ?? []) !== 1 || array_diff($paths, array_keys($compute['resources'] ?? []))) {
            throw new InventoryError('vdc_endpoint_outside_selection');
        }
        $compute['resources'] = array_intersect_key($compute['resources'], array_flip($paths));
        $compute['resources'][VmInventory::TEMPLATE]['serverSync'] = true;
        foreach (['vmMemberships' => VmInventory::TEMPLATE, 'nicMemberships' => NicInventory::TEMPLATE] as $source => $template) {
            if (in_array($source, $securitySources, true)) {
                $compute['resources'][$template]['depth'] = 3;
                $compute['resources'][$template]['securityMemberships'] = true;
            }
        }
        foreach ([SecurityGroupInventory::GROUP_RULES, SecurityGroupInventory::NIC_RULES] as $template) {
            if (isset($compute['resources'][$template])) {
                $compute['resources'][$template]['firewallRuleSync'] = true;
            }
        }
        if (isset($compute['resources'][SecurityGroupInventory::GROUPS])) {
            $compute['resources'][SecurityGroupInventory::GROUPS]['securityGroupSync'] = true;
        }
        if (isset($compute['resources'][ClassicLoadBalancerInventory::BALANCERS])) {
            $compute['resources'][ClassicLoadBalancerInventory::BALANCERS]['classicBalancerSync'] = true;
        }
        if ($includeNatRules) {
            $compute['resources'][NatInventory::RULES]['natRuleSync'] = true;
        }
        if ($includeNlbRules) {
            $compute['resources'][NlbForwardingInventory::RULES]['nlbRuleSync'] = true;
        }
        if ($includeAlbRules) {
            $compute['resources'][AlbRoutingInventory::RULES]['albRuleSync'] = true;
        }
        if ($includeTargetGroups) {
            $compute['resources'][AlbInventory::GROUPS]['targetGroupSync'] = true;
        }
        $databases = $includeMariaDb ? array_intersect_key($products, MariaDbInventory::PRODUCTS) : [];
        if ($includePostgreSql) {
            $databases += array_intersect_key($products, PostgreSqlInventory::PRODUCTS);
        }
        if ($includeMongoDb) {
            $databases += array_intersect_key($products, MongoDbInventory::PRODUCTS);
        }
        if ($includeValkey) {
            $databases += array_intersect_key($products, ValkeyInventory::PRODUCTS);
        }
        $cert = $includeCertificates ? ($products['cert'] ?? null) : null;
        $nfs = $products['nfs'] ?? null;
        $vpn = $products['vpn'] ?? null;
        $products = ['compute' => $compute];
        if ($cert !== null) {
            $cert['resources'] = array_intersect_key($cert['resources'], array_flip(CertificateInventory::PATHS));
            $products['cert'] = $cert;
        }
        if ($vpn !== null) {
            $children = array_intersect_key(VpnConnectionInventory::TEMPLATES, array_flip($vpnConnectionProtocols));
            $paths = ['/ipsecgateways', '/wireguardgateways', ...array_values($children)];
            $vpn['resources'] = array_intersect_key($vpn['resources'], array_flip($paths));
            $products['vpn'] = $vpn;
        }
        if ($nfs !== null && ($includeNfs || $includeNfsShares)) {
            $paths = $includeNfsShares ? [NfsInventory::CLUSTERS, NfsInventory::SHARES] : [NfsInventory::CLUSTERS];
            $nfs['resources'] = array_intersect_key($nfs['resources'], array_flip($paths));
            $products['nfs'] = $nfs;
        }
        foreach ($databases as $product => $plan) {
            $plan['resources'] = array_intersect_key($plan['resources'], [DatabaseClusterInventory::CLUSTERS => true]);
            $products[$product] = $plan;
        }
        return $products;
    }

    /**
     * Persist a private snapshot and report whether all its scopes were read.
     *
     * @param string $root Collector root under which the private .tmp/inventory report directory is created.
     * @param array<string,mixed> $report Collected inventory, scope statuses and timing metadata.
     * @return bool True for a complete inventory, false when any selected scope was incomplete.
     * @throws InventoryError If the output directory or either report cannot be written.
     * @throws \JsonException If the report or scope counts cannot be encoded.
     * @throws \Random\RandomException If the random report directory suffix cannot be generated.
     */
    private static function save(string $root, array $report): bool
    {
        $directory = $root . '/.tmp/inventory/' . gmdate('Ymd\THis\Z') . '-' . bin2hex(random_bytes(5));
        if (!mkdir($directory, 0700, true)) {
            throw new InventoryError('output_directory_failed');
        }
        $json = json_encode($report,JSON_THROW_ON_ERROR|JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES) . "\n";
        $tmp = $directory . '/inventory.tmp';
        $summary = Summary::markdown($report);
        if (file_put_contents($directory . '/coverage.md', $summary, LOCK_EX) !== strlen($summary)) {
            throw new InventoryError('coverage_write_failed');
        }
        if (file_put_contents($tmp,$json,LOCK_EX) !== strlen($json) || !rename($tmp,$directory.'/inventory.json')) {
            throw new InventoryError('inventory_write_failed');
        }
        echo 'Inventory report: .tmp/inventory/', basename($directory), "/inventory.json\n";
        $counts = array_count_values(array_column($report['scopes'],'status'));
        ksort($counts);
        echo 'Scope results: ', json_encode($counts,JSON_THROW_ON_ERROR), "\n";
        return $report['complete'];
    }
}
