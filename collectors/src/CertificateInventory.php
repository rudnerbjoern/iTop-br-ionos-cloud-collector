<?php

/**
 * Project public Certificate Manager facts and prepare an authoritative synchronization snapshot.
 *
 * @copyright   Copyright (C) 2026 Björn Rudner
 * @license     https://www.gnu.org/licenses/gpl-3.0.en.html
 */

declare(strict_types=1);

namespace BR\IonosCloud\Collector;

use DateTimeImmutable;
use DateTimeZone;
use Exception;
use RuntimeException;

require_once __DIR__ . '/VmInventory.php';

/**
 * Read issuance providers, automation configurations and issued certificates as related resources.
 *
 * Responsibilities:
 *  - Retain only the fields needed for inventory before observations reach any report or CSV.
 *  - Validate collection coverage and provider UUID references before native sources can expire replicas.
 *
 * Notes:
 *  - Validity dates describe a certificate's usable interval independently of its CMDB lifecycle.
 */
final class CertificateInventory
{
    public const PROVIDERS = '/providers';
    public const AUTOMATIONS = '/auto-certificates';
    public const CERTIFICATES = '/certificates';
    public const PATHS = [self::PROVIDERS, self::AUTOMATIONS, self::CERTIFICATES];

    /**
     * Hold native source rows from a complete, internally consistent snapshot.
     *
     * @param list<array> $providers Issuance provider rows.
     * @param list<array> $automations Automatic issuance configuration rows.
     * @param list<array> $certificates Issued certificate rows, including manual uploads.
     */
    private function __construct(
        public readonly array $providers,
        public readonly array $automations,
        public readonly array $certificates,
    ) {
    }

    /**
     * Allowlist provider fields while reading a page, before any inventory report is persisted.
     *
     * @param string $id Reported resource UUID.
     * @param array $properties Untrusted IONOS properties including fields outside the inventory scope.
     * @param array $metadata Untrusted resource metadata.
     * @param string $path Certificate Manager list path.
     * @return array{id:string,attributes:array,ipFacts:array} Validated, public inventory observation.
     * @throws InventoryError For missing or malformed identifiers, dates, serial numbers or public fields.
     */
    public static function project(string $id, array $properties, array $metadata, string $path): array
    {
        $id = self::identifier($id);
        $attrs = ['name' => self::text($properties['name'] ?? null)];
        if ($path === self::AUTOMATIONS || $path === self::CERTIFICATES) {
            $source = $path === self::AUTOMATIONS ? $properties : $metadata;
            $attrs['commonName'] = self::text($source['commonName'] ?? null);
            $names = $source['subjectAlternativeNames'] ?? ($path === self::AUTOMATIONS ? [] : null);
            if (!is_array($names) || !array_is_list($names)) {
                throw new InventoryError('invalid_certificate_names');
            }
            $attrs['subjectAlternativeNames'] = array_map(self::text(...), $names);
        }
        if ($path === self::AUTOMATIONS) {
            $attrs['provider'] = self::identifier($properties['provider'] ?? null);
            $attrs['keyAlgorithm'] = self::text($properties['keyAlgorithm'] ?? null);
        } elseif ($path === self::CERTIFICATES) {
            $attrs['autoCertificate'] = isset($metadata['autoCertificate'])
                ? self::identifier($metadata['autoCertificate']) : null;
            $serial = self::text($metadata['serialNumber'] ?? null);
            if (!preg_match('/\A(?:[a-f0-9]+|[a-f0-9]{2}(?::[a-f0-9]{2})+)\z/i', $serial)) {
                throw new InventoryError('invalid_certificate_serial');
            }
            $attrs['serialNumber'] = $serial;
            $attrs['notBefore'] = self::utcDate($metadata['notBefore'] ?? null);
            $attrs['notAfter'] = self::utcDate($metadata['notAfter'] ?? null);
            if ($attrs['notAfter'] < $attrs['notBefore']) {
                throw new InventoryError('invalid_certificate_interval');
            }
        }
        return ['id' => $id, 'attributes' => $attrs, 'ipFacts' => []];
    }

    /**
     * Prepare the three sources together from the Certificate Manager lists at the configured origin.
     *
     * @param array $report Shared inventory including per-path completeness and projected public observations.
     * @param int $org Destination organization ID.
     * @param int $provider Cloud provider organization ID.
     * @return self Ordered source rows for providers, automation and issued certificates.
     * @throws RuntimeException When any list is incomplete, duplicated or missing, or a reference is inconsistent.
     */
    public static function fromReport(array $report, int $org, int $provider): self
    {
        $lists = [];
        $origin = null;
        foreach ($report['scopes'] as $scope) {
            $path = $scope['template'];
            if ($scope['product'] !== 'cert' || !in_array($path, self::PATHS, true)) {
                continue;
            }
            $origin ??= $scope['base'];
            if ($scope['complete'] !== true || $scope['status'] !== ($scope['items'] === [] ? 'empty' : 'present')) {
                throw new RuntimeException("Incomplete Certificate Manager inventory for $path ({$scope['status']}).");
            }
            if ($scope['base'] !== $origin || $scope['path'] !== $path || isset($lists[$path])) {
                throw new RuntimeException("Unexpected Certificate Manager inventory scope for $path.");
            }
            $lists[$path] = [];
            foreach ($scope['items'] as $item) {
                $id = $item['id'];
                if (isset($lists[$path][$id])) {
                    throw new RuntimeException("Repeated Certificate Manager UUID in $path.");
                }
                $lists[$path][$id] = $item['attributes'];
            }
        }
        foreach (self::PATHS as $path) {
            if (!isset($lists[$path])) {
                throw new RuntimeException("Missing Certificate Manager inventory for $path.");
            }
        }

        $rows = [];
        foreach ($lists as $path => $items) {
            foreach ($items as $id => $attrs) {
                $row = ['primary_key' => $id, 'provider_resource_id' => $id, 'name' => $attrs['name'],
                    'org_id' => $org, 'provider_id' => $provider, 'status' => 'production'];
                if ($path !== self::PROVIDERS) {
                    $row['common_name'] = $attrs['commonName'];
                    $row['subject_alternative_names'] = implode("\n", $attrs['subjectAlternativeNames']);
                }
                if ($path === self::AUTOMATIONS) {
                    $parent = $attrs['provider'];
                    if (!isset($lists[self::PROVIDERS][$parent])) {
                        throw new RuntimeException("Unresolved certificate provider for automation $id.");
                    }
                    $row['certificate_provider_id'] = $parent;
                    $row['key_algorithm'] = $attrs['keyAlgorithm'];
                } elseif ($path === self::CERTIFICATES) {
                    $automation = $attrs['autoCertificate'];
                    if ($automation !== null && !isset($lists[self::AUTOMATIONS][$automation])) {
                        throw new RuntimeException("Unresolved issuance configuration for certificate $id.");
                    }
                    $row['automation_id'] = $automation ?? '';
                    $row['serial_number'] = $attrs['serialNumber'];
                    $row['valid_from'] = $attrs['notBefore'];
                    $row['valid_until'] = $attrs['notAfter'];
                }
                $rows[$path][] = $row;
            }
        }
        return new self($rows[self::PROVIDERS] ?? [], $rows[self::AUTOMATIONS] ?? [],
            $rows[self::CERTIFICATES] ?? []);
    }

    /**
     * Convert a provider identifier to its canonical UUID without logging untrusted input.
     *
     * @param mixed $value UUID supplied by the provider.
     * @return string Lowercase UUID.
     * @throws InventoryError If the value is absent or not a UUID.
     */
    private static function identifier(mixed $value): string
    {
        return VmInventory::uuid($value) ?? throw new InventoryError('invalid_certificate_identifier');
    }

    /**
     * Validate a public single-line field before copying it into the inventory.
     *
     * @param mixed $value Provider text.
     * @return string Nonempty value suitable for the native iTop field.
     * @throws InventoryError If the value cannot be represented faithfully.
     */
    private static function text(mixed $value): string
    {
        if (!is_string($value) || trim($value) === '' || $value === '<NULL>' || mb_strlen($value) > 255
            || preg_match('/[\x00-\x1f\x7f]/', $value)) {
            throw new InventoryError('invalid_certificate_text');
        }
        return $value;
    }

    /**
     * Normalize an API date-time including its offset to the native whole-second UTC format.
     *
     * @param mixed $value RFC 3339 certificate validity timestamp.
     * @return string UTC timestamp suitable for iTop AttributeDateTime.
     * @throws InventoryError If the timestamp is absent or invalid.
     */
    private static function utcDate(mixed $value): string
    {
        if (!is_string($value) || !preg_match('/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d+)?(?:Z|[+-](?:[01]\d|2[0-3]):[0-5]\d)\z/i', $value)) {
            throw new InventoryError('invalid_certificate_date');
        }
        try {
            $date = new DateTimeImmutable($value);
        } catch (Exception) {
            throw new InventoryError('invalid_certificate_date');
        }
        if (DateTimeImmutable::getLastErrors() !== false) {
            throw new InventoryError('invalid_certificate_date');
        }
        return $date->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }
}
