<?php

/** Register the inventory or target-aware VDC synchronization with Combodo Data Collector Base. */

declare(strict_types=1);

namespace BR\IonosCloud\Collector;

use Collector;
use Orchestrator;
use RuntimeException;
use Utils;

require_once __DIR__ . '/src/Run.php';

if (Utils::ReadBooleanParameter('dump_config_only', false)) {
    return;
}
/** Read the IONOS settings shared by the inventory and VDC endpoints. */
function inventoryConfig(): array
{
    $config = [];
    foreach (['ionos_token_env', 'ionos_contract_number', 'ionos_products', 'ionos_api_bases',
        'ionos_timeout', 'ionos_page_size', 'ionos_max_pages'] as $key) {
        $config[$key] = Utils::GetConfigurationValue($key, null);
    }
    return $config;
}

/** Expose the inventory-only phase to the native Combodo orchestration lifecycle. */
final class IonosCloudInventoryCollector extends Collector
{
    /** This collector produces a report without configuring a synchronization data source. */
    public function Init(): void
    {
        // Inventory writes a local report and has no iTop synchronization data source.
    }

    /** Return the display name for the Base logger. */
    public function GetName()
    {
        return 'IONOS Cloud inventory';
    }

    /** Read the installed collector release identifier when supplied by the distribution. */
    public function GetVersion()
    {
        $file = __DIR__ . '/VERSION';
        return is_file($file) ? trim(file_get_contents($file)) : 'development';
    }

    /**
     * @param int $iMaxChunkSize Base CSV chunk size. API pagination uses ionos_page_size.
     * @return bool Whether the local snapshot is complete for all requested collections.
     */
    public function Collect($iMaxChunkSize = 0)
    {
        return Run::execute(rtrim(APPROOT, '/\\'), inventoryConfig());
    }
}

Orchestrator::AddRequirement('8.3.0');
$collectOnly = Utils::ReadBooleanParameter('collect_only', false);
$configureOnly = Utils::ReadBooleanParameter('configure_only', false);
if (Utils::ReadBooleanParameter('synchro_only', false) || ($collectOnly && $configureOnly)) {
    throw new RuntimeException('Use the default command for a fresh VDC sync, or one of --collect_only and --configure_only.');
}
if ($collectOnly) {
    Orchestrator::AddCollector(1, IonosCloudInventoryCollector::class);
    return;
}

require_once __DIR__ . '/src/SourceInventory.php';
require_once __DIR__ . '/src/VdcSync.php';
require_once __DIR__ . '/src/VdcCollector.php';
require_once __DIR__ . '/src/LanSync.php';
require_once __DIR__ . '/src/MariaDbInventory.php';
require_once __DIR__ . '/src/PostgreSqlInventory.php';
require_once __DIR__ . '/src/MongoDbInventory.php';
require_once __DIR__ . '/src/ValkeyInventory.php';
require_once __DIR__ . '/src/ManagedDatabaseCollectors.php';
require_once __DIR__ . '/src/NfsCollectors.php';
require_once __DIR__ . '/src/NfsInventory.php';
require_once __DIR__ . '/src/LanCollector.php';
require_once __DIR__ . '/src/LanSubnetLinkCollectors.php';
require_once __DIR__ . '/src/PrivateCrossConnectCollector.php';
require_once __DIR__ . '/src/VolumeCollectors.php';
require_once __DIR__ . '/src/ClassicLoadBalancerCollectors.php';
require_once __DIR__ . '/src/VdcIpv6BlockCollector.php';
require_once __DIR__ . '/src/VdcIpv6AllocationCollector.php';
require_once __DIR__ . '/src/NatInventory.php';
require_once __DIR__ . '/src/NatCollectors.php';
require_once __DIR__ . '/src/NetworkIpSources.php';
require_once __DIR__ . '/src/NlbInventory.php';
require_once __DIR__ . '/src/NlbCollectors.php';
require_once __DIR__ . '/src/AlbCollectors.php';
require_once __DIR__ . '/src/AlbRoutingCollectors.php';
require_once __DIR__ . '/src/VpnCollectors.php';
require_once __DIR__ . '/src/VmOperatingSystems.php';
require_once __DIR__ . '/src/OSCatalogCollectors.php';
require_once __DIR__ . '/src/VmCollector.php';
require_once __DIR__ . '/src/NicCollectors.php';

$org = filter_var(Utils::GetConfigurationValue('ionos_org_id'), FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]);
$provider = filter_var(Utils::GetConfigurationValue('ionos_provider_id'), FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]);
if (!$org || !$provider) {
    throw new RuntimeException('Set ionos_org_id and ionos_provider_id to existing iTop organization IDs.');
}
if (trim(Utils::GetConfigurationValue('itop_url')) === ''
    || (Utils::GetConfigurationValue('itop_token') === '' && Utils::GetConfigurationValue('itop_login') === '')) {
    throw new RuntimeException('Set the iTop URL and target credentials before running VDC synchronization.');
}
// Base CSVs share a data directory. Keep configuration, collection and synchronization in one exclusive run.
$lock = fopen(Utils::GetDataFilePath('ionos-vdc.lock'), 'c');
if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
    throw new RuntimeException('Cannot acquire the VDC synchronization lock in data_path.');
}
register_shutdown_function(static function () use ($lock): void { fclose($lock); });

$client = new \RestClient();
$client->SetVersion('1.4');
$capabilities = VdcSync::targetCapabilities($client->Get(...));
Utils::CheckModuleInstallation('br-cloud-datamodel/0.4.0', true, $client);
Utils::CheckModuleInstallation('br-ionos-cloud-datamodel/0.4.0', true, $client);
if ($capabilities['ipam']) {
    Utils::CheckModuleInstallation('br-cloud-datamodel-bridge-for-teemip/0.4.0', true, $client);
}
if ($capabilities['ipv6']) {
    Utils::CheckModuleInstallation('teemip-ipv6-mgmt', true, $client);
}
$resolver = new VdcResolver($client->Get(...));
$resolver->organization($org);
$resolver->organization($provider);
$config = inventoryConfig();
$contract = trim((string) ($config['ionos_contract_number'] ?? ''));
if ($contract !== '' && !ctype_digit($contract)) {
    throw new RuntimeException('Invalid IONOS contract number.');
}
$sourceScope = "org $org - provider $provider" . ($contract === '' ? '' : " - contract $contract");
$vdcs = $lans = $gateways = $balancers = [];
$servers = $vpnGateways = [];
$report = [];
require_once __DIR__ . '/src/IonosCollectionPlan.php';
$products = Run::selectedProducts($config);
IonosCollectionPlan::$useVpn = $configureOnly || isset($products['vpn']);
IonosCollectionPlan::$useMariaDb = isset($products['dbaas/mariadb']) || isset($products['mariadb-v1']);
IonosCollectionPlan::$usePostgreSql = (bool) array_intersect_key($products, PostgreSqlInventory::PRODUCTS);
IonosCollectionPlan::$useMongoDb = (bool) array_intersect_key($products, MongoDbInventory::PRODUCTS);
IonosCollectionPlan::$useValkey = (bool) array_intersect_key($products, ValkeyInventory::PRODUCTS);
IonosCollectionPlan::$useNfs = isset($products['nfs']) && $capabilities['storage'];
IonosCollectionPlan::$useNfsBridge = $capabilities['storageBridge'];
IonosCollectionPlan::$useIpam = $capabilities['ipam'];
IonosCollectionPlan::$useIpv6 = $capabilities['ipv6'];
Orchestrator::UseCollectionPlan(IonosCollectionPlan::class);
$plan = IonosCollectionPlan::GetPlan();
$enabled = array_column($plan->GetSortedLaunchSequence(), 'enable', 'name');
$ipOrg = $org;
$ipSources = [\BRIonosNatIpv4Collector::class, \BRIonosNatIpv6Collector::class];
$lanLinkSources = [4 => \BRIonosLanIpv4SubnetLinkCollector::class, 6 => \BRIonosLanIpv6SubnetLinkCollector::class];
if ($capabilities['ipam']) {
    $ipOrg = SourceInventory::prepare([...$ipSources, \BRIonosLanIpv4SubnetCollector::class, ...$lanLinkSources], static function () use ($org, $resolver): int {
        $value = trim((string) Utils::GetConfigurationValue('ionos_ip_org_id'));
        if ($value === '') {
            return $org;
        }
        $id = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($id === false) {
            throw new RuntimeException('Set ionos_ip_org_id to an existing positive iTop organization ID or leave it empty.');
        }
        return $resolver->organization($id);
    }) ?? $org;
}
$familyEnabled = ($enabled['BRIonosOSFamilyCollector'] ?? 'no') === 'yes';
$versionEnabled = ($enabled['BRIonosOSVersionCollector'] ?? 'no') === 'yes';
$reservationsEnabled = $capabilities['ipam'] && ($enabled['BRIonosReservedIpv4StatusCollector'] ?? 'no') === 'yes';
$volumesEnabled = ($enabled['BRIonosBlockVolumeCollector'] ?? 'no') === 'yes';
$attachmentsEnabled = ($enabled['BRIonosVolumeAttachmentCollector'] ?? 'no') === 'yes';
$nfsEnabled = IonosCollectionPlan::$useNfs && ($enabled['BRIonosNfsClusterCollector'] ?? 'no') === 'yes';
$sharesEnabled = $nfsEnabled && ($enabled['BRIonosNfsShareCollector'] ?? 'no') === 'yes';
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
    \BRIonosMariaDbServiceCollector::class => [$plan->hasMariaDbSources, MariaDbInventory::class, MariaDbSources::class],
    \BRIonosPostgreSqlServiceCollector::class => [$plan->hasPostgreSqlSources, PostgreSqlInventory::class, PostgreSqlSources::class],
    \BRIonosMongoDbServiceCollector::class => [$plan->hasMongoDbSources, MongoDbInventory::class, MongoDbSources::class],
    \BRIonosValkeyServiceCollector::class => [$plan->hasValkeySources, ValkeyInventory::class, ValkeySources::class],
];
$databaseEngines = array_filter($databaseEngines, static fn (array $engine) => $engine[0]);
$databaseServices = array_fill_keys(array_keys($databaseEngines), []);
$reportWarning = static fn (string $warning) => Utils::Log(LOG_WARNING, $warning);
$resolveCloud = static fn (string $uuid): int => $resolver->cloud($provider, $org, $uuid);
if (!$configureOnly) {
    $report = Run::read(APPROOT, $config, syncOnly: true, includeOs: $familyEnabled,
        selectedProducts: $products, includeReservations: $reservationsEnabled,
        includeVolumes: $volumesEnabled, includeAttachments: $attachmentsEnabled, includeMariaDb: $plan->hasMariaDbSources,
        includePostgreSql: $plan->hasPostgreSqlSources, includeMongoDb: $plan->hasMongoDbSources,
        includeValkey: $plan->hasValkeySources, includeNatRules: $natRulesEnabled, includeCrossConnects: $plan->hasCrossConnects,
        includeNlbRules: $nlbRulesEnabled, includeClassicBalancers: $classicEnabled, includeClassicMemberships: $classicMembersEnabled,
        includeAlbs: $albEnabled, includeAlbRules: $albRulesEnabled, includeTargetGroups: $groupsEnabled,
        includeNfs: $nfsEnabled, includeNfsShares: $sharesEnabled);
    if ($plan->hasCrossConnects) {
        $crossConnects = SourceInventory::prepare(\BRIonosPrivateCrossConnectCollector::class, static fn () =>
            PrivateCrossConnectInventory::fromReport($report, $org));
    }
    if ($reservationsEnabled) {
        $reservations = SourceInventory::prepare(\BRIonosReservedIpv4StatusCollector::class, static fn () =>
            Ipv4Reservations::blocks(SourceInventory::compute($report, Ipv4Reservations::TEMPLATE))) ?? [];
    }
    $datacenters = '/datacenters';
    $lanTemplate = '/datacenters/{datacenterId}/lans';
    $vdcs = SourceInventory::prepare(\BRIonosVdcCollector::class, static fn () =>
        VdcSync::rows(SourceInventory::compute($report, $datacenters), $resolver, $org, $provider)) ?? [];
    $servers = SourceInventory::prepare(\BRIonosVmCollector::class, static fn () =>
        VmInventory::rows($report, $vdcs, static fn (string $error) => SourceFailures::block(\BRIonosVmCollector::class, $error))) ?? [];
    if ($classicEnabled) {
        $classicBalancers = SourceInventory::prepare(\BRIonosClassicLoadBalancerCollector::class, static fn () =>
            ClassicLoadBalancerInventory::balancers($report, $vdcs)) ?? [];
    }
    if ($volumesEnabled) {
        $volumes = SourceInventory::prepare(\BRIonosBlockVolumeCollector::class, static fn () =>
            VolumeInventory::volumes($report, $vdcs)) ?? [];
    }
    if ($attachmentsEnabled) {
        $attachments = SourceInventory::prepare(\BRIonosVolumeAttachmentCollector::class, static fn () =>
            VolumeInventory::attachments($report, $servers, $volumes)) ?? [];
    }
    $lans = SourceInventory::prepare(\BRIonosLanCollector::class, static fn () =>
        LanSync::rows(SourceInventory::compute($report, $datacenters, $lanTemplate), $vdcs, $crossConnects, SourceFailures::report(...))) ?? [];
    if ($nfsEnabled) {
        $nfsClusters = SourceInventory::prepare(\BRIonosNfsClusterCollector::class, static fn () =>
            NfsInventory::clusters($report, $lans)) ?? [];
        if ($sharesEnabled) {
            foreach ($nfsClusters as $cluster) {
                try {
                    $nfsShares[$cluster['provider_resource_id']] = NfsInventory::shares($report, $cluster);
                } catch (\Throwable $error) {
                    // Withhold this source. An empty complete list would authorize native expiry.
                    SourceFailures::report($error->getMessage());
                }
            }
        }
    }
    if ($subnetsEnabled) {
        $subnets = SourceInventory::prepare(\BRIonosLanIpv4SubnetCollector::class, static fn () =>
            LanIpv4Subnets::observations(SourceInventory::compute($report, $datacenters, $lanTemplate), $vdcs, $lans)) ?? [];
    }
    if ($lanLinksEnabled) {
        $linkLans = SourceInventory::prepare($lanLinkSources, static fn () =>
            VdcChildScopes::items(SourceInventory::compute($report, $datacenters, $lanTemplate), $vdcs, 'lans')) ?? [];
    }
    $gateways = SourceInventory::prepare(\BRIonosNatGatewayCollector::class, static fn () =>
        NatInventory::gateways(SourceInventory::compute($report, $datacenters, $lanTemplate,
            '/datacenters/{datacenterId}/natgateways'), $vdcs));
    if ($natRulesEnabled) {
        $natRules = SourceInventory::prepare(\BRIonosNatGatewayRuleCollector::class, static fn () =>
            NatInventory::rules($report, $gateways ?? [])) ?? [];
    }
    $balancers = SourceInventory::prepare(\BRIonosNlbCollector::class, static fn () =>
        NlbInventory::loadBalancers(SourceInventory::compute($report, $datacenters, $lanTemplate,
            '/datacenters/{datacenterId}/networkloadbalancers'), $vdcs, $lans));
    if ($nlbRulesEnabled) {
        $nlbRules = SourceInventory::prepare(\BRIonosNlbForwardingRuleCollector::class, static fn () =>
            NlbForwardingInventory::rules($report, $balancers ?? [])) ?? [];
        if (($enabled['BRIonosNlbRuleTargetCollector'] ?? 'no') === 'yes') {
            $nlbTargets = SourceInventory::prepare(\BRIonosNlbRuleTargetCollector::class, static fn () =>
                NlbForwardingInventory::targets($nlbRules, $capabilities['ipam'], $capabilities['ipv6'])) ?? [];
        }
    }
    if ($albEnabled || $reservationsEnabled) {
        $albs = SourceInventory::prepare(\BRIonosAlbCollector::class, static fn () =>
            AlbInventory::loadBalancers($report, $vdcs, $lans));
    }
    if ($groupsEnabled) {
        $targetGroups = SourceInventory::prepare(\BRIonosAlbTargetGroupCollector::class, static fn () =>
            AlbInventory::targetGroups($report, $org)) ?? [];
    }
    if ($albRulesEnabled) {
        $albRules = SourceInventory::prepare(\BRIonosAlbForwardingRuleCollector::class, static fn () =>
            AlbRoutingInventory::rules($report, $albs ?? [])) ?? [];
    }
    if ($httpRulesEnabled) {
        $httpRules = SourceInventory::prepare(\BRIonosAlbHttpRuleCollector::class, static fn () =>
            AlbRoutingInventory::httpRules($albRules, $targetGroups)) ?? [];
    }
    if ($membersEnabled) {
        $members = SourceInventory::prepare(\BRIonosAlbTargetGroupMemberCollector::class, static fn () =>
            AlbRoutingInventory::members($targetGroups, $httpRules, $albs ?? [], $capabilities['ipam'], $capabilities['ipv6'])) ?? [];
    }
    $databaseLans = ($enabled['BRIonosLanCollector'] ?? 'no') === 'yes' ? $lans : null;
    foreach ($databaseEngines as $source => [, $inventory]) {
        // With only the shared software catalog enabled, other engines can still contribute rows.
        $missingService = ($enabled[$source] ?? 'no') === 'yes'
            ? static fn (string $error) => SourceFailures::block($source, $error)
            : SourceFailures::report(...);
        try {
            $databaseServices[$source] = $inventory::snapshot($report, SourceFailures::report(...), $reportWarning,
                $databaseLans, $missingService);
        } catch (\Throwable $error) {
            $missingService($error->getMessage());
        }
    }
}
VdcCollector::setContext($vdcs, "IONOS VDCs - $sourceScope");
\BRIonosPrivateCrossConnectCollector::setContext($crossConnects?->rows ?? [], "IONOS private cross connects - $sourceScope");
LanCollector::setContext($lans, "IONOS LANs - $sourceScope", $resolveCloud);
if ($subnetsEnabled) {
    \BRIonosLanIpv4SubnetCollector::setContext($subnets, "IONOS LAN IPv4 subnets - $sourceScope", $ipOrg,
        $resolveCloud, new CheckedTargetRead($client->Get(...)));
}
if ($lanLinksEnabled) {
    $links = new LanSubnetLinks($org, $ipOrg, $resolveCloud, new CheckedTargetRead($client->Get(...)));
    foreach ($lanLinkSources as $linkSource) {
        $linkSource::setContext($linkLans, $links, $sourceScope);
    }
}
\BRIonosBlockVolumeCollector::setContext($volumes, "IONOS block volumes - $sourceScope", $resolveCloud);
\BRIonosVolumeAttachmentCollector::setContext($attachments, "IONOS volume attachments - $sourceScope", null);
SourceInventory::prepare(\BRIonosNatGatewayCollector::class, static fn () =>
    NatSources::setContext($gateways ?? [], $sourceScope, $org, $provider, $capabilities['ipam'], $natRules));
SourceInventory::prepare(\BRIonosNlbCollector::class, static fn () =>
    NlbSources::setContext($balancers ?? [], $sourceScope, $org, $provider, $capabilities['ipam'], $nlbRules, $nlbTargets));
SourceInventory::prepare(\BRIonosAlbCollector::class, static fn () =>
    AlbSources::setContext($albs ?? [], $sourceScope, $org, $provider, $capabilities['ipam'], $capabilities['ipv6']));
\BRIonosAlbTargetGroupCollector::setContext($targetGroups, "IONOS ALB target groups - $sourceScope");
AlbRoutingSources::setContext($albRules, $httpRules, $members, $sourceScope, $org, $provider, $capabilities['ipam']);
$catalogSources = [\BRIonosOSFamilyCollector::class, \BRIonosOSVersionCollector::class, \BRIonosVmCollector::class];
$os = SourceInventory::prepare($catalogSources, static function () use ($configureOnly, $familyEnabled, $versionEnabled, $report, $servers) {
    $images = !$configureOnly && $familyEnabled ? VmBootImages::byServer($report) : [];
    $familyMapping = new \MappingTable('os_family_mapping');
    $versionMapping = new \MappingTable('os_version_mapping');
    return VmOperatingSystems::prepare($servers, $images, $familyMapping->MapValue(...),
        $versionEnabled ? $versionMapping->MapValue(...) : static fn (string $value): ?string => null);
}) ?? ['families' => [], 'versions' => [], 'servers' => []];
\BRIonosOSFamilyCollector::setContext($os['families'], "IONOS OS families - $sourceScope");
\BRIonosOSVersionCollector::setContext($os['versions'], "IONOS OS versions - $sourceScope");
VmCollector::setContext($os['servers'], [], "IONOS VMs - $sourceScope", $org, $provider);
$nics = [];
if (!$configureOnly && ($reservationsEnabled || ($enabled['BRIonosNicCollector'] ?? 'no') === 'yes')) {
    $nics = SourceInventory::prepare(\BRIonosNicCollector::class, static fn () => NicInventory::observations($report, $vdcs, $lans));
}
if (!$configureOnly && $classicMembersEnabled) {
    $classicMembers = SourceInventory::prepare(\BRIonosClassicLoadBalancerNicCollector::class, static fn () =>
        ClassicLoadBalancerInventory::memberships($report, $classicBalancers, $nics ?? [])) ?? [];
}
\BRIonosClassicLoadBalancerCollector::useIpam($capabilities['ipam']);
\BRIonosClassicLoadBalancerCollector::setContext($classicBalancers, "IONOS classic load balancers - $sourceScope", $resolveCloud);
\BRIonosClassicLoadBalancerNicCollector::setContext($classicMembers, "IONOS classic load balancer NICs - $sourceScope");
$nicSync = new NicSync(new CheckedTargetRead($client->Get(...)), $nics, null, $org, $provider, $ipOrg, [
    4 => $capabilities['ipam'] && ($enabled['BRIonosNicIpv4LinkCollector'] ?? 'no') === 'yes',
    6 => $capabilities['ipam'] && $capabilities['ipv6'] && ($enabled['BRIonosNicIpv6LinkCollector'] ?? 'no') === 'yes',
]);
foreach ([\BRIonosNicCollector::class, \BRIonosNicIpv4LinkCollector::class, \BRIonosNicIpv6LinkCollector::class] as $source) {
    $source::setContext($nicSync, $sourceScope);
}
if ($capabilities['ipam'] && $capabilities['ipv6'] && ($enabled['BRIonosVdcIpv6BlockCollector'] ?? 'no') === 'yes') {
    $allocations = $configureOnly ? [] : SourceInventory::prepare(\BRIonosVdcIpv6BlockCollector::class, static fn () =>
        VdcSync::ipv6Allocations(SourceInventory::compute($report, '/datacenters')['scopes'][0]['items'])) ?? [];
    \BRIonosVdcIpv6BlockCollector::setContext($allocations, "IONOS VDC IPv6 blocks - $sourceScope", $org);
    \BRIonosVdcIpv6AllocationCollector::setContext($allocations, "IONOS VDC IPv6 - $sourceScope", $org, $provider);
}
if ($plan->hasVpnSources) {
    $vpnSources = array_filter(VpnSources::GATEWAY_COLLECTORS, static fn ($name) => ($enabled[$name] ?? 'no') === 'yes');
    if (!$configureOnly) {
        $vpnGateways = SourceInventory::prepare($vpnSources, static fn () =>
            VpnInventory::snapshot($report, $vdcs, $lans, SourceFailures::report(...), $reportWarning, array_keys($vpnSources))) ?? [];
    }
    SourceInventory::prepare($vpnSources, static function () use ($vpnGateways, $sourceScope, $org, $provider, $capabilities, $enabled) {
        VpnSources::setContext($vpnGateways, $sourceScope, $org, $provider, $capabilities['ipam']);
        VpnTargetScopes::configure($vpnGateways, $org, $provider, $capabilities['ipam'], $capabilities['ipv6'], $enabled);
    });
}
if ($plan->hasDatabaseSources && ($enabled['BRIonosDatabaseSoftwareCollector'] ?? 'no') === 'yes') {
    SourceInventory::prepare(\BRIonosDatabaseSoftwareCollector::class, static function () use ($databaseServices, $sourceScope) {
        $vendorMapping = new \MappingTable('db_software_vendor_mapping');
        \BRIonosDatabaseSoftwareCollector::setContext(array_merge(...array_values($databaseServices)), $vendorMapping->MapValue(...),
            "IONOS database software - $sourceScope");
    });
}
if ($nfsEnabled) {
    SourceInventory::prepare(\BRIonosNfsClusterCollector::class, static fn () =>
        NfsSources::setContext($nfsClusters, $nfsShares, $sourceScope, $org, $provider, $capabilities['storageBridge'],
            $capabilities['ipam'] && $capabilities['ipv6'] && ($enabled['BRIonosNatIpv6Collector'] ?? 'no') === 'yes', $ipOrg,
            $capabilities['ipam'] && ($enabled['BRIonosNatIpv4Collector'] ?? 'no') === 'yes'));
}
$databaseNetwork = $enabled;
if (!$capabilities['ipv6']) {
    $databaseNetwork['BRIonosNatIpv6Collector'] = 'no';
}
foreach ($databaseEngines as $source => [, , $context]) {
    SourceInventory::prepare($source, static fn () =>
        $context::setContext($databaseServices[$source], $sourceScope, $org, $provider, $capabilities['ipam'], $ipOrg, $databaseNetwork));
}
if ($capabilities['ipam']) {
    if ($reservations !== []) {
        $reservations = SourceInventory::prepare(\BRIonosReservedIpv4StatusCollector::class, static fn () =>
            Ipv4Reservations::withNetworkUsage($reservations, $nics, $gateways,
                $balancers, $report['scopes'], $albs)) ?? [];
    }
    $databaseHosts = array_intersect_key($databaseServices, array_filter($enabled, static fn ($flag) => $flag === 'yes'));
    SourceInventory::prepare($ipSources, static fn () =>
        NetworkIpSources::setContext($gateways ?? [], $balancers ?? [], $sourceScope, $org, $provider, $ipOrg,
            $resolver->organizationName($ipOrg), $capabilities['ipv6'], $enabled, $vpnGateways, $nicSync, $reservations,
            array_merge(...array_values($databaseHosts)), $nlbTargets, $classicBalancers, $albs ?? [], AlbRoutingInventory::memberHosts($members),
            $capabilities['storageBridge'] && $org === $ipOrg ? $nfsClusters : []));
}
