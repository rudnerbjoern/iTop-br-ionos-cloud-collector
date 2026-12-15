# IONOS inventory backlog

The following items describe open work. Their IDs and acceptance examples can be used in implementation issues. A read operation establishes source coverage. Check the [resource catalog](resource-catalog.md) and [projected inventory attributes](../collectors/src/Inventory.php) before implementing an item. The [shared architecture](https://github.com/rudnerbjoern/iTop-br-cloud-datamodel/blob/main/docs/architecture/README.md) documents the implemented model and synchronization rules.

Features planned for a later release are listed in the [cloud inventory roadmap](roadmap.md).

Keep this file and its entry template when the last open item is removed or moved to the roadmap.

## Evidence and synchronization conventions

The concepts below compare the [read plan](../collectors/resources.json), the [inventory projection](../collectors/src/Inventory.php), the [current source definitions](../collectors/json), the [neutral model][neutral], the [IONOS extension][ionos-model] and the native iTop 3.3 [configuration][itop-config] and [virtualization][itop-virtual] models. Proposed class names identify gaps to implement. A listed endpoint by itself does not produce a synchronization source.

The local full-product inventory reviewed on 10 December contained no positive example for these candidate CIs. The retained 26 November run reported empty lists or no parents for the compute candidates, CDN and Kafka. API Gateway failed name resolution, so routes were never read. Object Storage Management returned regions. These observations describe that run and principal only. Use synthetic API-shaped responses for the acceptance cases; no production resource needs to be created or reconfigured.

Inventory imports use the [shared import lifecycle][lifecycle] and [identity, ownership and coverage rules][concepts]. Read the selected pages once, project only the listed fields, then synchronize parents, children and links through native iTop sources. Lock provider identities and authoritative configuration. Preserve manual entries and existing relationships on incomplete or ambiguous evidence. Apply withdrawal only after the entire scope represented by a source is complete and its interval has expired. Use the existing VM lifecycle for inventory CIs with a modeled status (production, obsolete, reactivation on the same identity). Expire collector-owned membership links separately. For catalog classes without such a lifecycle, retain the object unless its entry specifies withdrawal. If one source covers several regions or parents, a partial list cannot drive expiry for that source. Retain previously created sources. For new classes expose the owning object, reverse navigation and meaningful impact relations in the native presentation.

## Template for new backlog items

Copy the entry below into the relevant section. Keep every field. If a check does
not apply, state why. If evidence is missing, record what would resolve the gap.

- **Proposed** — the scope or evidence is still under review.
- **Ready** — the pre-qualification checks are complete, the acceptance criteria
  are testable and no open decision prevents implementation.
- **Blocked** — a specific dependency, missing capability or decision prevents
  progress. Name it and state what would unblock the item.
- **In progress** — implementation has started. Link the issue when available.

```markdown
### <ID> · <Capability>

- **Status.** <Proposed | Ready | Blocked | In progress>. <Reason or next step.>
- **CMDB scope.** <Who needs this information, for which task? Which durable
  objects, attributes and relationships belong in scope?>
- **Pre-qualification — IONOS.** <Identify the API version, read endpoints,
  permissions, parent scope and resource keys. Compare documented fields with
  the read plan and inventory projection. Record what was observed, what was
  empty or inaccessible, and what still needs a fixture or a reader change.>
- **Pre-qualification — iTop.** <Name the existing iTop 3.3, cloud model or
  optional TeemIP classes, fields and links checked. State what can be reused
  and which concrete gap requires an extension.>
- **Implementation and dependencies.** <Identify affected repositories, parent
  imports and optional modules. Describe identity, reconciliation, field
  ownership and what happens on withdrawal or an incomplete inventory.>
- **Acceptance.** <Give observable results for a representative import, a repeat
  run and the relevant change or failure case. State any profile differences.>
- **References.** <Link the official API operation, the relevant inventory
  reader or projection, the existing model, and the applicable architecture
  decision or reference collector. Place each link next to the claim it supports
  or identify it here by name.>
```

## Compute, storage and managed services

### VM-2 · Auto Scaling groups and VM membership

- **Status.** Proposed. Verify that iTop can reconcile both endpoints of the native membership link.
- **CMDB scope.** Infrastructure operators need to see which VDC hosts a scaling group, its minimum and maximum replica counts, and which VMs currently belong to it.
- **Pre-qualification — IONOS.** The token needs read access to the groups, VDCs and servers. The read plan selects `/groups` and `/groups/{groupId}/servers`. The reviewed inventory had no positive example. Use a synthetic response to verify the group ID, `properties.datacenter.id`, `minReplicaCount` and `maxReplicaCount`. On each membership, `properties.datacenterServer.id` identifies the Compute VM. The top-level ID identifies the membership itself.
- **Pre-qualification — iTop.** Native `Group` and `lnkGroupToCI` support VM membership. `Farm` groups hypervisors. Prefer a specialized Group carrying the provider ID, Cloud and scaling bounds. Check which reconciliation keys are available on each external key's declared class.
- **Implementation and dependencies.** Extend the neutral model and collector. Import the Cloud and VMs first, then groups and membership links. Resolve groups and VMs by their provider IDs and identify each link by its group and Compute VM. IONOS owns the replica limits and observed memberships. Apply withdrawal only after complete coverage and interval expiry. Withdrawing a group or link preserves the VM. Bare and Bridge use the same mapping.
- **Acceptance.** Use distinct membership and Compute IDs for the same VM. Verify that the link resolves to the existing VM and that a repeat import preserves group and link IDs. Move or remove the membership and confirm the VM remains. Withhold an unresolved link and preserve previous assignments on an incomplete member list.
- **References.** [IONOS Auto Scaling operations][scaling] · [Read plan](../collectors/resources.json) · [Inventory projection](../collectors/src/Inventory.php) · [Native configuration model][itop-config] · [Shared reconciliation rules][concepts].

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
[scaling]: https://pkg.go.dev/github.com/ionos-cloud/sdk-go-bundle/products/vmautoscaling/v2
