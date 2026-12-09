# Collector checks

The default installed `vdc-sync.php` fixture exercises NIC imports through the
packaged Base entry point in Bare and Bridge. It verifies native placement,
the native Bare IPv4 field and TeemIP address links, source ownership, partial-read
protection and withdrawal. Use `-Variant Both -NicOnly` to run this scenario
after provisioning its prerequisites. The Bridge fixture also supplies synthetic REST responses for a
failed or partial read, duplicate host results and a module inventory without
IPv6 Management. The compiled Bridge target retains IPv6 Management.

Use `-Variant Both -SourceLifecycleOnly` to enable the distributed launch sequence against synthetic endpoints for all supported products. The fixture compares the complete source set across first use, replay, incomplete coverage, expiry, manual deletion and reappearance. It also checks configuration-only updates of existing sources scoped to a cluster or VDC.

Use `-Variant Both -NfsOnly` to run the regional NFS fixture through the Base CLI. It checks equal share names on two clusters, scoped LANs, IPv4 and IPv6 endpoints, GiB normalization, optional quotas, share renames, an interrupted second page and native expiry on Bare and Bridge.

Use `-Variant Both -SubnetOnly` to check LAN IPv4 subnet synchronization in iTop. The fixture links an operator-managed block between runs, checks stable LAN and subnet IDs, and verifies that ambiguous blocks or incomplete reads preserve existing subnets. It also checks shared IPv4 subnets with a confirmed Private Cross Connect, preservation of links on conflict, reciprocal LAN/subnet membership, expiry of source-created links and retention of manual links and subnets. Bare verifies LAN import without a TeemIP subnet source.

Use `-Variant Both -ReservationOnly` for the reserved public IPv4 fixture. Add `-NicOnly` to run the existing NIC link scenarios in the same installations. Bare checks that synchronization skips the reservations endpoint. Bridge exercises paginated inventory, reuse of hosts, occupancy changes, replay and a failed page.

The NIC link fixture checks the IPv4 and IPv6 staging rows and source attributes, ambiguous endpoints and replay after a MAC change. Expected results are defined in the [shared architecture quality scenarios](https://github.com/rudnerbjoern/iTop-br-cloud-datamodel/blob/main/docs/architecture/adoc/10_quality_requirements.adoc).

From the repository root, run `composer install` with PHP 8.3, then
`composer test` to run the offline PHPUnit suite. To run a single test class,
use `composer test -- --filter VdcMappingTest`. The existing
`php tests/run.php` entry point also runs this suite.
Synthetic fixtures cover numeric and opaque pagination, duplicate resources,
missing permissions, empty results, partial parents, native VDC relationship
checks and IPv4/IPv6 observations. Tests also validate release increments, the
distributed XML and the syntax of collector PHP and JSON files.

The [Docker integration test](base-integration.md) runs Combodo's actual PHP
entry point against a local HTTPS fixture.

For end-to-end Cloud network imports using the real Base and disposable iTop 3.3,
run `tests/Invoke-VdcSyncIntegration.ps1 -BasePath <extracted-base-directory>`
from PowerShell. The runner reads the model extensions from the sibling
`iTop-br-cloud-datamodel` and `iTop-br-ionos-cloud-datamodel` repositories.
Use `-CloudDatamodelPath` and `-DatamodelPath` to override their paths.
It tests the generic model and the IONOS add-on in four combinations with
and without TeemIP, using synthetic VDCs, overlapping IDs and test credentials.
The IPv6 allocation scenarios cover prefix changes, explicit release and
preservation of manually assigned IP objects, including a manual link to the exact reported block.
Use `-Variant Both -AllocationOnly` to run the focused allocation scenarios with and without TeemIP.

Use `-Variant Both -MariaDbOnly` to exercise the service, database engine, schema
and direct service endpoint imports against synthetic regional MariaDB v1 and v2 endpoints. It checks
DNS changes, missing values, host placement with TeemIP and partial coverage.
Database fixtures also exercise shared Software entries, upgrades, missing
versions and retention of a manually inactivated database server. Service
lifecycle checks cover partial inventory, replica expiry, a complete empty
inventory and reactivation of the same CI after its UUID returns.
Two clusters report the same initial database. The test verifies independent
identities, adoption of a manually documented schema, and preservation of its
manual rename when the initial name is replayed or omitted.

Use `-Variant Both -ValkeyOnly` to exercise paginated In-Memory DB clusters, primary endpoints on VDC-local LANs, native software and server identity, failed reads, retirement and reactivation.

Use `-Variant Both -MongoDbOnly` to exercise Business and sharded Enterprise clusters, catalog lookup, same-name databases, single-host and multi-host endpoints, pagination failure, retirement and reactivation.

Use `-Variant Both -PostgreSqlOnly` to verify regional PostgreSQL v2 together
with MariaDB. Two clusters report the same database name. The native Base
run checks independent schema and parent IDs, replay, service LANs and host addresses and
preservation of existing schemas when a cluster omits or changes the name.

Use `-Variant Both -AlbOnly` to check application load balancers, listener and HTTP rule order, reusable target groups, address ownership and expiry against the native synchronization interface. The fixture injects interrupted pages and an ambiguous private backend on TeemIP.

Use `-Variant Both -SecurityGroupsOnly` to check separate VM and NIC memberships, group and NIC firewall rule ownership, replay and native expiry after a complete member list. The fixture uses a local API and synthetic resources.

Use `-Variant Both -ClassicLoadBalancerOnly` to check Classic Load Balancer IP and DHCP fields, a NIC moving between balancers, retention after a failed second page, and retirement and reactivation in both installation profiles.

Use `-Variant Both -PccOnly` to check two private LANs with the same local ID in different VDCs, partial evidence, confirmed detaches and native cross-connect retirement and reactivation.

Use `-Variant Bare -LanOnly` to run the LAN lifecycle fixture. It checks
that a failed listing preserves the inventory and that a complete empty
listing retires an expired LAN while retaining its NAT gateway attachment.
When the LAN returns, its original CI and attachment remain linked. The
fixture also checks that a recently seen LAN stays in production and that a
manual LAN keeps its default `implementation` status without acquiring a replica.

The NAT fixtures in [nat-import.php](nat-import.php) create a gateway with
two public addresses and the private host `192.0.2.33/25` on LAN 1. Repeated
imports check native replica keys, adoption of a matching reservation, renames,
stable host identities after changes to provider CIDRs, and retention of unrelated manual assignments. With TeemIP,
they also check creation and reuse of scoped IPv4 and IPv6 hosts. A denied
NAT list must leave the previous inventory intact. A complete empty list
retains gateways and assignments according to the native source policy.
Use `-Variant Both -NatOnly` to run the focused integration in both modes, including the native rule source, scoped translation references, CIDR filters and optional destination ports.

Use `composer test -- --filter Nat` for focused offline checks of NAT
inventory validation, IP preparation and NAT assignment reconciliation with both models.

The [VM fixture](vm-import.php) runs the real Base command against native
synchronization sources. It checks initial adoption and creation, stable scoped
source keys, rename, existing relationships and omitted metrics. An incomplete
VDC listing also prevents a pending replica from changing its VM. Duplicate
source names and ambiguous target reservations each have a failure case.
Use `-Variant Bridge -VmOnly` or `-Variant Bare -VmOnly` to run this fixture
after its Cloud prerequisites.

The same [network load balancer fixture](nlb-import.php) runs in the `Bare`
and `Bridge` variants. It checks adoption of existing CIs, independent replicas
for identical load balancer IDs in two VDCs, LAN roles, renames, changes to provider CIDRs
and retention of omitted assignments and unrelated manual rows. A failed fetch
must preserve both VDC inventories. With TeemIP, it exercises IPv4 and IPv6
hosts and a public address shared with a NAT gateway.
The forwarding-rule scenarios verify listener assignment reuse, shared backend endpoints, weight zero, native withdrawal after expiry, incomplete target evidence and retention of IPAM records.
Use `-Variant Both -NlbOnly` for the load balancer fixture. Add `-NatOnly` to
run the NAT fixture in the same installations. Use `composer test -- --filter Nlb`
for offline checks.

The [VPN fixture](vpn-import.php) runs the regional HTTPS lists against the
installed iTop target in the same two variants. It checks the IPsec and WireGuard
source classes, reservation adoption, public endpoints, LAN-side hosts,
WireGuard interface addresses and VDC-scoped replica keys. Repeated
imports exercise regional and protocol failures, a rename and retention of missing and manual entries. It simulates a second-page failure and
an unresolved LAN while a complete list for the other protocol reconciles.
The fixture also exercises both native gateway connection sources, stable identity after a peer rename, retention after a failed second page and withdrawal on an independently verified empty list.
Use `-Variant Both -VpnOnly` for both Docker targets, and `composer test -- --filter Vpn` for focused offline checks.

## NAT model upgrade

The [NAT upgrade fixture](nat-upgrade.php) is opt-in for a disposable runner
that copies runtime modules into a writable installation. Build a separate
test package using the pre-VPN generic and IONOS model snapshots and pre-VPN
collector runtime. Keep the current `vdc-sync.php` and `nat-upgrade.php`
together in the test package as `integration.php` and `nat-upgrade.php`.
Include the normal Base and bridge-mode inputs. From the candidate revisions,
copy the three model module directories and `collectors` into
`.dev/tests/nat-upgrade-inputs/`. Run the test package in both `Bare` and
`Bridge`. The fixture imports NAT using the baseline collector, takes an
identity and reference snapshot, installs the candidate modules through unattended
iTop Setup, and checks the snapshot in a new process before and after
rerunning NAT with the candidate collector.

The standard locally bind-mounted module paths are read-only. Use the
copy-based test runner for the upgrade fixture so it can replace only the
disposable installation's module files.
