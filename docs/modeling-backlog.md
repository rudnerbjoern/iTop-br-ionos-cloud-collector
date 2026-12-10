# IONOS inventory modeling backlog

The following items describe open work. Their IDs and acceptance examples can be used in implementation issues. A read operation establishes source coverage. Check the [resource catalog](resource-catalog.md) and [projected inventory attributes](../collectors/src/Inventory.php) before implementing an item. The [shared architecture](https://github.com/rudnerbjoern/iTop-br-cloud-datamodel/blob/main/docs/architecture/README.md) documents the implemented model and synchronization rules.

Features planned for a later release are listed in the [cloud inventory roadmap](roadmap.md).

## Evidence and synchronization conventions

The concepts below compare the [read plan](../collectors/resources.json), the [inventory projection](../collectors/src/Inventory.php), the [current source definitions](../collectors/json), the [neutral model][neutral], the [IONOS extension][ionos-model] and the native iTop 3.3 [configuration][itop-config] and [virtualization][itop-virtual] models. Proposed class names identify gaps to implement. A listed endpoint by itself does not produce a synchronization source.

The local full-product inventory reviewed on 10 December contained no positive example for these candidate CIs. The retained 26 November run reported empty lists or no parents for the compute candidates, CDN and Kafka. Logging and Monitoring returned empty lists. Tracing was forbidden. API Gateway failed name resolution, so routes were never read. Object Storage Management returned regions. These observations describe that run and principal only. Use synthetic API-shaped responses for the acceptance cases; no production resource needs to be created or reconfigured.

All items use the [shared import lifecycle][lifecycle] and [identity, ownership and coverage rules][concepts]. Read the selected pages once, project only the listed fields, then synchronize parents, children and links through native iTop sources. Lock provider identities and authoritative configuration. Preserve manual entries and existing relationships on incomplete or ambiguous evidence. Apply withdrawal only after the entire scope represented by a source is complete and its interval has expired. Use the existing VM lifecycle for inventory CIs with a modeled status (production, obsolete, reactivation on the same identity). Expire collector-owned membership links separately. For catalog classes without such a lifecycle, retain the object unless its entry specifies withdrawal. If one source covers several regions or parents, a partial list cannot drive expiry for that source. Retain previously created sources. For new classes expose the owning object, reverse navigation and meaningful impact relations in the native presentation.

## Compute, storage and managed services

### VM-2 · Auto Scaling groups and GPUs

- **Auto Scaling.** Read `/groups` and `/groups/{groupId}/servers`. Project the group's `properties.datacenter.id`, `minReplicaCount` and `maxReplicaCount`. On each membership project **`properties.datacenterServer.id`**. The top-level member ID belongs to Auto Scaling and differs from the Compute VM ID. Resolve the VDC and VM by their existing provider IDs. A native `Farm` groups hypervisors; the native `Group` and its CI members fit a collection of VMs. Prefer a specialized Group carrying the provider ID, Cloud and scaling bounds, and reuse `lnkGroupToCI`. Before enabling membership sync, verify that both native link endpoints reconcile unambiguously on the installed model; a provider ID declared only on a subclass is not automatically an attribute of the external key's base class. [IONOS Auto Scaling API][scaling]
- **GPUs.** Implement independently of scaling. The existing per-server `/gpus` list supplies card ID and `properties.name/vendor/model/type`; add vendor and model to the projection. Use a neutral attached-GPU record with the existing VM as parent. Hardware catalog entries describe purchasable models; an observed card instance is the evidence for an assignment. A VM may have multiple cards of the same model. Keep the provider's attachment mode distinct from the top-level resource type. [Compute API][compute]
- **Acceptance.** Use different membership and Compute IDs for the same VM. Resolve one existing VM, move or remove its group membership and preserve the VM. Include a VM outside any group with two identical-model cards. Withhold an unresolved membership and preserve assignments if either child inventory fails.

### OBS-1 · Observability pipelines

- **Source.** Logging, Monitoring and Tracing each expose a regional `/pipelines`. Use product-specific allowlists. Logging exposes configured log inputs and destinations plus service addresses; Monitoring supplies a name and endpoint metadata; Tracing adds a protocol and OTLP endpoint. Store only configured, non-secret endpoint and routing fields. Omit keys, credentials, samples, metrics and traces. A product-specific mapper is necessary because all three use the same path. [Logging API][logging] · [Monitoring API][monitoring] · [Tracing API][tracing]
- **Model.** Use one neutral pipeline CI with kind, organization/provider, reported location and native status. Retain endpoint region as collection scope, distinguishing it from resource placement. Reconcile within the provider, product and authoritative scope using the pipeline ID. The existing monitoring extension's probes describe monitored targets. A pipeline is the configured ingestion service. Link an independently inventoried destination only on explicit identity.
- **Acceptance.** Use identical names across products and regions, including a synthetic positive Tracing response. Deny one region and present an empty list in another. Retain previously synchronized pipelines for incomplete sources, and keep independent product sources usable.

## Work that needs another inventory source

### S3-1 · Customer buckets

- **Source gap.** The management reader lists `/regions`. Neither a region nor a destination in a flow log proves bucket ownership. Add read-only S3 `ListBuckets` using the supported IONOS endpoint, ownership model and signed S3 credentials in the collector's private configuration. Distinguish contract-owned and user-owned coverage, follow the continuation mechanism actually supported by the endpoint, and read bucket location only when listing omits it and permissions allow. Keep key material out of reports. No object listing is required. [IONOS Object Storage][s3] · [IONOS ownership and endpoints][ownership]
- **Model.** Add a neutral bucket CI. `CloudNAS` represents a network file service and `LogicalVolume` represents block storage. Neither represents an object namespace. Scope bucket identity by provider, authoritative owner/namespace and bucket name; deduplicate listings through different credentials for the same owner. Keep reported region as placement. [LOG-1 on the roadmap](roadmap.md#log-1--flow-log-configurations) can subsequently link a uniquely resolved bucket while retaining the configured destination prefix.
- **Acceptance.** List two buckets and repeat through two permitted endpoints with overlapping results. Verify one CI per owned bucket. A denied list, missing credentials or unknown location must never imply an empty owner inventory.

Provider locations, hardware templates, public images, supported engine versions and AI Model Hub entries serve as reference data. Backup plans, protected workloads and recovery activity need separate backup-service evidence before they can be added to the backlog as implementation issues.

## Taking an item into implementation

1. Open a collector issue with the backlog ID, selected read paths, parent scope, proposed iTop classes and acceptance example. Record which fields the inventory report already projects and which must be added.
2. Put reusable classes and relationships in the [generic cloud model](https://github.com/rudnerbjoern/iTop-br-cloud-datamodel), provider fields in the [IONOS extension](https://github.com/rudnerbjoern/iTop-br-ionos-cloud-datamodel), and provider reads, row preparation and native source definitions in this collector. The iTop synchronization engine reconciles and writes the submitted rows. An item that can use existing classes may need only a collector change.
3. Use domain fixtures for repeated observations, changed assignments and partial responses. Compare object and link identities and include a manual record in the same scope. For installed acceptance, group the checks in the existing combined run, once Bare and once with the TeemIP bridge. Record the visible result in the issue.

[neutral]: https://github.com/rudnerbjoern/iTop-br-cloud-datamodel/tree/main/br-cloud-datamodel
[ionos-model]: https://github.com/rudnerbjoern/iTop-br-ionos-cloud-datamodel/tree/main/br-ionos-cloud-datamodel
[itop-config]: https://github.com/Combodo/iTop/blob/3.3.0/datamodels/2.x/itop-config-mgmt/datamodel.itop-config-mgmt.xml
[itop-virtual]: https://github.com/Combodo/iTop/blob/3.3.0/datamodels/2.x/itop-virtualization-mgmt/datamodel.itop-virtualization-mgmt.xml
[lifecycle]: https://github.com/rudnerbjoern/iTop-br-cloud-datamodel/blob/main/docs/architecture/adoc/06_runtime_view.adoc#collector-import-lifecycle
[concepts]: https://github.com/rudnerbjoern/iTop-br-cloud-datamodel/blob/main/docs/architecture/adoc/08_concepts.adoc
[compute]: https://github.com/ionos-cloud/sdk-go
[scaling]: https://pkg.go.dev/github.com/ionos-cloud/sdk-go-bundle/products/vmautoscaling/v2
[logging]: https://docs.ionos.com/cloud/api-reference/observability/logging-service/pipelines/retrieve-all-pipelines
[monitoring]: https://docs.ionos.com/cloud/api-reference/observability/monitoring-service/pipelines/retrieve-all-pipelines
[tracing]: https://docs.ionos.com/cloud/api-reference/observability/tracing-service/pipelines/retrieve-all-pipelines
[s3]: https://docs.ionos.com/sdk-go-bundle/sdks/objectstorage
[ownership]: https://docs.ionos.com/cloud/support/general-information/service-catalog
