<?php

/**
 * Resolve existing iTop references for the virtual datacenter synchronization.
 *
 * @copyright   Copyright (C) 2026 Björn Rudner
 * @license     https://www.gnu.org/licenses/gpl-3.0.en.html
 */

declare(strict_types=1);

namespace BR\IonosCloud\Collector;

use Closure;
use RestClient;
use RuntimeException;
use Throwable;

/**
 * Read native iTop organizations, provider locations and allocated TeemIP IPv6 blocks.
 *
 * Responsibilities:
 * - Resolve configured organizations, locations, Clouds and existing IPv6 blocks in iTop.
 *
 * Notes:
 * - Required single-object references are checked for a unique match.
 *
 * @since 0.1.0
 */
final class VdcResolver
{
    /** @var Closure(string,int|string|array<array-key, mixed>,string,int):mixed Base core/get transport. */
    private readonly Closure $get;

    /** @var array<int,array<array-key, mixed>> Organization fields cached during this collection. */
    private array $aOrganizations = [];

    /**
     * Create a resolver using the supplied iTop reader or the default REST client.
     *
     * @param callable|null $get Optional RestClient::Get-compatible reader. A null value selects the native Base
     *     client.
     * @return void
     */
    public function __construct(?callable $get = null)
    {
        $this->get = Closure::fromCallable($get ?? [new RestClient(), 'Get']);
    }

    /**
     * Verify the configured provider or tenant organization by its native iTop ID.
     *
     * @param int $iId Native iTop organization ID to validate.
     * @return int The verified organization ID.
     * @throws RuntimeException If the ID is invalid or the organization is unavailable.
     */
    public function Organization(int $iId): int
    {
        if ($iId < 1) {
            throw new RuntimeException('The configured iTop organization ID must be positive.');
        }
        if (!isset($this->aOrganizations[$iId])) {
            $object = $this->One('Organization', $iId, 'id,name');
            if ($object['key'] !== $iId) {
                throw new RuntimeException('The returned organization differs from the requested ID.');
            }
            $this->aOrganizations[$iId] = $object['fields'];
        }
        return $iId;
    }

    /**
     * Return the configured organization's exact name for native IPv4 external-key reconciliation.
     *
     * @param int $iId Native iTop organization ID whose name is required.
     * @return string Exact non-empty organization name used in address reconciliation.
     * @throws RuntimeException If the organization or its name cannot be resolved.
     */
    public function OrganizationName(int $iId): string
    {
        $this->Organization($iId);
        $name = $this->aOrganizations[$iId]['name'] ?? null;
        if (!is_string($name) || trim($name) === '') {
            throw new RuntimeException('The configured IPv4 address organization has no readable name.');
        }
        return $name;
    }

    /**
     * Find a provider-owned Location whose name exactly matches the IONOS public location code.
     *
     * @param int $iProviderId iTop organization ID of the Cloud provider.
     * @param string $sLocationCode Exact IONOS location code, including its original spelling.
     * @return int Native ID of the unique provider-owned Location.
     * @throws RuntimeException If the provider or the location cannot be identified uniquely.
     */
    public function Location(int $iProviderId, string $sLocationCode): int
    {
        if ($sLocationCode === '' || trim($sLocationCode) !== $sLocationCode) {
            throw new RuntimeException('A location lookup requires the exact IONOS location code.');
        }
        $this->Organization($iProviderId);
        $object = $this->One('Location', ['org_id' => $iProviderId, 'name' => $sLocationCode], 'name,org_id');
        if (
            ($object['fields']['name'] ?? null) !== $sLocationCode
            || (string) ($object['fields']['org_id'] ?? '') !== (string) $iProviderId
        ) {
            throw new RuntimeException('The returned location differs from the requested provider or code.');
        }
        return $object['key'];
    }

    /**
     * Resolve a previously synchronized VDC within the configured provider and customer.
     *
     * @param int $iProvider iTop organization ID of the Cloud provider.
     * @param int $iCustomer iTop organization ID that must own the resolved Cloud.
     * @param string $sUuid VDC provider resource ID used for lookup.
     * @return int Native ID of the matching customer Cloud.
     * @throws RuntimeException If the parent cannot be resolved uniquely with the expected ownership.
     */
    public function Cloud(int $iProvider, int $iCustomer, string $sUuid): int
    {
        $key = ['provider_id' => $iProvider, 'provider_resource_id' => $sUuid];
        $object = $this->One('Cloud', $key, 'provider_id,provider_resource_id,org_id');
        $fields = $object['fields'];
        if (
            (string) ($fields['provider_id'] ?? '') !== (string) $iProvider
            || ($fields['provider_resource_id'] ?? null) !== $sUuid
            || (string) ($fields['org_id'] ?? '') !== (string) $iCustomer
        ) {
            throw new RuntimeException('The resolved LAN parent differs from the expected VDC or its owner.');
        }
        return $object['key'];
    }

    /**
     * Calculate the inclusive bounds of a VDC IPv6 allocation.
     *
     * @param string $sCidr Network-aligned IPv6 prefix in /56 CIDR notation.
     * @return array{string,string} Expanded first and last addresses of an aligned VDC /56.
     * @throws RuntimeException If the address or prefix length is invalid or host bits are set.
     */
    public static function Ipv6Bounds(string $sCidr): array
    {
        [$address, $prefix] = array_pad(explode('/', $sCidr, 2), 2, null);
        if (
            $address === null || $prefix !== '56' || filter_var(
                $address,
                FILTER_VALIDATE_IP,
                FILTER_FLAG_IPV6
            ) === false
        ) {
            throw new RuntimeException('The VDC allocation must be an IPv6 /56 prefix.');
        }
        $packed = inet_pton($address);
        if ($packed === false || substr($packed, 7) !== str_repeat("\0", 9)) {
            throw new RuntimeException('The IPv6 /56 prefix contains host bits.');
        }
        // TeemIP exposes its canonical, zero-padded _text columns as iTop 3.3 OQL fields.
        $first = implode(':', str_split(bin2hex($packed), 4));
        $last = implode(':', str_split(bin2hex(substr($packed, 0, 7).str_repeat("\xff", 9)), 4));
        return [$first, $last];
    }

    /**
     * Convert a validated TeemIP boundary to the compressed native address.
     *
     * @param string $sAddress Expanded IPv6 address.
     * @return string Compressed IPv6 address.
     * @throws RuntimeException If the address cannot be converted.
     */
    public static function CompressIpv6(string $sAddress): string
    {
        $sBytes = inet_pton($sAddress);
        if ($sBytes === false || strlen($sBytes) !== 16 || ($sText = inet_ntop($sBytes)) === false) {
            throw new RuntimeException('Invalid IPv6 block boundary.');
        }
        return $sText;
    }

    /**
     * Find an existing block in the tenant's address space with the exact VDC /56 boundaries.
     *
     * @param int $iTenantId iTop ID of the organization owning the block.
     * @param string $sCidr Network-aligned VDC IPv6 /56 prefix.
     * @return int Native ID of the uniquely matching TeemIP IPv6 block.
     * @throws RuntimeException If the CIDR is malformed, misaligned or the tenant or block cannot be resolved.
     */
    public function Ipv6Block(int $iTenantId, string $sCidr): int
    {
        [$first, $last] = self::Ipv6Bounds($sCidr);
        $this->Organization($iTenantId);
        $query = "SELECT IPv6Block WHERE org_id = $iTenantId AND firstip_text = '$first' AND lastip_text = '$last'";
        $object = $this->One('IPv6Block', $query, 'org_id');
        if ((string) ($object['fields']['org_id'] ?? '') !== (string) $iTenantId) {
            throw new RuntimeException('The returned IPv6 block belongs to a different tenant.');
        }
        return $object['key'];
    }

    /**
     * Read at most two matches, requiring a successful response containing one valid iTop object.
     *
     * @param string $sClass Native iTop class to query.
     * @param int|string|array<string,int|string> $key Numeric ID, OQL or structured iTop search key.
     * @param string $sFields Comma-separated attribute codes to request.
     * @return array{key:int,fields:array<array-key, mixed>} Native iTop key and requested output fields.
     * @throws RuntimeException If the request fails or returns an invalid or ambiguous result.
     */
    private function One(string $sClass, int|string|array $key, string $sFields): array
    {
        try {
            $response = ($this->get)($sClass, $key, $sFields, 2);
        } catch (Throwable) {
            // The Base client's original exception can contain the full HTTP response.
            throw new RuntimeException("iTop core/get failed for $sClass.");
        }
        if (!is_array($response) || ($response['code'] ?? null) !== 0) {
            throw new RuntimeException("iTop rejected core/get for $sClass.");
        }
        $objects = $response['objects'] ?? [];
        if (!is_array($objects) || count($objects) !== 1) {
            throw new RuntimeException("Expected exactly one matching iTop $sClass.");
        }
        $row = reset($objects);
        $id = is_array($row) ? ($row['key'] ?? null) : null;
        if (
            (!is_int($id) && !is_string($id)) || filter_var(
                $id,
                FILTER_VALIDATE_INT,
                ['options' => ['min_range' => 1]]
            ) === false
            || (string) (int) $id !== (string) $id || ($row['code'] ?? null) !== 0
            || ($row['class'] ?? null) !== $sClass || !is_array($row['fields'] ?? null)
            || array_key_first($objects) !== "$sClass::$id"
        ) {
            throw new RuntimeException("Invalid object in iTop core/get response for $sClass.");
        }
        return ['key' => (int) $id, 'fields' => $row['fields']];
    }
}
