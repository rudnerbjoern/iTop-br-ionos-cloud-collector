<?php

declare(strict_types=1);

namespace BR\IonosCloud\Collector;

use RuntimeException;

require_once __DIR__ . '/CheckedTargetRead.php';
require_once __DIR__ . '/IpFacts.php';
require_once __DIR__ . '/LanSync.php';

/** Place reported LAN prefixes in operator-managed TeemIP IPv4 blocks. */
final class LanIpv4Subnets
{
    /** Combine reported prefixes with the LAN source's verified PCC membership from the same inventory. */
    public static function observations(array $report, array $vdcs, array $lanRows): array
    {
        $memberships = array_column($lanRows, 'cross_connect_id', 'primary_key');
        $observations = [];
        foreach (VdcChildScopes::items($report, $vdcs, 'lans') as $cloud => $lans) {
            foreach ($lans as $lan) {
                $prefix = $lan['attributes']['ipv4CidrBlock'] ?? null;
                if ($prefix !== null) {
                    $observations[$cloud][] = ['lan' => $lan['id'], 'name' => $lan['attributes']['name'] ?? '',
                        'prefix' => $prefix, 'pcc' => $memberships[$cloud . '/' . $lan['id']] ?? null];
                }
            }
        }
        return $observations;
    }

    /**
     * Resolve Cloud parents and their block associations after VDC synchronization.
     * Each subnet has one replica even when several LANs share the same allocation.
     *
     * @param array<string,list<array>> $observations LAN IDs and observed prefixes grouped by VDC UUID.
     * @param callable(string):int $resolveCloud Resolve the VDC in the configured provider and customer.
     * @param callable(string):void $warn Report missing or ambiguous placement without failing the run.
     * @param callable(string):void $error Report technical failures while processing independent LANs.
     * @param callable(string,string,array):void|null $placed Record each LAN's positively placed network for the later link phase.
     * @return list<array> Native IPv4Subnet source rows.
     */
    public static function rows(array $observations, int $org, callable $resolveCloud, CheckedTargetRead $read,
        callable $warn, callable $error, ?callable $placed = null): array
    {
        $candidates = [];
        $spansByPrefix = [];
        // For a shared subnet, the lowest VDC UUID and then the lowest numeric LAN ID supply the initial name.
        uksort($observations, 'strcasecmp');
        foreach ($observations as $uuid => $lans) {
            try {
                $cloud = $resolveCloud($uuid);
                $linked = $read->objects('IPv4Block', "SELECT IPv4Block AS b JOIN lnkCloudToIPObject AS l"
                    . " ON l.ipobject_id = b.id WHERE l.cloud_id = $cloud AND b.org_id = $org");
            } catch (RuntimeException $exception) {
                $error("Cannot read IPv4 block assignments for VDC $uuid: " . $exception->getMessage());
                continue;
            }
            usort($lans, static fn (array $a, array $b): int => strnatcmp((string) $a['lan'], (string) $b['lan']));
            foreach ($lans as $lan) {
                $context = "LAN {$lan['lan']} in VDC $uuid";
                try {
                    [$ip, $mask, $broadcast] = self::network($lan['prefix']);
                    $prefix = $lan['prefix'];
                    $reason = "Skipping IPv4 subnet $prefix for $context";
                    $matching = [];
                    if ($linked !== []) {
                        $spansByPrefix[$prefix] ??= self::blockSpans($read->objects('IPv4Block',
                            "SELECT IPv4Block AS b WHERE b.org_id = $org AND INET_ATON(b.firstip) <= INET_ATON('$ip')"
                            . " AND INET_ATON('$broadcast') <= INET_ATON(b.lastip)", ['firstip', 'lastip']));
                        $matching = array_intersect_key($spansByPrefix[$prefix], $linked);
                    }
                    if ($matching === []) {
                        $warn("$reason: no linked IPv4 block in organization $org covers the entire prefix. "
                            . 'Link a covering block under IP blocks and subnets on the Cloud.');
                        continue;
                    }
                    $span = min($matching);
                    $smallest = array_keys($matching, $span, true);
                    if (count($smallest) > 1) {
                        $warn("$reason: multiple linked IPv4 blocks share the smallest range (" . implode(', ', $smallest) . ").");
                        continue;
                    }
                    $block = $smallest[0];
                    // TeemIP ComputeValues chooses from the entire address organization, including unlinked blocks.
                    $unlinked = array_diff_key($spansByPrefix[$prefix], $linked);
                    $competing = array_keys(array_filter($unlinked, static fn (int $other): bool => $other <= $span));
                    if ($competing !== []) {
                        $warn("$reason: TeemIP could place the subnet in an unlinked IPv4 block ("
                            . implode(', ', $competing) . ") instead of block $block.");
                        continue;
                    }
                    $key = "$block/$ip/$mask";
                    $candidates[$key][] = ['cloud' => $uuid, 'lan' => $lan['lan'], 'name' => $lan['name'] ?? '',
                        'pcc' => $lan['pcc'] ?? null, 'prefix' => $prefix, 'block_id' => $block, 'ip' => $ip, 'mask' => $mask];
                } catch (RuntimeException $exception) {
                    $error("Cannot place IPv4 subnet for $context: " . $exception->getMessage());
                }
            }
        }
        return self::confirmedRows($candidates, $org, $warn, $placed);
    }

    /** Publish the subnet and its placements together, once all LANs claiming the same target are known. */
    private static function confirmedRows(array $candidates, int $org, callable $warn, ?callable $placed): array
    {
        $rows = [];
        foreach ($candidates as $key => $members) {
            $first = $members[0];
            $pcc = $first['pcc'];
            if (count($members) > 1 && ($pcc === null || $pcc === '' || count(array_unique(array_column($members, 'pcc'))) > 1)) {
                $contexts = array_map(static fn (array $member): string => "LAN {$member['lan']} in VDC {$member['cloud']}", $members);
                $warn("Skipping IPv4 subnet {$first['prefix']} in block {$first['block_id']}: "
                    . 'no confirmed common Private Cross Connect for ' . implode(', ', $contexts) . '.');
                continue;
            }

            $lanName = LanSync::displayName((string) $first['lan'], $first['name']);
            $suffix = ' - ' . $first['prefix'];
            $row = ['primary_key' => $key, 'org_id' => $org, 'block_id' => $first['block_id'],
                'ip' => $first['ip'], 'mask' => $first['mask'], 'name' => mb_substr($lanName, 0, 255 - strlen($suffix), 'UTF-8') . $suffix];
            $rows[] = $row;
            if ($placed !== null) {
                foreach ($members as $member) {
                    $placed($member['cloud'], $member['lan'], $row);
                }
            }
        }
        return $rows;
    }

    /** Return the network, dotted subnet mask and inclusive broadcast address of an aligned IPv4 LAN prefix. */
    private static function network(mixed $raw): array
    {
        $host = IpFacts::parse($raw);
        if ($host === null || $host['family'] !== 4 || $host['prefix'] === null || $host['prefix'] < 16 || $host['prefix'] > 28
            || $raw !== $host['address'] . '/' . $host['prefix']) {
            throw new RuntimeException('Invalid LAN IPv4 CIDR.');
        }
        $ip = $host['address'];
        $mask = pack('N', -1 << (32 - $host['prefix']));
        $packed = inet_pton($ip);
        if (($packed & $mask) !== $packed) {
            throw new RuntimeException("LAN IPv4 prefix $raw contains host bits.");
        }
        return [$ip, inet_ntop($mask), inet_ntop($packed | ~$mask)];
    }

    /** Return the size of each covering IPv4 range as its inclusive last address minus its first. */
    private static function blockSpans(array $blocks): array
    {
        $sizes = [];
        foreach ($blocks as $id => $bounds) {
            $first = filter_var($bounds['firstip'], FILTER_VALIDATE_IP, FILTER_FLAG_IPV4);
            $last = filter_var($bounds['lastip'], FILTER_VALIDATE_IP, FILTER_FLAG_IPV4);
            if ($first === false || $last === false || strcmp(inet_pton($first), inet_pton($last)) > 0) {
                throw new RuntimeException("Invalid address range on IPv4 block $id.");
            }
            $sizes[$id] = ip2long($last) - ip2long($first);
        }
        return $sizes;
    }
}
