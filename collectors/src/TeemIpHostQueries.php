<?php

/**
 * Scope host and subnet lookups to the configured organization and Cloud address space.
 *
 * @copyright   Copyright (C) 2026 Björn Rudner
 * @license     https://www.gnu.org/licenses/gpl-3.0.en.html
 */

declare(strict_types=1);

namespace BR\IonosCloud\Collector;

use RuntimeException;

require_once __DIR__ . '/IpFacts.php';

/**
 * Scope host and subnet lookups to the configured organization and Cloud address space.
 *
 * Responsibilities:
 *  - Build address and subnet lookup conditions for the configured network context.
 *
 * Notes:
 *  - Private subnet candidates must belong to address space linked to the Cloud.
 */
final class TeemIpHostQueries
{
    /**
     * Return the native address field and its comparable value for a validated host.
     *
     * @param array{family:int,address:string} $host Validated IPv4 or IPv6 host observation.
     * @return array{string,string} TeemIP field and comparison literal, expanded for IPv6.
     */
    public static function fieldAndValue(array $host): array
    {
        if ($host['family'] === 6) {
            return ['ip_text', implode(':', str_split(bin2hex(inet_pton($host['address'])), 4))];
        }
        return ['ip', $host['address']];
    }

    /**
     * Build the OQL lookups used to place one observed IP address.
     *
     * @param int $org iTop organization ID owning the address.
     * @param int $cloudId Cloud ID used to restrict a private address to its VDC.
     * @param string $ip IPv4 or IPv6 host literal without a prefix length.
     * @param bool $private Restrict the lookup to the Cloud address space when true.
     * @param bool $requireMissingHost Exclude candidate subnets if a matching host already exists.
     * @return array{string,string} Queries for an exact host and for its eligible containing subnets.
     * @throws RuntimeException If the organization, required Cloud or host literal is invalid.
     */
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

    /**
     * Restrict private subnets to the Cloud's explicitly linked subnet or parent block.
     *
     * @param int $org iTop organization ID owning the subnets.
     * @param int $cloudId Cloud ID whose linked address space scopes private subnet candidates.
     * @param bool $private Use only organization scope for public addresses, or also require a Cloud link for private addresses.
     * @param string $subnet OQL alias of the candidate subnet.
     * @param string $suffix Optional suffix keeping nested OQL aliases unique.
     * @return string OQL predicate restricting the candidate subnet.
     */
    public static function subnetScope(int $org, int $cloudId, bool $private, string $subnet, string $suffix = ''): string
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
