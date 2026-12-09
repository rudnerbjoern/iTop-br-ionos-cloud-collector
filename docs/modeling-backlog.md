# IONOS inventory modeling backlog

The following items describe open work. Their IDs and acceptance examples can be used in implementation issues. A read operation establishes source coverage. Check the [resource catalog](resource-catalog.md) and [projected inventory attributes](../collectors/src/Inventory.php) before implementing an item. The [shared architecture](https://github.com/rudnerbjoern/iTop-br-cloud-datamodel/blob/main/docs/architecture/README.md) documents the implemented model and synchronization rules.

## Extend the network inventory

- **LOG-1 · Flow log configurations.** Attach each configuration to its reported NIC, NAT gateway or load balancer as its parent model becomes available. Accept two parents with identically named configurations. Verify the destination and enabled state against the source for each.

## Compute, storage and managed services

The read plan covers the resource families below. The [projection](../collectors/src/Inventory.php) selects fields explicitly. For example, DNS record contents and certificate validity dates are outside the current projection. Define the fields needed by each acceptance case before adding a native source.

- **VM-2 · Auto Scaling groups and GPUs.** Link scaling group members to existing VMs and record reported GPU attachments on their servers. Accept a VM observed in both the compute and scaling APIs as one CI. A membership change preserves the VM.
- **DNS-1 · DNS zones and records.** Model primary and secondary zones, their records and separately sourced reverse records. Use a TeemIP domain for a registration only when customer ownership is established. Accept two zones with the same relative record name and a record pointing outside the customer network. Preserve the correct zone and record value.
- **CERT-1 · Certificates.** Model certificates, automatic certificate resources and provider references. Accept two certificates for the same domain with distinct provider IDs. Show their individual validity periods when reported.
- **EDGE-1 · API gateways and CDN.** Model API gateways with their routes, and CDN distributions with evidenced origins. Link certificates from CERT-1 when their IDs resolve. Accept two gateways with the same route path and a distribution with an external origin.
- **K8S-1 · Managed Kubernetes.** Model clusters, node pools and observed nodes. Evaluate native `ContainerCluster` and `ContainerHost`. Keep the provider identities of the cluster and pool separate. Place a host on its observed backing system and associate it with the cluster in the same organization. A region alone does not establish a host system. Link an identifiable backing VM to its existing VirtualMachine CI. Accept a pool with desired capacity three and two observed nodes. Display both values and exactly two observed nodes.
- **REG-1 · Container registries.** Model registries, repositories and artifacts with their digests. Map an image to native `ContainerImage` when its media type and required name, publisher, version and image are known. Using the repository namespace as publisher requires an ownership mapping. Accept a tag moving to a new digest and preserve the registry context for both artifacts.
- **KAFKA-1 · Event streams.** Model Kafka clusters and their topics. Accept identically named topics on two clusters. Removing a topic affects only the matching cluster.
- **OBS-1 · Observability pipelines.** Model configured logging, monitoring and tracing pipelines with product and region. Accept two pipelines with the same name across services. A partial regional response preserves the last complete inventory for that scope.

## Work that needs another inventory source

- **S3-1 · Customer buckets.** The current management adapter lists regions. Add an S3 bucket-list reader with S3 credentials first, then model bucket identity and ownership. Accept two customer buckets and a run without bucket-list permission. The latter leaves the known bucket inventory intact.
- **APP-1 · Running Kubernetes workloads.** After K8S-1, add a scoped Kubernetes workload reader. Evaluate native `ContainerApplication` with its required container host and the native application-to-image link. Link an observed deployment to its namespace, cluster and, where resolved, image digest from REG-1. Accept the same deployment name in two namespaces and verify two identities.

Provider locations, hardware templates, public images, supported engine versions and AI Model Hub entries serve as reference data. Backup plans, protected workloads and recovery activity need separate backup-service evidence before they can be added to the backlog as implementation issues.

## Taking an item into implementation

1. Open a collector issue with the backlog ID, selected read paths, parent scope, proposed iTop classes and acceptance example. Record which fields the inventory report already projects and which must be added.
2. Put reusable classes and relationships in the [generic cloud model](https://github.com/rudnerbjoern/iTop-br-cloud-datamodel), provider fields in the [IONOS extension](https://github.com/rudnerbjoern/iTop-br-ionos-cloud-datamodel), and provider reads, row preparation and native source definitions in this collector. The iTop synchronization engine reconciles and writes the submitted rows. An item that can use existing classes may need only a collector change.
3. Run the acceptance example twice and compare object and link IDs. Exercise an incomplete source list and a manual record in the same scope. For address work, verify the base model and the TeemIP bridge. Record the tested commits and the visible result in the issue.
