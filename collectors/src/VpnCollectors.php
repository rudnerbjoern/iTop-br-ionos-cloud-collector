<?php

/**
 * Stage VPN gateways and their LAN, LAN address and WireGuard interface address collections.
 *
 * @copyright   Copyright (C) 2026 Björn Rudner
 * @license     https://www.gnu.org/licenses/gpl-3.0.en.html
 */

declare(strict_types=1);

namespace BR\IonosCloud\Collector {
    use BRIonosVpnIpsecGatewayCollector;
    use BRIonosVpnWireGuardGatewayCollector;
    use BRIonosVpnInterfaceAddressCollector;
    use BRIonosVpnLanAddressCollector;
    use BRIonosVpnLanCollector;
    use IgnoredRowException;
    use RuntimeException;

    require_once __DIR__.'/NetworkInventoryCollector.php';
    require_once __DIR__.'/VpnInventory.php';
    require_once __DIR__.'/VpnTargetScopes.php';

    /**
     * Source configuration for VPN gateways and their network assignments.
     *
     * Responsibilities:
     *  - Prepare protocol-specific gateway snapshots and the dependent LAN and address sources.
     *
     * Notes:
     *  - IPsec and WireGuard have separate gateway source definitions.
     *
     * @since 0.3.0
     */
    final class VpnSources
    {
        /** Concrete gateway collectors by IONOS API protocol. */
        public const GATEWAY_COLLECTORS = [
            'ipsec' => BRIonosVpnIpsecGatewayCollector::class,
            'wireguard' => BRIonosVpnWireGuardGatewayCollector::class,
        ];

        /**
         * Return the native data source name for this protocol and installation.
         *
         * @param string $sProtocol Provider VPN protocol (ipsec or wireguard).
         * @param string $sScope Organization and provider scope appended to the source name.
         * @return string Stable name used for target discovery and native gateway imports.
         * @throws \RuntimeException If the VPN protocol is unsupported.
         */
        public static function GatewaySourceName(string $sProtocol, string $sScope): string
        {
            $label = match ($sProtocol) {
                'ipsec' => 'IPsec',
                'wireguard' => 'WireGuard',
                default => throw new \RuntimeException('Unsupported VPN protocol.'),
            };
            return "IONOS $label gateways - $sScope";
        }

        /**
         * Bind VPN gateways, LAN attachments and addresses to their scoped native sources.
         *
         * @param list<array<array-key, mixed>> $aGateways Validated observations from the regional service lists.
         * @param string $sScope Customer and provider scope appended to source names.
         * @param int $iOrg iTop organization ID owning the network inventory.
         * @param int $iProvider iTop organization ID of the Cloud provider.
         * @param bool $bIpam Use TeemIP references when true, or literal addresses when false.
         * @return void
         * @throws \RuntimeException If a source name or inventory snapshot is invalid.
         */
        public static function SetContext(
            array $aGateways,
            string $sScope,
            int $iOrg,
            int $iProvider,
            bool $bIpam
        ): void {
            $rows = ['ipsec' => [], 'wireguard' => []];
            $attachments = $lanAddresses = $interfaces = [];
            $address = $bIpam ? 'ipaddress_id' : 'address';
            $endpoint = $bIpam ? 'public_endpoint_id' : 'public_endpoint';
            foreach ($aGateways as $gateway) {
                $key = $gateway['key'];
                $cloud = $gateway['cloud'];
                $rows[$gateway['protocol']][] = $gateway['fields'] + [
                    'primary_key' => $key, 'cloud_id' => $cloud, 'org_id' => $iOrg,
                    'provider_resource_id' => $gateway['id'],
                    $endpoint => $gateway['endpoint'],
                ];
                foreach ($gateway['attachments'] as $lan => $hosts) {
                    $attachments[] = [
                        'primary_key' => "$key/$lan",
                        'vpn_gateway_id' => $key,
                        'cloud_lan_id' => (string) $lan
                    ];
                    foreach ($hosts as $ip) {
                        $lanAddresses[] = ['primary_key' => "$key/$lan/$ip", 'attachment_id' => "$key/$lan",
                            $address => $ip];
                    }
                }
                foreach ($gateway['interface'] as $ip) {
                    $interfaces[] = ['primary_key' => "$key/$ip", 'vpn_gateway_id' => $key,
                        $address => $ip];
                }
            }
            BRIonosVpnIpsecGatewayCollector::Configure(
                $rows['ipsec'],
                self::GatewaySourceName('ipsec', $sScope),
                $iOrg,
                $iProvider,
                $bIpam
            );
            BRIonosVpnWireGuardGatewayCollector::Configure(
                $rows['wireguard'],
                self::GatewaySourceName('wireguard', $sScope),
                $iOrg,
                $iProvider,
                $bIpam
            );
            BRIonosVpnLanCollector::Configure(
                $attachments,
                "IONOS VPN LAN attachments - $sScope",
                $iOrg,
                $iProvider,
                $bIpam
            );
            BRIonosVpnLanAddressCollector::Configure(
                $lanAddresses,
                "IONOS VPN LAN addresses - $sScope",
                $iOrg,
                $iProvider,
                $bIpam
            );
            BRIonosVpnInterfaceAddressCollector::Configure(
                $interfaces,
                "IONOS VPN interface addresses - $sScope",
                $iOrg,
                $iProvider,
                $bIpam
            );
        }
    }

    /**
     * Resolve parent gateways by their Cloud and provider resource ID.
     *
     * Responsibilities:
     *  - Resolve gateway and network references and select the endpoint representation for the target model.
     *
     * Notes:
     *  - An existing source can accept verified rows even when another region is rejected.
     *
     * @since 0.3.0
     */
    abstract class VpnCollector extends NetworkInventoryCollector
    {
        protected const GATEWAY_CLASS = 'CloudVpnGateway';
        protected const PROTOCOL = null;
        private int $iKeyColumn;

        /**
         * The optional TeemIP bridge also replaces the public endpoint on the root CI.
         *
         * @return string Path to the source definition matching the installed endpoint representation.
         */
        public function GetSynchroDataSourceDefinitionFile(): string
        {
            if (static::PARENT === 'cloud_id' && self::$bIpam) {
                return dirname(__DIR__).'/json/'.static::DEFINITION.'TeemIp.json';
            }
            return parent::GetSynchroDataSourceDefinitionFile();
        }

        /**
         * Require complete protocol coverage for first use of this source.
         *
         * @return bool True if every contributing collection for this source has verified coverage.
         */
        protected function CanCreateSource(): bool
        {
            return VpnTargetScopes::Complete(static::PROTOCOL);
        }

        /**
         * Existing sources can import verified rows independently of a rejected region.
         *
         * @param list<array<array-key, mixed>> $aRows Candidate VPN rows for this source.
         * @return bool True for verified empty coverage or when at least one row comes from an accepted collection.
         * @throws \RuntimeException If the target VPN scope cannot be verified.
         */
        protected function HasRowsToSynchronize(array $aRows): bool
        {
            if ($aRows === []) {
                return VpnTargetScopes::Complete(static::PROTOCOL);
            }
            foreach ($aRows as $row) {
                if (VpnTargetScopes::AcceptsRow($row['primary_key'])) {
                    return true;
                }
            }
            return false;
        }

        /**
         * Skip a rejected scope before attempting any parent or host lookups for the row.
         *
         * @param array<array-key, mixed> $aLineData CSV header or data cells for the Base to preprocess in place.
         * @param int $iLineIndex Zero for the header, otherwise the data row index.
         * @return void
         * @throws IgnoredRowException If the row belongs to a rejected VPN collection.
         * @throws \RuntimeException If the gateway key is unknown or required references cannot be resolved.
         */
        protected function ProcessLineBeforeSynchro(&$aLineData, $iLineIndex): void
        {
            if ($iLineIndex === 0) {
                $this->iKeyColumn = array_flip($aLineData)['primary_key'];
            } else {
                $key = $aLineData[$this->iKeyColumn];
                if (!VpnTargetScopes::AcceptsRow($key)) {
                    throw new IgnoredRowException("Skipping VPN row $key from a rejected collection.");
                }
            }
            parent::ProcessLineBeforeSynchro($aLineData, $iLineIndex);
        }

        /**
         * Resolve each assignment's gateway, LAN and TeemIP address within its hosting VDC.
         *
         * @param array<array-key, mixed> $aRow Source row whose parent and host references are resolved in place.
         * @param int $iCloud Native iTop Cloud ID for the gateway.
         * @param non-empty-list<string> $aPath Provider identity components of the parent path, starting with the VDC
         *     UUID.
         * @return void
         * @throws \RuntimeException If a required gateway, LAN, attachment or host cannot be resolved uniquely.
         */
        protected function ResolveReferences(array &$aRow, int $iCloud, array $aPath): void
        {
            if (static::PARENT === 'cloud_id') {
                $aRow['cloud_id'] = $iCloud;
                $this->ResolveHost($aRow, $iCloud, false, 'public_endpoint_id');
                return;
            }
            $id = $aPath[1];
            $class = static::GATEWAY_CLASS;
            $gateway = $this->aIds["gateway/$iCloud/$id"] ??= NetworkLookup::Id(
                "SELECT $class WHERE cloud_id = $iCloud AND provider_resource_id = '$id'"
            );
            if (static::PARENT === 'attachment_id') {
                $lan = $this->Lan($iCloud, $aPath[array_key_last($aPath)]);
                $aRow['attachment_id'] = $this->aIds["attachment/$gateway/$lan"] ??= NetworkLookup::Id(
                    "SELECT CloudVpnGatewayLan WHERE vpn_gateway_id = $gateway AND cloud_lan_id = $lan"
                );
            } else {
                $aRow['vpn_gateway_id'] = $gateway;
                if (static::IDENTITY === 'cloud_lan_id') {
                    $aRow['cloud_lan_id'] = $this->Lan($iCloud, $aRow['cloud_lan_id']);
                }
            }
            $this->ResolveHost($aRow, $iCloud, true);
        }
    }
}

namespace {
    use BR\IonosCloud\Collector\VpnCollector;

    /**
     * Native gateway source for IONOS IPsec VPNs.
     *
     * Responsibilities:
     *  - Stage IPsec gateway CIs under their owning Clouds.
     *
     * Notes:
     *  - The source is restricted to the IPsec inventory and keys rows by Cloud and provider resource ID.
     *
     * @since 0.3.0
     */
    final class BRIonosVpnIpsecGatewayCollector extends VpnCollector
    {
        protected const PROTOCOL = 'ipsec';
        protected const DEFINITION = 'VpnIpsecGatewayCollector';
        protected const PARENT = 'cloud_id';
        protected const IDENTITY = 'provider_resource_id';
    }

    /**
     * Native gateway source for IONOS WireGuard VPNs.
     *
     * Responsibilities:
     *  - Stage WireGuard gateway CIs and their optional listening ports.
     *
     * Notes:
     *  - An omitted listening port uses the Base null marker.
     *
     * @since 0.3.0
     */
    final class BRIonosVpnWireGuardGatewayCollector extends VpnCollector
    {
        protected const PROTOCOL = 'wireguard';
        protected const DEFINITION = 'VpnWireGuardGatewayCollector';
        protected const PARENT = 'cloud_id';
        protected const IDENTITY = 'provider_resource_id';

        /**
         * The SQL integer column requires a null marker when IONOS supplies no listening port.
         *
         * @param string $sAttCode Native WireGuard gateway attribute code being staged.
         * @return bool True for the listening port or any attribute nullified by the Base.
         */
        public function AttributeIsNullified($sAttCode): bool
        {
            return $sAttCode === 'listen_port' || parent::AttributeIsNullified($sAttCode);
        }
    }

    /**
     * Native gateway-to-LAN attachment source.
     *
     * Responsibilities:
     *  - Stage a VPN gateway's attachments to Cloud LANs.
     *
     * Notes:
     *  - Gateway and LAN identify each attachment.
     *
     * @since 0.3.0
     */
    final class BRIonosVpnLanCollector extends VpnCollector
    {
        protected const DEFINITION = 'VpnLanCollector';
        protected const PARENT = 'vpn_gateway_id';
        protected const IDENTITY = 'cloud_lan_id';
    }

    /**
     * Native VPN LAN address source.
     *
     * Responsibilities:
     *  - Stage host addresses assigned to a VPN LAN attachment.
     *
     * Notes:
     *  - Each address belongs to its specific attachment.
     *
     * @since 0.3.0
     */
    final class BRIonosVpnLanAddressCollector extends VpnCollector
    {
        protected const DEFINITION = 'VpnLanAddressCollector';
        protected const PARENT = 'attachment_id';
        protected const IDENTITY = 'address';
    }

    /**
     * Native WireGuard interface address source.
     *
     * Responsibilities:
     *  - Stage interface addresses reported on WireGuard gateways.
     *
     * Notes:
     *  - The WireGuard gateway and address identify the assignment.
     *
     * @since 0.3.0
     */
    final class BRIonosVpnInterfaceAddressCollector extends VpnCollector
    {
        protected const PROTOCOL = 'wireguard';
        protected const DEFINITION = 'VpnInterfaceAddressCollector';
        protected const GATEWAY_CLASS = 'CloudWireGuardGateway';
        protected const PARENT = 'vpn_gateway_id';
        protected const IDENTITY = 'address';
    }
}
