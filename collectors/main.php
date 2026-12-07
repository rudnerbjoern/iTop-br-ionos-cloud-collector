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

require_once __DIR__ . '/src/VdcSync.php';
require_once __DIR__ . '/src/VdcCollector.php';
require_once __DIR__ . '/src/LanSync.php';
require_once __DIR__ . '/src/MariaDbInventory.php';
require_once __DIR__ . '/src/PostgreSqlInventory.php';
require_once __DIR__ . '/src/MongoDbInventory.php';
require_once __DIR__ . '/src/ValkeyInventory.php';
require_once __DIR__ . '/src/ManagedDatabaseCollectors.php';
require_once __DIR__ . '/src/LanCollector.php';
require_once __DIR__ . '/src/VolumeCollectors.php';
require_once __DIR__ . '/src/VdcIpv6BlockCollector.php';
require_once __DIR__ . '/src/VdcIpv6AllocationCollector.php';
require_once __DIR__ . '/src/NatInventory.php';
require_once __DIR__ . '/src/NatCollectors.php';
require_once __DIR__ . '/src/NetworkIpSources.php';
require_once __DIR__ . '/src/NlbInventory.php';
require_once __DIR__ . '/src/NlbCollectors.php';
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
$ipOrg = $org;
if ($capabilities['ipam']) {
    $value = trim((string) Utils::GetConfigurationValue('ionos_ip_org_id'));
    if ($value !== '') {
        $ipOrg = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($ipOrg === false) {
            throw new RuntimeException('Set ionos_ip_org_id to an existing positive iTop organization ID or leave it empty.');
        }
        $resolver->organization($ipOrg);
    }
}
$config = inventoryConfig();
$contract = trim((string) ($config['ionos_contract_number'] ?? ''));
if ($contract !== '' && !ctype_digit($contract)) {
    throw new RuntimeException('Invalid IONOS contract number.');
}
$sourceScope = "org $org - provider $provider" . ($contract === '' ? '' : " - contract $contract");
$vdcs = $lans = $gateways = $balancers = [];
$servers = $serverErrors = [];
$vpnGateways = $vpnErrors = [];
require_once __DIR__ . '/src/IonosCollectionPlan.php';
$products = Run::selectedProducts($config);
IonosCollectionPlan::$useVpn = $configureOnly || isset($products['vpn']);
IonosCollectionPlan::$useMariaDb = isset($products['dbaas/mariadb']) || isset($products['mariadb-v1']);
IonosCollectionPlan::$usePostgreSql = (bool) array_intersect_key($products, PostgreSqlInventory::PRODUCTS);
IonosCollectionPlan::$useMongoDb = (bool) array_intersect_key($products, MongoDbInventory::PRODUCTS);
IonosCollectionPlan::$useValkey = (bool) array_intersect_key($products, ValkeyInventory::PRODUCTS);
IonosCollectionPlan::$useIpam = $capabilities['ipam'];
IonosCollectionPlan::$useIpv6 = $capabilities['ipv6'];
Orchestrator::UseCollectionPlan(IonosCollectionPlan::class);
$plan = IonosCollectionPlan::GetPlan();
$enabled = array_column($plan->GetSortedLaunchSequence(), 'enable', 'name');
$familyEnabled = ($enabled['BRIonosOSFamilyCollector'] ?? 'no') === 'yes';
$versionEnabled = ($enabled['BRIonosOSVersionCollector'] ?? 'no') === 'yes';
$reservationsEnabled = $capabilities['ipam'] && ($enabled['BRIonosReservedIpv4StatusCollector'] ?? 'no') === 'yes';
$volumesEnabled = ($enabled['BRIonosBlockVolumeCollector'] ?? 'no') === 'yes';
$attachmentsEnabled = ($enabled['BRIonosVolumeAttachmentCollector'] ?? 'no') === 'yes';
$volumes = $attachments = $reservations = [];
$mariaDbServices = $postgreSqlServices = $mongoDbServices = $valkeyServices = $databaseErrors = [];
$reportDatabaseError = static function (string $error) use (&$databaseErrors): void {
    $databaseErrors[] = $error;
};
$volumeError = $attachmentError = null;
$resolveCloud = static fn (string $uuid): int => $resolver->cloud($provider, $org, $uuid);
if (!$configureOnly) {
    $report = Run::read(APPROOT, $config, syncOnly: true, includeOs: $familyEnabled,
        selectedProducts: $products, includeReservations: $reservationsEnabled,
        includeVolumes: $volumesEnabled, includeAttachments: $attachmentsEnabled, includeMariaDb: $plan->hasMariaDbSources,
        includePostgreSql: $plan->hasPostgreSqlSources, includeMongoDb: $plan->hasMongoDbSources,
        includeValkey: $plan->hasValkeySources);
    if ($reservationsEnabled) {
        foreach ($report['scopes'] as $scope) {
            if ($scope['product'] === 'compute' && $scope['template'] === Ipv4Reservations::TEMPLATE && !$scope['complete']) {
                throw new RuntimeException("Incomplete IONOS /ipblocks inventory ({$scope['status']}). Synchronization stopped.");
            }
        }
        $reservations = Ipv4Reservations::blocks($report);
    }
    $compute = $report;
    $compute['scopes'] = array_values(array_filter($report['scopes'],
        static fn ($scope) => $scope['product'] === 'compute'
            && !in_array($scope['template'], [VmInventory::TEMPLATE, NicInventory::TEMPLATE,
                VmBootImages::IMAGES, VmBootImages::VOLUMES, VolumeInventory::ATTACHMENTS, Ipv4Reservations::TEMPLATE], true)));
    foreach ($compute['scopes'] as $scope) {
        if (!$scope['complete']) {
            throw new RuntimeException("Incomplete IONOS inventory for {$scope['path']} ({$scope['status']}). Synchronization stopped.");
        }
    }
    $compute['complete'] = true;
    $vdcs = VdcSync::rows($compute, $resolver, $org, $provider);
    $servers = VmInventory::rows($report, $vdcs, static function (string $error) use (&$serverErrors): void {
        $serverErrors[] = $error;
    });
    if ($volumesEnabled) {
        try {
            $volumes = VolumeInventory::volumes($report, $vdcs);
        } catch (RuntimeException $error) {
            $volumeError = $error->getMessage();
        }
    }
    if ($attachmentsEnabled && $volumeError === null) {
        try {
            if ($serverErrors !== []) {
                throw new RuntimeException(implode("\n", $serverErrors));
            }
            $attachments = VolumeInventory::attachments($report, $servers, $volumes);
        } catch (RuntimeException $error) {
            $attachmentError = $error->getMessage();
        }
    }
    $lans = LanSync::rows($compute, $vdcs);
    $gateways = NatInventory::gateways($compute, $vdcs);
    $balancers = NlbInventory::loadBalancers($compute, $vdcs, $lans);
    $databaseLans = ($enabled['BRIonosLanCollector'] ?? 'no') === 'yes' ? $lans : null;
    $reportDatabaseWarning = static fn (string $warning) => Utils::Log(LOG_WARNING, $warning);
    if ($plan->hasMariaDbSources) {
        $mariaDbServices = MariaDbInventory::snapshot($report, $reportDatabaseError, $reportDatabaseWarning, $databaseLans);
    }
    if ($plan->hasPostgreSqlSources) {
        $postgreSqlServices = PostgreSqlInventory::snapshot($report, $reportDatabaseError, $reportDatabaseWarning, $databaseLans);
    }
    if ($plan->hasMongoDbSources) {
        $mongoDbServices = MongoDbInventory::snapshot($report, $reportDatabaseError, $reportDatabaseWarning, $databaseLans);
    }
    if ($plan->hasValkeySources) {
        $valkeyServices = ValkeyInventory::snapshot($report, $reportDatabaseError, $reportDatabaseWarning, $databaseLans);
    }
}
VdcCollector::setContext($vdcs, "IONOS VDCs - $sourceScope");
LanCollector::setContext($lans, "IONOS LANs - $sourceScope", $resolveCloud);
\BRIonosBlockVolumeCollector::setContext($volumes, "IONOS block volumes - $sourceScope", $resolveCloud, $volumeError);
\BRIonosVolumeAttachmentCollector::setContext($attachments, "IONOS volume attachments - $sourceScope", $volumeError ?? $attachmentError);
NatSources::setContext($gateways, $sourceScope, $org, $provider, $capabilities['ipam']);
NlbSources::setContext($balancers, $sourceScope, $org, $provider, $capabilities['ipam']);
$images = !$configureOnly && $familyEnabled ? VmBootImages::byServer($report) : [];
$familyMapping = new \MappingTable('os_family_mapping');
$versionMapping = new \MappingTable('os_version_mapping');
$os = VmOperatingSystems::prepare($servers, $images, $familyMapping->MapValue(...),
    $versionEnabled ? $versionMapping->MapValue(...) : static fn (string $value): ?string => null);
\BRIonosOSFamilyCollector::setContext($os['families'], "IONOS OS families - $sourceScope");
\BRIonosOSVersionCollector::setContext($os['versions'], "IONOS OS versions - $sourceScope");
VmCollector::setContext($os['servers'], $serverErrors, "IONOS VMs - $sourceScope", $org, $provider);
$nics = [];
$nicError = null;
if (!$configureOnly && ($reservationsEnabled || ($enabled['BRIonosNicCollector'] ?? 'no') === 'yes')) {
    try {
        $nics = NicInventory::observations($report, $vdcs, $lans);
    } catch (RuntimeException $error) {
        $nics = null;
        $nicError = $error->getMessage();
    }
}
$nicSync = new NicSync(new CheckedTargetRead($client->Get(...)), $nics, $nicError, $org, $provider, $ipOrg, [
    4 => $capabilities['ipam'] && ($enabled['BRIonosNicIpv4LinkCollector'] ?? 'no') === 'yes',
    6 => $capabilities['ipam'] && $capabilities['ipv6'] && ($enabled['BRIonosNicIpv6LinkCollector'] ?? 'no') === 'yes',
]);
foreach ([\BRIonosNicCollector::class, \BRIonosNicIpv4LinkCollector::class, \BRIonosNicIpv6LinkCollector::class] as $source) {
    $source::setContext($nicSync, $sourceScope);
}
if ($capabilities['ipam'] && $capabilities['ipv6'] && ($enabled['BRIonosVdcIpv6BlockCollector'] ?? 'no') === 'yes') {
    $allocations = $configureOnly ? [] : VdcSync::ipv6Allocations($compute['scopes'][0]['items']);
    \BRIonosVdcIpv6BlockCollector::setContext($allocations, "IONOS VDC IPv6 blocks - $sourceScope", $org);
    \BRIonosVdcIpv6AllocationCollector::setContext($allocations, "IONOS VDC IPv6 - $sourceScope", $org, $provider);
}
if ($plan->lastVpnSource !== null) {
    if (!$configureOnly) {
        $protocols = array_keys(array_filter(VpnSources::GATEWAY_COLLECTORS, static fn ($name) => ($enabled[$name] ?? 'no') === 'yes'));
        $vpnGateways = VpnInventory::snapshot($report, $vdcs, $lans,
            static function (string $error) use (&$vpnErrors): void { $vpnErrors[] = $error; },
            static fn (string $warning) => Utils::Log(LOG_WARNING, $warning), $protocols);
    }
    VpnSources::setContext($vpnGateways, $sourceScope, $org, $provider, $capabilities['ipam']);
    VpnTargetScopes::configure($vpnGateways, $org, $provider, $capabilities['ipam'], $capabilities['ipv6'], $enabled);
    VpnSources::reportErrorsAfter($plan->lastVpnSource, $vpnErrors);
}
if ($plan->lastDatabaseSource !== null && ($enabled['BRIonosDatabaseSoftwareCollector'] ?? 'no') === 'yes') {
    $vendorMapping = new \MappingTable('db_software_vendor_mapping');
    \BRIonosDatabaseSoftwareCollector::setContext(array_merge($mariaDbServices, $postgreSqlServices, $mongoDbServices, $valkeyServices), $vendorMapping->MapValue(...),
        "IONOS database software - $sourceScope");
}
$databaseNetwork = $enabled;
if (!$capabilities['ipv6']) {
    $databaseNetwork['BRIonosNatIpv6Collector'] = 'no';
}
if ($plan->hasMariaDbSources) {
    MariaDbSources::setContext($mariaDbServices, $sourceScope, $org, $provider, $capabilities['ipam'], $ipOrg, $databaseNetwork);
}
if ($plan->hasPostgreSqlSources) {
    PostgreSqlSources::setContext($postgreSqlServices, $sourceScope, $org, $provider, $capabilities['ipam'], $ipOrg, $databaseNetwork);
}
if ($plan->hasMongoDbSources) {
    MongoDbSources::setContext($mongoDbServices, $sourceScope, $org, $provider, $capabilities['ipam'], $ipOrg, $databaseNetwork);
}
if ($plan->hasValkeySources) {
    ValkeySources::setContext($valkeyServices, $sourceScope, $org, $provider, $capabilities['ipam'], $ipOrg, $databaseNetwork);
}
if ($plan->lastDatabaseSource !== null) {
    ManagedDatabaseSources::reportErrorsAfter($plan->lastDatabaseSource, $databaseErrors);
}
if ($capabilities['ipam']) {
    if ($reservations !== []) {
        $reservations = Ipv4Reservations::withNetworkUsage($reservations, $nics, $gateways, $balancers, $report['scopes']);
    }
    NetworkIpSources::setContext($gateways, $balancers, $sourceScope, $org, $provider, $ipOrg, $resolver->organizationName($ipOrg), $capabilities['ipv6'], $enabled,
        $vpnGateways, $nicSync, $reservations, array_merge(
            ($enabled['BRIonosMariaDbServiceCollector'] ?? 'no') === 'yes' ? $mariaDbServices : [],
            ($enabled['BRIonosPostgreSqlServiceCollector'] ?? 'no') === 'yes' ? $postgreSqlServices : [],
            ($enabled['BRIonosMongoDbServiceCollector'] ?? 'no') === 'yes' ? $mongoDbServices : [],
            ($enabled['BRIonosValkeyServiceCollector'] ?? 'no') === 'yes' ? $valkeyServices : []
        ));
}
