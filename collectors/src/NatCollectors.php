<?php

/**
 * Project authoritative IONOS gateway trees into native synchronization sources.
 *
 * @copyright   Copyright (C) 2026 Björn Rudner
 * @license     https://www.gnu.org/licenses/gpl-3.0.en.html
 */

declare(strict_types=1);

namespace BR\IonosCloud\Collector {
    use BRIonosNatGatewayCollector;
    use BRIonosNatGatewayLanAddressCollector;
    use BRIonosNatGatewayLanCollector;
    use BRIonosNatGatewayPublicAddressCollector;
    use BRIonosNatGatewayRuleCollector;
    use RuntimeException;

    require_once __DIR__.'/NetworkInventoryCollector.php';

    /**
     * Source configuration for the NAT gateway inventory.
     *
     * Responsibilities:
     *  - Prepare separate snapshots for gateways, LAN attachments, addresses and translation rules.
     *
     * Notes:
     *  - Source configuration can also run with an empty context.
     *
     * @since 0.3.0
     */
    final class NatSources
    {
        /**
         * Prepare the source contexts, including empty contexts for Base configuration-only runs.
         *
         * @param list<array<array-key, mixed>> $aGateways Validated NAT gateways and their observed addresses.
         * @param string $sScope Organization and provider scope appended to native source names.
         * @param int $iOrg Native organization ID of the customer that owns the cloud resources.
         * @param int $iProvider Native organization ID of the IONOS provider.
         * @param bool $bIpam True when the target uses TeemIP address references, false for literal addresses.
         * @param list<array<array-key, mixed>> $aRules Validated NAT translation rule rows.
         * @param string|null $ruleError Reason the rule inventory was withheld, or null when it succeeded.
         * @return void
         * @throws \RuntimeException If a source name or inventory snapshot is invalid.
         */
        public static function SetContext(
            array $aGateways,
            string $sScope,
            int $iOrg,
            int $iProvider,
            bool $bIpam,
            array $aRules = [],
            ?string $ruleError = null
        ): void {
            $gatewayRows = $attachments = $private = $public = [];
            $addressField = $bIpam ? 'ipaddress_id' : 'address';
            foreach ($aGateways as $gateway) {
                $vdc = strtolower($gateway['cloud_resource_id']);
                $uuid = $gateway['provider_resource_id'];
                $gatewayKey = "$vdc/$uuid";
                $gatewayRows[] = ['primary_key' => $gatewayKey, 'cloud_id' => $vdc, 'provider_resource_id' => $uuid,
                    'name' => $gateway['name'], 'org_id' => $gateway['org_id']];
                foreach ($gateway['public_ips'] as $host) {
                    $public[] = ['primary_key' => "$gatewayKey/$host", 'nat_gateway_id' => $gatewayKey,
                        $addressField => $host];
                }
                foreach ($gateway['lans'] as $lan) {
                    $lanId = $lan['provider_resource_id'];
                    $attachmentKey = "$gatewayKey/$lanId";
                    $attachments[] = ['primary_key' => $attachmentKey, 'nat_gateway_id' => $gatewayKey,
                        'cloud_lan_id' => $lanId];
                    foreach ($lan['addresses'] as $host) {
                        $private[] = ['primary_key' => "$attachmentKey/$host", 'attachment_id' => $attachmentKey,
                            $addressField => $host];
                    }
                }
            }
            BRIonosNatGatewayCollector::Configure(
                $gatewayRows,
                "IONOS NAT gateways - $sScope",
                $iOrg,
                $iProvider,
                $bIpam
            );
            BRIonosNatGatewayLanCollector::Configure(
                $attachments,
                "IONOS NAT LAN attachments - $sScope",
                $iOrg,
                $iProvider,
                $bIpam
            );
            BRIonosNatGatewayLanAddressCollector::Configure(
                $private,
                "IONOS NAT LAN addresses - $sScope",
                $iOrg,
                $iProvider,
                $bIpam
            );
            BRIonosNatGatewayPublicAddressCollector::Configure(
                $public,
                "IONOS NAT public addresses - $sScope",
                $iOrg,
                $iProvider,
                $bIpam
            );
            BRIonosNatGatewayRuleCollector::Configure(
                $aRules,
                "IONOS NAT rules - $sScope",
                $iOrg,
                $iProvider,
                $bIpam,
                $ruleError
            );
        }
    }

    /**
     * Resolve the upstream references specific to NAT gateways and their attachments.
     *
     * Responsibilities:
     *  - Resolve gateway, LAN, attachment and host references for NAT rows.
     *
     * Notes:
     *  - Private host lookups use the LAN attachment's context.
     *
     * @since 0.3.0
     */
    abstract class NatCollector extends NetworkInventoryCollector
    {
        /**
         * Resolve the gateway, LAN, attachment and host used by this NAT row.
         *
         * @param array<string,mixed> $aRow Source row, updated in place with reconciled references.
         * @param int $iCloud Native iTop ID of the owning Cloud.
         * @param list<string> $aPath Provider identifiers from the VDC through the row's parent.
         * @return void
         * @throws \RuntimeException If a required parent or translation address cannot be reconciled.
         */
        protected function ResolveReferences(array &$aRow, int $iCloud, array $aPath): void
        {
            if (static::PARENT === 'cloud_id') {
                $aRow['cloud_id'] = $iCloud;
                return;
            }
            $gateway = $this->Resource('CloudNatGateway', $iCloud, $aPath[1]);
            $aRow[static::PARENT] = $gateway;
            if (static::IDENTITY === 'cloud_lan_id') {
                $aRow['cloud_lan_id'] = $this->Lan($iCloud, $aRow['cloud_lan_id']);
            } elseif (static::PARENT === 'attachment_id') {
                $lan = $this->Lan($iCloud, $aPath[2]);
                $aRow['attachment_id'] = $this->aIds["attachment/$gateway/$lan"] ??= NetworkLookup::Id(
                    "SELECT CloudNatGatewayLan WHERE nat_gateway_id = $gateway AND cloud_lan_id = $lan"
                );
            }
            if (isset($aRow['public_address_id'])) {
                $host = IpFacts::Parse($aRow['public_address_id']);
                if ($host === null || $host['prefix'] !== null) {
                    throw new RuntimeException('Invalid NAT rule translation address.');
                }
                $ip = $host['address'];
                $class = $host['family'] === 4 ? 'IPv4Address' : 'IPv6Address';
                $oql = self::$bIpam
                    ? "SELECT CloudNatGatewayPublicAddress AS a"
                        ." JOIN $class AS h ON a.ipaddress_id = h.id"
                        ." WHERE a.nat_gateway_id = $gateway"
                        ." AND h.ip = '$ip'"
                    : "SELECT CloudNatGatewayPublicAddress WHERE nat_gateway_id = $gateway AND address = '$ip'";
                $aRow['public_address_id'] = $this->aIds["public/$gateway/$ip"] ??= NetworkLookup::Id($oql);
            }
            $this->ResolveHost($aRow, $iCloud, static::PARENT === 'attachment_id');
        }
    }
}

namespace {
    use BR\IonosCloud\Collector\NatCollector;

    /**
     * Stage the NAT gateway's provider identity, owning Cloud and display name.
     *
     * Responsibilities:
     *  - Stage NAT gateway CIs with their VDC and provider resource ID.
     *
     * Notes:
     *  - The owning Cloud supplies the parent part of the replica key.
     *
     * @since 0.3.0
     */
    final class BRIonosNatGatewayCollector extends NatCollector
    {
        protected const DEFINITION = 'NatGatewayCollector';
        protected const PARENT = 'cloud_id';
        protected const IDENTITY = 'provider_resource_id';
    }

    /**
     * Stage each link from a gateway to one of its private Cloud LANs.
     *
     * Responsibilities:
     *  - Record the private LANs attached to each NAT gateway.
     *
     * Notes:
     *  - Each attachment is identified by its gateway and Cloud LAN.
     *
     * @since 0.3.0
     */
    final class BRIonosNatGatewayLanCollector extends NatCollector
    {
        protected const DEFINITION = 'NatGatewayLanCollector';
        protected const PARENT = 'nat_gateway_id';
        protected const IDENTITY = 'cloud_lan_id';
    }

    /**
     * Stage the host addresses for a gateway's LAN attachment.
     *
     * Responsibilities:
     *  - Stage private host addresses assigned to a NAT gateway LAN attachment.
     *
     * Notes:
     *  - The attachment scopes the address identity.
     *
     * @since 0.3.0
     */
    final class BRIonosNatGatewayLanAddressCollector extends NatCollector
    {
        protected const DEFINITION = 'NatGatewayLanAddressCollector';
        protected const PARENT = 'attachment_id';
        protected const IDENTITY = 'address';
    }

    /**
     * Native source for IONOS NAT translation rules.
     *
     * Responsibilities:
     *  - Stage translation rules and reconcile their public address on the owning gateway.
     *
     * Notes:
     *  - An omitted destination port bound is sent with the native null marker.
     *
     * @since 0.3.0
     */
    final class BRIonosNatGatewayRuleCollector extends NatCollector
    {
        protected const DEFINITION = 'NatGatewayRuleCollector';
        protected const PARENT = 'nat_gateway_id';
        protected const IDENTITY = 'provider_resource_id';

        /**
         * Emit the native null marker for each port bound omitted by IONOS.
         *
         * @param string $sAttCode Native synchronization attribute code to inspect.
         * @return bool Whether Base should emit its null marker for this attribute.
         */
        public function AttributeIsNullified($sAttCode): bool
        {
            return in_array($sAttCode, ['destination_port_start', 'destination_port_end'], true)
                || parent::AttributeIsNullified($sAttCode);
        }
    }

    /**
     * Stage the gateway's public addresses.
     *
     * Responsibilities:
     *  - Stage the public addresses assigned to each NAT gateway.
     *
     * Notes:
     *  - The gateway and address identify the assignment consumed by the rule source.
     *
     * @since 0.3.0
     */
    final class BRIonosNatGatewayPublicAddressCollector extends NatCollector
    {
        protected const DEFINITION = 'NatGatewayPublicAddressCollector';
        protected const PARENT = 'nat_gateway_id';
        protected const IDENTITY = 'address';
    }
}
