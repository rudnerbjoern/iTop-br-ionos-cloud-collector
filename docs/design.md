# Inventory and CMDB design

The [resource catalog](resource-catalog.md) lists IONOS services. A local inventory report records what the configured credential could read. This document describes which observations the collector imports into iTop and how it reconciles them. Proposed mappings are tracked in the [modeling backlog](modeling-backlog.md). The [shared architecture](https://github.com/rudnerbjoern/iTop-br-cloud-datamodel/blob/main/docs/architecture/README.md) records decisions across the collector and both data models.

## Mandatory iTop synchronization interface

The shared architecture defines the [synchronization interface](https://github.com/rudnerbjoern/iTop-br-cloud-datamodel/blob/main/docs/architecture/adoc/02_architecture_constraints.adoc#collector-sync-interface). The collector checks target modules when selecting the installation profile. [Target module checks](../collectors/src/VdcSync.php)

### Required NIC address link row

The [central mapping](https://github.com/rudnerbjoern/iTop-br-cloud-datamodel/blob/main/docs/architecture/adoc/02_architecture_constraints.adoc#native-nic-link-reconciliation) defines the row values, reconciliation attributes and replica key. The collector implements it in the [row builder](../collectors/src/NicSync.php) and the [link source definition](../collectors/json/NicAddressLinkCollector.json).

## Collection boundary

The runtime is PHP 8.3 under the `BR\IonosCloud\Collector` namespace. It uses PHP cURL and JSON for the IONOS APIs. The `ionos_token_env` setting selects the bearer credential from the process or the ignored installation-root `.env`. Its default is `IONOS_TOKEN`. XML settings select products, API bases and request limits. The [deployment template](../conf/params.example.xml) also contains the native iTop connection and synchronization parameters. Credentials stay out of distributed files and inventory reports.

Combodo's Data Collector Base loads `collectors/main.php` from `exec.php`.
The collector requires both `br-cloud-datamodel` and `br-ionos-cloud-datamodel`.
The [launch sequence](../collectors/params.distrib.xml) orders sources by dependency.
[Base entry point][base] · [Azure collection plan][azure] · [Intune collection plan][intune]

| Command                         | Data read and effect                                                                                                                                                                           |
| ------------------------------- | ---------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `php exec.php --collect_only`   | Uses the configured inventory plan and writes a local report. The standalone inventory command uses the same engine.                                                                           |
| `php exec.php --configure_only` | Checks the target and refreshes existing eligible sources. The first regular import with data creates a missing source.                                                                        |
| `php exec.php`                  | Reads Compute and selected VPN resources. Includes boot images for OS import and `/ipblocks` for TeemIP reservation import. Synchronizes the objects and relationships below.                  |

The import requires fresh provider data and rejects `--synchro_only`. The [source activation decision](https://github.com/rudnerbjoern/iTop-br-cloud-datamodel/blob/main/docs/architecture/adoc/09_architecture_decisions.adoc#sync-source-first-use) applies across the launch sequence, including shared sources and sources per parent.
With the bridge and IPv6 Management, the VDC block source runs at rank 0.
Clouds, Private Cross Connects and LANs run at ranks 1–3, followed by optional VDC allocation links
(4), OS families (5), OS versions (6), VMs (7) and NICs (8). The bridge imports LAN IPv4 subnets at 9,
shared TeemIP hosts at 10–11 and native NIC address links at 12–13.
Contract backup units (14) precede block volumes so the native volume source can reconcile the provisioning reference by UUID. [Backup unit model and failure handling](https://github.com/rudnerbjoern/iTop-br-cloud-datamodel/blob/main/docs/architecture/adoc/09_architecture_decisions.adoc#cloud-backup-unit)

Block volumes (15) and VM attachments (35) use the same inventory in both profiles. With TeemIP, the IPv4 (16) and optional IPv6 (17) sources synchronize [LAN subnet memberships](https://github.com/rudnerbjoern/iTop-br-cloud-datamodel/blob/main/docs/architecture/adoc/09_architecture_decisions.adoc#lan-ip-subnet-membership) from the LAN observations.
The [boot image decision](https://github.com/rudnerbjoern/iTop-br-cloud-datamodel/blob/main/docs/architecture/adoc/09_architecture_decisions.adoc#vm-boot-image-os) describes field ownership and lookup order.
NAT runs at 18–22, network load balancers at 23–25, and VPN gateways and
their relationships at 26–30. With TeemIP, the shared IPv4 source also imports public reservation members, and the final IPv4 status source runs at 32 after the enabled link sources. [Collector entry point](../collectors/main.php) · [Inventory selection](../collectors/src/Run.php)

The resource plan selects official HTTPS bases and GET paths. Child URLs use encoded provider identifiers obtained from their listed parents. A pagination link never selects a new destination for an authorization header. Explicit product selection reduces the set of API calls. Counts apply only to the services, locations, identity and time represented by that selection. See the [runtime plan](../collectors/resources.json).

## Reading an inventory report

Reports live under `.tmp/inventory/<run>/inventory.json`. Each run records start and end time, selected products, the plan fingerprint and results per scope. A scope is one collection operation against one API base and concrete parent. Each row contains the provider ID and projected inventory attributes. An IP observation additionally records the source field, address family, address and any prefix. API response bodies can contain additional values that are unnecessary for CMDB reconciliation.

- **Present.** The endpoint was traversed successfully and returned rows. Check whether those rows represent customer assets, relationships or provider reference data in the resource catalog.
- **Empty.** The collection completed and returned zero items for that scope. When a complete parent list is empty, a child scope can instead record `no_parents` without making a request.
- **Unavailable.** A forbidden or unauthenticated request, a missing endpoint, a transport failure or a rate limit leaves the scope incomplete. For a v1 API, HTTP 404 or 410 leaves the inventory for that scope unknown. Consult the regional migration notice and inventory the matching v2 endpoint where available.
- **Partial.** Later pages can fail after some rows have been read. An inconsistent count, repeated identity, malformed record or unresolved continuation also leaves the scope incomplete. Previously observed rows can assist diagnosis. A missing or incomplete parent inventory prevents a full child inventory.
- **Documented only or outside selection.** No request was made for the product or resource family. The catalog of capabilities may be more extensive than the scopes in any one run.

A report can contain a mixture of outcomes. Inspect `complete` on the report and on its scopes together with `product`, `base`, `template`, `path`, `status` and the page count. Summing every row overstates asset counts because the same resource can appear in a membership list, a parent enumeration and overlapping API generations. Resources can change between API calls. A completed run establishes what was visible during its collection interval.

## Ownership and identity for synchronization

The configured customer, IONOS provider and optional contract identify the source scope.
A replica binds the source row's stable key to its iTop destination. On first
import the principal sources below create a CI on zero matches, adopt one
matching CI and report an error on multiple matches. On later imports the
binding survives a rename. LAN IDs are local to their VDC. [iTop data synchronization][synchro]

Every initial match field in this table is also `master_locked`. iTop locks
these fields and the additional fields shown while the CI is synchronized.

| iTop class                 | Initial match fields                         | Additional `master_locked` fields                                               |
| -------------------------- | -------------------------------------------- | ------------------------------------------------------------------------------- |
| `Cloud`                    | `provider_resource_id`, `provider_id`        | `name`, `org_id`, `location_id`, `ionos_sec_auth_protection`                    |
| `CloudLan`                 | `cloud_id`, `provider_resource_id`           | `name`, `org_id`, `public`, `status`                                            |
| `CloudBlockVolume`         | `cloud_id`, `provider_resource_id`           | `name`, `org_id`, `capacity_gb`, `storage_class`, `status`                      |
| `CloudNatGateway`          | `cloud_id`, `provider_resource_id`, `org_id` | `name`                                                                          |
| `CloudNetworkLoadBalancer` | `cloud_id`, `provider_resource_id`, `org_id` | `name`, `listener_lan_id`, `backend_lan_id`                                     |
| `CloudIpsecGateway`        | `cloud_id`, `provider_resource_id`           | `org_id`, `name`, `ike_version`, `ionos_tier`, `public_endpoint`                |
| `CloudWireGuardGateway`    | `cloud_id`, `provider_resource_id`           | `org_id`, `name`, `listen_port`, `ionos_tier`, `public_endpoint`                |
| `VirtualMachine`           | `name`, `org_id`, `virtualhost_id`           | `status`, `provider_resource_id`, `ionos_server_type`, `cpu`, `ram`, `hostname` |
| `LogicalInterface`         | `virtualmachine_id`, `provider_resource_id`  | `name`, `cloud_lan_id`, `macaddress`                                            |

For both VPN sources the bridge replaces `public_endpoint` with
`public_endpoint_id` under the same locking policy. Association sources
have their own field policies. For example, the IPv4 host source reconciles on organization and IP. It locks organization, IP and IP configuration, and initializes status with `write_if_empty`. The IPv4 source supplies a uniquely eligible subnet with `write_if_empty`. IPv4 addresses can be created and linked without a subnet when the address organization has no covering subnet. A known private subnet must be linked to the Cloud directly or through its parent block. The IPv6 source uses `write_if_empty` for organization, subnet, address and initial status. Reservation-backed public IPv4 hosts also take part in the [reserved IPv4 occupancy decision](https://github.com/rudnerbjoern/iTop-br-cloud-datamodel/blob/main/docs/architecture/adoc/09_architecture_decisions.adoc#reserved-public-ipv4).

All source definitions take `full_load_periodicity` from
`json_placeholders/full_load_interval` (default 604800 seconds, seven days).
A missing Cloud, gateway, load balancer, topology assignment or shared
TeemIP host stays in iTop (`delete_policy=ignore`). The following sources handle absence explicitly.

- **Private Cross Connects.** The collector reads `/pccs` once for both the connection inventory and LAN membership checks. The LAN source submits a connection UUID for native reconciliation. [Membership and lifecycle decision](https://github.com/rudnerbjoern/iTop-br-cloud-datamodel/blob/main/docs/architecture/adoc/09_architecture_decisions.adoc#cloud-private-cross-connect)
- **Cloud LANs.** A manually created LAN starts in `implementation`. Each observed LAN supplies `status=production`. A complete synchronization, including an empty LAN inventory, sets a LAN missing past the configured interval to `obsolete` (`delete_policy=update`, `delete_policy_update=status:obsolete`). An incomplete VDC or LAN list withholds the LAN source and preserves the existing lifecycle states. When the same Cloud and local LAN ID reappear, the existing CI returns to `production` with its gateway relationships.
- **Virtual machines.** Each observed server supplies `status=production` independently of its power state. Once the interval has elapsed, a successful VM synchronization, including a complete empty listing, marks a missing VM obsolete (`delete_policy=update`, `delete_policy_update=status:obsolete`). An incomplete server listing stops the VM source. The native mass-disappearance guard applies. A returning server restores the same CI to `production`.
- **Logical interfaces and NIC address assignments.** Native sources use `delete_policy=delete` with separate native IPv4 and IPv6 link sources on Bridge. A complete inventory can expire replicas for missing records. The engine deletes source-created destinations and retains pre-existing ones. A failed page, conflicting placement or incomplete target read withholds the affected sources before staging. An explicit empty host array permits withdrawal for that family. [VM interface identity and withdrawal](https://github.com/rudnerbjoern/iTop-br-cloud-datamodel/blob/main/docs/architecture/adoc/09_architecture_decisions.adoc#vm-interface-identity)
- **VDC IPv6 allocation links.** With the bridge and IPv6 management, the first importable allocation creates its VDC's source for `lnkCloudToIPObject`. The preceding native `IPv6Block` source creates or reuses the block by customer and both boundaries of the reported /56. The block survives allocation withdrawal. A new prefix or explicit null lets the source retire its own previous link after the interval (`delete_policy=delete`). A missing VDC keeps its links. An omitted allocation field or a failed or ambiguous block reconciliation prevents the link update. Pre-existing manual links survive, including a manual link that already satisfies the allocation. The Cloud source omits the IP object list.

## NAT gateway reconciliation

The synchronization run reads the VDC, LAN and NAT gateway lists before importing the topology.
An incomplete NAT gateway list or invalid attachment withholds the NAT sources. A failed rule collection
withholds the rule source. Independent sources run with their own complete inputs, and the command reports the failed scopes. Ranks 18–22 import gateways, LAN attachments, public addresses, rules and LAN-side addresses in that order.
Each rule can therefore reference a public address assignment already synchronized on its gateway.

| iTop class                     | Identity within this import               | Source fields                         |
| ------------------------------ | ----------------------------------------- | ------------------------------------- |
| `CloudNatGateway`              | Cloud, customer and gateway UUID          | Gateway name and provider resource ID |
| `CloudNatGatewayLan`           | Gateway and private Cloud LAN             | `lans[].id` in the gateway’s VDC      |
| `CloudNatGatewayLanAddress`    | LAN attachment and canonical host address | `gatewayIps[]` host address           |
| `CloudNatGatewayPublicAddress` | Gateway and canonical host address        | `publicIps[]` host                    |
| `CloudNatGatewayRule`          | Gateway and provider rule UUID            | Rule filters and translation address  |

A rename updates the existing gateway. A change to the CIDR mask alone keeps the existing host assignment. A reported private IP belongs to its LAN attachment even
when another VDC uses the same address or LAN number.

The source scope includes the customer, provider and optional contract. Each row
has a stable external key incorporating its provider parent identity. On first
import iTop creates a record when there is no match, updates a unique match
and reports ambiguous matches. A native replica binds the source row to that
record. The NAT sources retain missing records (`delete_policy=ignore`),
including after a complete empty list. Unrelated manual records remain in place.

Without TeemIP the assignment key uses the canonical host in `address`.
The bridge replaces that field with the required `ipaddress_id`. The IPv4 and
IPv6 sources synchronize TeemIP hosts before the assignments resolve their
references. A private IPv4 host may have no subnet. When the source supplies a private subnet, the Cloud must link to the subnet or its parent block. TeemIP determines membership from its subnet mask.

## Classic load balancer reconciliation

Ranks 48 and 49 import the classic balancer and its NIC memberships from the same Compute inventory. The membership source submits the balancer and NIC UUIDs for native iTop reconciliation. See the [Classic Load Balancer decision](https://github.com/rudnerbjoern/iTop-br-cloud-datamodel/blob/main/docs/architecture/adoc/09_architecture_decisions.adoc#cloud-classic-load-balancer) for address ownership, native expiry and partial inventory handling.

## Network load balancer reconciliation

The Compute API supplies the load balancer UUID, name, LAN roles and host lists.
The balancer source updates the name and both LAN references. Each LAN must
resolve within the owning VDC and customer.

| iTop class                                | Identity within this import | Source fields                                               |
| ----------------------------------------- | --------------------------- | ----------------------------------------------------------- |
| `CloudNetworkLoadBalancer`                | Cloud, customer and UUID    | `name`, `listenerLan`, `targetLan`                          |
| `CloudNetworkLoadBalancerListenerAddress` | Load balancer and host      | `ips[]`                                                     |
| `CloudNetworkLoadBalancerBackendAddress`  | Load balancer and host      | `lbPrivateIps[]` host address                               |
| `CloudNetworkLoadBalancerForwardingRule`  | Load balancer and rule UUID | Rule ID, name, listener IP and port, protocol and algorithm |
| `CloudNetworkLoadBalancerRuleTarget`      | Rule, target IP and port    | `targets[].ip`, `port` and `weight`                         |

Three native synchronization sources import the balancer, its listener addresses
and its backend addresses. Each source creates a missing CI, updates a unique
match and reports ambiguous matches. A replica binds the row to its destination
across renames and prefix changes. The sources retain missing rows, including
after a complete empty list. Incomplete coverage or an invalid load balancer address withholds the load balancer sources.

Both address sources use `address` on the standalone model and `ipaddress_id`
on the TeemIP bridge. The IP sources at ranks 10 and 11 also serve NAT gateways.
They resolve a public listener in the configured TeemIP address organization and private
listeners and backend hosts in the Cloud's linked networks.

The forwarding rule source runs after listener address assignments. Each rule references its own balancer's listener. The target source follows the rule source and, on Bridge, uses the shared host in the backend network context. Each native source expires confirmed withdrawals after the full-load interval. An incomplete rule list preserves both rules and targets. A missing or malformed target list preserves memberships, while an explicit empty list confirms that the rule has no targets. [Forwarding rule decision](https://github.com/rudnerbjoern/iTop-br-cloud-datamodel/blob/main/docs/architecture/adoc/09_architecture_decisions.adoc#cloud-nlb-forwarding-rules)

## VPN gateway reconciliation

The selected regional VPN lists feed separate sources for `CloudIpsecGateway`
and `CloudWireGuardGateway`, both derived from `CloudVpnGateway`. The parent
Cloud supplies the location. The gateway replica key is `VDC-UUID/gateway-ID`.
An incomplete list or invalid connection contributes no rows for its region
and protocol. Complete scopes still refresh their records. Later independent sources, including managed database inventory, run before the command reports the failure. A gateway whose local VDC is absent from a complete Compute
inventory is skipped individually under the [shared VPN coverage rules](https://github.com/rudnerbjoern/iTop-br-cloud-datamodel/blob/main/docs/architecture/adoc/08_concepts.adoc).

Both sources import the IONOS tier and public endpoint. IPsec also imports
the IKE version. WireGuard imports the listen port and has a separate source
for interface addresses. Both types have sources for LAN attachments and
LAN-side addresses. With TeemIP, an endpoint change updates the reference
to the shared host. Provisioning status belongs to the local inventory report.
WireGuard peers and IPsec tunnels have separate native sources per gateway. Both types appear on the gateway's VPN connections tab. [Connection identity, coverage and withdrawal](https://github.com/rudnerbjoern/iTop-br-cloud-datamodel/blob/main/docs/architecture/adoc/09_architecture_decisions.adoc#cloud-vpn-connections) · [VPN import fixtures](../tests/vpn-import.php)

## Native iTop and TeemIP mappings

The base data model requires the iTop 3.3 virtualization and container modules. The optional bridge links Clouds to existing blocks and subnets when the generic cloud module and TeemIP IP Management are installed. The IONOS allocation import also requires TeemIP IPv6 Management. Other TeemIP mappings depend on the corresponding IP management and interface modules in the target installation. Review the installed model before defining source mappings. [iTop virtualization][virtual] · [iTop containers][containers] · [TeemIP descriptor][teemip]

### Compute, location and connectivity

- **VDC → `Cloud`.** This concrete `VirtualHost` subclass inherits the VM list. The collector resolves the customer and IONOS provider, then requires exactly one provider-owned `Location` whose name matches the IONOS location code. Several VDCs can reference that location. Missing access protection maps to `unknown`. [Location resolver](../collectors/src/VdcResolver.php) · [Cloud model][virtual]
- **Server → `VirtualMachine`.** The Base stages complete server listings with a VDC UUID/server UUID row key. On first import iTop matches name, customer and resolved hosting Cloud. The source updates a unique match, creates on a miss and reports multiple matching CIs. On repeat it uses its bound replica. The VM stores the server UUID in the neutral `provider_resource_id` and the server type in `ionos_server_type`. Its linked Cloud holds the VDC UUID. CPU and RAM use native VM fields. The source also imports the optional IONOS hostname into `VirtualMachine.hostname`. [VM identity and hostname ownership](https://github.com/rudnerbjoern/iTop-br-cloud-datamodel/blob/main/docs/architecture/adoc/09_architecture_decisions.adoc#vm-reservation-adoption) [Virtual machine import](../README.md#virtual-machines-and-reservations) · [Virtualization model][virtual]
- **NIC → `LogicalInterface`.** The interface source resolves the required `virtualmachine_id` by server UUID in its customer/provider Cloud and resolves the LAN number inside the same Cloud. The native NIC UUID identifies the source row. [Interface specification](https://github.com/rudnerbjoern/iTop-br-cloud-datamodel/blob/main/docs/architecture/adoc/09_architecture_decisions.adoc#vm-interface-identity) · [TeemIP virtualization adapter][adapter]
- **LAN → `CloudLan`.** Resolve `cloud_id` within the IONOS provider using the VDC UUID. Reconcile on the resulting Cloud and the local LAN `provider_resource_id`. Use the customer organization of the parent Cloud. The native `VLAN` class requires `vlan_tag` and `org_id`. A provider's LAN number alone does not prove the network's IEEE 802.1Q tag. A native `VLAN` can be linked after an explicit, validated mapping. [Configuration management model][core]
- **Storage.** `CloudBlockVolume` represents a disk throughout its lifecycle. The volume has a required Cloud and an optional VM attachment. The [volume decision](https://github.com/rudnerbjoern/iTop-br-cloud-datamodel/blob/main/docs/architecture/adoc/09_architecture_decisions.adoc#cloud-block-volume-import) explains identity, coverage and native expiry. The optional storage model represents a managed NFS cluster as `CloudNAS` and its shares as native `NASFileSystem` objects linked by `nas_id`. The collector stages the regional clusters before their shares. [Managed file storage decision](https://github.com/rudnerbjoern/iTop-br-cloud-datamodel/blob/main/docs/architecture/adoc/09_architecture_decisions.adoc#managed-file-storage). [Storage model][storage]
- **Network appliances.** `NetworkDevice` with its device type is a native candidate for basic appliance inventory. iTop supplies the Load Balancer type. The NAT gateway and network load balancer imports use the classes described above to represent LANs and address assignments. Application load balancers use the same managed balancer LAN roles. Their HTTP and HTTPS rules can forward to independently imported target groups. [Network device model][core] · [Network resource catalog](resource-catalog.md#networking-dns-and-security)

### Container classes and relationships

The following mappings are candidates for future sources. The current collector does not synchronize container classes.

- **Cluster → `ContainerCluster`.** A managed cluster is a candidate for this concrete subclass of abstract `ContainerVirtualHost`. The target inherits `FunctionalCI` name and organization. Use the cluster's provider ID as the source key. Node pools describe scheduling, placement and capacity. A pool and a cluster must retain separate identities.
- **Node → `ContainerHost`.** The required `system_id` targets a `FunctionalCI` and the native selector admits `Server`, `VirtualMachine` and `Cloud`. Select the actual backing VM or server when its identity is known. A `Cloud` target is possible where the deployment semantics justify it. A region alone is insufficient. `containercluster_id` links the host to a cluster in the same organization. `role` distinguishes master, worker and standalone hosts. A pool may reference several nodes and may reference a VDC independently of the cluster.
- **Registry artifact → `ContainerImage`** when confirmed as a container image. iTop requires `name`, `publisher`, `version` and `image`. A source needs a justified value for each. Reconcile immutable artifacts using the registry, repository and manifest digest. Record mutable tags as observations. A repository namespace can be used as the publisher only after an ownership mapping. An artifact with an unknown publisher or ambiguous media type remains unresolved. `ContainerImageType` and `Software` are optional links. `ContainerImage` derives directly from `cmdbAbstractObject`.
- **Deployment → `ContainerApplication`** when workload evidence becomes available. Its required `containervirtualhost_id` points to a `ContainerVirtualHost`. Native iTop computes the inherited `system_id` from this value. The native `lnkContainerApplicationToImage` relation links an actual application to the images it uses. The infrastructure and registry APIs do not establish this runtime use. [iTop 3.3 container classes and selectors][containers]

### IP address management

- **Normalize facts before reconciliation.** `ipFacts` retains literals, address family, origin field and optional prefix. Preserve whether an address was assigned to a NIC, exposed by a gateway, listed as a listener, used by a backend or present in a firewall rule. Matching text in two fields does not automatically identify the owner of that address.
- **IPv4 and IPv6 addresses.** Use `IPv4Address` and `IPv6Address`. Resolve an existing customer address space and, where available, its subnet and network context. Compare canonical addresses. The `org_id` on `IPObject` is mandatory. The native models support subnet references on addresses. Overlapping private space across VDCs or routing domains can make even an organization plus address ambiguous. Keep the scope unresolved until the subnet or VRF can distinguish the address.
- **Subnets and blocks.** `IPv4Subnet` and `IPv6Subnet` require a same-family parent `block_id`, IP and mask. Choose `IPv4Block` or `IPv6Block` only for an evidenced administrative allocation. A single host address with a prefix, a NAT source or destination filter, a backup connection or a list of reserved addresses does not establish an administratively owned subnet or block. Operators prepare the parent IPv4 blocks for each datacenter as described in the [collector setup](../README.md#prepare-ipv4-blocks-for-each-virtual-datacenter). The TeemIP subnet source imports a reported LAN IPv4 prefix under the smallest Cloud-linked block covering the entire prefix. A tie for the smallest address span or a competing unlinked block of equal or smaller span prevents placement. [LAN IPv4 subnet placement](https://github.com/rudnerbjoern/iTop-br-cloud-datamodel/blob/main/docs/architecture/adoc/09_architecture_decisions.adoc#lan-ipv4-subnet-placement) TeemIP can associate an existing IPv4 address when a covering subnet is added later. Create native ranges only with evidence of the interval and parent.
- **Interface links.** The Bridge uses `lnkIPInterfaceToIPAddress` when the host resolves in the verified address space. TeemIP exposes these native pairs in the inherited `ip_list`. Bare writes the first IPv4 host in provider order to `ipaddress`. The inventory report retains all observations, including provider prefixes and hosts that cannot be linked. A VM's `managementip_id` requires independent evidence for the management role. [TeemIP IPv4 model][ip4] · [TeemIP IPv6 model][ip6] · [TeemIP virtualization adapter][adapter]

### Other managed services

- **Databases.** `DBServer` is a `SoftwareInstance` with a required host. `DatabaseSchema` has a required `dbserver_id`. MariaDB, PostgreSQL, MongoDB and Valkey synchronize one `CloudDatabaseService` per regional cluster UUID within the configured account and one logical `DBServer` hosted on that service. The IONOS service fields record the observed database version and instance count. The neutral service records [the backup storage location, retention period and scheduled snapshot hours](https://github.com/rudnerbjoern/iTop-br-cloud-datamodel/blob/main/docs/architecture/adoc/09_architecture_decisions.adoc#database-backup-settings) from the same regional v2 cluster response. Each DBServer references the native catalog entry for its engine, version and configured software vendor. The catalog supplies the displayed end-of-support date. The server status is initialized to active. The native service source sets the optional LAN (resolved within its VDC) and one host address directly on the service. TeemIP installations reference a shared IP address. Other installations store the host literal. See the [managed database decision](https://github.com/rudnerbjoern/iTop-br-cloud-datamodel/blob/main/docs/architecture/adoc/09_architecture_decisions.adoc#managed-database-service). The regional PostgreSQL, MariaDB and MongoDB v2 cluster responses can supply the provisioned database name for a native schema under that cluster's server. Missing names preserve existing schemas. Valkey reports its primary endpoint and total node count without a database catalog. Operators can document additional databases under any of these engines and can rename an imported MariaDB schema. The neutral `dns_name` on the service records the provider's reported cluster endpoint. [Configuration management model][core]
- **DNS, circuits and networks.** TeemIP `Domain` is a candidate for a customer-owned DNS domain. A hosted secondary zone or DNS record is a different entity from domain registration. TeemIP `WANLink` can describe a validated carrier circuit and `VRF` a verified routing context. A service product name, VPN endpoint or private LAN alone cannot substantiate those relationships. [TeemIP network model][network]
- **Other resource families.** Observe the service instance or configuration with its native IONOS identity for certificates, distributions, scaling groups, backups, pipelines, topics and gateways. Reference catalogs such as versions, regions and model offerings are useful for enrichment. A product-specific CI proposal needs a defined lifecycle, owner, relationship and intended CMDB use. [Resource catalog](resource-catalog.md)

## Evidence required before enabling CMDB writes

The repository provides local import fixtures for [VDCs, LANs and IPv6
allocations](../tests/vdc-sync.php), [VM reservation adoption and lifecycle](../tests/vm-import.php),
[NAT](../tests/nat-import.php), [network load balancers](../tests/nlb-import.php)
and [VPN](../tests/vpn-import.php). The [source definition tests](../tests/Unit/NetworkSourceDefinitionTest.php)
check the native templates. These files describe the available checks.
The [modeling backlog](modeling-backlog.md) tracks remaining acceptance work.

Before enabling another family, verify its customer and parent resolution,
initial match fields, replica keys, field authority and disappearance policy.
Exercise ambiguous matches and incomplete listings in an isolated iTop 3.3
installation. For mappings affected by TeemIP, cover both installation variants.

[base]: https://github.com/Combodo/itop-data-collector-base/blob/1.5.1/exec.php
[azure]: https://github.com/Combodo/itop-data-collector-ms-azure/blob/master/main.php
[intune]: https://github.com/Combodo/itop-data-collector-ms-intune/blob/master/main.php
[synchro]: https://www.itophub.io/wiki/page?id=3_3_0:advancedtopics:data_synchronization
[virtual]: https://github.com/Combodo/iTop/blob/3.3.0/datamodels/2.x/itop-virtualization-mgmt/datamodel.itop-virtualization-mgmt.xml
[containers]: https://github.com/Combodo/iTop/blob/3.3.0/datamodels/2.x/itop-container-mgmt/datamodel.itop-container-mgmt.xml
[core]: https://github.com/Combodo/iTop/blob/3.3.0/datamodels/2.x/itop-config-mgmt/datamodel.itop-config-mgmt.xml
[storage]: https://github.com/Combodo/iTop/blob/3.3.0/datamodels/2.x/itop-storage-mgmt/datamodel.itop-storage-mgmt.xml
[teemip]: https://github.com/TeemIP/teemip-core-ip-mgmt/blob/3.3.1/extension.xml
[ip4]: https://github.com/TeemIP/teemip-core-ip-mgmt/blob/3.3.1/teemip-ip-mgmt/datamodel.teemip-ip-mgmt.xml
[ip6]: https://github.com/TeemIP/teemip-core-ip-mgmt/blob/3.3.1/teemip-ipv6-mgmt/datamodel.teemip-ipv6-mgmt.xml
[adapter]: https://github.com/TeemIP/teemip-core-ip-mgmt/blob/3.3.1/teemip-virtualization-mgmt-adaptor/datamodel.teemip-virtualization-mgmt-adaptor.xml
[network]: https://github.com/TeemIP/teemip-core-ip-mgmt/blob/3.3.1/teemip-network-mgmt/datamodel.teemip-network-mgmt.xml
