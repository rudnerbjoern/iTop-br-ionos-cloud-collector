<?php

declare(strict_types=1);

namespace BR\IonosCloud\Collector {
    require_once __DIR__ . '/InventorySyncCollector.php';
    require_once __DIR__ . '/VdcResolver.php';

    /** Publish the customer IPv6 blocks reported by IONOS virtual datacenters. */
    abstract class VdcIpv6BlockCollector extends InventorySyncCollector
    {
        /**
         * Stage each observed block once, independently of its Cloud assignments.
         *
         * @param array<string,?string> $allocations VDC UUIDs and their /56 prefixes or explicit withdrawals.
         */
        public static function setContext(array $allocations, string $source, int $org): void
        {
            $rows = [];
            foreach ($allocations as $cidr) {
                if ($cidr === null) {
                    continue;
                }
                [$first, $last] = VdcResolver::ipv6Bounds($cidr);
                // The native TeemIP import attributes reconcile on their compressed SQL representations.
                $first = inet_ntop(inet_pton($first));
                $last = inet_ntop(inet_pton($last));
                $key = $org . '/' . $first . '/56';
                $rows[$key] = ['primary_key' => $key, 'org_id' => $org, 'firstip' => $first,
                    'lastip' => $last, 'name' => $first . '/56'];
            }
            parent::setSnapshot(array_values($rows), $source);
        }

        /** Identify this organization's /56 independently of the name of its existing TeemIP block. */
        protected function replicaKey(array $row): ?string
        {
            return $row['org_id'] . '/' . $row['firstip'] . '/56';
        }

        /** Locate the native source definition in the collector package. */
        public function GetSynchroDataSourceDefinitionFile(): string
        {
            return dirname(__DIR__) . '/json/VdcIpv6BlockCollector.json';
        }
    }
}

namespace {
    /** Native Data Collector Base entry point for VDC IPv6 blocks. */
    final class BRIonosVdcIpv6BlockCollector extends \BR\IonosCloud\Collector\VdcIpv6BlockCollector
    {
    }
}
