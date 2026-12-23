<?php

/**
 * Verify the files and metadata shipped with the collector.
 *
 * @copyright   Copyright (C) 2026 Björn Rudner
 * @license     https://www.gnu.org/licenses/gpl-3.0.en.html
 */

declare(strict_types=1);

namespace BR\IonosCloud\Collector\Tests\Unit\Packaging;

use FilesystemIterator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

require_once __DIR__.'/../../../../scripts/prepare-release.php';

/**
 * Verify the files and metadata shipped with the collector.
 *
 * @since 0.3.0
 */
final class CollectorPackageTest extends TestCase
{
    private const ROOT = __DIR__.'/../../../..';

    /**
     * The published version must use the release script's canonical format.
     *
     * @throws \PHPUnit\Framework\ExpectationFailedException If the result differs from the expected value.
     * @throws \RuntimeException If the fixture is invalid.
     */
    public function testProjectVersionIsValid(): void
    {
        $contents = file_get_contents(self::ROOT.'/VERSION') ?: throw new \RuntimeException('Missing input.');
        $version = trim($contents);
        self::assertSame($version, ValidateVersion($version));
        self::assertSame($version, ReleaseBranchVersion("release/$version"));
    }

    /**
     * Both deployment templates must expose the same settings and ship empty credentials.
     *
     * @throws \PHPUnit\Framework\ExpectationFailedException If the result differs from the expected value.
     */
    public function testParameterTemplatesMatchAndContainEmptyCredentials(): void
    {
        $settings = [];
        foreach (['collectors/params.distrib.xml', 'conf/params.example.xml'] as $path) {
            $template = simplexml_load_file(self::ROOT.'/'.$path, options: LIBXML_NONET);
            self::assertNotFalse($template, $path);
            self::assertSame('parameters', $template->getName(), $path);
            self::assertSame('604800', (string) $template->json_placeholders->full_load_interval);
            self::assertSame('array', (string) $template->db_software_vendor_mapping['type']);
            self::assertSame(
                [
                    '/^MariaDB$/MariaDB',
                    '/^PostgreSQL$/PostgreSQL Global Development Group',
                    '/^MongoDB$/MongoDB, Inc.',
                    '/^Valkey$/Valkey'
                ],
                array_map('strval', $template->xpath('db_software_vendor_mapping/pattern') ?: [])
            );
            $ranks = [];
            foreach ($template->collectors_launch_sequence->collector as $stage) {
                self::assertSame('yes', (string) $stage->enable);
                $ranks[(string) $stage->name] = (int) $stage->rank;
            }
            self::assertSame([
                'BRIonosVdcIpv6BlockCollector' => 0,
                'BRIonosVdcCollector' => 1,
                'BRIonosPrivateCrossConnectCollector' => 2,
                'BRIonosLanCollector' => 3, 'BRIonosVdcIpv6AllocationCollector' => 4,
                'BRIonosOSFamilyCollector' => 5, 'BRIonosOSVersionCollector' => 6,
                'BRIonosVmCollector' => 7, 'BRIonosNicCollector' => 8,
                'BRIonosLanIpv4SubnetCollector' => 9, 'BRIonosNatIpv4Collector' => 10,
                'BRIonosNatIpv6Collector' => 11,
                'BRIonosNicIpv4LinkCollector' => 12,
                'BRIonosNicIpv6LinkCollector' => 13,
                'BRIonosBackupUnitCollector' => 14, 'BRIonosBlockVolumeCollector' => 15,
                'BRIonosLanIpv4SubnetLinkCollector' => 16, 'BRIonosLanIpv6SubnetLinkCollector' => 17,
                'BRIonosNatGatewayCollector' => 18, 'BRIonosNatGatewayLanCollector' => 19,
                'BRIonosNatGatewayPublicAddressCollector' => 20, 'BRIonosNatGatewayRuleCollector' => 21,
                'BRIonosNatGatewayLanAddressCollector' => 22,
                'BRIonosNlbCollector' => 23, 'BRIonosNlbListenerAddressCollector' => 24,
                'BRIonosNlbBackendAddressCollector' => 25, 'BRIonosVpnIpsecGatewayCollector' => 26,
                'BRIonosVpnWireGuardGatewayCollector' => 27, 'BRIonosVpnLanCollector' => 28,
                'BRIonosVpnLanAddressCollector' => 29, 'BRIonosVpnInterfaceAddressCollector' => 30,
                'BRIonosDatabaseSoftwareCollector' => 31, 'BRIonosReservedIpv4StatusCollector' => 32,
                'BRIonosMariaDbServiceCollector' => 33, 'BRIonosMariaDbServerCollector' => 34,
                'BRIonosVolumeAttachmentCollector' => 35,
                'BRIonosPostgreSqlServiceCollector' => 36, 'BRIonosPostgreSqlServerCollector' => 37,
                'BRIonosPostgreSqlSchemaCollector' => 39,
                'BRIonosMariaDbSchemaCollector' => 40,
                'BRIonosMongoDbServiceCollector' => 41,
                'BRIonosMongoDbServerCollector' => 42,
                'BRIonosMongoDbSchemaCollector' => 43,
                'BRIonosValkeyServiceCollector' => 44, 'BRIonosValkeyServerCollector' => 45,
                'BRIonosNlbForwardingRuleCollector' => 46, 'BRIonosNlbRuleTargetCollector' => 47,
                'BRIonosClassicLoadBalancerCollector' => 48, 'BRIonosClassicLoadBalancerNicCollector' => 49,
                'BRIonosAlbCollector' => 50,
                'BRIonosAlbListenerAddressCollector' => 51,
                'BRIonosAlbBackendAddressCollector' => 52,
                'BRIonosAlbTargetGroupCollector' => 53,
                'BRIonosAlbForwardingRuleCollector' => 54,
                'BRIonosAlbHttpRuleCollector' => 55,
                'BRIonosAlbTargetGroupMemberCollector' => 56,
                'BRIonosNfsClusterCollector' => 57, 'BRIonosNfsShareCollector' => 58,
                'BRIonosVpnWireGuardPeerCollector' => 59, 'BRIonosVpnIpsecTunnelCollector' => 60,
                'BRIonosSecurityGroupCollector' => 61,
                'BRIonosSecurityGroupRuleCollector' => 62,
                'BRIonosNicFirewallRuleCollector' => 63,
                'BRIonosSecurityGroupVmCollector' => 64,
                'BRIonosSecurityGroupNicCollector' => 65,
                'BRIonosCertificateProviderCollector' => 66,
                'BRIonosCertificateAutomationCollector' => 67,
                'BRIonosCertificateCollector' => 68,
                'BRIonosObjectStorageBucketCollector' => 69, 'BRIonosGpuCollector' => 70,
            ], $ranks);
            $settings[$path] = array_keys((array) $template);
            foreach (['itop_login', 'itop_password', 'itop_token'] as $key) {
                self::assertTrue(isset($template->$key), "$path is missing $key");
                self::assertSame('', (string) $template->$key, "$path contains a value for $key");
            }
        }
        self::assertSame($settings['collectors/params.distrib.xml'], $settings['conf/params.example.xml']);
    }

    /**
     * @return iterable<string, array{string}> Runtime PHP files and synchronization definitions.
     * @throws \UnexpectedValueException If a directory cannot be read.
     * @throws \PHPUnit\Framework\ExpectationFailedException If the result differs from the expected value.
     */
    public static function RuntimeFiles(): iterable
    {
        $root = realpath(self::ROOT.'/collectors');
        self::assertNotFalse($root);
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            if ($file->isFile() && in_array($file->getExtension(), ['php', 'json'], true)) {
                $path = $file->getPathname();
                yield substr($path, strlen($root) + 1) => [$path];
            }
        }
    }

    /**
     * Check each shipped PHP or JSON file without loading the collector runtime.
     *
     * @throws \JsonException If JSON processing fails.
     * @throws \PHPUnit\Framework\Exception If a test assertion cannot be evaluated.
     */
    #[DataProvider('runtimeFiles')]
    public function testRuntimeFileSyntax(string $sPath): void
    {
        if (str_ends_with($sPath, '.json')) {
            $json = file_get_contents($sPath);
            self::assertNotFalse($json);
            self::assertJson($json);
            if (basename($sPath) !== 'resources.json') {
                $definition = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
                self::assertSame('$full_load_interval$', $definition['full_load_periodicity']);
                foreach ($definition['attribute_list'] as $attribute) {
                    if ($attribute['attcode'] === 'provider_resource_id') {
                        self::assertSame('1', $attribute['update']);
                        self::assertSame('master_locked', $attribute['update_policy']);
                    }
                }
            }
            return;
        }
        $log = tmpfile();
        self::assertIsResource($log);
        $process = proc_open([PHP_BINARY, '-l', $sPath], [1 => $log, 2 => $log], $pipes);
        self::assertIsResource($process);
        $status = proc_close($process);
        rewind($log);
        $output = stream_get_contents($log);
        fclose($log);
        self::assertIsString($output);
        self::assertSame(0, $status, $output);
    }
}
