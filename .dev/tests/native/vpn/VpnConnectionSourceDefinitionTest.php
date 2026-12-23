<?php

/**
 * Verify gateway-scoped reconciliation, ownership and expiry for both VPN connection sources.
 *
 * @copyright   Copyright (C) 2026 Björn Rudner
 * @license     https://www.gnu.org/licenses/gpl-3.0.en.html
 */

declare(strict_types=1);

namespace BR\IonosCloud\Collector\Tests\Unit\Vpn;

use BR\IonosCloud\Collector\CheckedTargetRead;
use BR\IonosCloud\Collector\ParentScopedCollector;
use BR\IonosCloud\Collector\SourceDefinitions;
use BR\IonosCloud\Collector\Tests\Support\CollectorFiles;
use BR\IonosCloud\Collector\Tests\Support\RestResponse;
use BR\IonosCloud\Collector\VpnTargetScopes;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

require_once __DIR__.'/../../support/CollectorFiles.php';
require_once __DIR__.'/../../support/RestResponse.php';

/**
 * Test source-level ownership, parent coverage and native reconciliation.
 *
 * @since 0.3.0
 */
final class VpnConnectionSourceDefinitionTest extends TestCase
{
    /**
     * Concrete VPN source definitions and their protocol-specific fields.
     *
     * @return array<array-key,mixed>
     */
    public static function Definitions(): array
    {
        return [
            ['VpnWireGuardPeerCollector', 'CloudWireGuardPeer', 'endpoint_port'],
            ['VpnIpsecTunnelCollector', 'CloudIpsecTunnel', 'local_cidrs'],
        ];
    }

    /**
     * Existing parent sources accept good regions; a first import needs complete gateway coverage.
     *
     * @throws \PHPUnit\Framework\ExpectationFailedException If the result differs from the expected value.
     * @throws \RuntimeException If the fixture is invalid.
     */
    #[RunInSeparateProcess]
    public function testParentSourceEligibilityBeforeChildActivationAndWithdrawal(): void
    {
        require_once __DIR__.'/../../support/CollectorBaseStubs.php';
        require_once __DIR__.'/../../../../collectors/src/VpnConnectionCollectors.php';
        $id = '25a9d684-3029-4ad3-bb70-5196ecb9699e';
        $scope = 'org 2 - provider 3';
        $groups = [$id => ['gateway' => ['scope' => 'de-fra/wireguard'], 'rows' => []]];
        $worker = new \BRIonosVpnWireGuardPeerCollector();
        (new \ReflectionProperty(ParentScopedCollector::class, 'sParentId'))->setValue($worker, $id);
        $accepts = new \ReflectionMethod($worker, 'hasRowsToSynchronize');

        SourceDefinitions::Load(new CheckedTargetRead(static fn () => [
            'code' => 0, 'message' => 'Found: 0', 'objects' => null,
        ]), $scope);
        $worker::SetGroups($groups, $scope);
        VpnTargetScopes::Configure([], 2, 3, false, false, [], ['wireguard' => true]);
        self::assertFalse($accepts->invoke($worker, [['vpn_gateway_id' => $id]]));
        self::assertFalse($accepts->invoke($worker, []));
        VpnTargetScopes::Configure([], 2, 3, false, false, []);
        self::assertTrue($accepts->invoke($worker, []));

        SourceDefinitions::Load(
            new CheckedTargetRead(
                static fn () =>
                    RestResponse::One(
                        'SynchroDataSource',
                        1,
                        ['name' => "IONOS WireGuard gateways - $scope"]
                    ) + ['message' => 'Found: 1']
            ),
            $scope
        );
        $worker::SetGroups($groups, $scope);
        VpnTargetScopes::Configure([], 2, 3, false, false, [], ['wireguard' => true]);
        self::assertTrue($accepts->invoke($worker, []));
    }

    /**
     * The gateway and child UUID identify a connection without local destination IDs.
     *
     * @throws \PHPUnit\Framework\ExpectationFailedException If the result differs from the expected value.
     * @throws \JsonException If JSON processing fails.
     * @throws \RuntimeException If the fixture is invalid.
     */
    #[DataProvider('definitions')]
    public function testNativeDefinition(string $sSource, string $sClass, string $sSpecific): void
    {
        $definition = CollectorFiles::Source($sSource);
        self::assertSame($sClass, $definition['scope_class']);
        self::assertSame('use_attributes', $definition['reconciliation_policy']);
        self::assertSame('error', $definition['action_on_multiple']);
        self::assertSame('delete', $definition['delete_policy']);

        $fields = array_column($definition['attribute_list'], null, 'attcode');
        self::assertEqualsCanonicalizing(['vpn_gateway_id', 'provider_resource_id', 'name', 'description',
            'endpoint_host', 'remote_cidrs', $sSpecific], array_keys($fields));
        self::assertSame('SynchroAttExtKey', $fields['vpn_gateway_id']['finalclass']);
        self::assertSame('provider_resource_id', $fields['vpn_gateway_id']['reconciliation_attcode']);
        foreach ($fields as $code => $field) {
            self::assertSame('1', $field['update']);
            self::assertSame(
                in_array($code, ['vpn_gateway_id', 'provider_resource_id'], true) ? '1' : '0',
                $field['reconcile']
            );
            self::assertSame($code === 'description' ? 'write_if_empty' : 'master_locked', $field['update_policy']);
        }
    }
}
