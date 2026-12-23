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

require_once __DIR__.'/IpFacts.php';

/**
 * Scope host and subnet lookups to the configured organization and Cloud address space.
 *
 * Responsibilities:
 * - Build address and subnet lookup conditions for the configured network context.
 *
 * Notes:
 * - Private subnet candidates must belong to address space linked to the Cloud.
 *
 * @since 0.3.0
 */
final class TeemIpHostQueries
{
    /**
     * Return the native address field and its comparable value for a validated host.
     *
     * @param array{family:int,address:string} $aHost Validated IPv4 or IPv6 host observation.
     * @return array{string,string} TeemIP field and comparison literal, expanded for IPv6.
     * @throws \RuntimeException If an IPv6 address cannot be converted.
     */
    public static function FieldAndValue(array $aHost): array
    {
        if ($aHost['family'] === 6) {
            return [
                'ip_text',
                implode(
                    ':',
                    str_split(
                        bin2hex(inet_pton($aHost['address']) ?: throw new \RuntimeException('Invalid IPv6 address.')),
                        4
                    )
                )
            ];
        }
        return ['ip', $aHost['address']];
    }

    /**
     * Build the OQL lookups used to place one observed IP address.
     *
     * @param int $iOrg iTop organization ID owning the address.
     * @param int $iCloudId Cloud ID used to restrict a private address to its VDC.
     * @param string $sIp IPv4 or IPv6 host literal without a prefix length.
     * @param bool $bPrivate Restrict the lookup to the Cloud address space when true.
     * @param bool $bRequireMissingHost Exclude candidate subnets if a matching host already exists.
     * @return array{string,string} Queries for an exact host and for its eligible containing subnets.
     * @throws RuntimeException If the organization, required Cloud or host literal is invalid.
     */
    public static function ForHost(
        int $iOrg,
        int $iCloudId,
        string $sIp,
        bool $bPrivate,
        bool $bRequireMissingHost = false
    ): array {
        $host = IpFacts::Parse($sIp);
        if ($iOrg <= 0 || ($bPrivate && $iCloudId <= 0) || $host === null || $host['prefix'] !== null) {
            throw new RuntimeException('Invalid IP host or network scope.');
        }
        $family = $host['family'];
        [$field, $literal] = self::FieldAndValue($host);
        $subnet = "IPv{$family}Subnet";
        $address = "IPv{$family}Address";
        $hostJoins = '';
        $where = "a.org_id = $iOrg AND a.$field = '$literal'";
        $scope = self::SubnetScope($iOrg, $iCloudId, $bPrivate, 's');
        if ($bPrivate) {
            // OQL aliases must be unique across the whole statement, including nested subqueries.
            $hostSubnet = $bRequireMissingHost ? 'existingSubnet' : 's';
            $hostScope = $bRequireMissingHost ? self::SubnetScope($iOrg, $iCloudId, true, $hostSubnet, 'Host') : $scope;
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
        if ($bRequireMissingHost) {
            // LookupTable logs a failed read as an empty map. Require positive evidence before staging a new host.
            // IPv4 reconciliation matches organization and IP across all Clouds.
            $existingHost = $family === 4 ? " WHERE a.org_id = $iOrg AND a.ip = '$literal'" : "$hostJoins WHERE $where";
            $subnetQuery .= " AND s.org_id NOT IN (SELECT Organization AS owner JOIN $address AS a"
                ." ON a.org_id = owner.id$existingHost)";
        }
        return ["SELECT $address AS a$hostJoins WHERE $where", $subnetQuery];
    }

    /**
     * Restrict private subnets to the Cloud's explicitly linked subnet or parent block.
     *
     * @param int $iOrg iTop organization ID owning the subnets.
     * @param int $iCloudId Cloud ID whose linked address space scopes private subnet candidates.
     * @param bool $bPrivate Use only organization scope for public addresses, or also require a Cloud link for private
     *     addresses.
     * @param string $sSubnet OQL alias of the candidate subnet.
     * @param string $sSuffix Optional suffix keeping nested OQL aliases unique.
     * @return string OQL predicate restricting the candidate subnet.
     */
    public static function SubnetScope(
        int $iOrg,
        int $iCloudId,
        bool $bPrivate,
        string $sSubnet,
        string $sSuffix = ''
    ): string {
        $scope = "$sSubnet.org_id = $iOrg";
        if (!$bPrivate) {
            return $scope;
        }
        return $scope." AND ($sSubnet.id IN (SELECT IPSubnet AS sn$sSuffix JOIN lnkCloudToIPObject AS ls$sSuffix"
            ." ON ls$sSuffix.ipobject_id = sn$sSuffix.id WHERE ls$sSuffix.cloud_id = $iCloudId)"
            ." OR $sSubnet.block_id IN (SELECT IPBlock AS b$sSuffix JOIN lnkCloudToIPObject AS lb$sSuffix"
            ." ON lb$sSuffix.ipobject_id = b$sSuffix.id WHERE lb$sSuffix.cloud_id = $iCloudId))";
    }
}
