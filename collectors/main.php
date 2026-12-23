<?php

/**
 * Register IONOS inventory and synchronization collectors with Combodo Data Collector Base.
 *
 * @copyright   Copyright (C) 2026 Björn Rudner
 * @license     https://www.gnu.org/licenses/gpl-3.0.en.html
 */

declare(strict_types=1);

namespace BR\IonosCloud\Collector;

use Collector;
use Orchestrator;
use RuntimeException;
use Utils;

require_once __DIR__.'/src/Run.php';
require_once __DIR__.'/src/Diagnostics.php';
require_once __DIR__.'/src/DiagnosticParameters.php';

BaseDiagnostics::Install();

if (Utils::ReadBooleanParameter('dump_config_only', false)) {
    return;
}
/**
 * Read the inventory settings from the active Combodo Base configuration.
 *
 * @return array<string,mixed> IONOS parameters keyed by name, including the configured bearer credential.
 */
function InventoryConfig(): array
{
    $config = [];
    foreach (
        ['ionos_token', 'ionos_contract_number', 'ionos_products', 'ionos_api_bases',
        'ionos_timeout', 'ionos_page_size', 'ionos_max_pages', 'ionos_s3_credentials'] as $key
    ) {
        $config[$key] = Utils::GetConfigurationValue($key, null);
    }
    return $config;
}

/**
 * Inventory report collector for the Combodo orchestration lifecycle.
 *
 * Responsibilities:
 * - Run the configured IONOS inventory and expose its version and name to the Base logger.
 *
 * Notes:
 * - This phase produces the inventory report without configuring an iTop source.
 *
 * @since 0.1.0
 */
final class IonosCloudInventoryCollector extends Collector
{
    /**
     * Initialize the local inventory report collector. This phase needs no synchronization data source.
     *
     * @return void
     */
    public function Init(): void
    {
        // Inventory writes a local report and has no iTop synchronization data source.
    }

    /**
     * Identify the inventory phase in the Base log.
     *
     * @return string Display name used by the orchestrator.
     */
    public function GetName()
    {
        return 'IONOS Cloud inventory';
    }

    /**
     * Read the release identifier installed alongside this collector.
     *
     * @return string Packaged version, or 'development' when the version file is absent.
     */
    public function GetVersion()
    {
        $file = __DIR__.'/VERSION';
        return is_file($file) ? trim(file_get_contents($file) ?: '') : 'development';
    }

    /**
     * Collect a fresh IONOS inventory and write its local coverage report.
     *
     * @param int $iMaxChunkSize Base CSV chunk size, unused in report mode. API pagination uses ionos_page_size.
     * @return bool True when all requested collection scopes are complete.
     * @throws InventoryError If configuration is invalid or the local report cannot be saved.
     * @throws \JsonException If JSON processing fails.
     * @throws \RuntimeException If the resource plan or a VPN network cannot be read.
     */
    public function Collect($iMaxChunkSize = 0)
    {
        return Run::Execute(rtrim(APPROOT, '/\\'), InventoryConfig());
    }
}

Orchestrator::AddRequirement('8.3.0');
$collectOnly = Utils::ReadBooleanParameter('collect_only', false);
$configureOnly = Utils::ReadBooleanParameter('configure_only', false);
if (Utils::ReadBooleanParameter('synchro_only', false) || ($collectOnly && $configureOnly)) {
    throw new RuntimeException(
        'Use the default command for a fresh VDC sync, or one of --collect_only and --configure_only.'
    );
}
if ($collectOnly) {
    Orchestrator::AddCollector(1, IonosCloudInventoryCollector::class);
    return;
}

require_once __DIR__.'/src/SourceInventory.php';
require_once __DIR__.'/src/VdcSync.php';
require_once __DIR__.'/src/VdcCollector.php';
require_once __DIR__.'/src/LanSync.php';
require_once __DIR__.'/src/MariaDbInventory.php';
require_once __DIR__.'/src/PostgreSqlInventory.php';
require_once __DIR__.'/src/MongoDbInventory.php';
require_once __DIR__.'/src/ValkeyInventory.php';
require_once __DIR__.'/src/ManagedDatabaseCollectors.php';
require_once __DIR__.'/src/CertificateCollectors.php';
require_once __DIR__.'/src/ObjectStorageBucketCollector.php';
require_once __DIR__.'/src/CertificateInventory.php';
require_once __DIR__.'/src/NfsCollectors.php';
require_once __DIR__.'/src/NfsInventory.php';
require_once __DIR__.'/src/LanCollector.php';
require_once __DIR__.'/src/LanSubnetLinkCollectors.php';
require_once __DIR__.'/src/PrivateCrossConnectCollector.php';
require_once __DIR__.'/src/VolumeCollectors.php';
require_once __DIR__.'/src/SecurityGroupCollectors.php';
require_once __DIR__.'/src/ClassicLoadBalancerCollectors.php';
require_once __DIR__.'/src/VdcIpv6BlockCollector.php';
require_once __DIR__.'/src/VdcIpv6AllocationCollector.php';
require_once __DIR__.'/src/NatInventory.php';
require_once __DIR__.'/src/NatCollectors.php';
require_once __DIR__.'/src/NetworkIpSources.php';
require_once __DIR__.'/src/NlbInventory.php';
require_once __DIR__.'/src/NlbCollectors.php';
require_once __DIR__.'/src/AlbCollectors.php';
require_once __DIR__.'/src/AlbRoutingCollectors.php';
require_once __DIR__.'/src/VpnCollectors.php';
require_once __DIR__.'/src/VpnConnectionCollectors.php';
require_once __DIR__.'/src/VmOperatingSystems.php';
require_once __DIR__.'/src/OSCatalogCollectors.php';
require_once __DIR__.'/src/VmCollector.php';
require_once __DIR__.'/src/GpuCollector.php';
require_once __DIR__.'/src/NicCollectors.php';

$org = filter_var(Utils::GetConfigurationValue('ionos_org_id'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
$provider = filter_var(
    Utils::GetConfigurationValue('ionos_provider_id'),
    FILTER_VALIDATE_INT,
    ['options' => ['min_range' => 1]]
);
if (!$org || !$provider) {
    throw new RuntimeException('Set ionos_org_id and ionos_provider_id to existing iTop organization IDs.');
}
if (
    trim(Utils::GetConfigurationValue('itop_url')) === ''
    || (Utils::GetConfigurationValue('itop_token') === '' && Utils::GetConfigurationValue('itop_login') === '')
) {
    throw new RuntimeException('Set the iTop URL and target credentials before running VDC synchronization.');
}
// Base CSVs share a data directory. Keep configuration, collection and synchronization in one exclusive run.
$lock = fopen(Utils::GetDataFilePath('ionos-vdc.lock'), 'c');
if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
    throw new RuntimeException('Cannot acquire the VDC synchronization lock in data_path.');
}
register_shutdown_function(
    /**
     * Release the exclusive inventory lock when the process exits.
     *
     * @return void
     */
    static function () use ($lock): void {
        fclose($lock);
    }
);

$client = new \RestClient();
$client->SetVersion('1.4');
$capabilities = VdcSync::TargetCapabilities($client->Get(...));
Utils::CheckModuleInstallation('br-cloud-datamodel/0.4.0', true, $client);
Utils::CheckModuleInstallation('br-ionos-cloud-datamodel/0.4.0', true, $client);
if ($capabilities['ipam']) {
    Utils::CheckModuleInstallation('br-cloud-datamodel-bridge-for-teemip/0.4.0', true, $client);
}
if ($capabilities['ipv6']) {
    Utils::CheckModuleInstallation('teemip-ipv6-mgmt', true, $client);
}
$resolver = new VdcResolver($client->Get(...));
$resolver->Organization($org);
$resolver->Organization($provider);
$config = InventoryConfig();
$contract = trim((string) ($config['ionos_contract_number'] ?? ''));
if ($contract !== '' && !ctype_digit($contract)) {
    throw new RuntimeException('Invalid IONOS contract number.');
}
$sourceScope = "org $org - provider $provider".($contract === '' ? '' : " - contract $contract");
SourceDefinitions::Load(new CheckedTargetRead($client->Get(...)), $sourceScope);
$vdcs = $lans = $gateways = $balancers = [];
$servers = $vpnGateways = [];
$report = [];
require_once __DIR__.'/src/IonosCollectionPlan.php';
$products = Run::SelectedProducts($config);
IonosCollectionPlan::$bUseBuckets = isset($products['objectstoragemanagement']);
IonosCollectionPlan::$bUseCertificates = isset($products['cert']);
IonosCollectionPlan::$bUseVpn = isset($products['vpn']);
IonosCollectionPlan::$bUseMariaDb = isset($products['dbaas/mariadb']) || isset($products['mariadb-v1']);
IonosCollectionPlan::$bUsePostgreSql = (bool) array_intersect_key($products, PostgreSqlInventory::PRODUCTS);
IonosCollectionPlan::$bUseMongoDb = (bool) array_intersect_key($products, MongoDbInventory::PRODUCTS);
IonosCollectionPlan::$bUseValkey = (bool) array_intersect_key($products, ValkeyInventory::PRODUCTS);
IonosCollectionPlan::$bUseNfs = isset($products['nfs']) && $capabilities['storage'];
IonosCollectionPlan::$bUseNfsBridge = $capabilities['storageBridge'];
IonosCollectionPlan::$bUseIpam = $capabilities['ipam'];
IonosCollectionPlan::$bUseIpv6 = $capabilities['ipv6'];
Orchestrator::UseCollectionPlan(IonosCollectionPlan::class);
$plan = IonosCollectionPlan::GetPlan();
$enabled = array_column($plan->GetSortedLaunchSequence(), 'enable', 'name');
$ipOrg = $org;
$ipSources = [\BRIonosNatIpv4Collector::class, \BRIonosNatIpv6Collector::class];
$lanLinkSources = [4 => \BRIonosLanIpv4SubnetLinkCollector::class, 6 => \BRIonosLanIpv6SubnetLinkCollector::class];
if ($capabilities['ipam']) {
    $ipOrg = SourceInventory::Prepare(
        [...$ipSources, \BRIonosLanIpv4SubnetCollector::class, ...$lanLinkSources],
        /**
         * Choose the organization that owns the TeemIP addresses for this run.
         *
         * @return int Configured IP organization ID, or the CI organization ID when no override is set.
         * @throws RuntimeException If the override is invalid or cannot be resolved in iTop.
         */
        static function () use ($org, $resolver): int {
            $value = trim((string) Utils::GetConfigurationValue('ionos_ip_org_id'));
            if ($value === '') {
                return $org;
            }
            $id = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($id === false) {
                throw new RuntimeException(
                    'Set ionos_ip_org_id to an existing positive iTop organization ID or leave it empty.'
                );
            }
            return $resolver->Organization($id);
        }
    ) ?? $org;
}
$familyEnabled = ($enabled['BRIonosOSFamilyCollector'] ?? 'no') === 'yes';
$versionEnabled = ($enabled['BRIonosOSVersionCollector'] ?? 'no') === 'yes';
$reservationsEnabled = $capabilities['ipam'] && ($enabled['BRIonosReservedIpv4StatusCollector'] ?? 'no') === 'yes';
$backupUnitsEnabled = ($enabled['BRIonosBackupUnitCollector'] ?? 'no') === 'yes';
$backupUnits = null;
$certificates = null;
$bucketOwners = [];
$gpusEnabled = ($enabled['BRIonosGpuCollector'] ?? 'no') === 'yes';
$gpus = [];
$volumesEnabled = ($enabled['BRIonosBlockVolumeCollector'] ?? 'no') === 'yes';
$attachmentsEnabled = ($enabled['BRIonosVolumeAttachmentCollector'] ?? 'no') === 'yes';
$nfsEnabled = IonosCollectionPlan::$bUseNfs && ($enabled['BRIonosNfsClusterCollector'] ?? 'no') === 'yes';
$sharesEnabled = $nfsEnabled && ($enabled['BRIonosNfsShareCollector'] ?? 'no') === 'yes';
$securitySources = array_intersect([
    'groups' => \BRIonosSecurityGroupCollector::class,
    'groupRules' => \BRIonosSecurityGroupRuleCollector::class,
    'nicRules' => \BRIonosNicFirewallRuleCollector::class,
    'vmMemberships' => \BRIonosSecurityGroupVmCollector::class,
    'nicMemberships' => \BRIonosSecurityGroupNicCollector::class,
], array_keys($enabled, 'yes', true));
$vpnConnectionSources = array_intersect([
    'wireguard' => \BRIonosVpnWireGuardPeerCollector::class,
    'ipsec' => \BRIonosVpnIpsecTunnelCollector::class,
], array_keys($enabled, 'yes', true));
$nfsClusters = $nfsShares = [];
$nlbRulesEnabled = ($enabled['BRIonosNlbForwardingRuleCollector'] ?? 'no') === 'yes';
$classicEnabled = ($enabled['BRIonosClassicLoadBalancerCollector'] ?? 'no') === 'yes';
$classicMembersEnabled = ($enabled['BRIonosClassicLoadBalancerNicCollector'] ?? 'no') === 'yes';
$albEnabled = ($enabled['BRIonosAlbCollector'] ?? 'no') === 'yes';
$groupsEnabled = ($enabled['BRIonosAlbTargetGroupCollector'] ?? 'no') === 'yes';
$albRulesEnabled = ($enabled['BRIonosAlbForwardingRuleCollector'] ?? 'no') === 'yes';
$httpRulesEnabled = ($enabled['BRIonosAlbHttpRuleCollector'] ?? 'no') === 'yes';
$membersEnabled = ($enabled['BRIonosAlbTargetGroupMemberCollector'] ?? 'no') === 'yes';
$albs = $targetGroups = $albRules = $httpRules = $members = [];
$classicBalancers = $classicMembers = [];
$nlbRules = $nlbTargets = [];
$subnetsEnabled = $capabilities['ipam'] && ($enabled['BRIonosLanIpv4SubnetCollector'] ?? 'no') === 'yes'
    && ($enabled['BRIonosLanCollector'] ?? 'no') === 'yes';
$linkLans = $subnets = [];
$lanLinksEnabled = ($enabled['BRIonosLanCollector'] ?? 'no') === 'yes' && $capabilities['ipam']
    && (($subnetsEnabled && ($enabled[$lanLinkSources[4]] ?? 'no') === 'yes')
        || ($capabilities['ipv6'] && ($enabled[$lanLinkSources[6]] ?? 'no') === 'yes'));
$natRulesEnabled = ($enabled['BRIonosNatGatewayRuleCollector'] ?? 'no') === 'yes';
$volumes = $attachments = $reservations = $natRules = [];
$crossConnects = null;
$databaseEngines = [
    \BRIonosMariaDbServiceCollector::class => [
        $plan->bHasMariaDbSources,
        MariaDbInventory::class,
        MariaDbSources::class
    ],
    \BRIonosPostgreSqlServiceCollector::class => [
        $plan->bHasPostgreSqlSources,
        PostgreSqlInventory::class,
        PostgreSqlSources::class
    ],
    \BRIonosMongoDbServiceCollector::class => [
        $plan->bHasMongoDbSources,
        MongoDbInventory::class,
        MongoDbSources::class
    ],
    \BRIonosValkeyServiceCollector::class => [$plan->bHasValkeySources, ValkeyInventory::class, ValkeySources::class],
];
$databaseEngines = array_filter(
    $databaseEngines,
    /**
     * Select database engine families needed by this launch plan.
     *
     * @param array{bool,class-string,class-string} $engine Enabled flag, inventory class and source configuration
     *     class.
     * @return bool True when the plan needs the engine.
     */
    static fn (array $engine) => $engine[0]
);
$databaseServices = array_fill_keys(array_keys($databaseEngines), []);
$databaseCatalogComplete = true;
$vmCatalogInputsValid = true;
$reportWarning = Diagnostics::Warning(...);
$resolveCloud =
    /**
     * Resolve a VDC in the configured provider and customer organizations.
     *
     * @param string $uuid IONOS datacenter UUID.
     * @return int Native Cloud ID.
     * @throws RuntimeException If the parent Cloud cannot be resolved uniquely.
     */
    static fn (string $uuid): int => $resolver->Cloud($provider, $org, $uuid);
if (!$configureOnly) {
    $report = Run::Read(
        $config,
        bSyncOnly: true,
        bIncludeOs: $familyEnabled,
        selectedProducts: $products,
        bIncludeReservations: $reservationsEnabled,
        bIncludeVolumes: $volumesEnabled,
        bIncludeAttachments: $attachmentsEnabled,
        bIncludeMariaDb: $plan->bHasMariaDbSources,
        bIncludePostgreSql: $plan->bHasPostgreSqlSources,
        bIncludeMongoDb: $plan->bHasMongoDbSources,
        bIncludeValkey: $plan->bHasValkeySources,
        bIncludeNatRules: $natRulesEnabled,
        bIncludeCrossConnects: $plan->bHasCrossConnects,
        bIncludeNlbRules: $nlbRulesEnabled,
        bIncludeClassicBalancers: $classicEnabled,
        bIncludeClassicMemberships: $classicMembersEnabled,
        bIncludeAlbs: $albEnabled,
        bIncludeAlbRules: $albRulesEnabled,
        bIncludeTargetGroups: $groupsEnabled,
        bIncludeNfs: $nfsEnabled,
        bIncludeNfsShares: $sharesEnabled,
        aVpnConnectionProtocols: array_keys($vpnConnectionSources),
        aSecuritySources: array_keys($securitySources),
        bIncludeBackupUnits: $backupUnitsEnabled,
        bIncludeCertificates: $plan->bHasCertificateSources,
        bIncludeGpus: $gpusEnabled
    );
    if (IonosCollectionPlan::$bUseBuckets && ($enabled['BRIonosObjectStorageBucketCollector'] ?? 'no') === 'yes') {
        $bucketOwners = S3BucketInventory::Observe(
            $config['ionos_s3_credentials'],
            (int) $config['ionos_timeout'],
            SourceFailures::Report(...)
        );
    }
    if ($plan->bHasCertificateSources) {
        $certificates = SourceInventory::Prepare(
            [\BRIonosCertificateProviderCollector::class, \BRIonosCertificateAutomationCollector::class,
                \BRIonosCertificateCollector::class],
            /**
             * Validate the complete issuance inventory before any of its sources can expire replicas.
             *
             * @return CertificateInventory Contract-wide providers, automation and issued certificates.
             * @throws RuntimeException If any required scope or certificate relationship is incomplete.
             */
            static fn () => CertificateInventory::FromReport($report, $org, $provider)
        );
    }
    if ($backupUnitsEnabled) {
        $backupUnits = SourceInventory::Prepare(
            \BRIonosBackupUnitCollector::class,
            /**
             * Prepare current contract units for native lifecycle and provisioning references.
             *
             * @return array<string,array<array-key, mixed>> Unit rows indexed by provider UUID.
             * @throws RuntimeException If the unit list is incomplete or invalid.
             */
            static fn () => VolumeInventory::BackupUnits($report, $org)
        );
    }
    if ($plan->bHasCrossConnects) {
        $crossConnects = SourceInventory::Prepare(
            \BRIonosPrivateCrossConnectCollector::class,
            /**
             * Validate the contract-wide private cross-connect inventory.
             *
             * @return PrivateCrossConnectInventory Connections and their reported LAN peers.
             * @throws RuntimeException If the PCC scope or its records fail validation.
             */
            static fn () =>
                PrivateCrossConnectInventory::FromReport($report, $org)
        );
    }
    if ($reservationsEnabled) {
        $reservations = SourceInventory::Prepare(
            \BRIonosReservedIpv4StatusCollector::class,
            /**
             * Read IPv4 reservation membership from the verified compute scope.
             *
             * @return array<array-key, mixed> Reservation blocks and per-address occupancy evidence.
             * @throws RuntimeException If the required compute scope is unavailable.
             * @throws InventoryError If a reservation identity or membership is ambiguous.
             */
            static fn () =>
                Ipv4Reservations::Blocks(SourceInventory::Compute($report, Ipv4Reservations::TEMPLATE))
        ) ?? [];
    }
    $datacenters = '/datacenters';
    $lanTemplate = '/datacenters/{datacenterId}/lans';
    $vdcs = SourceInventory::Prepare(
        \BRIonosVdcCollector::class,
        /**
         * Resolve owning organizations and locations for the observed datacenters.
         *
         * @return list<array<array-key, mixed>> Native Cloud source rows.
         * @throws RuntimeException If VDC coverage, identity or a required reference fails validation.
         */
        static fn () =>
            VdcSync::Rows(SourceInventory::Compute($report, $datacenters), $resolver, $org, $provider)
    );
    $vmCatalogInputsValid = $vdcs !== null;
    $vdcs ??= [];
    $invalidServers =
        /**
         * Block VM synchronization and mark its OS catalog inputs incomplete.
         *
         * @param string $error Diagnostic from validating server coverage.
         * @return void
         */
        static function (string $error) use (&$vmCatalogInputsValid): void {
            $vmCatalogInputsValid = false;
            SourceFailures::Block(\BRIonosVmCollector::class, $error);
        };
    $servers = SourceInventory::Prepare(
        \BRIonosVmCollector::class,
        /**
         * Project the servers observed under each VDC for VM synchronization.
         *
         * @return array<array-key, mixed> VM rows from the accepted server observations.
         */
        static fn () =>
            VmInventory::Rows($report, $vdcs, $invalidServers)
    );
    $vmCatalogInputsValid = $vmCatalogInputsValid && $servers !== null;
    $servers ??= [];
    if ($gpusEnabled && $vmCatalogInputsValid) {
        $gpus = SourceInventory::Prepare(
            \BRIonosGpuCollector::class,
            /**
             * Prepare GPU rows for each VM with a verified card list.
             *
             * @return array<string,list<array<array-key, mixed>>> Native rows keyed by server UUID.
             */
            static fn (): array => GpuInventory::ByServer($report, $servers, $org, SourceFailures::Report(...))
        ) ?? [];
    }
    if ($classicEnabled) {
        $classicBalancers = SourceInventory::Prepare(
            \BRIonosClassicLoadBalancerCollector::class,
            /**
             * Read classic load balancers from the validated VDC inventory.
             *
             * @return array<array-key, mixed> Balancers with their provider IDs and network settings.
             * @throws RuntimeException If a required collection or balancer is invalid.
             */
            static fn () =>
                ClassicLoadBalancerInventory::Balancers($report, $vdcs)
        ) ?? [];
    }
    if ($volumesEnabled) {
        $volumes = SourceInventory::Prepare(
            \BRIonosBlockVolumeCollector::class,
            /**
             * Collect attached and detached block volumes under the observed VDCs.
             *
             * @return array<array-key, mixed> Validated volume source rows.
             * @throws RuntimeException If volume coverage or identity fails validation.
             */
            static fn () =>
                VolumeInventory::Volumes($report, $vdcs, $backupUnits, $reportWarning)
        ) ?? [];
    }
    if ($attachmentsEnabled) {
        $attachments = SourceInventory::Prepare(
            \BRIonosVolumeAttachmentCollector::class,
            /**
             * Resolve the reported server and disk pairs for the attachment source.
             *
             * @return array<array-key, mixed> Validated attachment rows.
             * @throws RuntimeException If the attachment lists are incomplete or report conflicting ownership.
             */
            static fn () =>
                VolumeInventory::Attachments($report, $servers, $volumes)
        ) ?? [];
    }
    $lans = SourceInventory::Prepare(
        \BRIonosLanCollector::class,
        /**
         * Prepare Cloud LAN rows and match reported private cross-connect memberships.
         *
         * @return array<array-key, mixed> LAN source rows scoped to their VDCs.
         * @throws RuntimeException If the required VDC or LAN inventory fails validation.
         */
        static fn () =>
            LanSync::Rows(
                SourceInventory::Compute($report, $datacenters, $lanTemplate),
                $vdcs,
                $crossConnects,
                SourceFailures::Report(...)
            )
    ) ?? [];
    if ($nfsEnabled) {
        $nfsClusters = SourceInventory::Prepare(
            \BRIonosNfsClusterCollector::class,
            /**
             * Prepare file storage clusters with their service LANs.
             *
             * @return array<array-key, mixed> Validated NAS cluster observations.
             * @throws RuntimeException If the required regional inventory or cluster properties are invalid.
             */
            static fn () =>
                NfsInventory::Clusters($report, $lans)
        ) ?? [];
        if ($sharesEnabled) {
            foreach ($nfsClusters as $cluster) {
                try {
                    $nfsShares[$cluster['provider_resource_id']] = NfsInventory::Shares($report, $cluster);
                } catch (\Throwable $error) {
                    // Withhold this source. An empty complete list would authorize native expiry.
                    SourceFailures::Report(Diagnostics::Failure($error));
                }
            }
        }
    }
    if ($subnetsEnabled) {
        $subnets = SourceInventory::Prepare(
            \BRIonosLanIpv4SubnetCollector::class,
            /**
             * Collect IPv4 subnet observations from the validated LAN inventory.
             *
             * @return array<array-key, mixed> Reported prefixes with their VDC and LAN context.
             * @throws RuntimeException If the required compute scopes are unavailable or invalid.
             */
            static fn () =>
                LanIpv4Subnets::Observations(
                    SourceInventory::Compute($report, $datacenters, $lanTemplate),
                    $vdcs,
                    $lans
                )
        ) ?? [];
    }
    if ($lanLinksEnabled) {
        $linkLans = SourceInventory::Prepare(
            $lanLinkSources,
            /**
             * Group reported LAN items by VDC for subnet assignment.
             *
             * @return array<string,array<array-key, mixed>> LAN lists keyed by VDC UUID.
             * @throws RuntimeException If the required LAN lists are missing, ambiguous or incomplete.
             */
            static fn () =>
                VdcChildScopes::Items(SourceInventory::Compute($report, $datacenters, $lanTemplate), $vdcs, 'lans')
        ) ?? [];
    }
    $gateways = SourceInventory::Prepare(
        \BRIonosNatGatewayCollector::class,
        /**
         * Validate the NAT gateway inventory for the selected VDCs.
         *
         * @return array<array-key, mixed> Gateways with their public addresses and LAN attachments.
         * @throws RuntimeException If the compute scopes or a gateway fail validation.
         */
        static fn () =>
            NatInventory::Gateways(SourceInventory::Compute(
                $report,
                $datacenters,
                $lanTemplate,
                '/datacenters/{datacenterId}/natgateways'
            ), $vdcs)
    );
    if ($natRulesEnabled) {
        $natRules = SourceInventory::Prepare(
            \BRIonosNatGatewayRuleCollector::class,
            /**
             * Read translation rules under the observed NAT gateways.
             *
             * @return array<array-key, mixed> Validated NAT rule rows.
             * @throws RuntimeException If gateway rule coverage or rule properties are invalid.
             */
            static fn () =>
                NatInventory::Rules($report, $gateways ?? [])
        ) ?? [];
    }
    $balancers = SourceInventory::Prepare(
        \BRIonosNlbCollector::class,
        /**
         * Resolve listener and backend networks for the observed network load balancers.
         *
         * @return array<array-key, mixed> Balancer observations with their LAN and address assignments.
         * @throws RuntimeException If inventory coverage or network references fail validation.
         */
        static fn () =>
            NlbInventory::LoadBalancers(SourceInventory::Compute(
                $report,
                $datacenters,
                $lanTemplate,
                '/datacenters/{datacenterId}/networkloadbalancers'
            ), $vdcs, $lans)
    );
    if ($nlbRulesEnabled) {
        $nlbRules = SourceInventory::Prepare(
            \BRIonosNlbForwardingRuleCollector::class,
            /**
             * Collect the forwarding rules under each observed network load balancer.
             *
             * @return array<array-key, mixed> Validated rules with their target observations.
             * @throws RuntimeException If any required rule list or rule is invalid.
             */
            static fn () =>
                NlbForwardingInventory::Rules($report, $balancers ?? [])
        ) ?? [];
        if (($enabled['BRIonosNlbRuleTargetCollector'] ?? 'no') === 'yes') {
            $nlbTargets = SourceInventory::Prepare(
                \BRIonosNlbRuleTargetCollector::class,
                /**
                 * Project network load balancer targets for the installed address model.
                 *
                 * @return array<array-key, mixed> Validated forwarding rule endpoints.
                 * @throws RuntimeException If target membership or endpoint properties are invalid.
                 */
                static fn () =>
                    NlbForwardingInventory::Targets($nlbRules, $capabilities['ipam'], $capabilities['ipv6'])
            ) ?? [];
        }
    }
    if ($albEnabled || $reservationsEnabled) {
        $albs = SourceInventory::Prepare(
            \BRIonosAlbCollector::class,
            /**
             * Project the application load balancers and their two LAN roles.
             *
             * @return array<array-key, mixed> Validated balancer observations.
             * @throws RuntimeException If balancer coverage or LAN references fail validation.
             */
            static fn () =>
                AlbInventory::LoadBalancers($report, $vdcs, $lans)
        );
    }
    if ($groupsEnabled) {
        $targetGroups = SourceInventory::Prepare(
            \BRIonosAlbTargetGroupCollector::class,
            /**
             * Read contract-wide target groups, including groups unused by a listener.
             *
             * @return array<array-key, mixed> Target group rows carrying their membership observations.
             * @throws RuntimeException If target group coverage or identity fails validation.
             */
            static fn () =>
                AlbInventory::TargetGroups($report, $org)
        ) ?? [];
    }
    if ($albRulesEnabled) {
        $albRules = SourceInventory::Prepare(
            \BRIonosAlbForwardingRuleCollector::class,
            /**
             * Read listeners and their HTTP actions from the application load balancer inventory.
             *
             * @return array<array-key, mixed> Forwarding rules with their observed HTTP actions.
             * @throws RuntimeException If required forwarding rule coverage or properties are invalid.
             */
            static fn () =>
                AlbRoutingInventory::Rules($report, $albs ?? [])
        ) ?? [];
    }
    if ($httpRulesEnabled) {
        $httpRules = SourceInventory::Prepare(
            \BRIonosAlbHttpRuleCollector::class,
            /**
             * Validate the ordered HTTP actions and their target group references.
             *
             * @return array<array-key, mixed> HTTP rule rows for native synchronization.
             * @throws RuntimeException If an action or a required group reference is invalid.
             */
            static fn () =>
                AlbRoutingInventory::HttpRules($albRules, $targetGroups)
        ) ?? [];
    }
    if ($membersEnabled) {
        $members = SourceInventory::Prepare(
            \BRIonosAlbTargetGroupMemberCollector::class,
            /**
             * Project target group endpoints for the installed address model.
             *
             * @return array<array-key, mixed> Member rows with their backend placement context.
             * @throws RuntimeException If target membership or endpoint properties are invalid.
             */
            static fn () =>
                AlbRoutingInventory::Members(
                    $targetGroups,
                    $httpRules,
                    $albs ?? [],
                    $capabilities['ipam'],
                    $capabilities['ipv6']
                )
        ) ?? [];
    }
    $databaseLans = ($enabled['BRIonosLanCollector'] ?? 'no') === 'yes' ? $lans : null;
    foreach ($databaseEngines as $source => [, $inventory]) {
        // With only the shared software catalog enabled, other engines can still contribute rows.
        $missingService =
            /**
             * Record incomplete database coverage and report the affected engine.
             *
             * @param string $error Diagnostic from the regional database inventory.
             * @return void
             */
            static function (string $error) use ($enabled, $source, &$databaseCatalogComplete): void {
                $databaseCatalogComplete = false;
                if (($enabled[$source] ?? 'no') === 'yes') {
                    SourceFailures::Block($source, $error);
                } else {
                    SourceFailures::Report($error);
                }
            };
        try {
            $databaseServices[$source] = $inventory::Snapshot(
                $report,
                SourceFailures::Report(...),
                $reportWarning,
                $databaseLans,
                $missingService
            );
        } catch (\Throwable $error) {
            $missingService(Diagnostics::Failure($error));
        }
    }
}
\BRIonosObjectStorageBucketCollector::SetOwners($bucketOwners, $org, $provider, $sourceScope);
\BRIonosGpuCollector::SetServers($gpus, $sourceScope);
\BRIonosVdcCollector::SetContext($vdcs, "IONOS VDCs - $sourceScope");
\BRIonosPrivateCrossConnectCollector::SetContext(
    $crossConnects->aRows ?? [],
    "IONOS private cross connects - $sourceScope"
);
\BRIonosLanCollector::SetContext($lans, "IONOS LANs - $sourceScope", $resolveCloud);
if ($subnetsEnabled) {
    \BRIonosLanIpv4SubnetCollector::SetContext(
        $subnets,
        "IONOS LAN IPv4 subnets - $sourceScope",
        $ipOrg,
        $resolveCloud,
        new CheckedTargetRead($client->Get(...))
    );
}
if ($lanLinksEnabled) {
    $links = new LanSubnetLinks($org, $ipOrg, $resolveCloud, new CheckedTargetRead($client->Get(...)));
    foreach ($lanLinkSources as $linkSource) {
        $linkSource::SetContext($linkLans, $links, $sourceScope);
    }
}
if ($plan->bHasCertificateSources) {
    \BRIonosCertificateProviderCollector::SetContext($certificates->aProviders ?? [], $sourceScope);
    \BRIonosCertificateAutomationCollector::SetContext($certificates->aAutomations ?? [], $sourceScope);
    \BRIonosCertificateCollector::SetContext($certificates->aCertificates ?? [], $sourceScope);
}
\BRIonosBackupUnitCollector::SetContext(array_values($backupUnits ?? []), "IONOS backup units - $sourceScope");
\BRIonosBlockVolumeCollector::SetContext($volumes, "IONOS block volumes - $sourceScope", $resolveCloud);
\BRIonosVolumeAttachmentCollector::SetContext($attachments, "IONOS volume attachments - $sourceScope", null);
SourceInventory::Prepare(
    \BRIonosNatGatewayCollector::class,
    /**
     * Bind the NAT gateway, attachment, address and rule source snapshots.
     *
     * @return void
     */
    static fn () =>
        NatSources::SetContext($gateways ?? [], $sourceScope, $org, $provider, $capabilities['ipam'], $natRules)
);
SourceInventory::Prepare(
    \BRIonosNlbCollector::class,
    /**
     * Bind the network load balancer, forwarding rule and target snapshots.
     *
     * @return void
     */
    static fn () =>
        NlbSources::SetContext(
            $balancers ?? [],
            $sourceScope,
            $org,
            $provider,
            $capabilities['ipam'],
            $nlbRules,
            $nlbTargets
        )
);
SourceInventory::Prepare(
    \BRIonosAlbCollector::class,
    /**
     * Bind the application load balancer and its listener and backend address snapshots.
     *
     * @return void
     */
    static fn () =>
        AlbSources::SetContext($albs ?? [], $sourceScope, $org, $provider, $capabilities['ipam'], $capabilities['ipv6'])
);
\BRIonosAlbTargetGroupCollector::SetContext($targetGroups, "IONOS ALB target groups - $sourceScope");
AlbRoutingSources::SetContext($albRules, $httpRules, $members, $sourceScope, $org, $provider, $capabilities['ipam']);
$catalogSources = [\BRIonosOSFamilyCollector::class, \BRIonosOSVersionCollector::class, \BRIonosVmCollector::class];
$osCoverage = $configureOnly || !$familyEnabled ? [
    'complete' => true,
    'noServers' => true
] : VmBootImages::CatalogCoverage($report);
if ($familyEnabled && !$vmCatalogInputsValid) {
    $osCoverage = ['complete' => false, 'noServers' => false];
}
$familySource = "IONOS OS families - $sourceScope";
$versionSource = "IONOS OS versions - $sourceScope";
$familyReady = $osCoverage['complete'] || SourceDefinitions::Exists($familySource);
$versionReady = $versionEnabled
    && $familyReady
    && ($osCoverage['complete'] || SourceDefinitions::Exists($versionSource));
if (!$osCoverage['complete']) {
    Diagnostics::Warning('Incomplete boot image or VM inventory. Deferring first use of OS catalog sources.');
}
$os = SourceInventory::Prepare(
    $catalogSources,
    /**
     * Map boot images to the available OS catalogs and enrich the VM rows.
     *
     * @return array{families:array<array-key, mixed>,versions:array<array-key, mixed>,servers:array<array-key, mixed>}
     *     Catalog rows and VM rows for this run.
     */
    static function () use ($configureOnly, $familyEnabled, $familyReady, $versionReady, $report, $servers) {
        $images = !$configureOnly && $familyEnabled ? VmBootImages::ByServer($report) : [];
        $familyMapping = new \MappingTable('os_family_mapping');
        $versionMapping = new \MappingTable('os_version_mapping');
        $unknown =
            /**
         * Leave an OS classification unset when its mapping table is unavailable.
         *
         * @param string $value Image label passed to the unavailable mapping.
         * @return null No classification.
         */
            static fn (string $value): ?string => null;
        return VmOperatingSystems::Prepare(
            $servers,
            $images,
            $familyReady ? $familyMapping->MapValue(...) : $unknown,
            $versionReady ? $versionMapping->MapValue(...) : $unknown
        );
    }
) ?? ['families' => [], 'versions' => [], 'servers' => []];
\BRIonosOSFamilyCollector::SetContext($os['families'], $familySource);
\BRIonosOSVersionCollector::SetContext($os['versions'], $versionSource);
if (!$osCoverage['noServers']) {
    // A VM can be present without a usable image or OS mapping. Only observed catalog rows may run.
    \BRIonosOSFamilyCollector::WithholdEmptyLoad();
    \BRIonosOSVersionCollector::WithholdEmptyLoad();
}
\BRIonosVmCollector::SetContext($os['servers'], [], "IONOS VMs - $sourceScope", $org, $provider);
$nics = [];
if (!$configureOnly && ($reservationsEnabled || ($enabled['BRIonosNicCollector'] ?? 'no') === 'yes')) {
    $nics = SourceInventory::Prepare(
        \BRIonosNicCollector::class,
        /**
         * Read the server interfaces and their address observations.
         *
         * @return array<array-key, mixed> NICs with per-family host evidence.
         * @throws RuntimeException If the required interface inventory fails validation.
         */
        static fn () => NicInventory::Observations($report, $vdcs, $lans)
    );
}
$securityGroups = [];
if (isset($securitySources['groups'])) {
    $securityGroups = $configureOnly ? [] : SourceInventory::Prepare(
        \BRIonosSecurityGroupCollector::class,
        /**
         * Project groups after validating the complete VDC inventory.
         *
         * @return array<array-key, mixed> Security group source rows.
         */
        static fn () => SecurityGroupInventory::Groups($report, $vdcs)
    ) ?? [];
    \BRIonosSecurityGroupCollector::SetContext(
        $securityGroups,
        \BRIonosSecurityGroupCollector::LABEL." - $sourceScope",
        $resolveCloud
    );
}
foreach ($securitySources as $kind => $worker) {
    if ($kind === 'groups') {
        continue;
    }
    $rows = $configureOnly ? [] : SourceInventory::Prepare(
        $worker,
        /**
         * Verify the selected ownership or membership snapshot independently.
         *
         * @return array<array-key, mixed> Firewall rule or membership rows for one native source.
         */
        static fn () => match ($kind) {
            'groupRules' => SecurityGroupInventory::GroupRules($report, $securityGroups),
            'nicRules' => SecurityGroupInventory::NicRules($report, $nics ?? []),
            'vmMemberships' => SecurityGroupInventory::Memberships($report, $vdcs, $securityGroups, 'vm'),
            'nicMemberships' => SecurityGroupInventory::Memberships($report, $vdcs, $securityGroups, 'nic'),
        }
    ) ?? [];
    $worker::SetContext($rows, $worker::LABEL." - $sourceScope");
}
if (!$configureOnly && $classicMembersEnabled) {
    $classicMembers = SourceInventory::Prepare(
        \BRIonosClassicLoadBalancerNicCollector::class,
        /**
         * Match each classic balancer membership to an observed VM interface.
         *
         * @return array<array-key, mixed> Balancer and NIC UUID pairs.
         * @throws RuntimeException If the membership list is incomplete or an endpoint cannot be matched.
         */
        static fn () =>
            ClassicLoadBalancerInventory::Memberships($report, $classicBalancers, $nics ?? [])
    ) ?? [];
}
\BRIonosClassicLoadBalancerCollector::UseIpam($capabilities['ipam']);
\BRIonosClassicLoadBalancerCollector::SetContext(
    $classicBalancers,
    "IONOS classic load balancers - $sourceScope",
    $resolveCloud
);
\BRIonosClassicLoadBalancerNicCollector::SetContext($classicMembers, "IONOS classic load balancer NICs - $sourceScope");
$nicSync = new NicSync(new CheckedTargetRead($client->Get(...)), $nics, null, $org, $provider, $ipOrg, [
    4 => $capabilities['ipam'] && ($enabled['BRIonosNicIpv4LinkCollector'] ?? 'no') === 'yes',
    6 => $capabilities['ipam'] && $capabilities['ipv6'] && ($enabled['BRIonosNicIpv6LinkCollector'] ?? 'no') === 'yes',
]);
foreach (
    [
    \BRIonosNicCollector::class,
    \BRIonosNicIpv4LinkCollector::class,
    \BRIonosNicIpv6LinkCollector::class
    ] as $source
) {
    $source::SetContext($nicSync, $sourceScope);
}
if ($capabilities['ipam'] && $capabilities['ipv6'] && ($enabled['BRIonosVdcIpv6BlockCollector'] ?? 'no') === 'yes') {
    $allocations = $configureOnly ? [] : SourceInventory::Prepare(
        \BRIonosVdcIpv6BlockCollector::class,
        /**
         * Read the IPv6 block allocation reported by each VDC.
         *
         * @return array<string,?string> Canonical prefix by VDC UUID, or null for a reported release.
         * @throws RuntimeException If VDC coverage or allocation data fails validation.
         */
        static fn () =>
            VdcSync::Ipv6Allocations(SourceInventory::Compute($report, '/datacenters')['scopes'][0]['items'])
    ) ?? [];
    \BRIonosVdcIpv6BlockCollector::SetContext($allocations, "IONOS VDC IPv6 blocks - $sourceScope", $org);
    \BRIonosVdcIpv6AllocationCollector::SetContext($allocations, "IONOS VDC IPv6 - $sourceScope", $org, $provider);
}
if ($plan->bHasVpnSources) {
    $vpnSources = array_filter(
        VpnSources::GATEWAY_COLLECTORS,
        /**
         * Keep gateway collectors enabled for the selected VPN protocols.
         *
         * @param class-string $name Gateway collector registered for this protocol.
         * @return bool True when the collector is enabled.
         */
        static fn ($name) => ($enabled[$name] ?? 'no') === 'yes'
    );
    $incompleteVpn = [];
    if (!$configureOnly) {
        $vpnGateways = SourceInventory::Prepare(
            $vpnSources,
            /**
             * Collect visible gateways and record incomplete regional VPN scopes.
             *
             * @return array<array-key, mixed> Gateway observations accepted for the selected protocols.
             */
            static function () use ($report, $vdcs, $lans, $reportWarning, $vpnSources, &$incompleteVpn) {
                return VpnInventory::Snapshot(
                    $report,
                    $vdcs,
                    $lans,
                    SourceFailures::Report(...),
                    $reportWarning,
                    array_keys($vpnSources),
                    $incompleteVpn
                );
            }
        ) ?? [];
    }
    SourceInventory::Prepare(
        $vpnSources,
        /**
         * Bind VPN gateways and network assignments to their verified regional scopes.
         *
         * @return void
         */
        static function () use ($vpnGateways, $sourceScope, $org, $provider, $capabilities, $enabled, $incompleteVpn) {
            VpnSources::SetContext($vpnGateways, $sourceScope, $org, $provider, $capabilities['ipam']);
            VpnTargetScopes::Configure(
                $vpnGateways,
                $org,
                $provider,
                $capabilities['ipam'],
                $capabilities['ipv6'],
                $enabled,
                $incompleteVpn
            );
        }
    );
    foreach ($vpnConnectionSources as $protocol => $source) {
        SourceInventory::Prepare(
            $source,
            /**
             * Bind this protocol's complete child lists to their gateway-specific native sources.
             *
             * @return void
             */
            static function () use ($protocol, $source, $sourceScope, $report, $vpnGateways, $configureOnly): void {
                $groups = [];
                if (!$configureOnly) {
                    $connections = VpnConnectionInventory::Snapshot(
                        $report,
                        $vpnGateways,
                        [$protocol],
                        SourceFailures::Report(...)
                    );
                    foreach ($connections as $group) {
                        $groups[$group['gateway']['id']] = $group;
                    }
                }
                $source::SetGroups($groups, $sourceScope);
            }
        );
    }
}
if ($plan->bHasDatabaseSources && ($enabled['BRIonosDatabaseSoftwareCollector'] ?? 'no') === 'yes') {
    SourceInventory::Prepare(
        \BRIonosDatabaseSoftwareCollector::class,
        /**
         * Configure the shared database software source from the observed engines.
         *
         * @return void
         */
        static function () use ($databaseServices, $sourceScope, $databaseCatalogComplete) {
            $vendorMapping = new \MappingTable('db_software_vendor_mapping');
            \BRIonosDatabaseSoftwareCollector::SetContext(
                array_merge(...array_values($databaseServices)),
                $vendorMapping->MapValue(...),
                "IONOS database software - $sourceScope",
                $databaseCatalogComplete
            );
        }
    );
}
if ($nfsEnabled) {
    SourceInventory::Prepare(
        \BRIonosNfsClusterCollector::class,
        /**
         * Bind the regional NAS cluster and per-cluster share snapshots.
         *
         * @return void
         */
        static fn () =>
            NfsSources::SetContext(
                $nfsClusters,
                $nfsShares,
                $sourceScope,
                $org,
                $provider,
                $capabilities['storageBridge'],
                $capabilities['ipam']
                && $capabilities['ipv6']
                && ($enabled['BRIonosNatIpv6Collector'] ?? 'no') === 'yes',
                $ipOrg,
                $capabilities['ipam'] && ($enabled['BRIonosNatIpv4Collector'] ?? 'no') === 'yes'
            )
    );
}
$databaseNetwork = $enabled;
if (!$capabilities['ipv6']) {
    $databaseNetwork['BRIonosNatIpv6Collector'] = 'no';
}
foreach ($databaseEngines as $source => [, , $context]) {
    SourceInventory::Prepare(
        $source,
        /**
         * Configure the service, server and supported schema sources for one database engine.
         *
         * @return void
         */
        static fn () =>
            $context::SetContext(
                $databaseServices[$source] ?? throw new RuntimeException("Missing database inventory for $source."),
                $sourceScope,
                $org,
                $provider,
                $capabilities['ipam'],
                $ipOrg,
                $databaseNetwork
            )
    );
}
if ($capabilities['ipam']) {
    if ($reservations !== []) {
        $reservations = SourceInventory::Prepare(
            \BRIonosReservedIpv4StatusCollector::class,
            /**
             * Combine reservation membership with NIC and network appliance usage.
             *
             * @return array<array-key, mixed> Reservations with confirmed or unknown occupancy per address.
             */
            static fn () =>
                Ipv4Reservations::WithNetworkUsage(
                    $reservations,
                    $nics,
                    $gateways,
                    $balancers,
                    $report['scopes'],
                    $albs
                )
        ) ?? [];
    }
    $databaseHosts = array_intersect_key($databaseServices, array_filter(
        $enabled,
        /**
         * Select enabled database sources as producers of shared host addresses.
         *
         * @param string $flag Enable setting from the Base launch sequence.
         * @return bool True for an enabled source.
         */
        static fn ($flag) => $flag === 'yes'
    ));
    // Failed producer inventories cannot establish that the shared address family is fully covered.
    $hostInputs = [
        \BRIonosNlbRuleTargetCollector::class,
        \BRIonosAlbTargetGroupMemberCollector::class,
        ...array_keys($databaseHosts)
    ];
    if ($capabilities['storageBridge'] && $org === $ipOrg) {
        $hostInputs[] = \BRIonosNfsClusterCollector::class;
    }
    $completeHosts = $gateways !== null && $balancers !== null && $albs !== null
        && !array_filter($hostInputs, SourceFailures::IsBlocked(...));
    $completeIpv4 = $completeHosts && !SourceFailures::IsBlocked(\BRIonosClassicLoadBalancerCollector::class)
        && !SourceFailures::IsBlocked(\BRIonosReservedIpv4StatusCollector::class);
    SourceInventory::Prepare(
        $ipSources,
        /**
         * Combine verified address observations for the two shared TeemIP host sources.
         *
         * @return void
         * @throws RuntimeException If the address organization cannot be resolved or IPv6 observations require
         *     unavailable IPv6 support.
         */
        static fn () =>
            NetworkIpSources::SetContext(
                $gateways ?? [],
                $balancers ?? [],
                $sourceScope,
                $org,
                $provider,
                $ipOrg,
                $resolver->OrganizationName($ipOrg),
                $capabilities['ipv6'],
                $enabled,
                $vpnGateways,
                $nicSync,
                $reservations,
                array_merge(...array_values($databaseHosts)),
                $nlbTargets,
                $classicBalancers,
                $albs ?? [],
                AlbRoutingInventory::MemberHosts($members),
                $capabilities['storageBridge'] && $org === $ipOrg ? $nfsClusters : [],
                [4 => $completeIpv4, 6 => $completeHosts]
            )
    );
}
