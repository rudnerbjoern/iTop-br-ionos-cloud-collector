<?php

declare(strict_types=1);

namespace BR\IonosCloud\Collector {
    use BRIonosNatGatewayCollector;
    use BRIonosNatGatewayLanAddressCollector;
    use BRIonosNatGatewayLanCollector;
    use BRIonosNatGatewayPublicAddressCollector;

    require_once __DIR__ . '/NetworkInventoryCollector.php';

    /** Project authoritative IONOS gateway trees into four native synchronization sources. */
    final class NatSources
    {
        /** Prepare the source contexts, including empty contexts for Base configuration-only runs. */
        public static function setContext(array $gateways, string $scope, int $org, int $provider, bool $ipam): void
        {
            $gatewayRows = $attachments = $private = $public = [];
            $addressField = $ipam ? 'ipaddress_id' : 'address';
            foreach ($gateways as $gateway) {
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
                    foreach ($lan['addresses'] as $address) {
                        $host = $address['address'];
                        $private[] = ['primary_key' => "$attachmentKey/$host", 'attachment_id' => $attachmentKey,
                            $addressField => $host, 'prefix_length' => $address['prefix_length']];
                    }
                }
            }
            BRIonosNatGatewayCollector::configure($gatewayRows, "IONOS NAT gateways - $scope", $org, $provider, $ipam);
            BRIonosNatGatewayLanCollector::configure($attachments, "IONOS NAT LAN attachments - $scope", $org, $provider, $ipam);
            BRIonosNatGatewayLanAddressCollector::configure($private, "IONOS NAT LAN addresses - $scope", $org, $provider, $ipam);
            BRIonosNatGatewayPublicAddressCollector::configure($public, "IONOS NAT public addresses - $scope", $org, $provider, $ipam);
        }
    }

    /** Resolve the upstream references specific to NAT gateways and their attachments. */
    abstract class NatCollector extends NetworkInventoryCollector
    {
        /** Resolve the gateway, LAN, attachment and host used by this NAT row. */
        protected function resolveReferences(array &$row, int $cloud, array $path): void
        {
            if (static::PARENT === 'cloud_id') {
                $row['cloud_id'] = $cloud;
                return;
            }
            $gateway = $this->resource('CloudNatGateway', $cloud, $path[1]);
            $row[static::PARENT] = $gateway;
            if (static::IDENTITY === 'cloud_lan_id') {
                $row['cloud_lan_id'] = $this->lan($cloud, $row['cloud_lan_id']);
            } elseif (static::PARENT === 'attachment_id') {
                $lan = $this->lan($cloud, $path[2]);
                $row['attachment_id'] = $this->ids["attachment/$gateway/$lan"] ??= NetworkLookup::id(
                    "SELECT CloudNatGatewayLan WHERE nat_gateway_id = $gateway AND cloud_lan_id = $lan"
                );
            }
            $this->resolveHost($row, $cloud, static::PARENT === 'attachment_id');
        }
    }
}

namespace {
    use BR\IonosCloud\Collector\NatCollector;

    /** Stage the NAT gateway's provider identity, owning Cloud and display name. */
    final class BRIonosNatGatewayCollector extends NatCollector
    {
        protected const DEFINITION = 'NatGatewayCollector';
        protected const PARENT = 'cloud_id';
        protected const IDENTITY = 'provider_resource_id';
    }

    /** Stage each link from a gateway to one of its private Cloud LANs. */
    final class BRIonosNatGatewayLanCollector extends NatCollector
    {
        protected const DEFINITION = 'NatGatewayLanCollector';
        protected const PARENT = 'nat_gateway_id';
        protected const IDENTITY = 'cloud_lan_id';
    }

    /** Stage the addresses and reported prefix lengths for a gateway's LAN attachment. */
    final class BRIonosNatGatewayLanAddressCollector extends NatCollector
    {
        protected const DEFINITION = 'NatGatewayLanAddressCollector';
        protected const PARENT = 'attachment_id';
        protected const IDENTITY = 'address';
    }

    /** Stage the gateway's public addresses. */
    final class BRIonosNatGatewayPublicAddressCollector extends NatCollector
    {
        protected const DEFINITION = 'NatGatewayPublicAddressCollector';
        protected const PARENT = 'nat_gateway_id';
        protected const IDENTITY = 'address';
    }
}
