# Cloud inventory roadmap

Current implementation work is tracked in the [backlog](backlog.md).

## Future release

These features are planned for a later release. The target version and delivery date are open.

### LOG-1 · Flow log configurations

The collector already inventories the four Cloud API v6 flow log lists. [IONOS allows one configuration per NIC, NAT gateway, network load balancer or application load balancer](https://learn.cloud.ionos.com/foundational/products/Network_Services/flow-logs.html). Import the configuration without reading individual log records.

Keep the provider ID and name alongside [the reported properties][flow]. The action filter selects `ACCEPTED`, `REJECTED` or `ALL` traffic. Direction selects `INGRESS`, `EGRESS` or `BIDIRECTIONAL` traffic at the monitored resource. Even for ingress alone, the log files travel **from the monitored resource to the bucket**. The API supplies no configuration-level enabled flag.

#### DataFlow options

| Option | Benefit | Limitation |
| --- | --- | --- |
| Use native `DataFlow` unchanged | Provides incoming and outgoing lists and a graph of log delivery. | Requires two `FunctionalCI` endpoints. A NIC cannot be the source, and the bucket must already exist in iTop. There are no dedicated fields for configuration UUID, action or direction. |
| Derive `CloudFlowLog` from `DataFlow` | Adds structured provider identity and traffic filters. | Inherits the endpoint restrictions and mandatory status and frequency. The configuration supplies neither a delivery schedule nor a reliable activity status. |
| Store the settings on each monitored object | Fits the current IONOS limit of one configuration per resource. | Repeats fields across interfaces, gateways and managed balancers. The configuration loses its independent identity and lifecycle. |
| Keep a separate `CloudFlowLog` with an optional DataFlow bridge | Preserves all four owner types and the full destination, even without S3 inventory. | Showing the export in the native graph would require an additional synchronized record. |

#### Recommended model

Follow the `CloudFirewallRule` pattern. Derive a neutral `CloudFlowLog` from `cmdbAbstractObject` with `provider_resource_id`, `name`, `action`, `direction` and `destination`. Populate exactly one owner key and show the configuration on that owner.

- `logicalinterface_id` references the monitored `LogicalInterface`.
- `nat_gateway_id` references a `CloudNatGateway`.
- `managed_load_balancer_id` references the shared `CloudManagedLoadBalancer` for NLBs and ALBs.

Preserve the complete `properties.bucket` value, including any key prefix. Set optional `bucket_id` only when the bucket name and ownership context identify one inventoried user-owned `CloudObjectStorageBucket`. Missing S3 access or an ambiguous match must leave the configuration visible. TeemIP network flows describe communications and do not capture this logging policy.

#### Open decision on the optional bridge

Decide whether the native graph justifies a separate `br-cloud-datamodel-bridge-for-dataflow` module and synchronization source. With [iTop 3.3 Flow Map](https://github.com/Combodo/iTop/blob/3.3.0/datamodels/2.x/itop-flow-map/datamodel.itop-flow-map.xml) installed, a `DataFlow` of type **Network Flow Log** could represent a gateway or managed balancer exporting to a uniquely resolved bucket. Set both impact flags to `no` by default. A logging outage alone does not establish a service outage.

Keep NIC configurations on the exact interface. Using the VM as a substitute would hide which interface is monitored. Before enabling automatic export records, decide how to populate the mandatory status and frequency. The native defaults of active and daily are not provider observations.

#### Acceptance

- Import equally named configurations on different owners, including an ALB. Verify distinct provider IDs, filters, full destinations and owner lists across all four resource types.
- Verify that a missing or ambiguous bucket leaves the destination intact. A unique match links the bucket without losing its prefix.
- Preserve previous configurations after a failed child list. A complete empty list can retire the missing configuration without affecting the owner.
- If the bridge is adopted, verify the same inventory with and without Flow Map. Check that an ingress filter still produces an export toward the bucket and that no substitute VM or placeholder bucket is created.

### DNS-1 · DNS zones and records

**Recommendation.** Keep DNS inventory available on Bare and on installations with core IPAM alone. With the optional DNS bridge, use TeemIP's native `Zone` and concrete record classes for the data they can represent faithfully. The integration documents the provider configuration in iTop. Publishing a zone file to a DNS server is outside its scope. The model and behavior below were checked against the released [TeemIP 3.3.1 datamodel][dns-xml], [zone-file implementation][dns-renderer], [module manifest][dns-module] and [IONOS DNS API][dns]. The [TeemIP administrator guide][dns-model] describes views, record generation and DNS access rights.

#### Installation and ownership

- Put a separate optional `br-cloud-datamodel-bridge-for-teemip-zone-mgmt` module in the neutral repository. Use the existing [bridge module pattern][dns-bridge-pattern]. Select it only with both the generic cloud model and `teemip-zone-mgmt` selected. Declare support for the verified zone module version using the project's optional dependency convention, for example `teemip-zone-mgmt/3.3.1 || !(teemip-zone-mgmt/0.0.0)` alongside the generic module dependency. Upstream declares dependencies on `teemip-ip-mgmt`, `teemip-ipv6-mgmt` and `teemip-network-mgmt`. Installing the current cloud IPAM bridge alone must leave neutral DNS usable.
- Detect the DNS bridge and upstream module with the Base module check. Build the matching native synchronization sources using the existing source lifecycle. The neutral extension owns portable DNS fields and relationships; the bridge owns TeemIP references and presentations; IONOS response parsing stays in the collector. Keep bridge attributes optional for existing manually maintained TeemIP objects. Grant access through the applicable upstream DNS and project Configuration rights without extending access to other organizations.
- Treat a hosted zone, domain registration and DNS view as separate concepts. `Zone` inherits organization and name from `DNSObject`. It has **no required Domain**. Its optional `view_id` is filtered by organization. Leave it empty unless an explicit operator mapping identifies a view; IONOS zone kind does not supply one. Keep primary/secondary as provider role. TeemIP's `mapping` means forward, IPv4 reverse or IPv6 reverse. Its `lnkFunctionalCIToZone.authority` describes a DNS server's role and validates a restricted set of CI classes. Neither field represents an IONOS hosting role.
- Use one representation per provider observation. On a Bare or IPAM-only target use the neutral zone, record and reverse assignment. With the DNS bridge, a compatible zone is the native `Zone` itself. For a record the native model cannot carry, keep the neutral record and let the bridge reference its native parent zone in place of its neutral parent. Enforce exactly one parent for a zone-scoped record. An independently reported reverse assignment can stand alone. Expose children from the selected parent. Never create a shadow neutral zone just to hold exceptions.

#### Zone evidence and SOA

- Keep the existing primary and secondary zone lists, both per-zone record lists and the independent reverse list. Project zone UUID, `properties.zoneName`, description, reported enabled flag, `metadata.nameservers` and, for secondary zones, `properties.primaryIps`. Project record owner, type, content, TTL, priority, enabled and relevant metadata per endpoint. Primary per-zone GET has no offset argument; the paginated primary `/records` list carries `metadata.zoneId` when needed. Check completeness separately for the zone list, its records and its SOA evidence.
- **Primary zones.** Add one read of `GET /zones/{zoneId}/zonefile` per selected primary zone needing a native representation. This is a BIND text response outside the current JSON-list reader. Parse the origin, default TTL and apex SOA. Map `MNAME` to `sourcedname`, DNS mailbox `RNAME` to the email field `mbox`, and the numerical values to `serial`, `refresh`, `retry`, `expire` and `minimum`. Handle escaped mailbox labels, multiline SOA, comments and duration units. Validate that the origin matches the zone and the values fit iTop. `Zone.ttl` is the zone default. The SOA record's own TTL and its negative-cache minimum are distinct; TeemIP's renderer has no separate SOA-record TTL field. Keep the JSON records authoritative for identities and enabled flags. The export supplies SOA evidence, not a second set of record rows. Discard its raw text after projection. [IONOS primary zone export][dns-export]
- **Secondary zones.** The secondary zone list supplies primary IPs and nameservers. Its record wrapper supplies owner and zone metadata, without a per-record ID. The documented zone-file export applies to primary zones. A nameserver list, a primary IP or a successful transfer status cannot fill the SOA mailbox, timings and serial. Keep a secondary zone and its records in the neutral representation until the supported source provides complete, validated SOA evidence. No external DNS queries or zone transfers are required from the operator for this increment.
- **Write behavior.** Set `serial_update_method=managed_remotely` for newly imported native zones, using the provider serial. Native record writes and deletions invoke `IncreaseSerial()` and update their parent. This setting prevents local increments. TeemIP still writes the parent after a record change. Leave independently managed zones and the organization's global serial policy alone. Normalize native zone names to absolute DNS names; let TeemIP compute `full_name`. A failed or malformed refresh preserves the last successful representation. Never switch profiles or invent SOA values because a read failed.

#### Native record mapping

Use the reported FQDN and zone to establish the owner; check DNS label boundaries, handle the apex as `@`, and resolve relative domain-valued data against the origin before passing it to TeemIP. Preserve case and escaping in non-domain record data. An explicit provider TTL maps to `overwrite_zone_ttl=yes` and `ttl`; select inheritance only if it is established. An absent value must not overwrite a known TTL. [TeemIP record classes and filters][dns-xml]

- **A and AAAA.** `ARecord.ip_id` requires an `IPv4Address`; `AAAARecord.ip_id` requires an `IPv6Address`. Both filters require the record's organization. Pass the observed address through native external-key reconciliation only when it resolves uniquely to the right family and organization. The collector's separate IPAM organization can legitimately differ from the DNS organization. For external, ambiguous, missing or differently owned addresses use the neutral text-valued record. Do not create IPAM hosts, change ownership or select a numeric destination ID to make a record fit.
- **CNAME, NS, MX and SRV.** Map domain targets to `CNAMERecord.cname`, `NSRecord.nsname`, `MXRecord.exchange` and `SRVRecord.target`. Use `MXRecord.preference` and `SRVRecord.priority/weight/port` for the numeric components. IONOS has a separate priority property for MX, SRV and URI. Validate each API content format against examples, account for priority exactly once and diagnose conflicting values. An external hostname needs no matching CI. Include service owners with underscores, delegated NS owners and the root target in fixtures.
- **`CAA`, `DS`, `SSHFP` and `TLSA`.** Parse DNS fields into `CAARecord.flag/tag/value`, `DSRecord.key_tag/algorithm/digest_type/digest`, `SSHFPRecord.algorithm/type/fingerprint` and `TLSARecord.certificate_usage/selector/matching_type/data`. CAA's native tag enum accepts only `issue`, `issuewild` and `iodef`. Preserve any other valid tag in a neutral record. Check data length and exact round-trip before choosing a typed target.
- **TXT and public key data.** `TXTRecord.txt` stores text; TeemIP's renderer re-splits it into 255-byte strings and supplies its own quotes. Import only allowlisted content that survives parsing and rendering with the intended DNS meaning. Do not expose verification tokens or unapproved key/certificate payloads in diagnostics or fixtures. Although `OPENPGPKEYRecord.key` exists, enable that mapping only under an explicit payload policy. For excluded content retain permitted inventory metadata and indicate the omission.
- **Other IONOS types.** `ALIAS`, `SMIMEA`, `HTTPS`, `SVCB`, `CERT`, `URI`, `RP` and `LOC` have no matching specialized class in this release. `GenericRecord` requires a `ResourceRecordType` and has a string `payload`. Reuse it for a permitted, losslessly representable record when the type can be resolved by its mnemonic; supply missing permitted type catalog rows by native synchronization first. Preserve unsupported provider semantics such as ALIAS, data exceeding the field length, or sensitive payloads in the neutral representation according to the payload policy. Never recast an ALIAS as CNAME.
- **PTR.** `/reverserecords` supplies its own UUID, address and target name. A native `PTRRecord.hostname` is text, but `zone_id` must resolve to an appropriate reverse `Zone`. Determine the owner from the address, then require a unique authoritative zone in the right organization and view. Honor IPv4 classless delegation and IPv6 nibble boundaries. TeemIP's zone filter allows PTR in reverse zones, never in direct zones. Without a verified reverse zone, keep the independent neutral assignment. Do not create a reverse zone from an address or infer ownership from a forward name.

#### Identity, side effects and changes of representation

- Add an optional provider-scoped external identity to native `Zone` and `ResourceRecord` through the bridge. Use the reported zone UUIDs, primary-record UUIDs and reverse-resource UUIDs in the scope of their provider and resource family. For secondary records derive a deterministic key from the zone identity, canonical owner and type, and type-specific record data including distinguishing priority. Use a digest of unambiguously encoded components for the replica key; exclude TTL, enabled state and cleartext payloads from key text. The generic inventory reader currently rejects records without an item ID, so adapt the secondary-record path specifically. Preserve distinct members of the same record set.
- Set native sources to reconcile on the imported identity. The upstream zone reconciliation names organization, name and view; record defaults include name and organization and cannot distinguish two A records at one owner. Use a bridge key visible on the actual external-key target class for native parent resolution. Follow the [shared import lifecycle][lifecycle]. Leave manual or IPAM-created records outside provider ownership. An ambiguous pre-existing match is a finding, not permission to adopt or delete it.
- `ResourceRecord` has no enabled flag, and the stock zone renderer enumerates records without filtering by provider state. Represent a disabled record as neutral inventory attached to the zone, outside native record export. Keep the reported zone-level enablement visible separately. Treat native zone files for provider inventory as documentation, not authoritative copies for serving DNS; this also applies to whole disabled zones and zones with omitted records.
- Separate a change of destination class from an ordinary field update. A temporarily failed IP/SOA lookup or a newly installed module must not redirect an existing replica. For a confirmed transition (for example active to disabled), retire only the old **collector-owned** representation through its native source, after complete coverage and expiry, before activating the replacement. Until then the installed view can show the last synchronized state. A class change cannot be implemented by submitting the same key to two independent sources. If safe handover cannot be verified, report the pending transition and keep the last known CI. Do not automatically convert manual zones or cascade-delete native zones containing manual records.
- The upstream IP hooks can create, update and remove A, AAAA, CNAME and PTR records. The published module defaults to `no` for the two organization switches and disables its periodic release task. Check the effective settings for `IPConfig.ip_update_dns_records`, `remove_rr_on_ip_obsolete` and the optional `rr_release_on_ip_status` background task. Its cleanup matches records by address or target hostname and organization, without an ownership or view exemption for provider records. A dedicated view alone cannot isolate them. When active automation can claim the same records, use the neutral path for those record kinds or retain the last safe state and report the ownership conflict. Do not change global IPAM settings. Use documented read-only capability checks and the native synchronization interface for all writes. [TeemIP IP hooks][dns-xml] · [Background cleanup][dns-cleanup]

#### Delivery and acceptance

1. Implement and fixture-test the IONOS projection, secondary identities, text SOA reader and neutral Bare representation. Add bridge selection and native sources in dependency order: referenced view if mapped, owned zone, required type or existing IPAM address, then records. No registered domain, manually seeded record type or placeholder IP is a prerequisite. Validate that TeemIP's Hostmaster and the intended CMDB user see the appropriate records and the reverse navigation.
2. In Bare and core-IPAM-only capability checks, verify neutral DNS without the optional module. In the existing installed Bridge run include DNS Zone Management and assert the actual targets. Keep the standard combined acceptance run. Check stable IDs on repeat, a primary zone and two same-owner A values, an apex MX, external CNAME, secondary records without UUIDs, a classless IPv4 PTR and an IPv6 PTR both with and without a suitable zone.
3. Compare native values and the generated zone-file data for typed records, default versus explicit TTL, escaped TXT and provider serial before and after a child change. Check disabled records, unsupported types, two views, separate IPAM ownership and an address outside IPAM. No misleading active record, duplicate representation or synthesized address should result after convergence.
4. Exercise a denied SOA export, a missing second record page, conflicting manual records and IP-driven cleanup. Verify the last confirmed state is retained, no manual records are adopted, and an independent zone can still be collected. Prove native class handover and installed reconciliation before enabling transitions. These are acceptance criteria for implementation, not results from an installed test.

### K8S-1 · Managed Kubernetes

- **Source.** Reuse `/k8s`, per-cluster node pools and per-pool nodes. Project cluster name/version, pool UUID, `datacenterId`, `nodeCount`, version and optional scaling bounds from `autoScaling`. Record the count of distinct node IDs only for a complete node list. The node schema supplies name, public/private IP and version but no explicit Compute server ID. [IONOS Kubernetes and Compute API][compute]
- **Model.** Extend native `ContainerCluster` with provider identity. Add a neutral node pool under it pointing to its evidenced `Cloud`. Reuse `ContainerHost` with its same-organization cluster, worker role, provider identity and pool reference. Its required `system_id` accepts Server, VirtualMachine or Cloud. Use an existing VM on proven identity, otherwise the pool's uniquely identified VDC; a region or matching node name supplies neither. Keep the cluster and pool when a node lacks a valid system. [Native container model][itop-container]
- **Acceptance.** With desired capacity three and two listed nodes, display three desired and two observed. Include one evidenced VM and one node placed through its pool's VDC. An incomplete list cannot publish a smaller observed count or withdraw a host.

### REG-1 · Container registries

- **Source.** The reader already handles registry cursor pagination and offset pagination for repositories and registry-wide artifacts. Project registry hostname and location, repository name, artifact digest, media type and tags. The digest is also the artifact item ID. A registry-wide list may repeat it across repositories, which conflicts with the reader's per-list duplicate-ID guard. Use the documented **per-repository artifact list** in that case, preferably as the sole artifact path for synchronization. Encode repository names as path parameters and keep registry scope. [IONOS Registry API][registry]
- **Model.** A registry owns repositories. Identify a repository by registry and reported repository name, and an artifact by repository and digest. Treat tags as mutable aliases. The native `ContainerImage` requires name, publisher, version and image reference. Link an eligible OCI image to it when the publisher mapping and a stable version/reference are known, using the registry hostname, repository and digest for the image reference. Use the immutable digest for an image version where appropriate. Preserve non-image artifacts and unmapped publishers at artifact level. [Native image fields][itop-container]
- **Acceptance.** Move one tag to a new digest, keep old artifacts still listed and import the same digest in two repositories. Include an untagged artifact and a non-image artifact. None should create a fictitious publisher or a second image because a tag moved.

### APP-1 · Running Kubernetes workloads

- **Source gap.** The IONOS K8S-1 management endpoints end at nodes. Add an explicitly configured read-only Kubernetes API reader per authorized cluster. Start with `apps/v1` Deployments across permitted namespaces; list ReplicaSets and Pods only to establish actual runtime image evidence via owner UIDs and `containerStatuses[].imageID`. Follow list continuation and distinguish namespace denial from an empty namespace. Exclude Secrets, environment values and raw manifests. [Kubernetes Deployments][deployments] · [Kubernetes API list semantics][kube-api]
- **Model.** Import a deployment as native `ContainerApplication` identified by cluster and Kubernetes UID. Keep namespace and name for display. Its required `containervirtualhost_id` accepts the K8S-1 `ContainerCluster`; iTop derives the inherited system field. Deployments can span nodes. Use native `lnkContainerApplicationToImage` only for an unambiguous `ContainerImage` from REG-1 and a digest reported in the deployment specification or verified on an owned Pod. Preserve the distinction between declared and observed images. A tag alone cannot prove the running digest. [Native application and image link][itop-container]
- **Acceptance.** Use the same deployment name in two namespaces, then recreate one with a new UID. A rollout may expose two running digests, and a deployment scaled to zero remains a deployment. An inaccessible namespace or unresolved registry image preserves the application and prevents destructive link withdrawal on incomplete coverage.

### EDGE-1 · API gateways and CDN

- **Source.** Gateway and per-gateway route lists and CDN distributions are already in the plan. Add explicit projections for gateway `customDomains[].name/certificateId`, route `type/paths/methods/websocket/upstreams`, and distribution `domain/certificateId/routingRules`. Each CDN rule carries scheme, prefix and upstream host; each API route may have several paths, methods and weighted upstreams. These structures are lost by the current generic projection. [Gateway API][gateway] · [CDN API][cdn]
- **Model.** Use neutral gateway and distribution CIs with provider/organization scope. The existing managed load balancer requires VDC network topology. A native `WebApplication` refers to a web server. Neither describes a regional edge endpoint on its own. Key gateways, routes and distributions by their provider IDs and keep the route's owning gateway. Model a gateway's identified route as a child; keep the API's match lists and upstreams together on that route. Present CDN routing rules under their distribution in provider order, retaining the external origin host. Rules without an API ID can be stored as ordered configuration on the parent. Resolve optional certificate references by certificate resource UUID, separately for each gateway custom domain. An unavailable certificate inventory must not block route or distribution import.
- **Acceptance.** Import the same path under two gateways, one route with multiple upstreams, and two prefixes on a distribution with an external origin. Verify routing order, association and certificate selection after a second import. A gateway read failure leaves CDN synchronization available.

### KAFKA-1 · Event streams

- **Source.** Reuse regional `/clusters` and per-cluster `/topics`. Project name, version and the provider's size class. The cluster schema supplies one connection with `datacenterId`, `lanId` and broker addresses. Resolve the existing Cloud first and its VDC-local `CloudLan` second. Preserve broker endpoints as reported. Project topic UUID, name, `numberOfPartitions`, `replicationFactor` and optional `logRetention` with provider units. The generic connection projection drops broker addresses and the topic settings need an explicit projection. [IONOS Event Streams API][kafka]
- **Model.** Use a neutral managed event-stream cluster CI with a list of topics. Native `Middleware` is a software installation on a system; `MiddlewareInstance` requires that software. IONOS evidences a managed cluster and a LAN connection, not customer-managed broker hosts. Keep topic identity scoped to its cluster and provider topic UUID. Remove an independently missing topic only after complete coverage and expiry.
- **Acceptance.** Import identically named topics in two clusters, update partition count and remove one topic. Verify stable identity for the surviving topic. Deny a topic-list page and verify that neither the existing topics nor their LAN relationships are lost.

### OBS-1 · Observability pipelines

- **Source.** Logging, Monitoring and Tracing each expose a regional `/pipelines`. Use product-specific allowlists. Logging exposes configured log inputs and destinations plus service addresses; Monitoring supplies a name and endpoint metadata; Tracing adds a protocol and OTLP endpoint. Store only configured, non-secret endpoint and routing fields. Omit keys, credentials, samples, metrics and traces. A product-specific mapper is necessary because all three use the same path. [Logging API][logging] · [Monitoring API][monitoring] · [Tracing API][tracing]
- **Model.** Use one neutral pipeline CI with kind, organization/provider, reported location and native status. Retain endpoint region as collection scope, distinguishing it from resource placement. Reconcile within the provider, product and authoritative scope using the pipeline ID. The existing monitoring extension's probes describe monitored targets. A pipeline is the configured ingestion service. Link an independently inventoried destination only on explicit identity.
- **Acceptance.** Use identical names across products and regions, including a synthetic positive Tracing response. Deny one region and present an empty list in another. Retain previously synchronized pipelines for incomplete sources, and keep independent product sources usable.

In the 26 November inventory, Logging and Monitoring returned empty lists and access to Tracing was denied for the collector account.

### AUD-1 · iTop audit rules for cloud inventory

These are ideas for [native iTop audit rules](https://www.itophub.io/wiki/page?id=3_3_0:admin:audit#managing_audit_rules). Each finding should give an administrator a specific reason to review an inventoried object. Apply policy checks only where the organization has defined a requirement.

#### Operating systems and database software

- **Unsupported VM operating system.** Review production cloud VMs whose recorded OS version has a known support end date before today. Confirm the installed version with the operator before planning an upgrade.
- **Unsupported database software.** Review active `DBServer` instances on production managed database services when the linked software catalog entry has passed its known support end date.
- **Inconsistent VM operating system.** When both fields are set, flag a version belonging to a different OS family. The [initial OS import](https://github.com/rudnerbjoern/iTop-br-cloud-datamodel/blob/main/docs/architecture/adoc/09_architecture_decisions.adoc#vm-boot-image-os) can fill either field independently.

#### Security and compliance

- **IONOS datacenter protection.** For IONOS datacenters requiring additional authentication, review an explicit `ionos_sec_auth_protection = 'no'`. Exclude `unknown`.
- **Database backup retention.** Compare a known `backup_retention_days` value with the organization's minimum for that service. The setting describes retention policy and gives no evidence of successful backups.

[lifecycle]: https://github.com/rudnerbjoern/iTop-br-cloud-datamodel/blob/main/docs/architecture/adoc/06_runtime_view.adoc#collector-import-lifecycle
[dns]: https://docs.ionos.com/sdk-go-bundle/sdks/dns
[dns-model]: https://wiki.teemip.net/doku.php?id=extensions:teemip-zone-mgmt
[dns-xml]: https://github.com/TeemIP/teemip-zone-mgmt/blob/3.3.1/teemip-zone-mgmt/datamodel.teemip-zone-mgmt.xml
[dns-renderer]: https://github.com/TeemIP/teemip-zone-mgmt/blob/3.3.1/teemip-zone-mgmt/src/Model/_Zone.php
[dns-module]: https://github.com/TeemIP/teemip-zone-mgmt/blob/3.3.1/teemip-zone-mgmt/module.teemip-zone-mgmt.php
[dns-cleanup]: https://github.com/TeemIP/teemip-zone-mgmt/blob/3.3.1/teemip-zone-mgmt/src/Hook/ReleaseRRsFromObsoleteIPs.php
[dns-export]: https://docs.ionos.com/cloud/network-services/cloud-dns/api-how-tos/export-dns-zone
[dns-bridge-pattern]: https://github.com/rudnerbjoern/iTop-br-cloud-datamodel/tree/main/br-cloud-datamodel-bridge-for-teemip
[flow]: https://docs.ionos.com/sdk-go-bundle/sdks/compute/models/flowlogproperties
[compute]: https://github.com/ionos-cloud/sdk-go
[deployments]: https://kubernetes.io/docs/concepts/workloads/controllers/deployment/
[itop-container]: https://github.com/Combodo/iTop/blob/3.3.0/datamodels/2.x/itop-container-mgmt/datamodel.itop-container-mgmt.xml
[kube-api]: https://kubernetes.io/docs/reference/using-api/api-concepts/
[registry]: https://docs.ionos.com/sdk-go-bundle/sdks/containerregistry
[gateway]: https://docs.ionos.com/sdk-go-bundle/sdks/apigateway
[cdn]: https://docs.ionos.com/cloud/api-reference/network-services/cdn/distributions/retrieve-all-distributions
[kafka]: https://docs.ionos.com/sdk-go-bundle/sdks/kafka
[logging]: https://docs.ionos.com/cloud/api-reference/observability/logging-service/pipelines/retrieve-all-pipelines
[monitoring]: https://docs.ionos.com/cloud/api-reference/observability/monitoring-service/pipelines/retrieve-all-pipelines
[tracing]: https://docs.ionos.com/cloud/api-reference/observability/tracing-service/pipelines/retrieve-all-pipelines
