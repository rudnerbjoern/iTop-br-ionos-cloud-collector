<?php

/**
 * Configure and run a shared IONOS inventory for collection and synchronization.
 *
 * @copyright   Copyright (C) 2026 Björn Rudner
 * @license     https://www.gnu.org/licenses/gpl-3.0.en.html
 */

declare(strict_types=1);

namespace BR\IonosCloud\Collector;

require_once __DIR__.'/IonosApi.php';
require_once __DIR__.'/Inventory.php';
require_once __DIR__.'/Summary.php';
require_once __DIR__.'/VmBootImages.php';
require_once __DIR__.'/NicInventory.php';
require_once __DIR__.'/VolumeInventory.php';
require_once __DIR__.'/ClassicLoadBalancerInventory.php';
require_once __DIR__.'/SecurityGroupInventory.php';
require_once __DIR__.'/NatInventory.php';
require_once __DIR__.'/AlbInventory.php';
require_once __DIR__.'/AlbRoutingInventory.php';
require_once __DIR__.'/NlbForwardingInventory.php';
require_once __DIR__.'/VpnConnectionInventory.php';

/**
 * Inventory entry point shared by the standalone CLI and Combodo Base.
 *
 * Responsibilities:
 * - Select the products and endpoints required for the run.
 * - Collect the shared inventory and persist its coverage report.
 *
 * Notes:
 * - The synchronization path can restrict reads to the endpoints needed by enabled collectors.
 *
 * @since 0.1.0
 */
final class Run
{
    /**
     * Collect the selected product inventory and write its local coverage and JSON reports.
     *
     * @param string $sRoot Private installation or checkout containing local configuration and output.
     * @param array<string,mixed> $aConfig Settings from the collector parameter files, including the IONOS credential.
     * @return bool True only when all selected scopes were read completely.
     * @throws InventoryError On invalid configuration or persistence failure.
     * @throws \JsonException If the resource catalog cannot be decoded or the report cannot be encoded.
     * @throws \Random\RandomException If the random report directory suffix cannot be generated.
     * @throws \RuntimeException If the resource plan or a VPN network cannot be read.
     */
    public static function Execute(string $sRoot, #[\SensitiveParameter] array $aConfig): bool
    {
        $report = self::Read($aConfig);
        return self::Save($sRoot, $report);
    }

    /**
     * Return the resource plans whose products and API bases match the operator configuration.
     *
     * @param array<string,mixed> $aConfig Collector settings selecting products and API bases, with "all" as the
     * default for either.
     * @return array<string,array{bases:list<string>,resources:array<string,array<mixed>>}>
     *     Product plans restricted to the selected bases.
     * @throws InventoryError If a requested product or API base is unknown.
     * @throws \JsonException If the packaged resource catalog contains invalid JSON.
     * @throws \RuntimeException If the packaged resource plan cannot be read.
     */
    public static function SelectedProducts(array $aConfig): array
    {
        $all = json_decode(
            file_get_contents(__DIR__.'/../resources.json') ?: throw new \RuntimeException(
                'Cannot read the collector definition.'
            ),
            true,
            flags: JSON_THROW_ON_ERROR
        );
        $selection = trim((string)($aConfig['ionos_products'] ?? 'all'));
        $products = $all;
        if ($selection !== 'all') {
            $names = array_map('trim', explode(',', $selection));
            if (array_diff($names, array_keys($all))) {
                throw new InventoryError('unknown_product');
            }
            $products = array_intersect_key($all, array_flip($names));
        }
        $baseSelection = trim((string) ($aConfig['ionos_api_bases'] ?? 'all'));
        if ($baseSelection !== 'all') {
            $requested = array_map('trim', explode(',', $baseSelection));
            $known = array_values(array_merge(...array_column($products, 'bases')));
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
     * @param array<string,mixed> $aConfig Inventory configuration shared by both entry points.
     * @param bool $bSyncOnly Restrict API reads to enabled synchronization inputs when true, or use the full selection
     * when false.
     * @param bool $bIncludeOs Read boot-image evidence when OS synchronization is enabled.
     * @param array<array-key, mixed>|null $selectedProducts Plans previously selected from the packaged resource
     * catalog.
     * @param bool $bIncludeReservations Read contract IPv4 reservations for TeemIP synchronization.
     * @param bool $bIncludeVolumes Read attached and detached volumes for their own CI source.
     * @param bool $bIncludeAttachments Read the volume memberships of every observed server.
     * @param bool $bIncludeMariaDb Read the selected regional MariaDB cluster lists.
     * @param bool $bIncludePostgreSql Read selected PostgreSQL cluster lists.
     * @param bool $bIncludeMongoDb Read selected MongoDB v2 cluster lists.
     * @param bool $bIncludeValkey Read selected Valkey v2 cluster lists.
     * @param bool $bIncludeNatRules Read the rule list of each observed NAT gateway.
     * @param bool $bIncludeCrossConnects Read private cross connects for the CI and LAN memberships.
     * @param bool $bIncludeNlbRules Read the forwarding rules and embedded targets of observed balancers.
     * @param bool $bIncludeClassicBalancers Read classic load balancers for the CI source.
     * @param bool $bIncludeClassicMemberships Read balanced NICs for each classic balancer.
     * @param bool $bIncludeAlbs Read application load balancer network configuration.
     * @param bool $bIncludeAlbRules Include listeners and ordered HTTP actions.
     * @param bool $bIncludeTargetGroups Read contract-wide groups and their observed members.
     * @param bool $bIncludeNfs Read managed NFS clusters on the selected regional API bases.
     * @param bool $bIncludeNfsShares Read the share lists of those clusters.
     * @param list<string> $aVpnConnectionProtocols VPN protocols whose gateway child lists are enabled.
     * @param list<string> $aSecuritySources Enabled security group, membership and firewall rule sources.
     * @param bool $bIncludeBackupUnits Read contract-wide units for volume provisioning assignments.
     * @param bool $bIncludeCertificates Read the three related Certificate Manager lists.
     * @param bool $bIncludeGpus Read attached GPU cards for each observed server.
     * @return array{startedAt:string,finishedAt:string,complete:bool,scopes:list<array<array-key, mixed>>} Snapshot
     * including selection and completeness evidence.
     * @throws InventoryError If product selection, timeout, credentials or collection configuration are invalid.
     * @throws \JsonException If the packaged resource catalog cannot be decoded.
     * @throws \RuntimeException If the resource plan or a VPN network cannot be read.
     */
    public static function Read(
        #[\SensitiveParameter] array $aConfig,
        bool $bSyncOnly = false,
        bool $bIncludeOs = true,
        ?array $selectedProducts = null,
        bool $bIncludeReservations = false,
        bool $bIncludeVolumes = false,
        bool $bIncludeAttachments = false,
        bool $bIncludeMariaDb = false,
        bool $bIncludePostgreSql = false,
        bool $bIncludeMongoDb = false,
        bool $bIncludeValkey = false,
        bool $bIncludeNatRules = false,
        bool $bIncludeCrossConnects = false,
        bool $bIncludeNlbRules = false,
        bool $bIncludeClassicBalancers = false,
        bool $bIncludeClassicMemberships = false,
        bool $bIncludeAlbs = false,
        bool $bIncludeAlbRules = false,
        bool $bIncludeTargetGroups = false,
        bool $bIncludeNfs = false,
        bool $bIncludeNfsShares = false,
        array $aVpnConnectionProtocols = [],
        array $aSecuritySources = [],
        bool $bIncludeBackupUnits = false,
        bool $bIncludeCertificates = false,
        bool $bIncludeGpus = false,
    ): array {
        $products = $selectedProducts ?? self::SelectedProducts($aConfig);
        if ($bSyncOnly) {
            $products = self::SyncProducts(
                $products,
                $bIncludeOs,
                $bIncludeReservations,
                $bIncludeVolumes,
                $bIncludeAttachments,
                $bIncludeMariaDb,
                $bIncludePostgreSql,
                $bIncludeMongoDb,
                $bIncludeValkey,
                $bIncludeNatRules,
                $bIncludeCrossConnects,
                $bIncludeNlbRules,
                $bIncludeClassicBalancers,
                $bIncludeClassicMemberships,
                $bIncludeAlbs,
                $bIncludeAlbRules,
                $bIncludeTargetGroups,
                $bIncludeNfs,
                $bIncludeNfsShares,
                $aVpnConnectionProtocols,
                $aSecuritySources,
                $bIncludeBackupUnits,
                $bIncludeCertificates,
                $bIncludeGpus
            );
        }
        $pageSize = (int)($aConfig['ionos_page_size'] ?? 100);
        $timeout = (int)($aConfig['ionos_timeout'] ?? 20);
        if ($timeout < 1 || $timeout > 120) {
            throw new InventoryError('invalid_timeout');
        }
        $token = (string) ($aConfig['ionos_token'] ?? '');
        if ($token === '') {
            throw new InventoryError('token_missing');
        }
        $contract = trim((string)($aConfig['ionos_contract_number'] ?? ''));
        $api = new IonosApi(
            $token,
            array_values(array_merge(...array_column($products, 'bases'))),
            $timeout,
            $contract
        );
        $inventory = new Inventory($api->Get(...), $pageSize, (int)($aConfig['ionos_max_pages'] ?? 500));
        $started = gmdate(DATE_ATOM);
        $report = $inventory->Collect($products);
        if (!$bSyncOnly && isset($products['objectstoragemanagement']) && !empty($aConfig['ionos_s3_credentials'])) {
            require_once __DIR__.'/S3BucketInventory.php';
            $owners = S3BucketInventory::Observe(
                $aConfig['ionos_s3_credentials'],
                $timeout,
                /**
                 * Record a redacted coverage error while preserving other owners' observations.
                 *
                 * @param string $message Explanation supplied by the credential-safe inventory reader.
                 */
                static function (string $message) use (&$report): void {
                    $report['complete'] = false;
                    $report['scopes'][] = [
                        'product' => 'objectstoragemanagement',
                        'template' => 'S3 ListBuckets',
                        'path' => '/',
                        'status' => 'incomplete',
                        'complete' => false,
                        'pages' => 0,
                        'items' => [],
                        'detail' => $message
                    ];
                }
            );
            foreach ($owners as $owner) {
                $report['scopes'][] = [
                    'product' => 'objectstoragemanagement',
                    'template' => 'S3 ListBuckets',
                    'path' => '/',
                    'status' => 'ok',
                    'complete' => true,
                    'pages' => 1,
                    'owner_type' => $owner['owner_type'],
                    'owner_identifier' => $owner['owner_identifier'],
                    'items' => $owner['buckets']
                ];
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
        $report['planSha256'] = hash_file('sha256', __DIR__.'/../resources.json');
        return $report;
    }

    /**
     * Select the provider endpoints used by an enabled synchronization phase.
     *
     * @param array<string,array{bases:list<string>,resources:array<string,array<mixed>>}> $aProducts
     *     Selected plans keyed by product name.
     * @param bool $bIncludeOs Read boot-image evidence when OS synchronization is enabled.
     * @param bool $bIncludeReservations Read contract IPv4 reservations for TeemIP synchronization.
     * @param bool $bIncludeVolumes Read attached and detached volumes for their own CI source.
     * @param bool $bIncludeAttachments Read the volume memberships of every observed server.
     * @param bool $bIncludeMariaDb Read the selected regional MariaDB cluster lists.
     * @param bool $bIncludePostgreSql Read selected PostgreSQL cluster lists.
     * @param bool $bIncludeMongoDb Read selected MongoDB v2 cluster lists.
     * @param bool $bIncludeValkey Read selected Valkey v2 cluster lists.
     * @param bool $bIncludeNatRules Read the rule list of each observed NAT gateway.
     * @param bool $bIncludeCrossConnects Read private cross connects for the CI and LAN memberships.
     * @param bool $bIncludeNlbRules Read the forwarding rules and embedded targets of observed balancers.
     * @param bool $bIncludeClassicBalancers Read classic load balancers for the CI source.
     * @param bool $bIncludeClassicMemberships Read balanced NICs for each classic balancer.
     * @param bool $bIncludeAlbs Read application load balancer network configuration.
     * @param bool $bIncludeAlbRules Include listeners and ordered HTTP actions.
     * @param bool $bIncludeTargetGroups Read contract-wide groups and their observed members.
     * @param bool $bIncludeNfs Read managed NFS clusters on the selected regional API bases.
     * @param bool $bIncludeNfsShares Read the share lists of those clusters.
     * @param list<string> $aVpnConnectionProtocols VPN protocols whose gateway child lists are enabled.
     * @param list<string> $aSecuritySources Enabled security group, membership and firewall rule sources.
     * @param bool $bIncludeBackupUnits Read contract-wide units for volume provisioning assignments.
     * @param bool $bIncludeCertificates Read the three related Certificate Manager lists.
     * @param bool $bIncludeGpus Read attached GPU cards for each observed server.
     * @return array<string,array{bases:list<string>,resources:array<string,array<mixed>>}>
     *     Requested sources and prerequisites.
     * @throws InventoryError If the compute selection lacks a required route or has other than one API base.
     */
    public static function SyncProducts(
        array $aProducts,
        bool $bIncludeOs,
        bool $bIncludeReservations = false,
        bool $bIncludeVolumes = false,
        bool $bIncludeAttachments = false,
        bool $bIncludeMariaDb = false,
        bool $bIncludePostgreSql = false,
        bool $bIncludeMongoDb = false,
        bool $bIncludeValkey = false,
        bool $bIncludeNatRules = false,
        bool $bIncludeCrossConnects = false,
        bool $bIncludeNlbRules = false,
        bool $bIncludeClassicBalancers = false,
        bool $bIncludeClassicMemberships = false,
        bool $bIncludeAlbs = false,
        bool $bIncludeAlbRules = false,
        bool $bIncludeTargetGroups = false,
        bool $bIncludeNfs = false,
        bool $bIncludeNfsShares = false,
        array $aVpnConnectionProtocols = [],
        array $aSecuritySources = [],
        bool $bIncludeBackupUnits = false,
        bool $bIncludeCertificates = false,
        bool $bIncludeGpus = false
    ): array {
        $compute = $aProducts['compute'] ?? [];
        $paths = ['/datacenters', '/datacenters/{datacenterId}/lans', '/datacenters/{datacenterId}/natgateways',
            '/datacenters/{datacenterId}/networkloadbalancers', VmInventory::TEMPLATE, NicInventory::TEMPLATE];
        if (array_intersect($aSecuritySources, ['groups', 'groupRules', 'vmMemberships', 'nicMemberships'])) {
            $paths[] = SecurityGroupInventory::GROUPS;
        }
        if (in_array('groupRules', $aSecuritySources, true)) {
            $paths[] = SecurityGroupInventory::GROUP_RULES;
        }
        if (in_array('nicRules', $aSecuritySources, true)) {
            $paths[] = SecurityGroupInventory::NIC_RULES;
        }
        if ($bIncludeAlbs || $bIncludeAlbRules || $bIncludeReservations) {
            $paths[] = AlbInventory::BALANCERS;
        }
        if ($bIncludeAlbRules) {
            $paths[] = AlbRoutingInventory::RULES;
        }
        if ($bIncludeTargetGroups) {
            $paths[] = AlbInventory::GROUPS;
        }
        if ($bIncludeClassicBalancers || $bIncludeClassicMemberships || $bIncludeReservations) {
            $paths[] = ClassicLoadBalancerInventory::BALANCERS;
        }
        if ($bIncludeClassicMemberships) {
            $paths[] = ClassicLoadBalancerInventory::MEMBERSHIPS;
        }
        if ($bIncludeGpus) {
            $paths[] = GpuInventory::TEMPLATE;
        }
        if ($bIncludeBackupUnits) {
            $paths[] = '/backupunits';
        }
        if ($bIncludeCrossConnects) {
            $paths[] = '/pccs';
        }
        if ($bIncludeNatRules) {
            $paths[] = NatInventory::RULES;
        }
        if ($bIncludeNlbRules) {
            $paths[] = NlbForwardingInventory::RULES;
        }
        if ($bIncludeReservations) {
            $paths[] = Ipv4Reservations::TEMPLATE;
        }
        if ($bIncludeOs) {
            $paths[] = VmBootImages::IMAGES;
        }
        if ($bIncludeOs || $bIncludeVolumes || $bIncludeAttachments) {
            $paths[] = VmBootImages::VOLUMES;
        }
        if ($bIncludeAttachments) {
            $paths[] = VolumeInventory::ATTACHMENTS;
        }
        $resources = $compute['resources'] ?? [];
        if (count($compute['bases'] ?? []) !== 1 || array_diff($paths, array_keys($resources))) {
            throw new InventoryError('vdc_endpoint_outside_selection');
        }
        $compute['resources'] = array_intersect_key($compute['resources'], array_flip($paths));
        $compute['resources'][VmInventory::TEMPLATE]['serverSync'] = true;
        foreach (
            [
            'vmMemberships' => VmInventory::TEMPLATE,
            'nicMemberships' => NicInventory::TEMPLATE
            ] as $source => $template
        ) {
            if (in_array($source, $aSecuritySources, true)) {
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
        if ($bIncludeNatRules) {
            $compute['resources'][NatInventory::RULES]['natRuleSync'] = true;
        }
        if ($bIncludeNlbRules) {
            $compute['resources'][NlbForwardingInventory::RULES]['nlbRuleSync'] = true;
        }
        if ($bIncludeAlbRules) {
            $compute['resources'][AlbRoutingInventory::RULES]['albRuleSync'] = true;
        }
        if ($bIncludeTargetGroups) {
            $compute['resources'][AlbInventory::GROUPS]['targetGroupSync'] = true;
        }
        $databases = $bIncludeMariaDb ? array_intersect_key($aProducts, MariaDbInventory::PRODUCTS) : [];
        if ($bIncludePostgreSql) {
            $databases += array_intersect_key($aProducts, PostgreSqlInventory::PRODUCTS);
        }
        if ($bIncludeMongoDb) {
            $databases += array_intersect_key($aProducts, MongoDbInventory::PRODUCTS);
        }
        if ($bIncludeValkey) {
            $databases += array_intersect_key($aProducts, ValkeyInventory::PRODUCTS);
        }
        $cert = $bIncludeCertificates ? ($aProducts['cert'] ?? null) : null;
        $nfs = $aProducts['nfs'] ?? null;
        $vpn = $aProducts['vpn'] ?? null;
        $aProducts = ['compute' => $compute];
        if ($cert !== null) {
            $cert['resources'] = array_intersect_key($cert['resources'], array_flip(CertificateInventory::PATHS));
            $aProducts['cert'] = $cert;
        }
        if ($vpn !== null) {
            $children = array_intersect_key(VpnConnectionInventory::TEMPLATES, array_flip($aVpnConnectionProtocols));
            $paths = ['/ipsecgateways', '/wireguardgateways', ...array_values($children)];
            $vpn['resources'] = array_intersect_key($vpn['resources'], array_flip($paths));
            $aProducts['vpn'] = $vpn;
        }
        if ($nfs !== null && ($bIncludeNfs || $bIncludeNfsShares)) {
            $paths = $bIncludeNfsShares ? [NfsInventory::CLUSTERS, NfsInventory::SHARES] : [NfsInventory::CLUSTERS];
            $nfs['resources'] = array_intersect_key($nfs['resources'], array_flip($paths));
            $aProducts['nfs'] = $nfs;
        }
        foreach ($databases as $product => $plan) {
            $plan['resources'] = array_intersect_key($plan['resources'], [DatabaseClusterInventory::CLUSTERS => true]);
            $aProducts[$product] = $plan;
        }
        return $aProducts;
    }

    /**
     * Persist a private snapshot and report whether all its scopes were read.
     *
     * @param string $sRoot Collector root under which the private .tmp/inventory report directory is created.
     * @param array{startedAt:string,finishedAt:string,complete:bool,scopes:list<array<array-key, mixed>>} $aReport
     *     Collected inventory, scope statuses and timing metadata.
     * @return bool True for a complete inventory, false when any selected scope was incomplete.
     * @throws InventoryError If the output directory or either report cannot be written.
     * @throws \JsonException If the report or scope counts cannot be encoded.
     * @throws \Random\RandomException If the random report directory suffix cannot be generated.
     */
    private static function Save(string $sRoot, array $aReport): bool
    {
        $directory = $sRoot.'/.tmp/inventory/'.gmdate('Ymd\THis\Z').'-'.bin2hex(random_bytes(5));
        if (!mkdir($directory, 0700, true)) {
            throw new InventoryError('output_directory_failed');
        }
        $json = json_encode($aReport, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n";
        $tmp = $directory.'/inventory.tmp';
        $summary = Summary::Markdown($aReport);
        if (file_put_contents($directory.'/coverage.md', $summary, LOCK_EX) !== strlen($summary)) {
            throw new InventoryError('coverage_write_failed');
        }
        if (file_put_contents($tmp, $json, LOCK_EX) !== strlen($json) || !rename($tmp, $directory.'/inventory.json')) {
            throw new InventoryError('inventory_write_failed');
        }
        echo 'Inventory report: .tmp/inventory/', basename($directory), "/inventory.json\n";
        $counts = array_count_values(array_column($aReport['scopes'], 'status'));
        ksort($counts);
        echo 'Scope results: ', json_encode($counts, JSON_THROW_ON_ERROR), "\n";
        return $aReport['complete'];
    }
}
