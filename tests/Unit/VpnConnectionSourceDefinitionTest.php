<?php

/**
 * Verify gateway-scoped reconciliation, ownership and expiry for both VPN connection sources.
 *
 * @copyright   Copyright (C) 2026 Björn Rudner
 * @license     https://www.gnu.org/licenses/gpl-3.0.en.html
 */

declare(strict_types=1);

namespace BR\IonosCloud\Collector\Tests\Unit;

use BR\IonosCloud\Collector\CheckedTargetRead;
use BR\IonosCloud\Collector\ParentScopedCollector;
use BR\IonosCloud\Collector\SourceDefinitions;
use BR\IonosCloud\Collector\Tests\Support\RestResponse;
use BR\IonosCloud\Collector\VpnTargetScopes;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../Support/RestResponse.php';

/** Test source-level ownership, parent coverage and native reconciliation. */
final class VpnConnectionSourceDefinitionTest extends TestCase
{
    /** Concrete VPN source definitions and their protocol-specific fields. */
    public static function definitions(): array
    {
        return [
            ['VpnWireGuardPeerCollector', 'CloudWireGuardPeer', 'endpoint_port'],
            ['VpnIpsecTunnelCollector', 'CloudIpsecTunnel', 'local_cidrs'],
        ];
    }

    /** Existing parent sources accept good regions; a first import needs complete gateway coverage. */
    #[RunInSeparateProcess]
    public function testParentSourceEligibilityBeforeChildActivationAndWithdrawal(): void
    {
        $baseStub = new class {};
        foreach (['Collector', 'Utils', 'LookupTable'] as $name) {
            class_alias($baseStub::class, $name);
        }
        require_once __DIR__ . '/../../collectors/src/VpnConnectionCollectors.php';
        $id = '25a9d684-3029-4ad3-bb70-5196ecb9699e';
        $scope = 'org 2 - provider 3';
        $groups = [$id => ['gateway' => ['scope' => 'de-fra/wireguard'], 'rows' => []]];
        $worker = new \BRIonosVpnWireGuardPeerCollector();
        (new \ReflectionProperty(ParentScopedCollector::class, 'parentId'))->setValue($worker, $id);
        $accepts = new \ReflectionMethod($worker, 'hasRowsToSynchronize');

        SourceDefinitions::load(new CheckedTargetRead(static fn () => [
            'code' => 0, 'message' => 'Found: 0', 'objects' => null,
        ]), $scope);
        $worker::setGroups($groups, $scope);
        VpnTargetScopes::configure([], 2, 3, false, false, [], ['wireguard' => true]);
        self::assertFalse($accepts->invoke($worker, [['vpn_gateway_id' => $id]]));
        self::assertFalse($accepts->invoke($worker, []));
        VpnTargetScopes::configure([], 2, 3, false, false, []);
        self::assertTrue($accepts->invoke($worker, []));

        SourceDefinitions::load(new CheckedTargetRead(static fn () =>
            RestResponse::one('SynchroDataSource', 1, ['name' => "IONOS WireGuard gateways - $scope"]) + ['message' => 'Found: 1']), $scope);
        $worker::setGroups($groups, $scope);
        VpnTargetScopes::configure([], 2, 3, false, false, [], ['wireguard' => true]);
        self::assertTrue($accepts->invoke($worker, []));
    }

    /** The gateway and child UUID identify a connection without local destination IDs. */
    #[DataProvider('definitions')]
    public function testNativeDefinition(string $source, string $class, string $specific): void
    {
        $json = file_get_contents(__DIR__ . "/../../collectors/json/$source.json");
        $definition = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
        self::assertSame($class, $definition['scope_class']);
        self::assertSame('use_attributes', $definition['reconciliation_policy']);
        self::assertSame('error', $definition['action_on_multiple']);
        self::assertSame('delete', $definition['delete_policy']);
        self::assertSame('$full_load_interval$', $definition['full_load_periodicity']);

        $fields = array_column($definition['attribute_list'], null, 'attcode');
        self::assertEqualsCanonicalizing(['vpn_gateway_id', 'provider_resource_id', 'name', 'description',
            'endpoint_host', 'remote_cidrs', $specific], array_keys($fields));
        self::assertSame('SynchroAttExtKey', $fields['vpn_gateway_id']['finalclass']);
        self::assertSame('provider_resource_id', $fields['vpn_gateway_id']['reconciliation_attcode']);
        foreach ($fields as $code => $field) {
            self::assertSame('1', $field['update']);
            self::assertSame(in_array($code, ['vpn_gateway_id', 'provider_resource_id'], true) ? '1' : '0', $field['reconcile']);
            self::assertSame($code === 'description' ? 'write_if_empty' : 'master_locked', $field['update_policy']);
        }
    }
}
