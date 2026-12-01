<?php

declare(strict_types=1);

namespace BR\IonosCloud\Collector {
    use BRIonosVpnIpsecGatewayCollector;
    use BRIonosVpnWireGuardGatewayCollector;
    use BRIonosVpnInterfaceAddressCollector;
    use BRIonosVpnLanAddressCollector;
    use BRIonosVpnLanCollector;
    use IgnoredRowException;
    use RuntimeException;

    require_once __DIR__ . '/NetworkInventoryCollector.php';
    require_once __DIR__ . '/VpnInventory.php';
    require_once __DIR__ . '/VpnTargetScopes.php';

    /** Stage VPN gateways and their LAN, LAN address and WireGuard interface address collections. */
    final class VpnSources
    {
        /** Concrete gateway collectors by IONOS API protocol. */
        public const GATEWAY_COLLECTORS = [
            'ipsec' => BRIonosVpnIpsecGatewayCollector::class,
            'wireguard' => BRIonosVpnWireGuardGatewayCollector::class,
        ];

        private static string $lastCollector = '';
        /** @var list<string> Provider scopes rejected while reading the inventory. */
        private static array $errors = [];

        /** @param list<array> $gateways Validated observations from the regional service lists. */
        public static function setContext(array $gateways, string $scope, int $org, int $provider, bool $ipam): void
        {
            $rows = ['ipsec' => [], 'wireguard' => []];
            $attachments = $lanAddresses = $interfaces = [];
            $address = $ipam ? 'ipaddress_id' : 'address';
            $endpoint = $ipam ? 'public_endpoint_id' : 'public_endpoint';
            foreach ($gateways as $gateway) {
                $key = $gateway['key'];
                $cloud = $gateway['cloud'];
                $rows[$gateway['protocol']][] = $gateway['fields'] + [
                    'primary_key' => $key, 'cloud_id' => $cloud, 'org_id' => $org,
                    'provider_resource_id' => $gateway['id'],
                    $endpoint => $gateway['endpoint'],
                ];
                foreach ($gateway['attachments'] as $lan => $hosts) {
                    $attachments[] = ['primary_key' => "$key/$lan", 'vpn_gateway_id' => $key, 'cloud_lan_id' => (string) $lan];
                    foreach ($hosts as $ip => $prefix) {
                        $lanAddresses[] = ['primary_key' => "$key/$lan/$ip", 'attachment_id' => "$key/$lan",
                            $address => $ip, 'prefix_length' => $prefix];
                    }
                }
                foreach ($gateway['interface'] as $ip => $prefix) {
                    $interfaces[] = ['primary_key' => "$key/$ip", 'vpn_gateway_id' => $key,
                        $address => $ip, 'prefix_length' => $prefix];
                }
            }
            BRIonosVpnIpsecGatewayCollector::configure($rows['ipsec'], "IONOS IPsec gateways - $scope", $org, $provider, $ipam);
            BRIonosVpnWireGuardGatewayCollector::configure($rows['wireguard'], "IONOS WireGuard gateways - $scope", $org, $provider, $ipam);
            BRIonosVpnLanCollector::configure($attachments, "IONOS VPN LAN attachments - $scope", $org, $provider, $ipam);
            BRIonosVpnLanAddressCollector::configure($lanAddresses, "IONOS VPN LAN addresses - $scope", $org, $provider, $ipam);
            BRIonosVpnInterfaceAddressCollector::configure($interfaces, "IONOS VPN interface addresses - $scope", $org, $provider, $ipam);
        }

        /** Signal partial coverage after the last enabled VPN source has submitted the valid scopes. */
        public static function reportErrorsAfter(string $lastCollector, array $errors): void
        {
            self::$lastCollector = $lastCollector;
            self::$errors = $errors;
        }

        /** Keep the failed run visible to the Base after independent sources have run. */
        public static function checkErrors(string $collector): void
        {
            if ($collector === self::$lastCollector) {
                $errors = array_merge(self::$errors, VpnTargetScopes::errors());
                if ($errors !== []) {
                    throw new RuntimeException(implode("\n", $errors));
                }
            }
        }
    }

    /** Resolve parent gateways by their Cloud and provider resource ID. */
    abstract class VpnCollector extends NetworkInventoryCollector
    {
        protected const GATEWAY_CLASS = 'CloudVpnGateway';
        private int $keyColumn;

        /** The optional TeemIP bridge also replaces the public endpoint on the root CI. */
        public function GetSynchroDataSourceDefinitionFile(): string
        {
            if (static::PARENT === 'cloud_id' && self::$ipam) {
                return dirname(__DIR__) . '/json/' . static::DEFINITION . 'TeemIp.json';
            }
            return parent::GetSynchroDataSourceDefinitionFile();
        }

        /** Avoid triggering pending replicas when every scope contributing to this source was rejected. */
        protected function hasRowsToSynchronize(array $rows): bool
        {
            foreach ($rows as $row) {
                if (VpnTargetScopes::acceptsRow($row['primary_key'])) {
                    return true;
                }
            }
            return false;
        }

        /** Skip a rejected scope before attempting any parent or host lookups for the row. */
        protected function ProcessLineBeforeSynchro(&$aLineData, $iLineIndex): void
        {
            if ($iLineIndex === 0) {
                $this->keyColumn = array_flip($aLineData)['primary_key'];
            } else {
                $key = $aLineData[$this->keyColumn];
                if (!VpnTargetScopes::acceptsRow($key)) {
                    throw new IgnoredRowException("Skipping VPN row $key from a rejected collection.");
                }
            }
            parent::ProcessLineBeforeSynchro($aLineData, $iLineIndex);
        }

        /** Resolve each assignment's gateway, LAN and TeemIP address within its hosting VDC. */
        protected function resolveReferences(array &$row, int $cloud, array $path): void
        {
            if (static::PARENT === 'cloud_id') {
                $row['cloud_id'] = $cloud;
                $this->resolveHost($row, $cloud, false, 'public_endpoint_id');
                return;
            }
            $id = $path[1];
            $class = static::GATEWAY_CLASS;
            $gateway = $this->ids["gateway/$cloud/$id"] ??= NetworkLookup::id(
                "SELECT $class WHERE cloud_id = $cloud AND provider_resource_id = '$id'"
            );
            if (static::PARENT === 'attachment_id') {
                $lan = $this->lan($cloud, end($path));
                $row['attachment_id'] = $this->ids["attachment/$gateway/$lan"] ??= NetworkLookup::id(
                    "SELECT CloudVpnGatewayLan WHERE vpn_gateway_id = $gateway AND cloud_lan_id = $lan"
                );
            } else {
                $row['vpn_gateway_id'] = $gateway;
                if (static::IDENTITY === 'cloud_lan_id') {
                    $row['cloud_lan_id'] = $this->lan($cloud, $row['cloud_lan_id']);
                }
            }
            $this->resolveHost($row, $cloud, true);
        }

        /** Complete valid VPN scopes, then report any failure through native Base orchestration. */
        public function Synchronize($iMaxChunkSize = 0): bool
        {
            $result = parent::Synchronize($iMaxChunkSize);
            VpnSources::checkErrors(static::class);
            return $result;
        }
    }
}

namespace {
    use BR\IonosCloud\Collector\VpnCollector;

    /** Native gateway source for IONOS IPsec VPNs. */
    final class BRIonosVpnIpsecGatewayCollector extends VpnCollector
    {
        protected const DEFINITION = 'VpnIpsecGatewayCollector';
        protected const PARENT = 'cloud_id';
        protected const IDENTITY = 'provider_resource_id';
    }

    /** Native gateway source for IONOS WireGuard VPNs. */
    final class BRIonosVpnWireGuardGatewayCollector extends VpnCollector
    {
        protected const DEFINITION = 'VpnWireGuardGatewayCollector';
        protected const PARENT = 'cloud_id';
        protected const IDENTITY = 'provider_resource_id';

        /** The SQL integer column requires a null marker when IONOS supplies no listening port. */
        public function AttributeIsNullified($sAttCode): bool
        {
            return $sAttCode === 'listen_port' || parent::AttributeIsNullified($sAttCode);
        }
    }

    /** Native gateway-to-LAN attachment source. */
    final class BRIonosVpnLanCollector extends VpnCollector
    {
        protected const DEFINITION = 'VpnLanCollector';
        protected const PARENT = 'vpn_gateway_id';
        protected const IDENTITY = 'cloud_lan_id';
    }

    /** Native VPN LAN address and prefix source. */
    final class BRIonosVpnLanAddressCollector extends VpnCollector
    {
        protected const DEFINITION = 'VpnLanAddressCollector';
        protected const PARENT = 'attachment_id';
        protected const IDENTITY = 'address';
    }

    /** Native WireGuard interface address and prefix source. */
    final class BRIonosVpnInterfaceAddressCollector extends VpnCollector
    {
        protected const DEFINITION = 'VpnInterfaceAddressCollector';
        protected const GATEWAY_CLASS = 'CloudWireGuardGateway';
        protected const PARENT = 'vpn_gateway_id';
        protected const IDENTITY = 'address';
    }
}
