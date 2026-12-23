<?php

/**
 * Check VDC IPv6 allocation evidence, reconciliation and native withdrawal.
 *
 * @copyright   Copyright (C) 2026 Björn Rudner
 * @license     https://www.gnu.org/licenses/gpl-3.0.en.html
 */

declare(strict_types=1);

namespace BR\IonosCloud\Collector\Tests\Unit\Ipam;

use BR\IonosCloud\Collector\Tests\Support\CollectorFiles;
use BR\IonosCloud\Collector\VdcSync;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

require_once __DIR__.'/../../../../collectors/src/VdcSync.php';
require_once __DIR__.'/../../support/CollectorFiles.php';

/**
 * Check VDC IPv6 allocation evidence, reconciliation and native withdrawal.
 *
 * @since 0.3.0
 */
final class VdcIpv6AllocationTest extends TestCase
{
    private const UUID = '1b376ba8-5f5d-40bf-a82b-dfb9eefa0561';
    private const ITEM = ['id' => self::UUID, 'attributes' => []];

    /** Synthetic iTop 3.3 HTML statistics from a complete allocation import. */
    private const ALLOCATION_SUMMARY = <<<'HTML'
        <div>#Data Source: 42<br/>
          #Data Lines: 1<br/>
          #Issues (before synchro): 0<br/>
          #Replicas touched since last synchro: 1<br/>
          #Objects reconciliation errors: 0<br/>
          #Replica disappeared, no action taken: 0<br/>
        </div>
        HTML;

    /**
     * Read the native count of seen replicas across HTML indentation and line endings.
     *
     * @throws \PHPUnit\Framework\ExpectationFailedException If the result differs from the expected value.
     * @throws \RuntimeException If the fixture is invalid.
     */
    public function testReadIndentedAllocationStatistics(): void
    {
        self::assertSame(1, VdcSync::FullLoadRowsSeen(self::ALLOCATION_SUMMARY, 42, 1));
        $windows = str_replace("\n", "\r\n", self::ALLOCATION_SUMMARY);
        self::assertSame(1, VdcSync::FullLoadRowsSeen($windows, 42, 1));
        $withdrawal = str_replace('Data Lines: 1', 'Data Lines: 0', self::ALLOCATION_SUMMARY);
        self::assertSame(1, VdcSync::FullLoadRowsSeen($withdrawal, 42, 0));
    }

    /** @return iterable<string,array{string,int,int}> Unconfirmed results cannot trigger a successful retirement. */
    public static function UnconfirmedAllocationSummaries(): iterable
    {
        yield 'missing response' => ['', 42, 1];
        yield 'wrong source' => [self::ALLOCATION_SUMMARY, 4, 1];
        yield 'wrong row count' => [self::ALLOCATION_SUMMARY, 42, 0];
        yield 'incomplete execution' => [str_replace('#Replica disappeared', '', self::ALLOCATION_SUMMARY), 42, 1];
        yield 'native failure' => [self::ALLOCATION_SUMMARY.'<p>ERROR: synchronization failed</p>', 42, 1];
    }

    /**
     * Reject incomplete or failed results before reporting a VDC's native import as complete.
     *
     * @throws \RuntimeException If the fixture is invalid.
     */
    #[DataProvider('unconfirmedAllocationSummaries')]
    public function testRejectUnconfirmedAllocationSummary(string $sResponse, int $iSource, int $iRows): void
    {
        $this->expectException(RuntimeException::class);
        VdcSync::FullLoadRowsSeen($sResponse, $iSource, $iRows);
    }

    /**
     * iTop reconciles the exact link pair and owns retirement through its native replicas.
     *
     * @throws \PHPUnit\Framework\ExpectationFailedException If the result differs from the expected value.
     * @throws \JsonException If JSON processing fails.
     * @throws \RuntimeException If the fixture is invalid.
     */
    public function testAllocationSourceReconcilesBothLinkEnds(): void
    {
        $definition = CollectorFiles::Source('VdcIpv6AllocationCollector');
        self::assertSame('lnkCloudToIPObject', $definition['scope_class']);
        self::assertSame('use_attributes', $definition['reconciliation_policy']);
        self::assertSame('create', $definition['action_on_zero']);
        self::assertSame('update', $definition['action_on_one']);
        self::assertSame('error', $definition['action_on_multiple']);
        self::assertSame('delete', $definition['delete_policy']);
        $fields = array_column($definition['attribute_list'], null, 'attcode');
        self::assertEqualsCanonicalizing(['cloud_id', 'ipobject_id'], array_keys($fields));
        foreach ($fields as $field) {
            self::assertSame('SynchroAttExtKey', $field['finalclass']);
            self::assertSame('1', $field['reconcile']);
            self::assertSame('write_if_empty', $field['update_policy']);
        }
    }

    /**
     * Unobserved IPv6 properties cannot cause an implicit allocation release.
     *
     * @throws \RuntimeException If the fixture is invalid.
     */
    public function testMissingPrefixIsRejected(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('omitted its IPv6 allocation');
        VdcSync::Ipv6Allocations([self::ITEM]);
    }

    /**
     * Explicit null releases the allocation for this VDC.
     *
     * @throws \PHPUnit\Framework\ExpectationFailedException If the result differs from the expected value.
     * @throws \RuntimeException If the fixture is invalid.
     */
    public function testExplicitNullReleasesTheAllocation(): void
    {
        $item = self::ITEM;
        $item['attributes']['ipv6CidrBlock'] = null;
        self::assertSame([self::UUID => null], VdcSync::Ipv6Allocations([$item]));
    }

    /**
     * First imports can stage a canonical prefix before a target block exists.
     *
     * @throws \PHPUnit\Framework\ExpectationFailedException If the result differs from the expected value.
     * @throws \RuntimeException If the fixture is invalid.
     */
    public function testReportedPrefixNeedsNoTargetLookup(): void
    {
        $item = self::ITEM;
        $item['attributes']['ipv6CidrBlock'] = '2001:0DB8:0000::/56';
        self::assertSame([self::UUID => '2001:db8::/56'], VdcSync::Ipv6Allocations([$item]));
    }

    /**
     * Reject a misaligned allocation before initializing native sources.
     *
     * @throws \RuntimeException If the fixture is invalid.
     */
    public function testRejectsPrefixWithHostBits(): void
    {
        $item = self::ITEM;
        $item['attributes']['ipv6CidrBlock'] = '2001:db8::1/56';
        $this->expectExceptionMessage('contains host bits');
        VdcSync::Ipv6Allocations([$item]);
    }
}
