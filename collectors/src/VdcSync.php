<?php

/**
 * Map an authoritative IONOS VDC list to the Cloud class of one iTop installation.
 *
 * @copyright   Copyright (C) 2026 Björn Rudner
 * @license     https://www.gnu.org/licenses/gpl-3.0.en.html
 */

declare(strict_types=1);

namespace BR\IonosCloud\Collector;

use RuntimeException;
use Throwable;

require_once __DIR__.'/VdcResolver.php';

/**
 * Target capability detection and VDC synchronization mapping.
 *
 * Responsibilities:
 * - Read the installed target modules and select the supported address model.
 * - Prepare Cloud rows and VDC IPv6 allocations for native synchronization.
 *
 * Notes:
 * - A failed module lookup cannot establish that a bridge is absent.
 *
 * @since 0.1.0
 */
final class VdcSync
{
    /**
     * Read the latest iTop installation record as the Base does, distinguishing REST failure from absence.
     *
     * @param callable $get RestClient::Get-compatible callable for module installation metadata.
     * @return bool True when both the Cloud IP bridge and IPv6 management module are present.
     * @throws RuntimeException If the installation metadata or a required module cannot be validated.
     */
    public static function CanSyncIpv6Links(callable $get): bool
    {
        $caps = self::TargetCapabilities($get);
        return $caps['ipam'] && $caps['ipv6'];
    }

    /**
     * Read the current module installation and determine which Cloud integration profiles are available.
     *
     * @param callable $get RestClient::Get-compatible callable for module installation metadata.
     * @return array{ipam:bool,ipv6:bool,storage:bool,storageBridge:bool} Optional capabilities on the current,
     *     validated target installation.
     * @throws RuntimeException If metadata is unreadable, inconsistent, incomplete or reports an incompatible module.
     */
    public static function TargetCapabilities(callable $get): array
    {
        $base = 'br-cloud-datamodel';
        $ionos = 'br-ionos-cloud-datamodel';
        $bridge = 'br-cloud-datamodel-bridge-for-teemip';
        $storage = 'br-cloud-datamodel-storage';
        $storageBridge = 'br-cloud-datamodel-storage-bridge-for-teemip';
        $ipv6 = 'teemip-ipv6-mgmt';
        $installs = self::Modules($get, ['name' => 'datamodel'], 'installed', 1);
        $latest = reset($installs);
        $date = $latest['fields']['installed'] ?? '';
        if (!is_string($date) || !preg_match('/^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d$/D', $date)) {
            throw new RuntimeException('Cannot identify the current iTop installation.');
        }
        $query = "SELECT ModuleInstallation WHERE installed = '$date'"
            ." AND name IN ('$base', '$ionos', '$bridge', '$ipv6', '$storage', '$storageBridge')";
        $names = [];
        foreach (self::Modules($get, $query, 'name,version') as $object) {
            $name = $object['fields']['name'] ?? '';
            if (
                !in_array(
                    $name,
                    [$base, $ionos, $bridge, $ipv6, $storage, $storageBridge],
                    true
                ) || isset($names[$name])
            ) {
                throw new RuntimeException('Ambiguous IONOS module installation records.');
            }
            $version = $object['fields']['version'] ?? '';
            $minimum = match ($name) {
                $ionos => '0.4.0',
                $ipv6 => '0.1.0',
                default => '0.4.0',
            };
            if (
                !is_string($version) || !preg_match('/^\d+(?:\.\d+)+(?:[-+][0-9A-Za-z.-]+)?$/D', $version)
                || version_compare($version, $minimum, '<')
            ) {
                throw new RuntimeException("Incompatible iTop module $name. Version $minimum or later is required.");
            }
            $names[$name] = true;
        }
        foreach ([$base, $ionos] as $required) {
            if (!isset($names[$required])) {
                throw new RuntimeException("Required iTop module $required is missing.");
            }
        }
        return ['ipam' => isset($names[$bridge]), 'ipv6' => isset($names[$ipv6]),
            'storage' => isset($names[$storage]), 'storageBridge' => isset($names[$storageBridge])];
    }

    /**
     * Read installation metadata without allowing a failed request to downgrade the bridge variant.
     *
     * @param callable $get RestClient::Get-compatible callable that reads ModuleInstallation records.
     * @param array<string,string>|string $key REST search key or OQL.
     * @param string $sFields Comma-separated installation fields to return.
     * @param int $iLimit Maximum number of matching records, or zero for no limit.
     * @return array<string,array<array-key, mixed>> Validated installation records.
     * @throws RuntimeException If the read fails or its records do not describe successful module installations.
     */
    private static function Modules(callable $get, array|string $key, string $sFields, int $iLimit = 0): array
    {
        try {
            $response = $get('ModuleInstallation', $key, $sFields, $iLimit);
        } catch (Throwable) {
            throw new RuntimeException('Cannot read iTop module installations.');
        }
        if (!is_array($response) || ($response['code'] ?? null) !== 0 || !is_array($response['objects'] ?? null)) {
            throw new RuntimeException('Cannot read iTop module installations with the configured credentials.');
        }
        foreach ($response['objects'] as $object) {
            if (($object['code'] ?? null) !== 0 || ($object['class'] ?? null) !== 'ModuleInstallation') {
                throw new RuntimeException('Invalid module installation response from iTop.');
            }
        }
        return $response['objects'];
    }

    /**
     * Resolve every row before the Base configures a source or uploads any batch.
     *
     * @param array<string,mixed> $aReport Fresh inventory starting with the compute /datacenters endpoint.
     * @param VdcResolver $resolver Target resolver for provider-owned Location records.
     * @param int $iOrg iTop organization ID owning the resulting Cloud rows.
     * @param int $iProvider iTop provider organization ID.
     * @return list<array<string,int|string|null>> CSV rows with the fields present on this target.
     * @throws RuntimeException If VDC coverage, identifying properties, protection flags or a required location cannot
     *     be verified.
     */
    public static function Rows(array $aReport, VdcResolver $resolver, int $iOrg, int $iProvider): array
    {
        $scopes = $aReport['scopes'] ?? [];
        $scope = $scopes[0] ?? [];
        if (
            ($aReport['complete'] ?? false) !== true || ($scope['complete'] ?? false) !== true
            || ($scope['product'] ?? '') !== 'compute' || ($scope['template'] ?? '') !== '/datacenters'
            || !is_array($scope['items'] ?? null)
        ) {
            throw new RuntimeException('The VDC or LAN inventory is incomplete. Synchronization stopped.');
        }
        $rows = [];
        foreach ($scope['items'] as $item) {
            $uuid = $item['id'];
            $attributes = $item['attributes'];
            $name = $attributes['name'] ?? null;
            $location = $attributes['location'] ?? null;
            if (
                !preg_match('/^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/iD', $uuid)
                || !is_string($name) || trim($name) === '' || !is_string($location)
            ) {
                throw new RuntimeException('A VDC lacks a valid UUID, name or location.');
            }
            $access = $attributes['secAuthProtection'] ?? null;
            $row = [
                'primary_key' => $uuid, 'provider_resource_id' => $uuid, 'name' => $name,
                'org_id' => $iOrg, 'provider_id' => $iProvider,
                'location_id' => $resolver->Location($iProvider, $location),
                'ionos_sec_auth_protection' => match ($access) {
                    true => 'yes', false => 'no', null => 'unknown',
                    default => throw new RuntimeException('Invalid VDC access protection value.'),
                },
            ];
            $rows[] = $row;
        }
        return $rows;
    }

    /**
     * Read the seen count from a complete native allocation import and execution summary.
     *
     * @param string $sResponse Native HTML or text summary from the combined import and execution endpoint.
     * @param int $iSourceId Expected native synchronization source ID.
     * @param int $iExpectedRows Expected number of submitted CSV data rows.
     * @return int Replica count reported as touched since the last synchronization.
     * @throws RuntimeException If the summary is incomplete, contains errors or describes another source or row count.
     */
    public static function FullLoadRowsSeen(string $sResponse, int $iSourceId, int $iExpectedRows): int
    {
        // iTop's CLI-like web page wraps its statistics in HTML and indents individual lines.
        $lines = preg_split('~<br\s*/?>|\R~i', $sResponse) ?: throw new RuntimeException(
            'Cannot parse the synchronization response.'
        );
        $summary = implode("\n", array_map(
            /**
             * Normalize one line of the native synchronization summary before matching statistics.
             *
             * @param string $line Line from the HTML or plain-text synchronization response.
             * @return string Trimmed statistics line without HTML tags.
             */
            static fn (string $line): string => trim(strip_tags($line)),
            $lines
        ));
        if (
            !preg_match('/^#Data Source: '.$iSourceId.'$/m', $summary)
            || !preg_match('/^#Data Lines: '.$iExpectedRows.'$/m', $summary)
            || !preg_match('/^#Replica disappeared, no action taken: \d+$/m', $summary)
            || !preg_match('/^#Replicas touched since last synchro: (\d+)$/m', $summary, $matches)
            || str_contains($summary, 'ERROR:')
        ) {
            throw new RuntimeException("Incomplete or unsuccessful native full-load summary for source $iSourceId.");
        }
        return (int) $matches[1];
    }

    /**
     * Validate the observed allocations without depending on existing iTop blocks.
     *
     * @param list<array<array-key, mixed>> $aItems Items from the complete VDC scope validated by rows().
     * @return array<string,?string> VDC UUID to canonical IPv6 /56, or null for an explicit release.
     * @throws RuntimeException If the allocation property is omitted or a reported prefix is invalid.
     */
    public static function Ipv6Allocations(array $aItems): array
    {
        $allocations = [];
        foreach ($aItems as $item) {
            if (!array_key_exists('ipv6CidrBlock', $item['attributes'])) {
                throw new RuntimeException('The VDC response omitted its IPv6 allocation.');
            }
            $prefix = $item['attributes']['ipv6CidrBlock'];
            if ($prefix !== null) {
                if (!is_string($prefix)) {
                    throw new RuntimeException('Invalid IPv6 allocation in VDC inventory.');
                }
                [$first] = VdcResolver::Ipv6Bounds($prefix);
                $prefix = VdcResolver::CompressIpv6($first).'/56';
            }
            $allocations[$item['id']] = $prefix;
        }
        return $allocations;
    }
}
