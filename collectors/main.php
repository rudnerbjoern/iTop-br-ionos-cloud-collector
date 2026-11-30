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
require_once __DIR__ . '/src/LanCollector.php';
require_once __DIR__ . '/src/VdcIpv6AllocationCollector.php';
require_once __DIR__ . '/src/NatInventory.php';
require_once __DIR__ . '/src/NatCollectors.php';
require_once __DIR__ . '/src/NetworkIpSources.php';
require_once __DIR__ . '/src/NlbInventory.php';
require_once __DIR__ . '/src/NlbCollectors.php';
require_once __DIR__ . '/src/VpnCollectors.php';
require_once __DIR__ . '/src/VmCollector.php';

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
$capabilities = VdcSync::targetCapabilities($client->Get(...));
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
$servers = $serverErrors = [];
$vpnGateways = $vpnErrors = [];
$useVpn = $configureOnly;
$resolveCloud = static fn (string $uuid): int => $resolver->cloud($provider, $org, $uuid);
if (!$configureOnly) {
    $report = Run::read(APPROOT, $config, true);
    $compute = $report;
    $compute['scopes'] = array_values(array_filter($report['scopes'],
        static fn ($scope) => $scope['product'] === 'compute' && $scope['template'] !== VmInventory::TEMPLATE));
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
    $lans = LanSync::rows($compute, $vdcs);
    $gateways = NatInventory::gateways($compute, $vdcs);
    $balancers = NlbInventory::loadBalancers($compute, $vdcs, $lans);
    $useVpn = in_array('vpn', $report['products'], true);
}
VdcCollector::setContext($vdcs, "IONOS VDCs - $sourceScope");
LanCollector::setContext($lans, "IONOS LANs - $sourceScope", $resolveCloud);
VmCollector::setContext($servers, $serverErrors, "IONOS VMs - $sourceScope", $org, $provider);
require_once __DIR__ . '/src/IonosCollectionPlan.php';
NatSources::setContext($gateways, $sourceScope, $org, $provider, $capabilities['ipam']);
NlbSources::setContext($balancers, $sourceScope, $org, $provider, $capabilities['ipam']);
IonosCollectionPlan::$useVpn = $useVpn;
IonosCollectionPlan::$useIpam = $capabilities['ipam'];
IonosCollectionPlan::$useIpv6 = $capabilities['ipv6'];
Orchestrator::UseCollectionPlan(IonosCollectionPlan::class);
$plan = IonosCollectionPlan::GetPlan();
$enabled = array_column($plan->GetSortedLaunchSequence(), 'enable', 'name');
if ($capabilities['ipam'] && $capabilities['ipv6'] && ($enabled['BRIonosVdcIpv6AllocationCollector'] ?? 'no') === 'yes') {
    $allocations = $configureOnly ? [] : VdcSync::ipv6Allocations($report['scopes'][0]['items'], $resolver, $org);
    \BRIonosVdcIpv6AllocationCollector::setContext($allocations, "IONOS VDC IPv6 - $sourceScope", $org, $provider);
}
if ($plan->lastVpnSource !== null) {
    if (!$configureOnly) {
        $protocols = array_keys(array_filter(VpnSources::GATEWAY_COLLECTORS, static fn ($name) => ($enabled[$name] ?? 'no') === 'yes'));
        $vpnGateways = VpnInventory::snapshot($report, $vdcs, $lans,
            static function (string $error) use (&$vpnErrors): void { $vpnErrors[] = $error; }, $protocols);
    }
    VpnSources::setContext($vpnGateways, $sourceScope, $org, $provider, $capabilities['ipam']);
    VpnTargetScopes::configure($vpnGateways, $org, $provider, $capabilities['ipam'], $capabilities['ipv6'], $enabled);
    VpnSources::reportErrorsAfter($plan->lastVpnSource, $vpnErrors);
}
if ($capabilities['ipam']) {
    NetworkIpSources::setContext($gateways, $balancers, $sourceScope, $org, $provider, $capabilities['ipv6'], $enabled, $vpnGateways);
}
