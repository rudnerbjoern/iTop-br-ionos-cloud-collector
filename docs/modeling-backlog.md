# IONOS inventory modeling backlog

**NET-1 (VM interfaces)** is the next modeling task, followed by **VOL-1 (block volumes)** and **DB-1 (managed databases)**. Start DB-1 with MariaDB, then PostgreSQL. The native VM import is implemented. The shared architecture exists and has a remaining review item.

## What is already available

- **VDC and LAN.** The collector imports VDCs as native `Cloud` objects and LANs as `CloudLan` under their VDC. With the bridge and IPv6 Management, each observed VDC can have a native source for its /56 allocation. A matching manually created block link survives withdrawal.
- **VM.** Native `VirtualMachine` objects appear under the hosting Cloud. A matching reservation can keep its iTop ID and existing relationships.
- **Gateways and load balancers.** NAT includes public addresses, LAN attachments and LAN-side addresses. Network load balancers include listener and backend LANs and address assignments. IPsec and WireGuard use separate concrete classes and native sources. Both have public endpoints and LAN attachments. WireGuard also has interface addresses.
- **TeemIP.** With the optional bridge, the network sources share IPv4 hosts and, when available, IPv6 hosts. Without the bridge, the supported gateway and load balancer address fields hold their literal values.

The [synchronization entry point](../collectors/main.php), [launch sequence](../collectors/params.distrib.xml) and [target configuration](../README.md#itop-target-and-synchronization) identify the active imports. `--configure_only` prepares the shared sources. VDC-specific allocation sources are initialized when the default import observes the VDC. The wider [read plan](../collectors/resources.json) supplies the standalone inventory report. The [synchronization selection](../collectors/src/Run.php) selects only the collection paths used by the active imports.

## Existing architecture and VM implementation

### ARC-1 · Complete the shared cloud inventory architecture

**Implemented.** The neutral model repository contains all twelve English arc42 chapters, embedded template help, a class index, collector phase and capability tables, and a renderer for the project and help editions. The chapters trace an IPsec gateway from the regional API through native synchronization to the installed gateway. The VM reservation decision is also maintained there. [Chapter index and build instructions](https://github.com/rudnerbjoern/iTop-br-cloud-datamodel/blob/main/docs/architecture/README.md)

**Remaining review.** Reconcile the class-index summary with the current XML. The checked-out neutral and IONOS modules define or extend 16 distinct class IDs, and the bridge brings the total to 17. The index introduction still quotes the earlier counts of 14 and 15. Review the chapters against their help blocks and record the results of the following checks.

- Check that chapters 1–4 identify the stakeholders, constraints, boundaries and solution strategy. Chapters 5–8 should trace the successful and partial gateway import, both deployment profiles and the rules for identity and ownership.
- Check that chapters 9–12 distinguish implemented decisions from proposals such as DB-1 and describe observable quality scenarios, current risks and consistent terminology.
- Build both editions with `npm run docs:architecture`. Check navigation, diagrams and cross-references in both outputs, with project content in each and template guidance only in the help edition.

### VM-1 · Virtual machines in their VDC

**Implemented.** On first import iTop reconciles the VM name, customer and hosting Cloud. The replica key combines the VDC UUID and server UUID. The neutral `VirtualMachine.provider_resource_id` stores the server UUID, and `ionos_server_type` stores the IONOS type. A provider rename preserves the CI and existing interface links. Reported VMs enter `production`. After the full-load interval (seven days by default), a successful complete sync can mark a missing VM `obsolete`. A reappearing VM returns to `production` on the same CI. An incomplete server list stops the VM source. [Native source](../collectors/VmCollector.json) · [Reservation and lifecycle fixture](../tests/vm-import.php) · [Operator guide](../README.md#virtual-machines-and-reservations)

The VM fixture uses a manually created logical interface to verify relationship preservation. Importing NICs from IONOS belongs to NET-1.

## Next modeling deliveries

All items from NET-1 onward describe open CMDB modeling or synchronization work. Their IDs and acceptance examples can be used in implementation issues. A read operation establishes source coverage. Check the [resource catalog](resource-catalog.md), [projected inventory attributes](../collectors/src/Inventory.php) and [iTop mapping analysis](design.md) before implementing an item.

### NET-1 · VM interfaces, LAN membership and addresses

- **Available input.** The report collects `/datacenters/{datacenterId}/servers/{serverId}/nics`. It can project LAN, MAC and reported address fields. The default sync already imports the VM and LAN parents.
- **Depends on** VM-1 and the existing LAN import. Map each server NIC to native `LogicalInterface`. Resolve its LAN number within its VDC. Preserve each reported address, family and supplied prefix. With TeemIP, resolve the host in the customer's matching address space.
- **Accept when** a VM with two NICs on different LANs shows the correct LAN and reported IPv4 and IPv6 addresses on each NIC in the base model. Add a second VDC using the same LAN number and private address. Both VDCs must retain distinct NICs and LANs. With TeemIP, verify each host link resolves in the correct subnet or routing context. Remove the distinguishing context from the fixture and repeat the import. The reported address must remain visible on its NIC and the ambiguous host link must remain unresolved. [IP address management](design.md#ip-address-management)

### VOL-1 · Block volumes and VM attachments

- **Available input.** The read plan collects both `/datacenters/{datacenterId}/volumes` and `/datacenters/{datacenterId}/servers/{serverId}/volumes`. The same volume can occur in both scopes.
- **Depends on** the VDC import for volumes and VM-1 for attachments. Use the VDC volume list for identity and the server volume list for attachment. Record name, provider ID, capacity and tier when present. During design, check if the source can supply the storage system and LUN required by native `LogicalVolume`. If either is unknown, model a cloud volume under its VDC.
- **Accept when** an attached volume and a detached volume are both visible under the VDC. Move the first volume to another VM. After import it retains its ID, its former attachment is gone and the detached volume is still present.

### DB-1 · Managed database services

**Model.** Use a shared, provider-neutral base class for managed database services wherever feasible. Check existing iTop classes first. Native `DBServer` requires a host through `SoftwareInstance.system_id`. For services whose backing host is hidden, a shared class derived from `FunctionalCI` in the generic cloud model is a candidate. Define customer organization, engine, provider resource ID and reported location once. Use the engine field to distinguish services. Introduce a subclass only for engine-specific attributes or relationships that need one. If an engine cannot use the common base, document the concrete constraint in its issue. [Existing iTop mapping analysis](design.md#other-managed-services)

**Scope.** Use one issue per engine. Import clusters or replica sets and their reported backups or snapshots. Link individual databases where the API lists them and identifies the parent. For backups, resolve the parent from a verified cluster ID in the response or the explicit parent path. PostgreSQL v1 lists backups and databases under `/clusters/{clusterId}`. MariaDB and PostgreSQL v2 list backups separately. If the available attributes give only location and type, leave the parent unresolved. [Database inventory coverage](resource-catalog.md#databases-and-event-streaming)

**Delivery order and acceptance by engine**

1. **MariaDB.** Establish the shared service model. Import two synthetic clusters with the same display name via the Berlin and Frankfurt endpoints. After two imports, the service list shows two MariaDB CIs with stable, distinct IDs. Include one cluster observed through both API generations with confirmed identity and verify it appears once. A backup with a verified cluster ID links to that cluster. A backup with only location and type stays unlinked even when the location matches.
2. **PostgreSQL.** Add a synthetic PostgreSQL cluster via Berlin alongside the two MariaDB fixtures. After two imports, one query on the shared base class returns all three CIs with the correct engines and stable IDs. Verify the same backup-parent rule for PostgreSQL.
3. **MongoDB.** Seed previously imported clusters, then run a successful v2 collection alongside a v1 cluster request returning HTTP 404. Repeat with HTTP 410. In both cases, reconcile the v2 data, report the v1 scope as unknown and the run as incomplete, and preserve the CIs previously observed in that scope.
4. **In-Memory DB.** Import a snapshot with a restore reported by the v1 API. Keep the restore as operational history associated with that snapshot. After a repeat import, the snapshot retains its ID and the restore creates no separate CI.

## Extend the network inventory

The read plan includes NAT rules, forwarding rules, target groups, VPN tunnels and peers, IP reservations, Private Cross Connect, security groups, classic load balancers and flow logs. These resources can appear in the standalone report. The current native sources handle gateway, LAN, load balancer and host inventory. The following items add their remaining relationships or new CI types.

- **NLB-1 · Forwarding rules and targets.** Show listener IP, port, protocol, distribution algorithm and target IPs, ports and weights under each network load balancer. Accept a rule on port 443 with two targets on 8443. Remove one target and verify the rule, the other target and the load balancer's own backend addresses keep their identities.
- **VPN-1 · IPsec tunnels and WireGuard peers.** Attach each tunnel or peer to its protocol-specific gateway and show its reported remote networks. Accept two gateways with overlapping remote prefixes. Removing a peer from one gateway affects only that peer. Use inventory fields that exclude keys and configuration exports. Verify the projection includes the remote networks required by this acceptance case.
- **NAT-1 · NAT rules.** Show each rule under its gateway with its reported protocol, translation address and source or destination filters. Accept a rule referring to an external CIDR. Its filter remains readable and the customer's TeemIP allocations stay unchanged.
- **NET-2 · Reserved IP pools.** Model a provider reservation and its member addresses. Reuse TeemIP objects when organization and address space resolve uniquely. Accept a reservation containing multiple addresses, one already referenced by a gateway. A repeat import preserves that host ID and its gateway link.
- **NET-3 · Private Cross Connect.** Show the provider connection and its evidenced LAN endpoints. Accept two VDCs linked to the same connection. Removing one endpoint preserves the connection and its remaining endpoint.
- **SEC-1 · Security groups and interface firewalls.** Show groups and their rules under the VDC and show NIC-specific rules on the interface from NET-1. Import membership only where reported. Accept two interfaces with different rules and one external source prefix. Verify each rule appears under the correct owner.
- **ALB-1 · Application load balancers.** Model the load balancer, listener and target LANs, forwarding rules, reusable target groups and their members. Accept two rules sharing one group. Remove one rule and verify the surviving rule still leads to the same group and targets.
- **LB-1 · Classic load balancers.** Depends on NET-1. Link each classic load balancer to its reported balanced NICs. Accept a member moving between two balancers while its NIC identity stays stable.
- **LOG-1 · Flow log configurations.** Attach each configuration to its reported NIC, NAT gateway or load balancer as its parent model becomes available. Accept two parents with identically named configurations. Verify the destination and enabled state against the source for each.

## Compute, storage and managed services

The read plan covers the resource families below. The [projection](../collectors/src/Inventory.php) selects fields explicitly. For example, DNS record contents and certificate validity dates are outside the current projection. Define the fields needed by each acceptance case before adding a native source.

- **VM-2 · Auto Scaling groups and GPUs.** Depends on VM-1. Link scaling group members to existing VMs and record reported GPU attachments on their servers. Accept a VM observed in both the compute and scaling APIs as one CI. A membership change preserves the VM.
- **VOL-2 · Snapshots, private images and mounted media.** Builds on VOL-1 and VM-1. Track customer snapshots and images, source volume references when supplied, and server media attachments. Accept a detached snapshot and one private image mounted by two servers. Unmounting the image on one server preserves the image.
- **BKP-1 · Backup units.** Represent each observed unit for its customer. Accept two units under the same contract and verify both on repeat import. Record workload protection only when a source supplies the workload-to-backup relationship.
- **NFS-1 · Managed file storage.** Model clusters and shares. Evaluate native `NAS` and `NASFileSystem` against the mandatory NAS parent. Accept equal share names on two clusters. Renaming one share preserves its identity and parent.
- **DNS-1 · DNS zones and records.** Model primary and secondary zones, their records and separately sourced reverse records. Accept two zones with the same relative record name and a record pointing outside the customer network. Preserve the correct zone and record value.
- **CERT-1 · Certificates.** Model certificates, automatic certificate resources and provider references. Accept two certificates for the same domain with distinct provider IDs. Show their individual validity periods when reported.
- **EDGE-1 · API gateways and CDN.** Model API gateways with their routes, and CDN distributions with evidenced origins. Link certificates from CERT-1 when their IDs resolve. Accept two gateways with the same route path and a distribution with an external origin.
- **K8S-1 · Managed Kubernetes.** Model clusters, node pools and observed nodes. Evaluate native `ContainerCluster` and `ContainerHost`. Use VM-1 when a backing VM can be identified. Accept a pool with desired capacity three and two observed nodes. Display both values and exactly two observed nodes.
- **REG-1 · Container registries.** Model registries, repositories and artifacts with their digests. Map eligible images to native `ContainerImage` when its required fields are present. Accept a tag moving to a new digest and preserve the registry context for both artifacts.
- **KAFKA-1 · Event streams.** Model Kafka clusters and their topics. Accept identically named topics on two clusters. Removing a topic affects only the matching cluster.
- **OBS-1 · Observability pipelines.** Model configured logging, monitoring and tracing pipelines with product and region. Accept two pipelines with the same name across services. A partial regional response preserves the last complete inventory for that scope.

## Work that needs another inventory source

- **S3-1 · Customer buckets.** The current management adapter lists regions. Add an S3 bucket-list reader with S3 credentials first, then model bucket identity and ownership. Accept two customer buckets and a run without bucket-list permission. The latter leaves the known bucket inventory intact.
- **APP-1 · Running Kubernetes workloads.** After K8S-1, add a scoped Kubernetes workload reader. Link an observed deployment to its namespace, cluster and, where resolved, image digest from REG-1. Accept the same deployment name in two namespaces and verify two identities.

Provider locations, hardware templates, public images, supported engine versions and AI Model Hub entries serve as reference data. Backup plans, protected workloads and recovery activity need separate backup-service evidence before they can be added to the backlog as implementation issues.

## Taking an item into implementation

1. Open a collector issue with the backlog ID, selected read paths, parent scope, proposed iTop classes and acceptance example. Record which fields the inventory report already projects and which must be added.
2. Put reusable classes and relationships in the [generic cloud model](https://github.com/rudnerbjoern/iTop-br-cloud-datamodel), provider fields in the [IONOS extension](https://github.com/rudnerbjoern/iTop-br-ionos-cloud-datamodel), and provider reads, row preparation and native source definitions in this collector. The iTop synchronization engine reconciles and writes the submitted rows. An item that can use existing classes may need only a collector change.
3. Run the acceptance example twice and compare object and link IDs. Exercise an incomplete source list and a manual record in the same scope. For address work, verify the base model and the TeemIP bridge. Record the tested commits and the visible result in the issue, then link the completed issue from this backlog.
