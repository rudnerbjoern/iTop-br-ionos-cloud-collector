<?php

/**
 * Collect projected resources and explicit per-scope completeness evidence.
 *
 * @copyright   Copyright (C) 2026 Björn Rudner
 * @license     https://www.gnu.org/licenses/gpl-3.0.en.html
 */

declare(strict_types=1);

namespace BR\IonosCloud\Collector;

use Closure;

require_once __DIR__.'/IpFacts.php';
require_once __DIR__.'/GpuInventory.php';
require_once __DIR__.'/SecurityGroupInventory.php';
require_once __DIR__.'/VpnConnectionInventory.php';
require_once __DIR__.'/NfsInventory.php';
require_once __DIR__.'/CertificateInventory.php';
require_once __DIR__.'/MariaDbInventory.php';
require_once __DIR__.'/PostgreSqlInventory.php';
require_once __DIR__.'/MongoDbInventory.php';
require_once __DIR__.'/ValkeyInventory.php';
require_once __DIR__.'/Ipv4Reservations.php';

/**
 * Traverse configured inventory lists, retaining status and parent context for every scope.
 *
 * Responsibilities:
 * - Follow pagination and record each collection with its parent context.
 * - Keep per-scope coverage alongside the projected resource rows.
 *
 * Notes:
 * - Observations from successful pages survive a later page failure with the scope marked incomplete.
 *
 * @since 0.1.0
 */
final class Inventory
{
    /**
     * Configure page retrieval and traversal limits for this inventory run.
     *
     * @param Closure(string,string,array<array-key, mixed>):array<array-key, mixed> $get Fetches one page from the
     *     selected base and path with the supplied query parameters.
     * @param int $iPageSize Maximum number of items to request per page.
     * @param int $iMaxPages Maximum pages to read per collection before reporting incomplete coverage.
     * @return void
     * @throws InventoryError For invalid request bounds.
     */
    public function __construct(
        private readonly Closure $get,
        private readonly int $iPageSize = 100,
        private readonly int $iMaxPages = 500,
    ) {
        if ($iPageSize < 1 || $iPageSize > 100 || $iMaxPages < 1 || $iMaxPages > 10000) {
            throw new InventoryError('invalid_page_settings');
        }
    }

    /**
     * Traverse the resource plan at each selected API origin and record per-scope coverage.
     *
     * @param array<string,array{bases:list<string>,resources:array<string,array<array-key, mixed>>}> $aProducts
     * Resource definitions and API bases indexed by selected product.
     * @return array{format:int,finishedAt:string,complete:bool,scopes:list<array<array-key, mixed>>} Inventory with
     * per-scope observations.
     * The complete flag covers every requested parent and child at every selected origin.
     * @throws InventoryError The selected plan is empty or requests a child before its parent collection.
     * @throws \RuntimeException If a VPN network prefix cannot be converted.
     */
    public function Collect(array $aProducts): array
    {
        if (!$aProducts) {
            throw new InventoryError('empty_resource_plan');
        }
        $scopes = [];
        foreach ($aProducts as $product => $plan) {
            if (empty($plan['bases']) || empty($plan['resources'])) {
                throw new InventoryError('empty_resource_plan');
            }
            foreach ($plan['bases'] as $base) {
                $sets = [];
                foreach ($plan['resources'] as $template => $options) {
                    if ($template === DatabaseClusterInventory::CLUSTERS) {
                        foreach (
                            [
                            MariaDbInventory::class,
                            PostgreSqlInventory::class,
                            MongoDbInventory::class,
                            ValkeyInventory::class
                            ] as $engine
                        ) {
                            if (isset($engine::PRODUCTS[$product])) {
                                $options['clusterMapper'] = $engine;
                                $options['clusterGeneration'] = $engine::PRODUCTS[$product];
                            }
                        }
                    }
                    if (
                        $product === 'nfs' && in_array($template, [NfsInventory::CLUSTERS, NfsInventory::SHARES], true)
                    ) {
                        $options['nfsTemplate'] = $template;
                    }
                    if ($product === 'compute' && $template === GpuInventory::TEMPLATE) {
                        $options['gpuCard'] = true;
                    }
                    if ($product === 'cert' && in_array($template, CertificateInventory::PATHS, true)) {
                        $options['certificateList'] = true;
                    }
                    if ($product === 'vpn') {
                        $protocol = array_search($template, VpnConnectionInventory::TEMPLATES, true);
                        if ($protocol !== false) {
                            $options['vpnConnectionProtocol'] = $protocol;
                        }
                    }
                    // Each child instance uses its parent's actual path and provider ID.
                    $scopesToRead = [$template];
                    if (preg_match('~^(.*)/\{[^{}]+\}(/[^/]+)$~D', $template, $match)) {
                        if (!isset($sets[$match[1]])) {
                            throw new InventoryError('parent_missing_from_plan');
                        }
                        $scopesToRead = [];
                        foreach ($sets[$match[1]] as $parentIndex) {
                            $parent = $scopes[$parentIndex];
                            foreach ($parent['items'] as $row) {
                                $scopesToRead[] = $parent['path'].'/'.rawurlencode($row['id']).$match[2];
                            }
                            if (!$parent['complete'] || !$parent['items']) {
                                $scopes[] = [
                                    'product' => $product, 'base' => $base, 'template' => $template,
                                    'path' => $parent['path'], 'items' => [], 'pages' => 0,
                                    'status' => $parent['complete'] ? 'no_parents' : 'parent_incomplete',
                                    'complete' => $parent['complete'],
                                ];
                                $sets[$template][] = array_key_last($scopes);
                            }
                        }
                    }
                    foreach ($scopesToRead as $path) {
                        $scopes[] = ['product' => $product, 'base' => $base, 'template' => $template, 'path' => $path]
                            + $this->ReadCollection($base, $path, $options);
                        $sets[$template][] = array_key_last($scopes);
                    }
                    $sets[$template] ??= [];
                }
            }
        }
        return [
            'format' => 1, 'finishedAt' => gmdate(DATE_ATOM),
            'complete' => !in_array(false, array_column($scopes, 'complete'), true),
            'scopes' => $scopes,
        ];
    }

    /**
     * A failed later page retains observed rows with complete=false.
     *
     * @param string $sBase Approved IONOS API base URL.
     * @param string $sPath Concrete resource collection path relative to the selected base.
     * @param array<string,mixed> $aOptions Collection and pagination contract from the resource plan.
     * @return array{status:string,complete:bool,pages:int,items:list<array<array-key, mixed>>,http?:int} Scope status,
     * pages read and retained observations, including any partial result.
     * @throws \RuntimeException If a VPN network prefix cannot be converted.
     */
    private function ReadCollection(string $sBase, string $sPath, array $aOptions): array
    {
        $rows = [];
        $seen = [];
        $pages = 0;
        $total = null;
        $nextLimit = null;
        $cursor = null;
        $cursors = [];
        try {
            while ($pages < $this->iMaxPages) {
                $offset = count($rows);
                $query = isset($aOptions['depth']) ? ['depth' => $aOptions['depth']] : [];
                if ($aOptions['offset'] || $nextLimit !== null) {
                    $query += ['limit' => $nextLimit ?? $this->iPageSize, 'offset' => $offset];
                } elseif (isset($aOptions['cursor'])) {
                    $query['limit'] = $this->iPageSize;
                    if ($cursor !== null) {
                        $query[$aOptions['cursor']] = $cursor;
                    }
                }
                $data = ($this->get)($sBase, $sPath, $query);
                ++$pages;
                if (
                    ($aOptions['offset'] || $nextLimit !== null)
                    && isset($data['offset'])
                    && $data['offset'] !== $offset
                ) {
                    throw new InventoryError('offset_mismatch');
                }
                $items = $data[$aOptions['items'] ?? 'items'] ?? null;
                // Some provider list schemas may omit an empty items array. Require pagination evidence.
                $generation = $aOptions['clusterGeneration'] ?? null;
                $links = $data['_links'] ?? null;
                $terminalDatabasePage = $generation === 2 && is_array($links) && empty($links['next']);
                $optionalItemsCollection = (isset($aOptions['nfsTemplate']) || isset($aOptions['certificateList']))
                    && is_array($links)
                    && ($data['type'] ?? null) === 'collection' && VmInventory::Uuid($data['id'] ?? null) !== null
                    && in_array($data['href'] ?? null, [$sPath, $sBase.$sPath], true);
                if (
                    !array_key_exists('items', $data) && ($data['offset'] ?? null) === $offset
                    && is_int($data['limit'] ?? null) && $data['limit'] > 0
                    && ($optionalItemsCollection
                        || $terminalDatabasePage
                        || ($generation !== null && ($data['total'] ?? null) === $offset))
                ) {
                    $items = [];
                }
                if (!is_array($items) || !array_is_list($items)) {
                    throw new InventoryError('invalid_items');
                }
                $reported = $data['totalCount'] ?? $data['total'] ?? null;
                if ($reported !== null) {
                    if (!is_int($reported) || $reported < 0 || ($total !== null && $reported !== $total)) {
                        throw new InventoryError('unstable_total');
                    }
                    $total = $reported;
                }
                foreach ($items as $item) {
                    if (!is_array($item)) {
                        throw new InventoryError('invalid_item');
                    }
                    $id = $item['id'] ?? null;
                    if ($aOptions['gpuCard'] ?? false) {
                        $id = VmInventory::Uuid($id);
                    }
                    if ((!is_string($id) && !is_int($id)) || (string)$id === '' || isset($seen[$id])) {
                        throw new InventoryError('missing_or_repeated_id');
                    }
                    $seen[$id] = true;
                    $rows[] = self::Project((string)$id, $item, $sPath, $aOptions);
                }
                $next = $data['_links']['next'] ?? $data['links']['next'] ?? null;
                $hasNext = $next !== null && $next !== '' && $next !== false;
                if (!empty($aOptions['nextOffset']) && $hasNext) {
                    if ($items === [] || ($total !== null && count($rows) >= $total)) {
                        throw new InventoryError('unresolved_continuation');
                    }
                    $nextLimit = self::AdvertisedLimit($next, $sBase.$sPath, count($rows), $this->iPageSize);
                    continue;
                }
                if (isset($aOptions['cursor']) && $hasNext) {
                    $cursor = self::NextCursor($next, $sBase, $sPath, $aOptions['cursor']);
                    if (!$items || isset($cursors[$cursor])) {
                        throw new InventoryError('stalled_cursor');
                    }
                    $cursors[$cursor] = true;
                    continue;
                }
                if (isset($aOptions['verifyEmbedded'])) {
                    // This Cloud API collection currently ignores both limit and offset.
                    $dc = ($this->get)($sBase, dirname($sPath), ['depth' => 2]);
                    $embedded = $dc['entities'][$aOptions['verifyEmbedded']] ?? [];
                    $references = $embedded['items'] ?? null;
                    if (
                        !is_array($references) || !array_is_list($references)
                        || count($references) !== count($rows) || !empty($embedded['_links']['next'])
                    ) {
                        throw new InventoryError('parent_list_mismatch');
                    }
                    $ids = array_column($references, 'id');
                    $listed = array_column($rows, 'id');
                    sort($ids);
                    sort($listed);
                    if ($ids !== $listed || $hasNext || ($total !== null && $total !== count($rows))) {
                        throw new InventoryError('parent_list_mismatch');
                    }
                    return [
                        'status' => $rows ? 'present' : 'empty',
                        'complete' => true,
                        'pages' => $pages,
                        'items' => $rows
                    ];
                }
                if (
                    !$items && $hasNext && ($aOptions['syntheticNext'] ?? false)
                    && ($data['offset'] ?? null) === $offset && ($data['limit'] ?? null) === $this->iPageSize
                    && self::IsSyntheticNext($next, $sBase.$sPath, $offset, $this->iPageSize)
                ) {
                    // Some regional APIs generate a forward link even on every empty page.
                    $hasNext = false;
                }
                if ($total !== null && count($rows) > $total) {
                    throw new InventoryError('count_mismatch');
                }
                // Never use a server-provided URL as the next authenticated destination.
                if (
                    !$items
                    || !$aOptions['offset']
                    || $terminalDatabasePage
                    || ($total !== null && count($rows) === $total)
                ) {
                    if ($hasNext || ($total !== null && count($rows) !== $total)) {
                        throw new InventoryError('unresolved_continuation');
                    }
                    return [
                        'status' => $rows ? 'present' : 'empty',
                        'complete' => true,
                        'pages' => $pages,
                        'items' => $rows
                    ];
                }
            }
            throw new InventoryError('page_limit');
        } catch (InventoryError $failure) {
            return [
                'status' => $failure->sReason,
                'http' => $failure->iStatus,
                'complete' => false,
                'pages' => $pages,
                'items' => $rows
            ];
        }
    }

    /**
     * Follow only an explicit continuation for the same resource and consecutive offset.
     *
     * @param mixed $Link Continuation link reported by the provider.
     * @param string $sExpected URL of the collection that issued the continuation.
     * @param int $iOffset Expected starting offset of the next page.
     * @param int $iPageSize Maximum number of items to request per page.
     * @return int Validated next-page size capped at the requested page size.
     * @throws InventoryError The continuation targets another collection or specifies an invalid offset or limit.
     */
    private static function AdvertisedLimit(mixed $Link, string $sExpected, int $iOffset, int $iPageSize): int
    {
        $href = is_array($Link) ? ($Link['href'] ?? null) : $Link;
        if (!is_string($href)) {
            throw new InventoryError('invalid_offset_link');
        }
        [$address, $query] = array_pad(explode('?', $href, 2), 2, '');
        if (!in_array($address, ['', $sExpected, parse_url($sExpected, PHP_URL_PATH)], true)) {
            throw new InventoryError('invalid_offset_origin');
        }
        $args = [];
        foreach (explode('&', $query) as $pair) {
            [$key, $value] = array_pad(explode('=', $pair, 2), 2, '');
            if (!in_array($key, ['limit', 'offset', 'depth'], true) || isset($args[$key]) || !ctype_digit($value)) {
                throw new InventoryError('invalid_offset_link');
            }
            $args[$key] = $value;
        }
        $limit = isset($args['limit']) ? filter_var($args['limit'], FILTER_VALIDATE_INT) : $iPageSize;
        if (($args['offset'] ?? '') !== (string) $iOffset || $limit === false || $limit < 1) {
            throw new InventoryError('invalid_offset_link');
        }
        return min($limit, $iPageSize);
    }

    /**
     * Recognize the exact linear next-page link generated even for empty regional lists.
     *
     * @param mixed $Link Continuation link reported by the provider.
     * @param string $sExpected URL of the collection that issued the continuation.
     * @param int $iOffset Offset of the current page.
     * @param int $iLimit Current page limit.
     * @return bool True when the link is the provider's synthetic linear continuation for this page.
     */
    private static function IsSyntheticNext(mixed $Link, string $sExpected, int $iOffset, int $iLimit): bool
    {
        $Link = is_array($Link) ? ($Link['href'] ?? null) : $Link;
        if (!is_string($Link)) {
            return false;
        }
        [$address, $query] = array_pad(explode('?', $Link, 2), 2, '');
        if (!in_array($address, ['', $sExpected, parse_url($sExpected, PHP_URL_PATH)], true)) {
            return false;
        }
        $args = [];
        foreach (explode('&', $query) as $pair) {
            [$key, $value] = array_pad(explode('=', $pair, 2), 2, '');
            if (!in_array($key, ['limit', 'offset'], true) || isset($args[$key])) {
                return false;
            }
            $args[$key] = $value;
        }
        return ($args['offset'] ?? '') === (string) ($iOffset + $iLimit)
            && ($args['limit'] ?? (string) $iLimit) === (string) $iLimit;
    }

    /**
     * Read only the named query token from a same-resource navigation link.
     *
     * @param mixed $Link Continuation link reported by the provider.
     * @param string $sBase Approved IONOS API base URL.
     * @param string $sPath Collection path that the cursor link must reference.
     * @param string $sKey Query parameter name containing the continuation token.
     * @return string Decoded continuation token for the same collection.
     * @throws InventoryError The continuation is malformed, has another origin or omits the required cursor token.
     */
    private static function NextCursor(mixed $Link, string $sBase, string $sPath, string $sKey): string
    {
        $Link = is_array($Link) ? ($Link['href'] ?? null) : $Link;
        if (!is_string($Link)) {
            throw new InventoryError('invalid_cursor_link');
        }
        $expected = $sBase.$sPath;
        [$address, $query] = array_pad(explode('?', $Link, 2), 2, '');
        if (!in_array($address, ['', $expected, parse_url($expected, PHP_URL_PATH)], true)) {
            throw new InventoryError('invalid_cursor_origin');
        }
        foreach (explode('&', $query) as $pair) {
            [$name, $value] = array_pad(explode('=', $pair, 2), 2, '');
            if (urldecode($name) === $sKey && $value !== '') {
                return urldecode($value);
            }
        }
        throw new InventoryError('missing_cursor_token');
    }

    /**
     * Project only documented child fields, retaining invalid rows for source-specific validation.
     *
     * @param mixed $Value Provider value expected to be a list of child objects.
     * @param array<array-key, mixed> $aFields Attribute names to include in the projection.
     * @return list<array<array-key, mixed>|null>|null Projected child rows with null for invalid entries, or null if
     *     the input is not a list.
     */
    private static function ProjectList(mixed $Value, array $aFields): ?array
    {
        if (!is_array($Value) || !array_is_list($Value)) {
            return null;
        }
        $allowed = array_flip($aFields);
        return array_map(
            /**
             * Select the allowed fields from one child resource.
             *
             * @param mixed $row One child element from the provider list.
             * @return array<array-key, mixed>|null Selected child fields, or null for a malformed child.
             */
            static fn ($row) => is_array($row) ? array_intersect_key($row, $allowed) : null,
            $Value
        );
    }

    /**
     * Project inventory attributes by allowlist; DNS payloads, keys and configuration secrets are excluded.
     *
     * @param string $sId Provider resource identifier.
     * @param array<string,mixed> $aItem One resource returned by its list operation.
     * @param string $sPath Concrete collection path used to select the resource projection.
     * @param array<array-key, mixed> $aOptions Collection and pagination settings for this route.
     * @return array{id:string,attributes:array<string,mixed>,ipFacts:list<array<array-key, mixed>>} Only the inventory
     * attributes and address facts used by downstream collectors.
     * @throws InventoryError Provider data required by this resource projection is malformed.
     * @throws \RuntimeException If a VPN network prefix cannot be converted.
     */
    private static function Project(string $sId, array $aItem, string $sPath, array $aOptions): array
    {
        $properties = $aItem['properties'] ?? [];
        if (!is_array($properties)) {
            throw new InventoryError('invalid_properties');
        }
        if ($aOptions['gpuCard'] ?? false) {
            return GpuInventory::Project($sId, $aItem['properties'] ?? null);
        }
        if (isset($aOptions['certificateList'])) {
            $metadata = $aItem['metadata'] ?? [];
            if (!is_array($metadata)) {
                throw new InventoryError('invalid_certificate_metadata');
            }
            return CertificateInventory::Project($sId, $properties, $metadata, $sPath);
        }
        if (isset($aOptions['vpnConnectionProtocol'])) {
            return VpnConnectionInventory::Project($sId, $properties, $aOptions['vpnConnectionProtocol']);
        }
        if (isset($aOptions['nfsTemplate'])) {
            $metadata = $aItem['metadata'] ?? null;
            return NfsInventory::Project(
                $sId,
                $properties,
                is_array($metadata) ? $metadata : [],
                $aOptions['nfsTemplate']
            );
        }
        if (isset($aOptions['clusterMapper'])) {
            $metadata = $aItem['metadata'] ?? [];
            return $aOptions['clusterMapper']::Project(
                $sId,
                $properties,
                is_array($metadata) ? $metadata : [],
                $aOptions['clusterGeneration']
            );
        }
        if ($aOptions['securityGroupSync'] ?? false) {
            $attrs = array_intersect_key($properties, array_flip(['name', 'description']));
            return ['id' => $sId, 'attributes' => $attrs, 'ipFacts' => []];
        }
        if ($aOptions['firewallRuleSync'] ?? false) {
            $attrs = array_intersect_key($properties, array_flip(SecurityGroupInventory::RULE_FIELDS));
            return ['id' => $sId, 'attributes' => $attrs, 'ipFacts' => []];
        }
        if ($aOptions['targetGroupSync'] ?? false) {
            $attrs = array_intersect_key($properties, array_flip(['name', 'algorithm', 'protocol', 'protocolVersion']));
            $attrs['targets'] = self::ProjectList(
                $properties['targets'] ?? null,
                ['ip', 'port', 'weight', 'maintenanceEnabled']
            );
            return ['id' => $sId, 'attributes' => $attrs, 'ipFacts' => []];
        }
        if ($aOptions['albRuleSync'] ?? false) {
            $attrs = array_intersect_key($properties, array_flip(['name', 'listenerIp', 'listenerPort', 'protocol']));
            $rules = self::ProjectList(
                $properties['httpRules'] ?? null,
                ['name', 'type', 'targetGroup', 'location', 'statusCode', 'conditions']
            );
            foreach ($rules ?? [] as $index => $rule) {
                if (is_array($rule) && array_key_exists('conditions', $rule)) {
                    $rules[$index]['conditions'] = self::ProjectList(
                        $rule['conditions'],
                        ['type', 'condition', 'key', 'value', 'negate']
                    );
                }
            }
            $attrs['httpRules'] = $rules;
            return ['id' => $sId, 'attributes' => $attrs, 'ipFacts' => []];
        }
        if ($aOptions['nlbRuleSync'] ?? false) {
            $attrs = array_intersect_key(
                $properties,
                array_flip(['name', 'protocol', 'algorithm', 'listenerIp', 'listenerPort'])
            );
            $targets = $properties['targets'] ?? null;
            // Keep an explicit empty list authoritative. Invalid entries must reach target validation.
            if (is_array($targets) && array_is_list($targets)) {
                $attrs['targets'] = array_map(
                    /**
                     * Project the endpoint fields of an NLB forwarding target.
                     *
                     * @param mixed $target Raw NLB target entry.
                     * @return array<array-key, mixed>|null Selected endpoint IP, port and weight, or null for a
                     *     malformed target.
                     */
                    static fn ($target) => is_array($target)
                        ? array_intersect_key($target, ['ip' => true, 'port' => true, 'weight' => true]) : null,
                    $targets
                );
            }
            return ['id' => $sId, 'attributes' => $attrs, 'ipFacts' => []];
        }
        if ($aOptions['natRuleSync'] ?? false) {
            $keys = ['name', 'type', 'protocol', 'sourceSubnet', 'targetSubnet', 'publicIp'];
            $attrs = array_intersect_key($properties, array_flip($keys));
            $attrs = array_map(
                /**
                 * Check the expected type of a NAT rule text property.
                 *
                 * @param mixed $value One reported NAT rule string property.
                 * @return string|false|null Original string or null, or false for another type.
                 */
                static fn ($value) => is_string($value) || $value === null ? $value : false,
                $attrs
            );
            $range = $properties['targetPortRange'] ?? null;
            if ($range !== null) {
                if (!is_array($range) || ($range !== [] && array_is_list($range))) {
                    throw new InventoryError('invalid_nat_port_range');
                }
                $attrs['targetPortRange'] = array_map(
                    /**
                     * Check the expected type of a destination port bound.
                     *
                     * @param mixed $value One reported bound of the destination port range.
                     * @return int|false|null Original integer or null, or false for another type.
                     */
                    static fn ($value) => is_int($value) || $value === null ? $value : false,
                    array_intersect_key($range, ['start' => true, 'end' => true])
                );
            }
            return ['id' => $sId, 'attributes' => $attrs, 'ipFacts' => []];
        }
        if ($aOptions['classicBalancerSync'] ?? false) {
            $attrs = array_intersect_key($properties, array_flip(['name', 'ip', 'dhcp']));
            foreach ($attrs as $key => $value) {
                if ($value !== null && !($key === 'dhcp' ? is_bool($value) : is_string($value))) {
                    throw new InventoryError('invalid_classic_load_balancer_property');
                }
            }
            return ['id' => $sId, 'attributes' => $attrs, 'ipFacts' => IpFacts::FromAttributes($attrs)];
        }
        if ($sPath === '/backupunits') {
            $attrs = [];
            foreach (['name', 'email'] as $field) {
                if (isset($properties[$field])) {
                    if (!is_string($properties[$field])) {
                        throw new InventoryError('invalid_backup_unit_property');
                    }
                    $attrs[$field] = $properties[$field];
                }
            }
            return ['id' => $sId, 'attributes' => $attrs, 'ipFacts' => []];
        }
        if ($sPath === '/pccs') {
            $attrs = array_intersect_key($properties, ['name' => true, 'description' => true]);
            foreach ($attrs as $field => $value) {
                if ($value !== null && !is_string($value)) {
                    throw new InventoryError('invalid_pcc_property');
                }
            }
            if (isset($properties['peers'])) {
                $peers = $properties['peers'];
                if (!is_array($peers) || !array_is_list($peers)) {
                    throw new InventoryError('invalid_pcc_peers');
                }
                $attrs['peers'] = [];
                foreach ($peers as $peer) {
                    if (
                        !is_array($peer) || !is_string($peer['datacenterId'] ?? null)
                        || (!is_string($peer['lanId'] ?? null) && !is_int($peer['lanId'] ?? null))
                    ) {
                        throw new InventoryError('invalid_pcc_peer');
                    }
                    $attrs['peers'][] = ['datacenterId' => $peer['datacenterId'], 'lanId' => (string) $peer['lanId']];
                }
            }
            return ['id' => $sId, 'attributes' => $attrs, 'ipFacts' => []];
        }
        if ($sPath === Ipv4Reservations::TEMPLATE) {
            $attrs = Ipv4Reservations::Project($properties);
            foreach (['state' => 'providerState', 'location' => 'providerLocation'] as $source => $target) {
                if (is_string($aItem['metadata'][$source] ?? null)) {
                    $attrs[$target] = $aItem['metadata'][$source];
                }
            }
            return ['id' => $sId, 'attributes' => $attrs, 'ipFacts' => IpFacts::FromAttributes($attrs)];
        }
        if ($sPath === '/ipsecgateways' || $sPath === '/wireguardgateways') {
            $keys = ['name','description','gatewayIP','tier','connections'];
            array_push($keys, ...($sPath === '/ipsecgateways' ? ['version']
                : ['listenPort','interfaceIPv4CIDR','interfaceIPv6CIDR']));
            $attrs = array_intersect_key($properties, array_flip($keys));
            if (isset($attrs['connections']) && is_array($attrs['connections'])) {
                $allowed = array_flip(['datacenterId','lanId','ipv4CIDR','ipv6CIDR']);
                $attrs['connections'] = array_map(
                    /**
                     * Project the network identifiers and prefixes of one VPN connection.
                     *
                     * @param mixed $connection Raw VPN gateway connection entry.
                     * @return array<array-key, mixed>|null Allowed connection fields with type markers, or null for a
                     *     malformed entry.
                     */
                    static function ($connection) use ($allowed): ?array {
                        if (!is_array($connection)) {
                            return null;
                        }
                        return array_map(
                            /**
                             * Preserve scalar VPN connection values and flag malformed fields.
                             *
                             * @param mixed $value One allowlisted VPN connection property.
                             * @return scalar|null Original scalar or null, or false for a nested value.
                             */
                            static fn ($value) => is_scalar($value) || $value === null ? $value : false,
                            array_intersect_key($connection, $allowed)
                        );
                    },
                    $attrs['connections']
                );
            } elseif (array_key_exists('connections', $attrs)) {
                $attrs['connections'] = null;
            }
            foreach ($keys as $key) {
                if ($key !== 'connections' && isset($attrs[$key]) && !is_scalar($attrs[$key])) {
                    $attrs[$key] = false;
                }
            }
            $status = $aItem['metadata']['status'] ?? null;
            $attrs['providerStatus'] = $status === null || is_string($status) ? $status : false;
            return ['id' => $sId,'attributes' => $attrs,'ipFacts' => IpFacts::FromAttributes($attrs)];
        }
        $keys = ['name','location','type','size','cores','ram','cpuFamily','availabilityZone',
            'vmState','state','version','k8sVersion','storageSize','storageType','instances','public',
            'lan','listenerLan','targetLan','mac','ips','ipv6Ips','publicIps','listenerIp','listenerPort',
            'protocol','sourceSubnet','targetSubnet','publicIp','datacenterId','serverId','volumeId',
            'sourceIp','targetIp','sourceMac','ipVersion','icmpCode','icmpType','portRangeStart','portRangeEnd',
            'lbPrivateIps','algorithm','tier','protocolVersion','serverCertificates',
            'targetGroup','targetGroupId','healthCheckPort','replicas','zoneId','cidr','ip','port','weight',
            'digest','repositoryName','registryId','tags','mediaType','artifactType','publisher','image',
            'k8sClusterId','nodePoolId','nodepoolId','privateIps','ipv6CidrBlock','ipv6CidrBlocks',
            'ipv4CidrBlock','dhcp','cpuArchitecture','minNodeCount','maxNodeCount','nodeCount','region'];
        $attrs = [];
        $bootVolumeId = $properties['bootVolume']['id'] ?? null;
        if (is_string($bootVolumeId) && str_ends_with($sPath, '/servers')) {
            $attrs['bootVolumeId'] = $bootVolumeId;
        }
        if (
            str_starts_with($sPath, '/datacenters/') && str_ends_with($sPath, '/servers')
            && is_string($properties['hostname'] ?? null) && $properties['hostname'] !== ''
        ) {
            $attrs['hostname'] = $properties['hostname'];
        }
        if ($aOptions['serverSync'] ?? false) {
            $attrs += array_intersect_key($properties, array_flip(['name', 'type', 'cores', 'ram']));
            $attrs = array_map(
                /**
                 * Preserve scalar VM attributes and flag malformed fields.
                 *
                 * @param mixed $value One allowlisted VM property.
                 * @return scalar|null Original scalar or null, or false for a nested value.
                 */
                static fn ($value) => is_scalar($value) || $value === null ? $value : false,
                $attrs
            );
            if ($aOptions['securityMemberships'] ?? false) {
                $attrs['securitygroups'] = SecurityGroupInventory::GroupReferences($aItem);
            }
            return ['id' => $sId, 'attributes' => $attrs, 'ipFacts' => []];
        }
        $isNatGateway = str_ends_with($sPath, '/natgateways');
        $isVolume = str_ends_with($sPath, '/volumes');
        $propertiesOnly = $isNatGateway || $isVolume || str_ends_with($sPath, '/networkloadbalancers')
            || str_ends_with($sPath, '/applicationloadbalancers');
        foreach ($keys as $key) {
            // The top-level type describes the resource; CI properties carry its provider classification.
            $value = $properties[$key] ?? ($propertiesOnly ? null : ($aItem[$key] ?? null));
            if (
                is_scalar($value) || (is_array($value) && array_is_list($value)
                && count(array_filter($value, 'is_scalar')) === count($value))
            ) {
                $attrs[$key] = $value;
            }
        }
        if (str_ends_with($sPath, '/lans')) {
            // Only the LAN properties describe its network assignments. Omitted and explicit null remain distinct.
            unset($attrs['ipv4CidrBlock'], $attrs['ipv6CidrBlock']);
            foreach (['pcc', 'ipv4CidrBlock', 'ipv6CidrBlock'] as $field) {
                if (array_key_exists($field, $properties)) {
                    $value = $properties[$field];
                    $attrs[$field] = is_string($value) || $value === null ? $value : false;
                }
            }
        }
        if ($sPath === '/images') {
            // Use provider properties only; aliases may contain moving release names.
            unset($attrs['name']);
            foreach (['name', 'imageType', 'licenceType'] as $key) {
                if (isset($properties[$key]) && is_string($properties[$key])) {
                    $attrs[$key] = $properties[$key];
                }
            }
            $aliases = $properties['imageAliases'] ?? null;
            if (
                is_array($aliases) && array_is_list($aliases) && count(
                    array_filter($aliases, 'is_string')
                ) === count($aliases)
            ) {
                $attrs['imageAliases'] = $aliases;
            }
        }
        if ($isVolume) {
            if (isset($properties['backupunitId'])) {
                $attrs['backupunitId'] = is_string($properties['backupunitId']) ? $properties['backupunitId'] : false;
            }
            // Keep malformed present values distinguishable from omitted provider measurements.
            foreach (['name', 'size', 'type'] as $field) {
                if (isset($properties[$field]) && !is_scalar($properties[$field])) {
                    $attrs[$field] = false;
                }
            }
            unset($attrs['image']);
            foreach (['image', 'licenceType'] as $field) {
                if (is_string($properties[$field] ?? null)) {
                    $attrs[$field] = $properties[$field];
                }
            }
        }
        if (str_ends_with($sPath, '/nics')) {
            foreach (['name', 'lan', 'mac', 'ipv6CidrBlock', 'ips', 'ipv6Ips'] as $field) {
                if (!array_key_exists($field, $properties)) {
                    unset($attrs[$field]);
                    continue;
                }
                $value = $properties[$field];
                $attrs[$field] = in_array($field, ['ips', 'ipv6Ips'], true)
                    ? (is_array($value) && array_is_list($value)
                        && count(array_filter($value, 'is_string')) === count($value) ? $value : null)
                    : (is_scalar($value) || $value === null ? $value : false);
            }
        }
        if ($sPath === '/datacenters') {
            // An explicit null allocation and an omitted provider field have different sync semantics.
            foreach (['secAuthProtection', 'ipv6CidrBlock'] as $field) {
                if (array_key_exists($field, $properties)) {
                    $value = $properties[$field];
                    if ($value !== null && !($field === 'secAuthProtection' ? is_bool($value) : is_string($value))) {
                        throw new InventoryError('invalid_vdc_property');
                    }
                    $attrs[$field] = $value;
                }
            }
        }
        $metadata = $aItem['metadata'] ?? [];
        foreach (['state','location'] as $key) {
            if (isset($metadata[$key]) && is_string($metadata[$key])) {
                $attrs['provider'.ucfirst($key)] = $metadata[$key];
            }
        }
        $portRange = $properties['targetPortRange'] ?? null;
        if (is_array($portRange)) {
            $attrs['targetPortRange'] = array_filter(
                array_intersect_key($portRange, ['start' => true, 'end' => true]),
                'is_int'
            );
        }
        foreach (
            ['targets' => ['ip','port','weight','proxyProtocol','healthCheckEnabled','maintenanceEnabled'],
            'httpRules' => ['name','type','targetGroup','statusCode'],
            'lans' => ['id','gatewayIps'], 'connections' => ['datacenterId','lanId','cidr']] as $key => $fields
        ) {
            if ($key === 'lans' && $isNatGateway && array_key_exists($key, $properties)) {
                $attrs[$key] = self::ProjectNatLans($properties[$key]);
                continue;
            }
            if (isset($properties[$key]) && is_array($properties[$key])) {
                foreach ($properties[$key] as $element) {
                    if (is_array($element)) {
                        $attrs[$key][] = array_intersect_key($element, array_flip($fields));
                    }
                }
            }
        }
        if ($aOptions['securityMemberships'] ?? false) {
            $attrs['securitygroups'] = SecurityGroupInventory::GroupReferences($aItem);
        }
        return ['id' => $sId,'attributes' => $attrs,'ipFacts' => IpFacts::FromAttributes($attrs)];
    }

    /**
     * Preserve explicit empty lists and prevent malformed attachment entries from disappearing.
     *
     * @param mixed $Lans Raw attachment list from the NAT gateway properties.
     * @return list<array{id:int|string,gatewayIps?:list<string>}> Normalized LAN identifiers and their reported gateway
     *     addresses.
     * @throws InventoryError The returned LAN attachments, identifiers or gateway address lists have an invalid shape.
     */
    private static function ProjectNatLans(mixed $Lans): array
    {
        if (!is_array($Lans) || !array_is_list($Lans)) {
            throw new InventoryError('invalid_nat_lans');
        }
        $result = [];
        foreach ($Lans as $entry) {
            $id = $entry['id'] ?? null;
            if (!is_int($id) && !is_string($id)) {
                throw new InventoryError('invalid_nat_lan_id');
            }
            $lan = ['id' => $id];
            if (array_key_exists('gatewayIps', $entry)) {
                $ips = $entry['gatewayIps'];
                if (!is_array($ips) || !array_is_list($ips) || count(array_filter($ips, 'is_string')) !== count($ips)) {
                    throw new InventoryError('invalid_nat_gateway_ips');
                }
                $lan['gatewayIps'] = $ips;
            }
            $result[] = $lan;
        }
        return $result;
    }
}
