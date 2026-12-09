# IONOS Cloud data collector for iTop

The PHP 8.3 collector reads IONOS Cloud inventory and produces a private snapshot
with explicit coverage for each product endpoint and parent resource. Synchronization
uses the provider-neutral iTop 3.3 cloud model and its IONOS add-on.
The inventory phase works independently of iTop.

- [Shared cloud inventory architecture](https://github.com/rudnerbjoern/iTop-br-cloud-datamodel/blob/main/docs/architecture/README.md)
- [Resource catalog and iTop mappings](docs/resource-catalog.md)
- [Modeling backlog and acceptance criteria](docs/modeling-backlog.md)
- [Design and synchronization contract](docs/design.md)
- [Offline checks](tests/README.md) and [Collector Base integration test](tests/base-integration.md)

## Local inventory

Enable PHP 8.3 with cURL, JSON and SimpleXML. Set `IONOS_TOKEN` in the process
environment or in the ignored `.env` at the repository root. See
[the environment template](.env.example). The token is used only for HTTPS GET
requests to the origins listed in [the endpoint plan](collectors/resources.json).

From the repository root run:

```sh
php scripts/inventory.php
```

The report and its coverage summary are saved under
`.tmp/inventory/<timestamp>-<run-id>/` as `inventory.json` and `coverage.md`.
Exit code 0 means every requested scope was read, 2 means a partial snapshot was
saved, and 1 means configuration or persistence failed. A 200 response can only
describe the resources visible to the supplied identity. The report includes
provider reference data, such as locations, versions and public images.
Observations can repeat across API versions and attachment relationships.

## Configuration

Copy [the deployment template](conf/params.example.xml) to
`conf/params.local.xml` under the installation root that runs the command.
The standalone inventory and the Base both read this file. The Base merges its
own defaults, the [IONOS module defaults](collectors/params.distrib.xml) and
the local file in that order. Its `--config_file=path` option selects a
different local file for a run.

### IONOS source

- `ionos_token_env` — Name of the variable holding the IONOS bearer token. Defaults to `IONOS_TOKEN`. The process value takes precedence over the installation-root `.env`.
- `ionos_contract_number` — Optional numeric contract for Cloud API v6. Regional services use the scope granted to the token.
- `ionos_products` — `all` or comma-separated product keys such as `compute,dbaas/psql`.
- `ionos_api_bases` — `all` or exact comma-separated URLs from the selected products in the [endpoint plan](collectors/resources.json). Only matching product and base pairs run.
- `ionos_timeout`, `ionos_page_size`, `ionos_max_pages` — Request timeout in seconds (1–120), requested page size (1–100) and maximum pages per collection (1–10,000).

For example, select `dbaas/psql` and `https://postgresql.de-txl.ionos.com/v2`
to inventory PostgreSQL v2 in Berlin. A filtered report covers the selected
bases only. It records those bases alongside the product keys.

### iTop target and synchronization

The template includes the native [Combodo Base parameters](https://github.com/Combodo/itop-data-collector-base/blob/1.5.1/conf/params.distrib.xml).
The standalone inventory requires only the IONOS settings. The default Base
command imports virtual datacenters, their LANs and Private Cross Connects, NAT and VPN gateways, network load balancers with their addresses, forwarding rules and targets, classic load balancers with their member NICs, and application load balancers with HTTP routing and target groups.

- `ionos_org_id` — Existing iTop customer organization ID for all VDCs visible to this configuration. Use one configuration and a matching source contract or token per customer.
- `ionos_ip_org_id` — Optional iTop organization ID for TeemIP IPv4 and IPv6 addresses. An empty value uses `ionos_org_id`. Select an existing organization and grant the synchronization account access to both organizations. Choose the owner before the first import. Existing hosts and assignments are not migrated when this value changes.
- `ionos_provider_id` — Existing iTop provider organization ID for IONOS. Its locations must use the exact API codes, such as `de/txl`.
- `itop_url` — HTTPS root of the iTop installation, e.g. `https://cmdb.example.org/itop`.
- `itop_token` or `itop_login` and `itop_password` — iTop credentials. A populated iTop token takes precedence. Keep credentials in the private deployment configuration.
- `itop_login_mode` — Leave empty for the Base to select `token` or `form` from the credentials.
- `collectors_launch_sequence` — Base synchronization order. The defaults run VDC IPv6 blocks (0), VDCs (1), Private Cross Connects (2), LANs (3),
  VDC IPv6 allocations (4), OS families (5), OS versions (6), VMs (7), NICs (8),
  TeemIP LAN IPv4 subnets (9), IPv4 and IPv6 hosts (10 and 11), NIC IPv4 and IPv6 links (12 and 13),
  contract backup units (14), block volumes (15), LAN links to IPv4 and IPv6 subnets (16 and 17), NAT gateways (18), NAT LAN attachments (19), public NAT addresses (20),
  NAT rules (21), NAT LAN addresses (22), network load balancers (23), listener addresses (24), backend addresses (25),
  IPsec gateways (26), WireGuard gateways (27), VPN LAN attachments (28), VPN LAN addresses (29), WireGuard interface addresses (30), database software catalog (31), reserved IPv4 status (32), MariaDB services and engines (33 and 34), VM volume attachments (35), PostgreSQL services, engines and provisioned databases (36, 37 and 39), MariaDB initial databases (40), MongoDB services, engines and provisioned databases (41, 42 and 43), Valkey services and engines (44 and 45), NLB forwarding rules (46), their targets (47), classic load balancers (48) and their NIC memberships (49). Ranks 50–56 synchronize application load balancers, listener and backend address assignments, target groups, forwarding rules, HTTP actions and target memberships. Ranks 57 and 58 synchronize managed NFS clusters and their shares when the cloud storage module is installed. Ranks 61–65 synchronize security groups, group rules, NIC firewall rules and the separate VM and NIC memberships. [Security group ownership and collection](https://github.com/rudnerbjoern/iTop-br-cloud-datamodel/blob/main/docs/architecture/adoc/09_architecture_decisions.adoc#cloud-security-groups)
  The bridge enables the IP phases automatically, with IPv6 hosts requiring IPv6 management. Each enabled phase requires its parents earlier in the sequence.
- `json_placeholders/full_load_interval` — Full load interval for all native synchronization sources, in seconds (default 604800, seven days). Each source applies its own policy for missing records.
- `synchro_user`, `contact_to_notify` — Login allowed to run synchronization and optional email of an existing iTop contact. With token authentication, specify the login explicitly to assign this user.
- `max_chunk_size` and `itop_synchro_timeout` set the batch size (1,000 rows) and request timeout (600 seconds). The Base setting `stop_on_synchro_error` defaults to `yes`. IONOS sources report their failures to the Base after all independent sources have run. The CLI returns a nonzero exit code for a partial run and logs each failed or skipped source.
- `data_path`, `date_format` — Base staging directory and date format for synchronization data. Local inventory reports use `.tmp/inventory/`.
- `curl_options` — HTTPS options used by the Base for iTop. The module enables certificate and hostname verification.
- Logging — Console, syslog and iTop event levels plus console date format. Base 1.5.1 prints XML credentials with `--dump_config_only` and at debug level 7.

### Prepare IPv4 blocks for each virtual datacenter

With the TeemIP bridge installed, prepare the parent blocks for each datacenter whose private LAN subnets you want to manage:

1. In TeemIP, create one or more IPv4 blocks (`IPv4Block`) covering the private LAN networks assigned to that datacenter. Reuse an existing block if it already represents the assigned range. Use the address organization selected by `ionos_ip_org_id` (defaults to `ionos_org_id`).
2. Once the datacenter is present in iTop as a `Cloud`, open it for editing. Under **IP blocks and subnets**, add each of its IPv4 blocks and save. Repeat for each datacenter.

The next regular import uses those links with the same collector configuration. For each reported LAN IPv4 prefix, the collector considers the datacenter's linked IPv4 blocks in the address organization that contain the entire prefix. It creates or reuses the native IPv4 subnet under the block with the smallest address span. For example, when a linked `/16` and a linked `/24` both cover a LAN's `/26`, the `/24` is the parent. Operators retain ownership of the blocks. The collector fills an empty IPv4 subnet name using the LAN name and CIDR, for example `Application LAN - 10.77.0.0/24`. You can edit this name in TeemIP. Later imports preserve your changes.

When several LANs report the same IPv4 prefix under the same block, the collector links them to one subnet only if their memberships in the same Private Cross Connect are confirmed. If they belong to different connections or membership is missing or unclear, the warning identifies the affected LANs and VDCs. Their existing assignments are preserved and unrelated LANs continue to import. A single LAN needs no Cross Connect.

Open **IP subnets** on the LAN or **Cloud LANs** on the subnet to inspect the synchronized connection. With IPv6 Management the collector also links an existing, matching LAN /64 in the datacenter's address space. A confirmed prefix change or withdrawal expires the old source-created link after the configured interval. Manual links and the subnet itself remain available. [LAN subnet memberships](https://github.com/rudnerbjoern/iTop-br-cloud-datamodel/blob/main/docs/architecture/adoc/09_architecture_decisions.adoc#lan-ip-subnet-membership)

If no linked block covers the prefix or several linked blocks tie for the smallest span, the collector logs a warning identifying the datacenter, LAN and prefix. The LAN still imports, and the IPv4 host import continues. TeemIP selects the smallest block covering the prefix in the entire address organization. If an unlinked block covers the entire prefix with a span equal to or smaller than the selected linked block, the collector warns and skips the subnet. Check the linked blocks and the ranges in that organization before the next run. A LAN without a reported prefix requires no block. Previously imported subnets survive if a block association is removed or the LAN inventory is incomplete. [LAN subnet placement](https://github.com/rudnerbjoern/iTop-br-cloud-datamodel/blob/main/docs/architecture/adoc/09_architecture_decisions.adoc#lan-ipv4-subnet-placement)

### Local acceptance import on port 8081

Set the acceptance settings from `.env.example` in the checkout's ignored `.env`.
Set `PREVIEW_BASE_PATH` to the Combodo Base 1.5.1 installation used for the IONOS
preview. Before each run the launcher copies the checkout's `collectors/` files
and `VERSION` into that installation's `collectors/` directory.
Relative paths start at the checkout root. Use the loopback URL
of the acceptance instance. Enter the customer and provider organization IDs.
An empty `IONOS_IP_ORG_ID` uses the customer for IP addresses. Supply either
`ITOP_LOGIN` and `ITOP_PASSWORD`, or `ITOP_TOKEN` and its owner's login in
`SYNCHRO_USER`. The launcher reads literal values from the file. Matching
single or double quotes around a value are optional.

The preview inherits `ionos_products` from the collector XML (default `all`).
Set `IONOS_PRODUCTS` in `.env` only to override that selection for the preview.

From the checkout root, this command starts a **live synchronization**:

```powershell
php -d extension=curl -d extension=openssl scripts/import-preview.php
```

The launcher supplies the local settings to Base through a temporary XML file
under the ignored `.tmp/` directory and removes it when PHP exits.

## Combodo Data Collector Base

Install the [official Base package](https://store.itophub.io/en_US/products/itop-data-collector-base)
in a private directory outside the web root. Copy the contents of this project's
`collectors/` into the Base installation's `collectors/`. Copy the project's
`VERSION` into `collectors/VERSION` for release identification. Supply
`IONOS_TOKEN` to this installation and run its entry point:

```sh
php exec.php --collect_only
```

This command and the standalone script read inventory independently of iTop.
A partial inventory returns a failure and saves its coverage report.

### Synchronize virtual datacenters, virtual machines and network inventory

Install both model extensions in the target iTop.

- `iTop-br-cloud-datamodel` 0.4.0 or later provides the `br-cloud-datamodel` module, the VM and NIC provider resource IDs, the block volume and network inventory classes and the optional TeemIP bridge.
- `iTop-br-ionos-cloud-datamodel` 0.4.0 or later provides the `br-ionos-cloud-datamodel` module. It adds the IONOS VM server type, access protection, VPN metadata, and optional provider and location samples.

The shared architecture defines the [native synchronization interface](https://github.com/rudnerbjoern/iTop-br-cloud-datamodel/blob/main/docs/architecture/adoc/02_architecture_constraints.adoc#collector-sync-interface) and [NIC link reconciliation](https://github.com/rudnerbjoern/iTop-br-cloud-datamodel/blob/main/docs/architecture/adoc/02_architecture_constraints.adoc#native-nic-link-reconciliation).

Fill in the iTop credentials and organization IDs in the private parameters.
The IONOS product and endpoint selection must include the Compute Cloud API v6.

- `php exec.php --configure_only` detects target modules and refreshes existing eligible sources. On a fresh installation the first regular import creates the sources its inventory needs. Keep unused collectors enabled to discover a feature when the account begins using it. See [source creation on first use](https://github.com/rudnerbjoern/iTop-br-cloud-datamodel/blob/main/docs/architecture/adoc/09_architecture_decisions.adoc#sync-source-first-use).
- `php exec.php` reads the VDC list, each VDC's block volumes, servers, VM volume attachments, NICs, LANs, NAT gateways, network load balancers, classic load balancers and their balanced NICs, and the selected VPN gateway lists. Native sources synchronize Clouds, LANs, VMs, NICs, contract backup units, block volumes, gateways, load balancers and their individual attachments and addresses. The network sources share TeemIP hosts when the bridge is installed.

The Cloud source matches the IONOS provider and VDC UUID
(`provider_id` and `provider_resource_id`). It owns the UUID, name, customer, provider, location and additional
access protection. An absent protection value maps to `unknown`. Existing CIs
keep their lifecycle and business criticality. A complete empty list leaves
existing CIs in place. VDC and LAN inventories supply the shared topology. An incomplete NAT, network load balancer or VPN inventory preserves the affected records. Independent sources still run, and the command reports the failed scopes.
This collector requires fresh data for this import, so use the default command for
synchronization. A customer, provider and optional contract identify the source
independently of the presence of the bridge.

With the neutral TeemIP bridge and TeemIP IPv6 Management installed, the collector
submits each reported VDC /56 to a native `IPv6Block` synchronization source.
iTop creates the block in `ionos_org_id` or reuses the block matching the customer
and both address boundaries. This also works when the customer has no IPv6 blocks yet.
Each observed VDC has its own native source for `lnkCloudToIPObject`,
scoped by customer, provider, optional contract and VDC UUID. iTop records
whether the source created each link. A matching manual link already
satisfies the allocation and survives release. Links created by older collector
versions before native synchronization are also treated as pre-existing links. A prefix change or an explicit null allocation
can remove only this source's previous link for that VDC once the full load interval since its last sighting has elapsed. Manual IPv4 blocks,
IPv6 blocks and subnets stay in the list. A VDC absent from the inventory keeps
its links. The block stays in TeemIP after withdrawal. An omitted allocation field,
failed block synchronization or ambiguous block prevents the affected link update. Standalone inventory records the provider prefix independently.

The LAN source resolves its parent within the configured provider, then matches
`CloudLan.cloud_id` and the LAN's local `provider_resource_id`. It imports the
LAN name, the customer organization of the Cloud and the public flag.
A manually created LAN defaults to `implementation`. An unnamed provider LAN is
displayed as `LAN <ID>`. Each observed LAN receives the locked
status `production`. A successful full synchronization, including an empty LAN
inventory, marks a LAN missing past the configured interval as `obsolete`.
An incomplete VDC or LAN list withholds the LAN source and preserves existing LANs. If the same VDC reports the
LAN again, its original CI returns to `production` with its links intact.
The same lifecycle applies with and without TeemIP.
[Upstream Base](https://github.com/Combodo/itop-data-collector-base/tree/1.5.1)

### Reserved public IPv4 addresses

With the TeemIP bridge, the shared IPv4 phase imports the individual members of IONOS reservations, including unused addresses. The source creates or reuses the address even when the configured address organization has no covering subnet. It supplies a unique eligible subnet with `write_if_empty`. TeemIP associates the same address when a covering subnet is added later. The collector reports ambiguous placement with the reservation UUID and IP. iTop matches IPv4 hosts by organization and IP. The configured organization's name and its TeemIP IP configuration must resolve uniquely.

A verified consumer or public network assignment yields `allocated`. An unused reservation member with complete evidence yields `reserved`. When occupancy is unknown, the collector omits the status update and initializes a new address as `unassigned`. TeemIP still applies its own lifecycle rules to link changes. The reserved IPv4 status source follows native links so that removing a NIC can return the same address to `reserved`. When a reservation page fails, the collector preserves the previous reservation members and their occupancy. Independent sources continue, and the command reports the failed scope. [Shared architecture decision](https://github.com/rudnerbjoern/iTop-br-cloud-datamodel/blob/main/docs/architecture/adoc/09_architecture_decisions.adoc#reserved-public-ipv4)

### Virtual machines and reservations

To reserve a VM before IONOS reports it, create a native `VirtualMachine` with
the expected server name, customer organization and hosting Cloud. You can
leave the provider resource ID and server type empty. On first import iTop updates a single matching VM
in place or creates a VM if none matches. If several VMs match all three fields,
iTop reports a reconciliation error for that row. Check those VMs for duplicate
reservations before retrying.

After import, the VM's `provider_resource_id` holds the IONOS server UUID.
The hosting Cloud's `provider_resource_id` holds the virtual datacenter UUID.
The source locks the VM's provider resource ID, server type, hosting Cloud,
organization, CPU, RAM, name and hostname.
A server rename keeps the same CI and its existing links.

Each reported VM receives the iTop status `production`, including an adopted
reservation. The native source locks this field while it manages the VM.
After seven days without a sighting, the next successful VM synchronization
marks the VM `obsolete` with the default full load interval.
A complete empty inventory also applies this policy. An incomplete server
listing stops the VM source. iTop's native mass-disappearance guard applies.
When the server reappears, the same CI returns to `production` with its
existing relationships. This status is independent of the server's power state.

[VM reservation decision in the shared architecture](https://github.com/rudnerbjoern/iTop-br-cloud-datamodel/blob/main/docs/architecture/adoc/09_architecture_decisions.adoc#vm-reservation-adoption)

#### Operating system at provisioning

The default import follows the VM's boot volume to its original image. It reuses native OS families and versions before seeding empty VM references. For example, an Ubuntu Server 22.04 image reuses the installed `Ubuntu server` family and its `22.04 LTS` version. A Windows Server 2022 image reuses `Windows server` and `2022`. After a guest upgrade, operators can update the version in iTop. Subsequent imports preserve that value. iTop checks the two fields independently. A VM with family `Windows` and an empty version can therefore keep `Windows` and receive the `22.04 LTS` version belonging to `Ubuntu server` from its boot image. Both fields remain editable so an operator can correct the pair.

Customize `os_family_mapping` and `os_version_mapping` in the local parameters using the distributed Base mapping tables as examples. Each table uses its first matching pattern per input. The image name and its aliases must give consistent results for the collector to submit a version. A rolling alias such as `ubuntu:latest` alone supplies no version. An explicit server family takes precedence over its general alias. A generic `LINUX` license alone supplies neither field. If the original image is absent from a complete catalog, the collector maps the selected boot volume's specific license. For example, `WINDOWS2025` seeds `Windows server` and `2025`. An inaccessible catalog leaves the OS fields untouched.

#### Server interfaces and host addresses

Open the VM's **Network Interfaces** tab to see its imported NICs. Each
NIC uses the native logical interface class. The Cloud and server UUIDs
locate the VM, and the LAN number locates the Cloud LAN in that same Cloud.
The NIC UUID identifies the source row. An existing interface is eligible
for reconciliation when it has the same VM and provider NIC ID.
An unnamed NIC uses `NIC <UUID>`.

Without TeemIP, the interface's native IP address field holds the first IPv4
host in the order reported by IONOS. A confirmed empty IPv4 list clears it.
With TeemIP, **Properties** shows resolved hosts under **IP Addresses**.
The collector synchronizes IPv4 and IPv6 hosts and their native interface
links. The inventory report retains the full observations and provider prefixes.

For private addresses, an eligible subnet is linked to the Cloud directly or through its parent block. An IPv4 address can also be created or reused without a subnet when the address organization has no covering subnet.
If another Cloud already holds the same address in the organization's
TeemIP inventory, the observation remains in the inventory report. The source logs
unresolved lookups and any previous verified assignment. If native external-key reconciliation encounters multiple visible interfaces with the same MAC or multiple hosts with the same IP, inspect the link replica in iTop. A new replica can record an error with no destination even when the Base process exits successfully. After the conflict is resolved, rerun the import.
Native links created
by the source expire when a complete lookup reports ambiguity for their address.

A complete empty NIC inventory or host array can withdraw absent records after
the configured full load interval. Incomplete placement preserves NICs and
their assignments. An omitted or malformed host array or incomplete target
lookup preserves the affected address family. Native synchronization retains
pre-existing NICs and manual links when only their replicas expire. When iTop
deletes a source-created NIC, it also removes the NIC's dependent pairs.
TeemIP retains its IP objects and applies its native status on detachment.

### Managed file storage

With the optional cloud storage module installed, include `nfs` alongside `compute` in the selected products. The default `all` includes both. Open the **Cloud NAS** on its Cloud or LAN to see the service address, provisioned GiB and exported file systems. The TeemIP storage bridge links the address to IPAM. The first importable share creates its cluster's native share source. Configuration-only runs do not contact IONOS. Keep the regional selection stable for a given cluster source: removing a region from its configuration can make that region's clusters eligible for retirement. Export paths and quotas are available on the individual file systems. [NFS identity and retirement](https://github.com/rudnerbjoern/iTop-br-cloud-datamodel/blob/main/docs/architecture/adoc/09_architecture_decisions.adoc#managed-file-storage)

### Backup units, block volumes and VM attachments

The collector reads the contract's backup units once and synchronizes them for the configured customer organization.
On a volume, **Backup unit at provisioning** shows the unit selected at creation. Open the unit to see its registered email and volumes.
A volume can have an empty reference. An unknown unit or a failed unit inventory leaves the previous assignment intact and allows other volume fields to refresh. Check the backup service for current protection and recovery points.
[Backup unit reconciliation and lifecycle](https://github.com/rudnerbjoern/iTop-br-cloud-datamodel/blob/main/docs/architecture/adoc/09_architecture_decisions.adoc#cloud-backup-unit)

Install the neutral model containing `CloudBlockVolume` and run iTop Setup before
enabling the volume sources. Each VDC's volume list supplies attached and detached disks, capacity in GB and the
storage class when reported. Each server's volume list supplies its attachments.
Both sources run with VM OS detection enabled or disabled. Enabling OS detection
reuses the VDC volume inventory for boot-image lookup.

The Cloud lists all its volumes. A VM lists its attached volumes. After the full
load interval, a complete inventory can expire a detached link or mark a missing
volume obsolete. A returning disk resumes production on the same CI. Check the
reported VDC or server scope when a failed page or conflicting attachment claims
prevent a refresh. [Volume lifecycle and reconciliation](https://github.com/rudnerbjoern/iTop-br-cloud-datamodel/blob/main/docs/architecture/adoc/09_architecture_decisions.adoc#cloud-block-volume-import)

### VPN gateway inventory

VPN synchronization uses only the IPsec and WireGuard gateway lists from
selected regional VPN bases. Keep `ionos_products=compute` for compute-only
synchronization. Select `compute,vpn` to include VPN, and use
`ionos_api_bases` to restrict the regions. Keep each credential's organization,
provider and optional contract settings stable, and use distinct settings for
different VPN accounts.

The parent Cloud lists both gateway types and provides their location. Both
types have a public IPv4 endpoint and connected LANs. IPsec gateways expose
the IKE version. WireGuard gateways expose the listen port and their interface
addresses. Each LAN attachment lists its host addresses. With
TeemIP, link the private LAN and interface networks to the Cloud before import
and ensure the customer's public endpoint can be resolved in IPAM.

The IPsec and WireGuard API lists feed separate native sources targeting
`CloudIpsecGateway` and `CloudWireGuardGateway`. To reserve a gateway before
import, create it in the corresponding class with its parent Cloud and provider
resource ID. iTop uses those two fields for reconciliation. The replica key is
`VDC-UUID/gateway-ID`. The LAN and address replica keys extend this key.
The API region and protocol identify the collection when a fetch fails.
Provisioning status is available only in the local VPN inventory report.
Three further native sources track LAN attachments, LAN addresses and
WireGuard interface addresses. If a private parameter file overrides
`collectors_launch_sequence`, use the two gateway entries and their ranks
from the distributed template.

Missing records stay in the CMDB. After import, iTop locks the Cloud, provider
resource ID, organization, name, IONOS tier and public endpoint on both gateway
types. It also locks the IPsec IKE version and the WireGuard listen port.
When IONOS changes the public endpoint, the source updates the address or
TeemIP reference. The previously referenced host remains in IPAM.

An incomplete regional list or invalid provider connection contributes no
new rows for that region and protocol. Other complete lists can refresh
their objects. The run reports rejected scopes as errors. When iTop executes
a shared source, it may retry pending replicas staged in an earlier run.

### Database engine software

MariaDB, PostgreSQL, MongoDB and Valkey share one native `Software` catalog source. Each
observed engine version is matched by name, version and vendor within the
`DBServer` software type. Set `db_software_vendor_mapping` in the local XML
parameters to match your catalog. It uses the same Base pattern syntax and
first-match order as `os_family_mapping`. The shipped rules map MariaDB to
`MariaDB`, PostgreSQL to `PostgreSQL Global Development Group`, MongoDB to `MongoDB, Inc.` and Valkey to `Valkey`. An engine
without a matching rule keeps its current software assignment.
The software is created or adopted before the native DBServer import.

An engine upgrade changes the software link on the affected server. An omitted
version preserves its current link. The server displays the catalog entry's
support date. Its status is initialized to `active` if empty and remains
editable. The software license, path and business fields can be maintained
locally. [Shared database model decision](https://github.com/rudnerbjoern/iTop-br-cloud-datamodel/blob/main/docs/architecture/adoc/09_architecture_decisions.adoc#managed-database-service)

### Managed MariaDB services

Select `compute,dbaas/mariadb` to synchronize MariaDB v2 alongside Compute.
Add `mariadb-v1` to include regional v1 lists. With `ionos_products=all`,
both generations are enabled. Set `ionos_api_bases` to limit the regional
endpoints, including the Compute base for VDC and LAN discovery.

Each cluster creates one `CloudDatabaseService` and one native `DBServer`.
The service records the provider UUID, engine, regional provider location,
reported database version, instance count and cluster DNS name. The provider
owns the DNS name, LAN and host address. These optional fields appear together
under **Network** on the service. The collector identifies the LAN by VDC and
LAN number. With TeemIP, the shared host source uses `ionos_ip_org_id` and iTop
resolves the reported host on the service. Without TeemIP, the service holds
the host address as text. Missing or ambiguous observations preserve the last
confirmed value for the affected field.

A v1 and v2 observation with the same regional UUID describe one cluster.
The collector uses v2 when both are complete. A failed cluster list stops collection before synchronization.
The native source uses the vSphere VM status and disappearance policies.
A v1 cluster endpoint returning HTTP 404 or 410 on the first page produces a
warning when its regional v2 cluster list is complete.

MariaDB, PostgreSQL, MongoDB and Valkey services enter `production` when observed.
After a complete inventory and expiry of `full_load_interval`, native iTop
synchronization sets missing services to `obsolete`. A returning cluster UUID
reactivates the same CI. Manually created services default to `implementation`.

When v2 supplies `properties.credentials.database`, the collector creates or
adopts that initial database in the native **DB schemas** tab of the cluster's
`DBServer`. A match requires the same organization, server and name. The
replica follows the cluster UUID and original database name, so a later manual
rename survives repeat imports. Missing observations preserve existing schemas.
Operators can document additional databases in the same tab.

### Managed PostgreSQL services

Select `compute,dbaas/psql` to synchronize PostgreSQL clusters with their LAN and host
on the service. With an explicit `ionos_api_bases` list, include the Compute base
and the desired regional PostgreSQL v2 bases. The collector authenticates to
IONOS with its bearer token.

Each observed cluster has one managed service and one native `DBServer`.
When the cluster reports `properties.credentials.database`, the collector
imports the reported database in the server's **DB schemas** tab. IONOS can
report a different name after a later provisioning request. The cluster UUID
keeps equal names on different servers separate. An omitted name preserves
existing schemas. Additional databases can be documented
manually on their server.

### Managed MongoDB services

Select `compute,dbaas/mongo` to import regional MongoDB v2 clusters with their LAN.
The default product selection (`all`) includes MongoDB. Each cluster supplies one
service and one native database server. Its reported version selects the software
catalog entry. Its provisioned database name appears under **DB schemas** on that server.

The service records the total instance count and the single DNS hostname from the
cluster connection URI, when available. It receives a host address only when the
instance addresses identify one distinct host. Multiple replica addresses still
allow the LAN to be linked. Snapshots remain available in the inventory report.
[MongoDB v2 cluster response](https://docs.ionos.com/cloud/api-reference/databases/v2-2/clusters/retrieve-all-clusters)

### Managed In-Memory DB services

The default `ionos_products=all` includes Valkey. To select the product explicitly,
use `compute,dbaas/inmemorydb`. If filtering `ionos_api_bases`, include the Compute
base and the regional In-Memory DB v2 endpoints for the clusters to synchronize.

Each cluster supplies one managed service and one native Valkey database server.
The service records the installed version, total node count and primary DNS name.
Its LAN is scoped to the connected VDC. The primary IP uses the TeemIP address
reference or the literal host field according to the installed model. The API
supplies no logical database names. Snapshots remain available in inventory reports.
[In-Memory DB v2](https://api.ionos.com/docs/in-memory-db/v2/)

### NAT gateway inventory

Open a Private Cross Connect to see each connected private LAN and its VDC. The connection remains in production when its last LAN detaches. [Private Cross Connect lifecycle](https://github.com/rudnerbjoern/iTop-br-cloud-datamodel/blob/main/docs/architecture/adoc/09_architecture_decisions.adoc#cloud-private-cross-connect)

Open a NAT gateway to see its NAT rules, public addresses and private LAN attachments.
Each attachment lists the gateway’s private host addresses. The **NAT rules** tab lists source and destination CIDRs, protocol, destination ports and the gateway address that translates the source. A new rule with both port fields empty matches any port. Port 0 remains a distinct value. [Synchronization of omitted NAT port bounds](https://github.com/rudnerbjoern/iTop-br-cloud-datamodel/blob/main/docs/architecture/adoc/08_concepts.adoc#synchro-nullable-values).
The rule source reads each gateway's rules after discovering the gateways and synchronizes them after their public address assignments.
An external filter creates no IPAM allocation. Flow log settings remain in the inventory report. This import uses the existing customer, provider and contract settings.

iTop matches each gateway within its Cloud, each LAN attachment within its gateway,
and each address within its gateway or LAN attachment. A unique match adopts the
existing record and a repeat import updates the same CI. Missing NAT rows are retained.

Without TeemIP, address assignments store the host IP. With the bridge, they link
to the TeemIP host imported by the IPv4 or IPv6 source. The IPv4 host and its gateway assignment can be created before a subnet exists. For IPv4 parent blocks, follow [the per-datacenter setup instructions](#prepare-ipv4-blocks-for-each-virtual-datacenter). For LAN-side subnet placement, the subnet or its parent block must be linked to the VDC. New IPv6 hosts require a unique eligible subnet. [NAT reconciliation](docs/design.md#nat-gateway-reconciliation)

### Application load balancer inventory

Open the application load balancer under the Cloud's **Network resources**. Its forwarding rules show the listener, protocol and port. Each HTTP action displays its evaluation order. Follow a forward action to its target group to see the endpoint addresses, ports, weights and maintenance settings. The collector also imports unused groups. [ALB routing and membership decisions](https://github.com/rudnerbjoern/iTop-br-cloud-datamodel/blob/main/docs/architecture/adoc/09_architecture_decisions.adoc#cloud-alb-http-routing)

### Classic load balancer inventory

Under the Cloud, open **Network resources** and select a classic load balancer. Its member list opens the existing VM interfaces. The balancer remains in production when its last member leaves. A partial member list retains the last confirmed assignments. [Classic load balancer model and synchronization](https://github.com/rudnerbjoern/iTop-br-cloud-datamodel/blob/main/docs/architecture/adoc/09_architecture_decisions.adoc#cloud-classic-load-balancer)

### Network load balancer inventory

Open **Network resources** on the Cloud and select the network load balancer. It shows its
listener and backend LANs and the host addresses on each LAN. Each of the three sources updates a unique existing match and keeps the
same CI across imports. Missing balancers and assignments stay in the CMDB.

The optional TeemIP bridge resolves private listener and backend hosts in
the address organization's networks associated with the Cloud. Public listener hosts
resolve in that organization's IP space. NAT and load balancer assignments can share
the same TeemIP host. Keep the balancer after the LAN source and its two address
sources after the balancer when customizing the launch sequence.
[Load balancer reconciliation](docs/design.md#network-load-balancer-reconciliation)

The **Forwarding rules** tab lists each rule's listener address, port, reported protocol (TCP or HTTP) and distribution algorithm. Open a rule to see its target addresses, ports and weights. Setting a weight to zero keeps the endpoint on the rule. A target reused by another rule has a separate membership there. The collector expires confirmed withdrawals after the full-load interval and retains targets when the provider returns incomplete data. [Forwarding rule and target lifecycle](https://github.com/rudnerbjoern/iTop-br-cloud-datamodel/blob/main/docs/architecture/adoc/09_architecture_decisions.adoc#cloud-nlb-forwarding-rules)

## Development

See [release preparation](scripts/README.md). Install the locked development dependencies and run the local checks:

```sh
npm ci --cache .tmp/npm-cache
npm run lint:md
npm run lint:spelling
composer install
composer test
```
