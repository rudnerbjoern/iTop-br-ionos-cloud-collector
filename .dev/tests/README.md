# Collector checks

## Verification

Use PHP CLI, Composer, Bash with curl, unzip and SHA-256 utilities, Node.js with the npm version in [package.json](../../package.json), xmllint and Gitleaks. Check `git config --get core.hooksPath` before using `git config --local core.hooksPath .githooks`. Preserve existing hooks by integrating the staged scan if needed. Run from the repository root.

```bash
composer install
npm ci --include=dev --ignore-scripts
composer provision
composer lint
composer cs:check
composer analyse
composer lint:json
composer test
composer sbom
composer test:sbom
node --test .dev/ci/release.test.mjs
npm run format:json:check
npm run format:xml:check
npm run lint:xml -- collectors/params.distrib.xml conf/params.example.xml phpcs.xml.dist phpunit.xml.dist
npm run validate:xml:xsd -- vendor/squizlabs/php_codesniffer/phpcs.xsd --nonet phpcs.xml.dist
npm run validate:xml:xsd -- vendor/phpunit/phpunit/phpunit.xsd --nonet phpunit.xml.dist
npm run lint:md
npm run lint:spelling
bash .dev/ci/verify.sh audit-composer
bash .dev/ci/verify.sh audit-npm
bash .dev/ci/verify.sh secrets
```

Use PHP 8.3 with cURL, DOM, mbstring and SimpleXML. `composer provision` verifies the digest of Base 1.5.1 and assembles `.dev/runtime/` from the clean `.dev/collector-base/` and local sources. Run it again after changing the source. The optional argument `composer provision -- path/to/base.zip` checks a local copy against the same digest. Keep instance credentials in the private runtime configuration.

The commands above verify formatting without rewriting source files. Use `composer cs:fix` or `npm run format:json` for deliberate edits. The locked Prettier XML plugin handles XML formatting. Run `composer test:coverage` with a coverage driver when coverage is needed.

## Pull request SBOM

For each pull request, the [CI workflow](../../.github/workflows/ci.yml) runs
`composer test:sbom` against the proposed merge commit. Download `pr-sbom` from
the workflow run to inspect `pr-sbom.cdx.json`. It contains the validated
CycloneDX 1.7 inventory for the package built from that commit. A failed
check or missing inventory blocks the PR checks. The release workflow
generates its own inventory from the exact release ZIP.

## Request labels

The [PR labeler](../../.github/workflows/pr-labeler.yml) reads branch metadata for PRs targeting `main`. It never checks out PR code. It requires an Actions policy permitting `pull_request_target` with `pull-requests: write`. Preserve existing labels and skip missing labels or unmatched prefixes.

| Source branch | Existing label | Generated release section |
| --- | --- | --- |
| `feat/*` | `enhancement` | New features |
| `fix/*` | `bug` | Bug fixes |
| `doc/*` | `documentation` | Documentation |

[GitHub release categories](../../.github/release.yml) group remaining changes under maintenance. Labels have no effect on release eligibility.

## Native and installed tests

`composer test:integration` invokes the combined PowerShell acceptance described below. It requires PowerShell 7, Docker Desktop, the prepared sibling test environment and both cloud models. Only use the disposable `itop33-tests` project. Run this acceptance locally before authorizing a release merge. The GitHub workflow runs native tests and offline [release checks](../../scripts/README.md) without an installed iTop environment.

The default Composer test command runs the handbook coding rules, native contracts and unit tests with PHPUnit 12.5. Each suite writes its own report under `build/junit/`. The provisioning tests use a synthetic archive in an isolated directory and check that local settings survive refresh and a modified ZIP is rejected. Run `composer test:unit` for release version checks.

Offline Collector scenarios live under `native/`. Each directory is independently runnable.
For example, `php vendor/bin/phpunit .dev/tests/native/storage` runs the storage tests. Look in
`support/` for the shared inventory, source definition and target response fixtures.

Run `php -d extension=pdo_sqlite .dev/tests/diagnostics/address-ownership.php` to check
address ownership across the collector and the TeemIP bridges. Supply the neutral
model repository path as the last argument if it is outside the sibling checkout.
The diagnostic compares the emitted address reference with the bridge field's
selection filter for a shared owner, separate owners and an overlapping private IP.
It uses in-memory SQLite. It does not exercise iTop synchronization or user permissions.
Exit code 2 reports a placement or selection gap. Exit code 0 means every case matched.

Installed-target scenarios are grouped under `integration/` by Compute, Storage, Database, Network, IPAM, LoadBalancing and VPN.
The Base fixtures exercise source lifecycle and the standalone Base entry point. Shared helpers in
`integration/support/` provide the synthetic IONOS service, Base execution and disposable iTop objects.

The regular Docker acceptance uses `-Variant Both`. It installs the neutral and IONOS models
once without TeemIP and once with TeemIP. Each installation runs both extension-owned model
suites and one collector synchronization. It checks the imported VM, LAN, NIC and IPv4
assignment through the native fields of the installed profile. The scenarios below exercise
additional transitions and failures when explicitly requested.

Use `-Variant Both -SourceLifecycleOnly` to enable the distributed launch sequence against synthetic endpoints for all supported products. The fixture compares the complete source set across first use, replay, incomplete coverage, expiry, manual deletion and reappearance. It also checks configuration-only updates of existing sources scoped to a cluster or VDC.

Use `-Variant Both -NfsOnly` to run the regional NFS fixture through the Base CLI. It checks equal share names on two clusters, scoped LANs, IPv4 and IPv6 endpoints, GiB normalization, optional quotas, share renames, an interrupted second page and native expiry on Bare and Bridge.

Use `-Variant Both -SubnetOnly` to check LAN IPv4 subnet synchronization in iTop. The fixture links an operator-managed block between runs, checks stable LAN and subnet IDs, and verifies that ambiguous blocks or incomplete reads preserve existing subnets. It also checks shared IPv4 subnets with a confirmed Private Cross Connect, preservation of links on conflict, reciprocal LAN/subnet membership, expiry of source-created links and retention of manual links and subnets. Bare verifies LAN import without a TeemIP subnet source.

Use `-Variant Both -ReservationOnly` for the reserved public IPv4 fixture. Add `-NicOnly` to run the existing NIC link scenarios in the same installations. Bare checks that synchronization skips the reservations endpoint. Bridge exercises paginated inventory, reuse of hosts, occupancy changes, replay and a failed page.

The NIC link fixture checks the IPv4 and IPv6 staging rows and source attributes, ambiguous endpoints and replay after a MAC change. Expected results are defined in the [shared architecture quality scenarios](https://github.com/rudnerbjoern/iTop-br-cloud-datamodel/blob/main/docs/architecture/adoc/10_quality_requirements.adoc).

From the repository root, run `composer install` with PHP 8.3, then
`composer test` to run the offline PHPUnit suite. To run a single test class,
use `composer test:native -- --filter VdcMappingTest`. Use
`composer test:native` to run PHPUnit without the coding standard fixtures.
Synthetic fixtures cover numeric and opaque pagination, duplicate resources,
missing permissions, empty results, partial parents, native VDC relationship
checks and IPv4/IPv6 observations. Tests also validate release increments, the
distributed XML and the syntax of collector PHP and JSON files.

The [Docker integration test](integration/base/base-integration.md) runs Combodo's actual PHP
entry point against a local HTTPS fixture.

For end-to-end Cloud network imports using the real Base and disposable iTop 3.3,
run `.dev/tests/Invoke-VdcSyncIntegration.ps1 -BasePath <extracted-base-directory> -Variant Both`
from PowerShell. The runner reads the model extensions from the sibling
`iTop-br-cloud-datamodel` and `iTop-br-ionos-cloud-datamodel` repositories.
Use `-CloudDatamodelPath` and `-DatamodelPath` to override their paths.
The default `-Variant Both` runs both installed model suites and one collector
import per installation, first without TeemIP (Bare) and then with TeemIP (Bridge).
The runner keeps the neutral model's integration tests and support files together
in a separate directory so their paths also work on case-sensitive systems.
The fixtures use synthetic VDCs, overlapping IDs and test credentials.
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

The NAT fixtures in [nat-import.php](integration/network/nat-import.php) create a gateway with
two public addresses and the private host `192.0.2.33/25` on LAN 1. Repeated
imports check native replica keys, adoption of a matching reservation, renames,
stable host identities after changes to provider CIDRs, and retention of unrelated manual assignments. With TeemIP,
they also check creation and reuse of scoped IPv4 and IPv6 hosts. A denied
NAT list must leave the previous inventory intact. A complete empty list
retains gateways and assignments according to the native source policy.
Use `-Variant Both -NatOnly` to run the focused integration in both modes, including the native rule source, scoped translation references, CIDR filters and optional destination ports.

Use `composer test:native -- --filter Nat` for focused offline checks of NAT
inventory validation, IP preparation and NAT assignment reconciliation with both models.

The [VM fixture](integration/compute/vm-import.php) runs the real Base command against native
synchronization sources. It checks initial adoption and creation, stable scoped
source keys, rename, existing relationships and omitted metrics. An incomplete
VDC listing also prevents a pending replica from changing its VM. Duplicate
source names and ambiguous target reservations each have a failure case.
Use `-Variant Bridge -VmOnly` or `-Variant Bare -VmOnly` to run this fixture
after its Cloud prerequisites.

The same [network load balancer fixture](integration/loadbalancing/nlb-import.php) runs in the `Bare`
and `Bridge` variants. It checks adoption of existing CIs, independent replicas
for identical load balancer IDs in two VDCs, LAN roles, renames, changes to provider CIDRs
and retention of omitted assignments and unrelated manual rows. A failed fetch
must preserve both VDC inventories. With TeemIP, it exercises IPv4 and IPv6
hosts and a public address shared with a NAT gateway.
The forwarding-rule scenarios verify listener assignment reuse, shared backend endpoints, weight zero, native withdrawal after expiry, incomplete target evidence and retention of IPAM records.
Use `-Variant Both -NlbOnly` for the load balancer fixture. Add `-NatOnly` to
run the NAT fixture in the same installations. Use `composer test:native -- --filter Nlb`
for offline checks.

The [VPN fixture](integration/vpn/vpn-import.php) runs the regional HTTPS lists against the
installed iTop target in the same two variants. It checks the IPsec and WireGuard
source classes, reservation adoption, public endpoints, LAN-side hosts,
WireGuard interface addresses and VDC-scoped replica keys. Repeated
imports exercise regional and protocol failures, a rename and retention of missing and manual entries. It simulates a second-page failure and
an unresolved LAN while a complete list for the other protocol reconciles.
The fixture also exercises both native gateway connection sources, stable identity after a peer rename, retention after a failed second page and withdrawal on an independently verified empty list.
Use `-Variant Both -VpnOnly` for both Docker targets, and `composer test:native -- --filter Vpn` for focused offline checks.
