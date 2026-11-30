<?php

declare(strict_types=1);

namespace BR\IonosCloud\Collector;

use RuntimeException;

require_once __DIR__ . '/NetworkLookup.php';

/** Check each regional VPN list against native references after the Cloud and LAN sources finish. */
final class VpnTargetScopes
{
    /** @var array<string,string> Regional API collection for each gateway's VDC/gateway ID key. */
    private static array $collections = [];
    /** @var array<string,list<array>> Gateways indexed by regional API collection. */
    private static array $pending = [];
    /** @var array<string,string> Rejected regional collections and their reference errors. */
    private static array $errors = [];
    private static int $org;
    private static int $provider;
    private static bool $ipam;
    private static bool $ipv6;
    private static array $enabled = [];

    /** Bind the validated snapshot without looking up references until synchronization starts. */
    public static function configure(array $gateways, int $org, int $provider, bool $ipam, bool $ipv6, array $enabled): void
    {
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

    /** Locate a gateway or child row's originating collection independently of its native replica key. */
    public static function acceptsRow(string $key): bool
    {
        $gateway = implode('/', array_slice(explode('/', $key, 3), 0, 2));
        $collection = self::$collections[$gateway] ?? throw new RuntimeException("Unknown VPN gateway key $gateway.");
        return self::accepts($collection);
    }

    /** Return whether every gateway in this regional collection has eligible Cloud, LAN and IP references. */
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
                            $hosts["$scope/$ip"] ??= NetworkIpSources::subnetId($org, $cloud, $ip, $scope !== 'public');
                        }
                    }
                }
            } catch (RuntimeException $error) {
                self::$errors[$collection] = "IONOS VPN $collection, gateway {$gateway['id']}: {$error->getMessage()}";
            }
            unset(self::$pending[$collection]);
        }
        return !isset(self::$errors[$collection]);
    }

    /** @return list<string> Target lookup errors for the current run. */
    public static function errors(): array
    {
        return array_values(self::$errors);
    }

    /** Yield address space and canonical host for each enabled native source. */
    public static function addresses(array $gateway, array $enabled): iterable
    {
        if (($enabled[VpnSources::GATEWAY_COLLECTORS[$gateway['protocol']]] ?? 'no') === 'yes') {
            yield ['public', $gateway['endpoint']];
        }
        if (($enabled['BRIonosVpnLanAddressCollector'] ?? 'no') === 'yes') {
            foreach ($gateway['attachments'] as $addresses) {
                foreach (array_keys($addresses) as $ip) {
                    yield [$gateway['cloud'], $ip];
                }
            }
        }
        if (($enabled['BRIonosVpnInterfaceAddressCollector'] ?? 'no') === 'yes') {
            foreach (array_keys($gateway['interface']) as $ip) {
                yield [$gateway['cloud'], $ip];
            }
        }
    }
}
