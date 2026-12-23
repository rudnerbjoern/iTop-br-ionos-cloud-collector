<?php

/**
 * Publish the customer IPv6 blocks reported by IONOS virtual datacenters.
 *
 * @copyright   Copyright (C) 2026 Björn Rudner
 * @license     https://www.gnu.org/licenses/gpl-3.0.en.html
 */

declare(strict_types=1);

namespace BR\IonosCloud\Collector {
    require_once __DIR__.'/InventorySyncCollector.php';
    require_once __DIR__.'/VdcResolver.php';

    /**
     * Publish the customer IPv6 blocks reported by IONOS virtual datacenters.
     *
     * Responsibilities:
     *  - Stage each observed customer IPv6 block once for the configured organization.
     *
     * Notes:
     *  - The block's identity is independent of its display name and its VDC assignments.
     *
     * @since 0.3.0
     */
    abstract class VdcIpv6BlockCollector extends InventorySyncCollector
    {
        /**
         * Stage each observed block once, independently of its Cloud assignments.
         *
         * @param array<string,?string> $aAllocations VDC UUIDs and their /56 prefixes or explicit withdrawals.
         * @param string $sSource Full native source name for the IPv6 block inventory.
         * @param int $iOrg iTop ID of the organization owning the observed IPv6 blocks.
         * @return void
         * @throws \RuntimeException If the source name is invalid or a reported prefix is not an aligned IPv6 /56.
         */
        public static function SetContext(array $aAllocations, string $sSource, int $iOrg): void
        {
            $rows = [];
            foreach ($aAllocations as $cidr) {
                if ($cidr === null) {
                    continue;
                }
                [$first, $last] = VdcResolver::Ipv6Bounds($cidr);
                // The native TeemIP import attributes reconcile on their compressed SQL representations.
                $first = VdcResolver::CompressIpv6($first);
                $last = VdcResolver::CompressIpv6($last);
                $key = $iOrg.'/'.$first.'/56';
                $rows[$key] = ['primary_key' => $key, 'org_id' => $iOrg, 'firstip' => $first,
                    'lastip' => $last, 'name' => $first.'/56'];
            }
            parent::SetSnapshot(array_values($rows), $sSource);
        }

        /**
         * Identify this organization's /56 independently of the name of its existing TeemIP block.
         *
         * @param array<array-key, mixed> $aRow IPv6 block row containing the organization ID and first address.
         * @return string Organization, first address and prefix length that identify the observed block.
         */
        protected function ReplicaKey(array $aRow): ?string
        {
            return $aRow['org_id'].'/'.$aRow['firstip'].'/56';
        }

        /**
         * Locate the native source definition in the collector package.
         *
         * @return string Absolute path to the TeemIP IPv6 block source definition.
         */
        public function GetSynchroDataSourceDefinitionFile(): string
        {
            return dirname(__DIR__).'/json/VdcIpv6BlockCollector.json';
        }
    }
}

namespace {
    /**
     * Native Data Collector Base entry point for VDC IPv6 blocks.
     *
     * Responsibilities:
     *  - Expose the IPv6 block source to Combodo Base.
     *
     * Notes:
     *  - Its parent stages the blocks before the separate VDC allocation phase.
     *
     * @since 0.3.0
     */
    final class BRIonosVdcIpv6BlockCollector extends \BR\IonosCloud\Collector\VdcIpv6BlockCollector
    {
    }
}
