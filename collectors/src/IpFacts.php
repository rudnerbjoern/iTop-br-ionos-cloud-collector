<?php

/**
 * Normalize address observations for TeemIP mapping.
 *
 * @copyright   Copyright (C) 2026 Björn Rudner
 * @license     https://www.gnu.org/licenses/gpl-3.0.en.html
 */

declare(strict_types=1);

namespace BR\IonosCloud\Collector;

/**
 * IP address and network prefix observations from provider attributes.
 *
 * Responsibilities:
 * - Extract host addresses and prefixes, retaining their source fields and address families.
 *
 * Notes:
 * - Private and link-local addresses carry network context used during placement.
 *
 * @since 0.1.0
 */
final class IpFacts
{
    /**
     * Identify hosts in public address space, including on a network appliance without a LAN reference.
     *
     * @param string $sIp Canonical host address from the provider inventory.
     * @return bool True for an address outside private, reserved and carrier-grade NAT space according to the filters.
     */
    public static function IsPublic(string $sIp): bool
    {
        $bytes = inet_pton($sIp);
        if ($bytes === false) {
            return false;
        }
        $carrierPrivate = strlen($bytes) === 4 && ord($bytes[0]) === 100 && (ord($bytes[1]) & 0xc0) === 0x40;
        return !$carrierPrivate && filter_var(
            $sIp,
            FILTER_VALIDATE_IP,
            FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE
        ) !== false;
    }

    /**
     * Preserve the source field and address family; link-local and private space are meaningful
     * only in the owning organization's address space. A host prefix is not a subnet allocation.
     *
     * @param array<string,mixed> $aAttributes Projected IONOS resource data.
     * @return list<array{field:string,address:string,family:int,prefix:?int}> Unique address observations retaining
     *     their source field and optional prefix.
     */
    public static function FromAttributes(array $aAttributes): array
    {
        $facts = [];
        foreach (
            ['ip','ips','privateIps','publicIp','publicIps','ipv6Ips','listenerIp','cidr',
            'lbPrivateIps','sourceIp','targetIp','gatewayIP','interfaceIPv4CIDR','interfaceIPv6CIDR',
            'sourceSubnet','targetSubnet','ipv6CidrBlock','ipv6CidrBlocks','ipv4CidrBlock'] as $field
        ) {
            foreach ((array) ($aAttributes[$field] ?? []) as $value) {
                self::add($facts, $field, $value);
            }
        }
        foreach (
            [
            'targets' => ['ip'],
            'lans' => ['gatewayIps'],
            'connections' => ['cidr','ipv4CIDR','ipv6CIDR']
            ] as $section => $fields
        ) {
            foreach ($aAttributes[$section] ?? [] as $entry) {
                foreach ($fields as $field) {
                    foreach ((array) ($entry[$field] ?? []) as $value) {
                        self::add($facts, $section.'.'.$field, $value);
                    }
                }
            }
        }
        return $facts;
    }

    /**
     * Append a valid IPv4 or IPv6 literal and its optional prefix length.
     *
     * @param list<array{field:string,address:string,family:int,prefix:?int}> $aFacts Address observations accumulated
     *     in place.
     * @param string $sField Provider attribute name recorded as the source of the observation.
     * @param mixed $Raw Unvalidated provider input.
     * @return void
     */
    private static function Add(array &$aFacts, string $sField, mixed $Raw): void
    {
        $host = self::Parse($Raw);
        if ($host !== null) {
            $aFacts[] = ['field' => $sField] + $host;
        }
    }

    /**
     * Parse a literal host and optional prefix without discarding host bits.
     *
     * @param mixed $Raw Provider host literal, optionally followed by a slash and prefix length.
     * @return array{address:string,family:int,prefix:?int}|null Canonical host and optional prefix, or null for invalid
     *     input.
     */
    public static function Parse(mixed $Raw): ?array
    {
        if (!is_string($Raw)) {
            return null;
        }
        [$host,$prefix] = array_pad(explode('/', $Raw, 2), 2, null);
        if ($host === null || !filter_var($host, FILTER_VALIDATE_IP)) {
            return null;
        }
        $family = str_contains($host, ':') ? 6 : 4;
        if ($prefix !== null && (!ctype_digit($prefix) || (int)$prefix > ($family === 6 ? 128 : 32))) {
            return null;
        }
        $bytes = inet_pton($host);
        $canonical = $bytes === false ? false : inet_ntop($bytes);
        if ($canonical === false) {
            return null;
        }
        return ['address' => $canonical,'family' => $family,
            'prefix' => $prefix === null ? null : (int)$prefix];
    }
}
