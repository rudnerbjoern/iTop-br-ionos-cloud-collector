<?php

/**
 * Place reported LAN prefixes in operator-managed TeemIP IPv4 blocks.
 *
 * @copyright   Copyright (C) 2026 Björn Rudner
 * @license     https://www.gnu.org/licenses/gpl-3.0.en.html
 */

declare(strict_types=1);

namespace BR\IonosCloud\Collector;

use RuntimeException;

require_once __DIR__.'/CheckedTargetRead.php';
require_once __DIR__.'/IpFacts.php';
require_once __DIR__.'/LanSync.php';

/**
 * Placement of observed LAN prefixes in TeemIP IPv4 blocks.
 *
 * Responsibilities:
 * - Normalize reported IPv4 prefixes and find a containing block linked to their Cloud.
 *
 * Notes:
 * - A prefix needs a verified block placement before it can produce a subnet.
 *
 * @since 0.3.0
 */
final class LanIpv4Subnets
{
    /**
     * Combine reported prefixes with the LAN source's verified PCC membership from the same inventory.
     *
     * @param array<array-key, mixed> $aReport Inventory report with resource observations and per-scope coverage.
     * @param list<array<string,mixed>> $aVdcs Validated VDC rows from the same inventory.
     * @param array<array-key, mixed> $aLanRows Projected LAN rows with their verified cross-connect membership.
     * @return array<string,list<array<array-key, mixed>>> LAN number, name, prefix and verified PCC identity grouped by
     *     VDC UUID.
     * @throws \RuntimeException A VDC's LAN collection is missing, incomplete or ambiguous.
     */
    public static function Observations(array $aReport, array $aVdcs, array $aLanRows): array
    {
        $memberships = array_column($aLanRows, 'cross_connect_id', 'primary_key');
        $observations = [];
        foreach (VdcChildScopes::Items($aReport, $aVdcs, 'lans') as $cloud => $lans) {
            foreach ($lans as $lan) {
                $prefix = $lan['attributes']['ipv4CidrBlock'] ?? null;
                if ($prefix !== null) {
                    $observations[$cloud][] = ['lan' => $lan['id'], 'name' => $lan['attributes']['name'] ?? '',
                        'prefix' => $prefix, 'pcc' => $memberships[$cloud.'/'.$lan['id']] ?? null];
                }
            }
        }
        return $observations;
    }

    /**
     * Resolve Cloud parents and their block associations after VDC synchronization.
     * Each subnet has one replica even when several LANs share the same allocation.
     *
     * @param array<string,list<array<array-key, mixed>>> $aObservations LAN IDs and observed prefixes grouped by VDC
     *     UUID.
     * @param int $iOrg Native organization ID owning the IPv4 blocks and subnets.
     * @param callable(string):int $resolveCloud Resolve the VDC in the configured provider and customer.
     * @param CheckedTargetRead $read Validated native query reader for network objects and replica bindings.
     * @param callable(string):void $warn Report missing or ambiguous placement without failing the run.
     * @param callable(string):void $error Receives technical lookup or validation failures while independent LANs
     *     continue.
     * @param callable(string,string,array<array-key, mixed>):void|null $placed Record each LAN's positively placed
     *     network for the later link phase.
     * @return list<array<array-key, mixed>> Native IPv4Subnet source rows.
     */
    public static function Rows(
        array $aObservations,
        int $iOrg,
        callable $resolveCloud,
        CheckedTargetRead $read,
        callable $warn,
        callable $error,
        ?callable $placed = null
    ): array {
        $candidates = [];
        $spansByPrefix = [];
        // For a shared subnet, the lowest VDC UUID and then the lowest numeric LAN ID supply the initial name.
        uksort($aObservations, 'strcasecmp');
        foreach ($aObservations as $uuid => $lans) {
            try {
                $cloud = $resolveCloud($uuid);
                $linked = $read->Objects('IPv4Block', "SELECT IPv4Block AS b JOIN lnkCloudToIPObject AS l"
                    ." ON l.ipobject_id = b.id WHERE l.cloud_id = $cloud AND b.org_id = $iOrg");
            } catch (RuntimeException $exception) {
                $error("Cannot read IPv4 block assignments for VDC $uuid: ".$exception->getMessage());
                continue;
            }
            usort(
                $lans,
                /**
                 * Order LANs naturally by their local LAN number when choosing the initial subnet name.
                 *
                 * @param array<array-key, mixed> $a First LAN in the ordering comparison.
                 * @param array<array-key, mixed> $b Second LAN in the ordering comparison.
                 * @return int Negative, zero or positive according to the natural order of the LAN numbers.
                 */
                static fn (array $a, array $b): int => strnatcmp((string) $a['lan'], (string) $b['lan'])
            );
            foreach ($lans as $lan) {
                $context = "LAN {$lan['lan']} in VDC $uuid";
                try {
                    [$ip, $mask, $broadcast] = self::Network($lan['prefix']);
                    $prefix = $lan['prefix'];
                    $reason = "Skipping IPv4 subnet $prefix for $context";
                    $matching = [];
                    if ($linked !== []) {
                        $spansByPrefix[$prefix] ??= self::BlockSpans($read->Objects(
                            'IPv4Block',
                            "SELECT IPv4Block AS b WHERE b.org_id = $iOrg AND INET_ATON(b.firstip) <= INET_ATON('$ip')"
                            ." AND INET_ATON('$broadcast') <= INET_ATON(b.lastip)",
                            ['firstip', 'lastip']
                        ));
                        $matching = array_intersect_key($spansByPrefix[$prefix], $linked);
                    }
                    if ($matching === []) {
                        $warn("$reason: no linked IPv4 block in organization $iOrg covers the entire prefix. "
                            .'Link a covering block under IP blocks and subnets on the Cloud.');
                        continue;
                    }
                    $span = min($matching);
                    $smallest = array_keys($matching, $span, true);
                    if (count($smallest) > 1) {
                        $warn(
                            "$reason: multiple linked IPv4 blocks share the smallest range ("
                                .implode(', ', $smallest).")."
                        );
                        continue;
                    }
                    $block = $smallest[0];
                    // TeemIP ComputeValues chooses from the entire address organization, including unlinked blocks.
                    $unlinked = array_diff_key($spansByPrefix[$prefix], $linked);
                    $competing = array_keys(array_filter(
                        $unlinked,
                        /**
                         * Check whether an unlinked block could compete for the same subnet placement.
                         *
                         * @param int $other Span of a covering block outside the Cloud's linked blocks.
                         * @return bool True when the unlinked block is at least as specific as the selected block.
                         */
                        static fn (int $other): bool => $other <= $span
                    ));
                    if ($competing !== []) {
                        $warn("$reason: TeemIP could place the subnet in an unlinked IPv4 block ("
                            .implode(', ', $competing).") instead of block $block.");
                        continue;
                    }
                    $key = "$block/$ip/$mask";
                    $candidates[$key][] = [
                        'cloud' => $uuid,
                        'lan' => $lan['lan'],
                        'name' => $lan['name'] ?? '',
                        'pcc' => $lan['pcc'] ?? null,
                        'prefix' => $prefix,
                        'block_id' => $block,
                        'ip' => $ip,
                        'mask' => $mask
                    ];
                } catch (RuntimeException $exception) {
                    $error("Cannot place IPv4 subnet for $context: ".$exception->getMessage());
                }
            }
        }
        return self::ConfirmedRows($candidates, $iOrg, $warn, $placed);
    }

    /**
     * Publish the subnet and its placements together, once all LANs claiming the same target are known.
     *
     * @param array<array-key, mixed> $aCandidates LAN placement candidates grouped by subnet replica key.
     * @param int $iOrg Organization ID for the emitted IPv4Subnet rows.
     * @param callable(string):void $warn Receives a diagnostic when a candidate cannot be placed.
     * @param callable(string,string,array<array-key, mixed>):void|null $placed Optional callback recording each
     *     verified LAN-to-subnet placement.
     * @return list<array<array-key, mixed>> Native subnet rows after shared LAN placement and ownership checks.
     */
    private static function ConfirmedRows(array $aCandidates, int $iOrg, callable $warn, ?callable $placed): array
    {
        $rows = [];
        foreach ($aCandidates as $key => $members) {
            $first = $members[0];
            $pcc = $first['pcc'];
            if (
                count($members) > 1 && ($pcc === null || $pcc === '' || count(
                    array_unique(array_column($members, 'pcc'))
                ) > 1)
            ) {
                $contexts = array_map(
                    /**
                     * Describe a competing LAN placement in the warning.
                     *
                     * @param array<array-key, mixed> $member LAN observation claiming a shared network.
                     * @return string LAN and VDC identifiers for the placement diagnostic.
                     */
                    static fn (array $member): string => "LAN {$member['lan']} in VDC {$member['cloud']}",
                    $members
                );
                $warn("Skipping IPv4 subnet {$first['prefix']} in block {$first['block_id']}: "
                    .'no confirmed common Private Cross Connect for '.implode(', ', $contexts).'.');
                continue;
            }

            $lanName = LanSync::DisplayName((string) $first['lan'], $first['name']);
            $suffix = ' - '.$first['prefix'];
            $row = [
                'primary_key' => $key,
                'org_id' => $iOrg,
                'block_id' => $first['block_id'],
                'ip' => $first['ip'],
                'mask' => $first['mask'],
                'name' => mb_substr($lanName, 0, 255 - strlen($suffix), 'UTF-8').$suffix
            ];
            $rows[] = $row;
            if ($placed !== null) {
                foreach ($members as $member) {
                    $placed($member['cloud'], $member['lan'], $row);
                }
            }
        }
        return $rows;
    }

    /**
     * Return the network, dotted subnet mask and inclusive broadcast address of an aligned IPv4 LAN prefix.
     *
     * @param mixed $Raw Provider LAN prefix in canonical network/prefix form.
     * @return array{string,string,string} Network address, mask and broadcast address in dotted notation.
     * @throws \RuntimeException The LAN prefix is outside the supported /16 to /28 range, malformed or contains host
     *     bits.
     */
    private static function Network(mixed $Raw): array
    {
        $host = IpFacts::Parse($Raw);
        if (
            $host === null
            || $host['family'] !== 4
            || $host['prefix'] === null
            || $host['prefix'] < 16
            || $host['prefix'] > 28
            || $Raw !== $host['address'].'/'.$host['prefix']
        ) {
            throw new RuntimeException('Invalid LAN IPv4 CIDR.');
        }
        $ip = $host['address'];
        $mask = pack('N', -1 << (32 - $host['prefix']));
        $packed = inet_pton($ip);
        if ($packed === false || ($packed & $mask) !== $packed) {
            throw new RuntimeException("LAN IPv4 prefix $Raw contains host bits.");
        }
        return [
            $ip,
            inet_ntop($mask) ?: throw new RuntimeException('Invalid IPv4 subnet mask.'),
            inet_ntop($packed | ~$mask) ?: throw new RuntimeException('Invalid IPv4 broadcast address.'),
        ];
    }

    /**
     * Return the size of each covering IPv4 range as its inclusive last address minus its first.
     *
     * @param array<array-key, mixed> $aBlocks Candidate IPv4 blocks indexed by iTop ID, each with firstip and lastip.
     * @return array<int,int> Address span for each candidate block, keyed by its native ID.
     * @throws \RuntimeException A candidate block has an invalid IPv4 range.
     */
    private static function BlockSpans(array $aBlocks): array
    {
        $sizes = [];
        foreach ($aBlocks as $id => $bounds) {
            $first = filter_var($bounds['firstip'], FILTER_VALIDATE_IP, FILTER_FLAG_IPV4);
            $last = filter_var($bounds['lastip'], FILTER_VALIDATE_IP, FILTER_FLAG_IPV4);
            if ($first === false || $last === false || ip2long($first) > ip2long($last)) {
                throw new RuntimeException("Invalid address range on IPv4 block $id.");
            }
            $sizes[$id] = ip2long($last) - ip2long($first);
        }
        return $sizes;
    }
}
