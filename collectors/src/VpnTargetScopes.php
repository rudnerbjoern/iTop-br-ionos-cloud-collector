<?php

/**
 * Check each regional VPN list against native references after the Cloud and LAN sources finish.
 *
 * @copyright   Copyright (C) 2026 Björn Rudner
 * @license     https://www.gnu.org/licenses/gpl-3.0.en.html
 */

declare(strict_types=1);

namespace BR\IonosCloud\Collector;

use RuntimeException;

require_once __DIR__ . '/NetworkLookup.php';

/**
 * Coverage and reference checks for regional VPN synchronization.
 *
 * Responsibilities:
 *  - Check regional VPN observations against the references available after VDC and LAN synchronization.
 *
 * Notes:
 *  - First source creation and empty loads require complete coverage of the contributing scopes.
 */
final class VpnTargetScopes
{
    /** @var array<string,string> Regional API collection for each gateway's VDC/gateway ID key. */
    private static array $collections = [];
    /** @var array<string,list<array>> Gateways indexed by regional API collection. */
    private static array $pending = [];
    /** @var array<string,string> Rejected regional collections and their reference errors. */
    private static array $errors = [];
    /** @var array<string,true> Protocols missing a complete provider inventory. */
    private static array $incompleteProtocols = [];
    private static int $org;
    private static int $provider;
    private static bool $ipam;
    private static bool $ipv6;
    private static array $enabled = [];

    /**
     * Bind the validated snapshot without looking up references until synchronization starts.
     *
     * @param list<array> $gateways Normalized gateways carrying their collection, VDC and gateway identity.
     * @param int $org Customer organization ID used for target lookups.
     * @param int $provider Cloud provider organization ID used for VDC lookup.
     * @param bool $ipam Validate TeemIP address placement when true.
     * @param bool $ipv6 Whether IPv6 management is available for observed IPv6 hosts.
     * @param array<string,string> $enabled Collector names mapped to their launch-sequence enable flags.
     * @param array<string,true> $incompleteProtocols Protocols whose regional inventory is incomplete.
     * @return void
     */
    public static function configure(array $gateways, int $org, int $provider, bool $ipam, bool $ipv6, array $enabled,
        array $incompleteProtocols = []): void
    {
        self::$incompleteProtocols = $incompleteProtocols;
        self::$collections = self::$pending = self::$errors = [];
        foreach ($gateways as $gateway) {
            self::$collections[$gateway['key']] = $gateway['scope'];
            self::$pending[$gateway['scope']][] = $gateway;
        }
        self::$org = $org;
        self::$provider = $provider;
        self::$ipam = $ipam;
        self::$ipv6 = $ipv6;
        self::$enabled = $enabled;
    }

    /**
     * Check all contributing collections before first creation or an empty synchronization.
     *
     * @param string|null $protocol Protocol name to check, or null to check every VPN collection.
     * @return bool True if all selected collections are complete and their target references are eligible.
     */
    public static function complete(?string $protocol = null): bool
    {
        if ($protocol === null ? self::$incompleteProtocols !== [] : isset(self::$incompleteProtocols[$protocol])) {
            return false;
        }
        foreach (array_keys(self::$pending + self::$errors) as $collection) {
            if (($protocol === null || str_ends_with($collection, '/' . $protocol)) && !self::accepts($collection)) {
                return false;
            }
        }
        return true;
    }

    /**
     * Locate a gateway or child row's originating collection independently of its native replica key.
     *
     * @param string $key Composite replica key beginning with the VDC and gateway identities.
     * @return bool True when the owning regional collection passed the target checks.
     * @throws RuntimeException If no gateway maps the row to a known collection.
     */
    public static function acceptsRow(string $key): bool
    {
        $gateway = implode('/', array_slice(explode('/', $key, 3), 0, 2));
        $collection = self::$collections[$gateway] ?? throw new RuntimeException("Unknown VPN gateway key $gateway.");
        return self::accepts($collection);
    }

    /**
     * Return whether every gateway in this regional collection has eligible Cloud, LAN and IP references.
     *
     * @param string $collection Regional scope in region/protocol form.
     * @return bool False after a reference check fails in this collection, otherwise true.
     */
    public static function accepts(string $collection): bool
    {
        if (isset(self::$pending[$collection])) {
            $clouds = $lans = $hosts = [];
            try {
                foreach (self::$pending[$collection] as $gateway) {
                    $uuid = $gateway['cloud'];
                    $cloud = $clouds[$uuid] ??= NetworkLookup::cloud(self::$org, self::$provider, $uuid);
                    $org = self::$org;
                    $class = VpnInventory::GATEWAY_CLASSES[$gateway['protocol']];
                    $id = $gateway['id'];
                    $other = NetworkLookup::value("SELECT CloudVpnGateway WHERE cloud_id = $cloud"
                        . " AND provider_resource_id = '$id' AND finalclass != '$class'", 'id');
                    if ($other !== null) {
                        throw new RuntimeException("Gateway $id already exists in this Cloud with a different class.");
                    }
                    foreach ($gateway['attachments'] as $lan => $_) {
                        $lans["$cloud/$lan"] ??= NetworkLookup::id("SELECT CloudLan WHERE org_id = $org"
                            . " AND cloud_id = $cloud AND provider_resource_id = '$lan'");
                    }
                    if (self::$ipam) {
                        foreach (self::addresses($gateway, self::$enabled) as [$scope, $ip]) {
                            if (!self::$ipv6 && str_contains($ip, ':')) {
                                throw new RuntimeException("IPv6 management is required for $ip.");
                            }
                            $hosts["$scope/$ip"] ??= NetworkIpSources::subnetId($cloud, $ip, $scope !== 'public');
                        }
                    }
                }
            } catch (RuntimeException $error) {
                self::$errors[$collection] = "IONOS VPN $collection, gateway {$gateway['id']}: {$error->getMessage()}";
                SourceFailures::report(self::$errors[$collection]);
            }
            unset(self::$pending[$collection]);
        }
        return !isset(self::$errors[$collection]);
    }

    /**
     * Yield address space and canonical host for each enabled native source.
     *
     * @param array $gateway Normalized gateway with its protocol, public endpoint, LAN hosts and interface hosts.
     * @param array<string,string> $enabled Collector names mapped to their launch-sequence enable flags.
     * @return iterable<int,array{string,string}> Pairs of address scope and host literal. The scope is public or the VDC UUID.
     */
    public static function addresses(array $gateway, array $enabled): iterable
    {
        if (($enabled[VpnSources::GATEWAY_COLLECTORS[$gateway['protocol']]] ?? 'no') === 'yes') {
            yield ['public', $gateway['endpoint']];
        }
        if (($enabled['BRIonosVpnLanAddressCollector'] ?? 'no') === 'yes') {
            foreach ($gateway['attachments'] as $addresses) {
                foreach ($addresses as $ip) {
                    yield [$gateway['cloud'], $ip];
                }
            }
        }
        if (($enabled['BRIonosVpnInterfaceAddressCollector'] ?? 'no') === 'yes') {
            foreach ($gateway['interface'] as $ip) {
                yield [$gateway['cloud'], $ip];
            }
        }
    }
}
