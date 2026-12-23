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

require_once __DIR__.'/NetworkLookup.php';

/**
 * Coverage and reference checks for regional VPN synchronization.
 *
 * Responsibilities:
 * - Check regional VPN observations against the references available after VDC and LAN synchronization.
 *
 * Notes:
 * - First source creation and empty loads require complete coverage of the contributing scopes.
 *
 * @since 0.3.0
 */
final class VpnTargetScopes
{
    /** @var array<string,string> Regional API collection for each gateway's VDC/gateway ID key. */
    private static array $aCollections = [];
    /** @var array<string,list<array<array-key, mixed>>> Gateways indexed by regional API collection. */
    private static array $aPending = [];
    /** @var array<string,string> Rejected regional collections and their reference errors. */
    private static array $aErrors = [];
    /** @var array<string,true> Protocols missing a complete provider inventory. */
    private static array $aIncompleteProtocols = [];
    private static int $iOrg;
    private static int $iProvider;
    private static bool $bIpam;
    private static bool $bIpv6;
    /** @var array<string,string> */
    private static array $aEnabled = [];

    /**
     * Bind the validated snapshot without looking up references until synchronization starts.
     *
     * @param list<array<array-key, mixed>> $aGateways Normalized gateways carrying their collection, VDC and gateway
     *     identity.
     * @param int $iOrg Customer organization ID used for target lookups.
     * @param int $iProvider Cloud provider organization ID used for VDC lookup.
     * @param bool $bIpam Validate TeemIP address placement when true.
     * @param bool $bIpv6 Whether IPv6 management is available for observed IPv6 hosts.
     * @param array<string,string> $aEnabled Collector names mapped to their launch-sequence enable flags.
     * @param array<string,true> $aIncompleteProtocols Protocols whose regional inventory is incomplete.
     * @return void
     */
    public static function Configure(
        array $aGateways,
        int $iOrg,
        int $iProvider,
        bool $bIpam,
        bool $bIpv6,
        array $aEnabled,
        array $aIncompleteProtocols = []
    ): void {
        self::$aIncompleteProtocols = $aIncompleteProtocols;
        self::$aCollections = self::$aPending = self::$aErrors = [];
        foreach ($aGateways as $gateway) {
            self::$aCollections[$gateway['key']] = $gateway['scope'];
            self::$aPending[$gateway['scope']][] = $gateway;
        }
        self::$iOrg = $iOrg;
        self::$iProvider = $iProvider;
        self::$bIpam = $bIpam;
        self::$bIpv6 = $bIpv6;
        self::$aEnabled = $aEnabled;
    }

    /**
     * Check all contributing collections before first creation or an empty synchronization.
     *
     * @param string|null $protocol Protocol name to check, or null to check every VPN collection.
     * @return bool True if all selected collections are complete and their target references are eligible.
     */
    public static function Complete(?string $protocol = null): bool
    {
        if ($protocol === null ? self::$aIncompleteProtocols !== [] : isset(self::$aIncompleteProtocols[$protocol])) {
            return false;
        }
        foreach (array_keys(self::$aPending + self::$aErrors) as $collection) {
            if (($protocol === null || str_ends_with($collection, '/'.$protocol)) && !self::Accepts($collection)) {
                return false;
            }
        }
        return true;
    }

    /**
     * Locate a gateway or child row's originating collection independently of its native replica key.
     *
     * @param string $sKey Composite replica key beginning with the VDC and gateway identities.
     * @return bool True when the owning regional collection passed the target checks.
     * @throws RuntimeException If no gateway maps the row to a known collection.
     */
    public static function AcceptsRow(string $sKey): bool
    {
        $gateway = implode('/', array_slice(explode('/', $sKey, 3), 0, 2));
        $collection = self::$aCollections[$gateway] ?? throw new RuntimeException("Unknown VPN gateway key $gateway.");
        return self::Accepts($collection);
    }

    /**
     * Return whether every gateway in this regional collection has eligible Cloud, LAN and IP references.
     *
     * @param string $sCollection Regional scope in region/protocol form.
     * @return bool False after a reference check fails in this collection, otherwise true.
     */
    public static function Accepts(string $sCollection): bool
    {
        if (isset(self::$aPending[$sCollection])) {
            $clouds = $lans = $hosts = [];
            try {
                foreach (self::$aPending[$sCollection] as $gateway) {
                    $uuid = $gateway['cloud'];
                    $cloud = $clouds[$uuid] ??= NetworkLookup::Cloud(self::$iOrg, self::$iProvider, $uuid);
                    $org = self::$iOrg;
                    $class = VpnInventory::GATEWAY_CLASSES[$gateway['protocol']];
                    $id = $gateway['id'];
                    $other = NetworkLookup::Value("SELECT CloudVpnGateway WHERE cloud_id = $cloud"
                        ." AND provider_resource_id = '$id' AND finalclass != '$class'", 'id');
                    if ($other !== null) {
                        throw new RuntimeException("Gateway $id already exists in this Cloud with a different class.");
                    }
                    foreach ($gateway['attachments'] as $lan => $_) {
                        $lans["$cloud/$lan"] ??= NetworkLookup::Id("SELECT CloudLan WHERE org_id = $org"
                            ." AND cloud_id = $cloud AND provider_resource_id = '$lan'");
                    }
                    if (self::$bIpam) {
                        foreach (self::Addresses($gateway, self::$aEnabled) as [$scope, $ip]) {
                            if (!self::$bIpv6 && str_contains($ip, ':')) {
                                throw new RuntimeException("IPv6 management is required for $ip.");
                            }
                            $hosts["$scope/$ip"] ??= NetworkIpSources::SubnetId($cloud, $ip, $scope !== 'public');
                        }
                    }
                }
            } catch (RuntimeException $error) {
                self::$aErrors[$sCollection] =
                    "IONOS VPN $sCollection, gateway {$gateway['id']}: {$error->getMessage()}";
                SourceFailures::Report(self::$aErrors[$sCollection]);
            }
            unset(self::$aPending[$sCollection]);
        }
        return !isset(self::$aErrors[$sCollection]);
    }

    /**
     * Yield address space and canonical host for each enabled native source.
     *
     * @param array<array-key, mixed> $aGateway Normalized gateway with its protocol, public endpoint, LAN hosts and
     *     interface hosts.
     * @param array<string,string> $aEnabled Collector names mapped to their launch-sequence enable flags.
     * @return iterable<int,array{string,string}> Pairs of address scope and host literal. The scope is public or the
     *     VDC UUID.
     */
    public static function Addresses(array $aGateway, array $aEnabled): iterable
    {
        if (($aEnabled[VpnSources::GATEWAY_COLLECTORS[$aGateway['protocol']]] ?? 'no') === 'yes') {
            yield ['public', $aGateway['endpoint']];
        }
        if (($aEnabled['BRIonosVpnLanAddressCollector'] ?? 'no') === 'yes') {
            foreach ($aGateway['attachments'] as $addresses) {
                foreach ($addresses as $ip) {
                    yield [$aGateway['cloud'], $ip];
                }
            }
        }
        if (($aEnabled['BRIonosVpnInterfaceAddressCollector'] ?? 'no') === 'yes') {
            foreach ($aGateway['interface'] as $ip) {
                yield [$aGateway['cloud'], $ip];
            }
        }
    }
}
