<?php

/**
 * Complete contract-level PCC inventory and optional endpoint evidence from the same API read.
 *
 * @copyright   Copyright (C) 2026 Björn Rudner
 * @license     https://www.gnu.org/licenses/gpl-3.0.en.html
 */

declare(strict_types=1);

namespace BR\IonosCloud\Collector;

use RuntimeException;

require_once __DIR__ . '/SourceInventory.php';
require_once __DIR__ . '/VmInventory.php';

/**
 * Complete contract-level PCC inventory and optional endpoint evidence from the same API read.
 *
 * Responsibilities:
 *  - Build the contract-wide inventory of private cross-connects.
 *  - Match reported peers against the LAN membership observations.
 *
 * Notes:
 *  - Only actual peers establish attachment. A potential datacenter is insufficient evidence.
 */
final class PrivateCrossConnectInventory
{
    /** @var list<array<string,string|int|null>> Native CI rows, including connections with no endpoints. */
    public readonly array $rows;

    /** @var array<string,bool> Observed PCC UUIDs and whether their peer list was supplied. */
    private array $hasPeerList = [];

    /** @var array<string,array<string,true>> PCC UUIDs observed for each VDC UUID and local LAN ID. */
    private array $peers = [];

    /** Whether every observed connection returned its list of current peers. */
    private bool $allPeersKnown;

    /**
     * Require exactly one complete PCC list before allowing the native lifecycle to run.
     *
     * @param array $report Shared inventory containing the contract-wide /pccs collection.
     * @param int $org iTop organization ID assigned to the projected connections.
     * @return self Validated connection inventory and LAN membership evidence.
     * @throws RuntimeException If the collection is missing, incomplete, repeated or contains an invalid connection or peer.
     */
    public static function fromReport(array $report, int $org): self
    {
        $scopes = SourceInventory::compute($report, '/pccs')['scopes'];
        $scope = $scopes[0];
        $items = $scope['items'] ?? null;
        if (count($scopes) !== 1 || $scope['path'] !== '/pccs' || !is_array($items) || !array_is_list($items)
            || $scope['status'] !== ($items === [] ? 'empty' : 'present')) {
            throw new RuntimeException('Unexpected or duplicate IONOS inventory for /pccs.');
        }
        return new self($items, $org);
    }

    /**
     * Index only actual peers. Potential datacenters cannot establish an attachment.
     *
     * @param list<array> $items Provider items from the complete /pccs listing.
     * @param int $org iTop organization ID for the connection rows.
     * @return void
     * @throws RuntimeException If a connection has an invalid or repeated identity, invalid text or a malformed peer.
     */
    private function __construct(array $items, int $org)
    {
        $rows = [];
        foreach ($items as $item) {
            $id = VmInventory::uuid($item['id'] ?? null);
            $attrs = $item['attributes'];
            $name = $attrs['name'] ?? null;
            $description = $attrs['description'] ?? null;
            if ($id === null || isset($this->hasPeerList[$id]) || !is_string($name) || trim($name) === ''
                || mb_strlen($name) > 255 || $name === '<NULL>' || preg_match('/[\x00-\x1f\x7f]/', $name)
                || ($description !== null && (!is_string($description) || $description === '<NULL>'))) {
                throw new RuntimeException('Invalid PCC identity, name or description in /pccs.');
            }
            $rows[] = ['primary_key' => $id, 'provider_resource_id' => $id, 'name' => $name, 'org_id' => $org,
                'description' => $description, 'status' => 'production'];
            $this->hasPeerList[$id] = isset($attrs['peers']);
            foreach ($attrs['peers'] ?? [] as $peer) {
                $cloud = VmInventory::uuid($peer['datacenterId'] ?? null);
                $lan = $peer['lanId'] ?? null;
                if ($cloud === null || !is_string($lan) || !preg_match('/^[1-9][0-9]*$/D', $lan)) {
                    throw new RuntimeException("Invalid peer in IONOS /pccs/$id.");
                }
                $this->peers["$cloud/$lan"][$id] = true;
            }
        }
        $this->allPeersKnown = !in_array(false, $this->hasPeerList, true);
        $this->rows = $rows;
    }

    /**
     * Return the external PCC UUID, or an empty cell for a confirmed detach.
     * A peer list may corroborate membership but cannot assign a PCC on behalf of the LAN.
     *
     * @param string $lanKey VDC UUID and local LAN ID separated by a slash.
     * @param array{public:bool,pcc?:?string} $attributes Observed LAN visibility and optional PCC assignment.
     * @return string Canonical PCC UUID for an assignment, or an empty string for a confirmed detach.
     * @throws RuntimeException If the LAN and peer evidence cannot confirm a single membership or detach.
     */
    public function membership(string $lanKey, array $attributes): string
    {
        $value = $attributes['pcc'] ?? null;
        $peers = $this->peers[strtolower($lanKey)] ?? [];
        if ($value === null) {
            if ($peers === [] && (array_key_exists('pcc', $attributes) || $attributes['public'] || $this->allPeersKnown)) {
                return '';
            }
        } else {
            $id = VmInventory::uuid($value);
            if ($id !== null && !$attributes['public'] && isset($this->hasPeerList[$id])
                && ($peers === [$id => true] || ($peers === [] && !$this->hasPeerList[$id]))) {
                return $id;
            }
        }
        throw new RuntimeException("Unconfirmed IONOS PCC membership for LAN $lanKey.");
    }
}
