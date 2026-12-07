<?php

declare(strict_types=1);

namespace BR\IonosCloud\Collector;

use RuntimeException;

require_once __DIR__ . '/IpFacts.php';

/** Scope host and subnet lookups to the configured organization and Cloud address space. */
final class TeemIpHostQueries
{
    /** Return the native address field and its comparable value for a validated host. */
    public static function fieldAndValue(array $host): array
    {
        if ($host['family'] === 6) {
            return ['ip_text', implode(':', str_split(bin2hex(inet_pton($host['address'])), 4))];
        }
        return ['ip', $host['address']];
    }

    /** @return array{string,string} Queries for an exact host and for its eligible containing subnets. */
    public static function forHost(int $org, int $cloudId, string $ip, bool $private, bool $requireMissingHost = false): array
    {
        $host = IpFacts::parse($ip);
        if ($org <= 0 || ($private && $cloudId <= 0) || $host === null || $host['prefix'] !== null) {
            throw new RuntimeException('Invalid IP host or network scope.');
        }
        $family = $host['family'];
        [$field, $literal] = self::fieldAndValue($host);
        $subnet = "IPv{$family}Subnet";
        $address = "IPv{$family}Address";
        $hostJoins = '';
        $where = "a.org_id = $org AND a.$field = '$literal'";
        $scope = self::subnetScope($org, $cloudId, $private, 's');
        if ($private) {
            // OQL aliases must be unique across the whole statement, including nested subqueries.
            $hostSubnet = $requireMissingHost ? 'existingSubnet' : 's';
            $hostScope = $requireMissingHost ? self::subnetScope($org, $cloudId, true, $hostSubnet, 'Host') : $scope;
            if ($family === 4) {
                $where .= " AND (a.subnet_id = 0 OR a.subnet_id IN (SELECT $subnet AS $hostSubnet WHERE $hostScope))";
            } else {
                $hostJoins = " JOIN $subnet AS $hostSubnet ON a.subnet_id = $hostSubnet.id";
                $where .= " AND $hostScope";
            }
        }
        $bounds = $family === 6 ? "s.ip_text <= '$literal' AND '$literal' <= s.lastip_text"
            : "INET_ATON(s.ip) <= INET_ATON('$literal') AND INET_ATON('$literal') <= INET_ATON(s.broadcastip)";
        $subnetQuery = "SELECT $subnet AS s WHERE $scope AND $bounds";
        if ($requireMissingHost) {
            // LookupTable logs a failed read as an empty map. Require positive evidence before staging a new host.
            // IPv4 reconciliation matches organization and IP across all Clouds.
            $existingHost = $family === 4 ? " WHERE a.org_id = $org AND a.ip = '$literal'" : "$hostJoins WHERE $where";
            $subnetQuery .= " AND s.org_id NOT IN (SELECT Organization AS owner JOIN $address AS a"
                . " ON a.org_id = owner.id$existingHost)";
        }
        return ["SELECT $address AS a$hostJoins WHERE $where", $subnetQuery];
    }

    /** Restrict private subnets to the Cloud's explicitly linked subnet or parent block. */
    private static function subnetScope(int $org, int $cloudId, bool $private, string $subnet, string $suffix = ''): string
    {
        $scope = "$subnet.org_id = $org";
        if (!$private) {
            return $scope;
        }
        return $scope . " AND ($subnet.id IN (SELECT IPSubnet AS sn$suffix JOIN lnkCloudToIPObject AS ls$suffix"
            . " ON ls$suffix.ipobject_id = sn$suffix.id WHERE ls$suffix.cloud_id = $cloudId)"
            . " OR $subnet.block_id IN (SELECT IPBlock AS b$suffix JOIN lnkCloudToIPObject AS lb$suffix"
            . " ON lb$suffix.ipobject_id = b$suffix.id WHERE lb$suffix.cloud_id = $cloudId))";
    }
}
