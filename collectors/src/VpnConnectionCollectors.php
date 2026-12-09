<?php

/**
 * Synchronize the verified peers and tunnels of individual IONOS VPN gateways.
 *
 * @copyright   Copyright (C) 2026 Björn Rudner
 * @license     https://www.gnu.org/licenses/gpl-3.0.en.html
 */

declare(strict_types=1);

namespace BR\IonosCloud\Collector {
    require_once __DIR__ . '/ParentScopedCollector.php';
    require_once __DIR__ . '/VpnCollectors.php';

    /**
     * Native synchronization of protocol-specific VPN connections under their gateways.
     *
     * Responsibilities:
     *  - Bind complete per-gateway lists and retain the regional parent coverage.
     *  - Validate compound replica keys while passing the gateway UUID to native reconciliation.
     *
     * Notes:
     *  - Each gateway has an independent source and CSV directory.
     */
    abstract class VpnConnectionCollector extends ParentScopedCollector
    {
        /** @var array<class-string,array<string,string>> Regional parent collection by class and gateway UUID. */
        private static array $regions = [];
        /** @var array<class-string,bool> Whether the gateway source existed at discovery time. */
        private static array $existingParents = [];

        /**
         * Accept verified lists for a single protocol, including empty lists.
         *
         * @param array<string,array{gateway:array,rows:list<array>}> $groups Complete groups by gateway UUID.
         * @param string $scope Customer and provider scope appended to native source names.
         * @return void
         */
        public static function setGroups(array $groups, string $scope): void
        {
            $rows = $regions = [];
            foreach ($groups as $uuid => $group) {
                $rows[$uuid] = $group['rows'];
                $regions[$uuid] = $group['gateway']['scope'];
            }
            self::$regions[static::class] = $regions;
            self::$existingParents[static::class] = SourceDefinitions::exists(VpnSources::gatewaySourceName(static::PROTOCOL, $scope));
            parent::bindParents($rows, $scope);
        }

        /**
         * Verify the child belongs to this source's parent and reproduce its native replica key.
         *
         * @param array<string,mixed> $row Validated source fields.
         * @return string|null Gateway and child UUIDs separated by a slash, or null for an invalid identity.
         */
        protected function replicaKey(array $row): ?string
        {
            $child = VmInventory::uuid($row['provider_resource_id']);
            return $row['vpn_gateway_id'] === $this->parentId && $child !== null
                ? $this->parentId . '/' . $child : null;
        }

        /**
         * Withhold new rows and empty loads if the parent gateway scope failed target validation.
         *
         * @param array $rows Complete snapshot for this gateway, possibly empty.
         * @return bool Whether the parent scope is eligible after the gateway synchronization.
         */
        protected function hasRowsToSynchronize(array $rows): bool
        {
            return VpnTargetScopes::accepts(self::$regions[static::class][$this->parentId])
                && (self::$existingParents[static::class] || VpnTargetScopes::complete(static::PROTOCOL));
        }

        /**
         * Use one native definition for every gateway of this protocol.
         *
         * @return string Path to the packaged native source definition.
         */
        public function GetSynchroDataSourceDefinitionFile(): string
        {
            return dirname(__DIR__) . '/json/' . static::DEFINITION . '.json';
        }
    }
}

namespace {
    use BR\IonosCloud\Collector\VpnConnectionCollector;

    /**
     * Native WireGuard peer source for one gateway.
     *
     * Responsibilities:
     *  - Synchronize a peer's endpoint and allowed prefixes.
     *
     * Notes:
     *  - Native reconciliation resolves each gateway by its provider resource ID.
     */
    final class BRIonosVpnWireGuardPeerCollector extends VpnConnectionCollector
    {
        protected const PROTOCOL = 'wireguard';
        protected const SOURCE_LABEL = 'IONOS WireGuard peers';
        protected const DATA_DIRECTORY = 'wireguard-peers';
        protected const DEFINITION = 'VpnWireGuardPeerCollector';

        /**
         * Keep an unreported endpoint port unset on first import.
         *
         * @param string $sAttCode Native synchronization attribute code.
         * @return bool Whether Base should emit its null marker for a missing value.
         */
        public function AttributeIsNullified($sAttCode): bool
        {
            return $sAttCode === 'endpoint_port' || parent::AttributeIsNullified($sAttCode);
        }
    }

    /**
     * Native IPsec tunnel source for one gateway.
     *
     * Responsibilities:
     *  - Synchronize the remote endpoint and both local and remote traffic selectors.
     *
     * Notes:
     *  - Gateway configuration and authentication keys are outside the tunnel source.
     */
    final class BRIonosVpnIpsecTunnelCollector extends VpnConnectionCollector
    {
        protected const PROTOCOL = 'ipsec';
        protected const SOURCE_LABEL = 'IONOS IPsec tunnels';
        protected const DATA_DIRECTORY = 'ipsec-tunnels';
        protected const DEFINITION = 'VpnIpsecTunnelCollector';
    }
}
