<?php

/**
 * Supply an in-memory lookup target for the cross-organization address diagnostic.
 *
 * @copyright   Copyright (C) 2026 Björn Rudner
 * @license     https://www.gnu.org/licenses/gpl-3.0.en.html
 */

declare(strict_types=1);

abstract class Collector
{
}

class Utils
{
    public static function Log(int $iLevel, string $sMessage): void
    {
        fwrite(STDERR, "$sMessage\n");
    }
}

/** Stand-in for Base's LookupTable. The production collector supplies the complete predicates. */
class LookupTable
{
    public static PDO $db;
    protected array $aData;

    public function __construct(string $sOql, array $aKeys, bool $bLoad, bool $bMandatory, string $sAttribute)
    {
        $this->aData = self::Select($sOql, $sAttribute);
    }

    /** Evaluate the scalar SELECTs used here, keeping the real WHERE conditions and subqueries. */
    public static function Select(string $sOql, string $sAttribute = 'id'): array
    {
        $outer = true;
        $sql = preg_replace_callback(
            '/\bSELECT (\w+)(?: AS (\w+))?/',
            static function ($match) use (&$outer, $sAttribute) {
                $name = $match[2] ?? $match[1];
                $columns = $outer ? "$name.id, $name.$sAttribute" : "$name.id";
                $outer = false;
                return "SELECT $columns FROM $match[1] AS $name";
            },
            $sOql
        );
        return self::$db->query($sql)->fetchAll(PDO::FETCH_KEY_PAIR);
    }
}

/** Load one datacenter and two separately owned, subnetless IPv4 hosts with the same literal. */
function InitializeOwnerFixture(int $iAddressOrg, bool $bDuplicate): void
{
    $db = LookupTable::$db = new PDO('sqlite::memory:', options: [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $db->exec("CREATE TABLE IPv4Address(id INTEGER, org_id INTEGER, ip TEXT, friendlyname TEXT, subnet_id INTEGER);
        CREATE VIEW IPAddress AS SELECT * FROM IPv4Address;
        INSERT INTO IPv4Address VALUES (201, $iAddressOrg, '10.70.0.8', '10.70.0.8', 0);
        INSERT INTO IPv4Address VALUES (202, $iAddressOrg, '198.51.100.8', '198.51.100.8', 0);
        CREATE TABLE IPv4Subnet(id INTEGER, org_id INTEGER, block_id INTEGER);
        CREATE VIEW IPSubnet AS SELECT * FROM IPv4Subnet;
        CREATE TABLE IPBlock(id INTEGER);
        CREATE TABLE lnkCloudToIPObject(ipobject_id INTEGER, cloud_id INTEGER);
        CREATE TABLE Cloud(id INTEGER, org_id INTEGER, provider_id INTEGER, provider_resource_id TEXT);
        CREATE TABLE Location(id INTEGER, org_id INTEGER, name TEXT);
        INSERT INTO Location VALUES (9, 8, 'de/fra');
        INSERT INTO Cloud VALUES (55, 10, 8, '".VDC."');
        CREATE TABLE CloudLan(id INTEGER, org_id INTEGER, cloud_id INTEGER, provider_resource_id TEXT);
        INSERT INTO CloudLan VALUES (61, 10, 55, '1');");
    if ($bDuplicate) {
        $db->exec("INSERT INTO IPv4Address VALUES (301, 30, '10.70.0.8', '10.70.0.8', 0)");
    }
    foreach (
        [
        'CloudNatGateway',
        'CloudWireGuardGateway',
        'CloudVpnGateway',
        'CloudNetworkLoadBalancer',
        'CloudApplicationLoadBalancer'
        ] as $class
    ) {
        $db->exec("CREATE TABLE $class(id INTEGER, org_id INTEGER, cloud_id INTEGER, provider_resource_id TEXT);
            INSERT INTO $class VALUES (70, 10, 55, '".RESOURCE."')");
    }
    $db->exec("CREATE TABLE CloudVpnGatewayLan(id INTEGER, vpn_gateway_id INTEGER, cloud_lan_id INTEGER);
        INSERT INTO CloudVpnGatewayLan VALUES (75,70,61);
        CREATE TABLE CloudNatGatewayLan(id INTEGER, nat_gateway_id INTEGER, cloud_lan_id INTEGER);
        INSERT INTO CloudNatGatewayLan VALUES (76,70,61);
        CREATE TABLE CloudNetworkLoadBalancerForwardingRule(id INTEGER, "
            ."load_balancer_id INTEGER, provider_resource_id TEXT);
        INSERT INTO CloudNetworkLoadBalancerForwardingRule VALUES (77,70,'".RULE_ID."')");
}
