# IONOS Cloud inventory for iTop

Move a data disk to another VM in IONOS and the next complete import can reconcile the attachment in iTop. The disk keeps its identity, and your team can still find it under its datacenter. That is what this collector brings to a CMDB. Your team gets an inventory that follows the infrastructure as it changes, down to the relationships between records.

![The collector reads IONOS inventory, lets you review its coverage, and synchronizes resources and relationships into iTop on an import run.](docs/images/ionos-inventory.svg)

[Try a read-only inventory](#local-inventory) · [Connect an iTop installation](#combodo-data-collector-base) · [Configure the collector](#configuration)

## What your team can explore

Open **Configuration Management → Cloud infrastructure** after an import. Follow a **Cloud** to its VMs, LANs, NAT and VPN gateways. Inspect firewall rules on a security group or interface, or trace a load balancer to its members or targets. **Block volumes** show their VM attachments and provisioning backup unit. With the optional storage module, **Cloud NAS** clusters expose their NFS shares.

**MariaDB, PostgreSQL, MongoDB and Valkey** clusters appear as managed database services with a native **DB Server**. Where an engine reports a provisioned database name, it appears as a **Database Schema** on that server. The collector can also report IONOS resources that have no CMDB import. [Full inventory and import coverage](docs/resource-catalog.md)

**Certificate Manager** shows issued and uploaded certificates with DNS names, serial numbers and validity dates. Open a renewal configuration to see its ACME provider and its issued certificates. An expired certificate stays in the inventory while IONOS continues to list it. Select the `cert` product when limiting the import to specific IONOS products.

## Local inventory

You can try the collector before connecting it to iTop. Extract the [IONOS collector release](https://github.com/rudnerbjoern/iTop-br-ionos-cloud-collector/releases) on a host with PHP 8.3, cURL, JSON and SimpleXML. Copy `conf/params.example.xml` to `conf/params.local.xml` in the extracted directory. Enter your read-capable IONOS API token as the value of `<ionos_token>`. The inventory report needs no iTop credentials. From that directory, run:

```sh
php scripts/inventory.php
```

Open `coverage.md` in the new `.tmp/inventory/` run directory to see which scopes were read. The accompanying `inventory.json` contains the observations. See [Reading an inventory report](docs/design.md) for scope results and partial reads. Exit code **0** means complete, **2** means a partial report was saved, and **1** means the command failed. This step makes no changes in iTop.

## Combodo Data Collector Base

1. On the iTop 3.3 target, install the [Cloud data model](https://github.com/rudnerbjoern/iTop-br-cloud-datamodel) and the [IONOS add-on](https://github.com/rudnerbjoern/iTop-br-ionos-cloud-datamodel), both 0.4.0 or later. Identify the customer and provider organizations. The provider owns the locations named with IONOS API codes such as `de/fra`.
2. On the collector host, install [Combodo Data Collector Base 1.5.1](https://github.com/Combodo/itop-data-collector-base/tree/1.5.1) outside the web root. Copy the contents of the release's `collectors/` into the Base's `collectors/` and copy `VERSION` to `collectors/VERSION`.

## Configuration

The [resource plan](collectors/resources.json) lists the IONOS service URLs, API versions and collection paths, including Cloud API v6 for Compute. Allow HTTPS access to the selected services and to the iTop host. The collector uses REST 1.4 for its target checks at `/webservices/rest.php`. Base 1.5.1 defaults to REST 1.0 and probes supported REST versions at startup. Synchronization also uses `/synchro/synchro_import.php` and `/synchro/synchro_exec.php`.

Copy the [configuration template](conf/params.example.xml) to `conf/params.local.xml` at the Base root. Store the IONOS API token in `<ionos_token>` and the iTop connection settings in that same private XML file. Only the account running the collector should need access to it.

### iTop target and synchronization

- **Destination and login.** Set `itop_url` to the HTTPS root of iTop. Supply `itop_token` or `itop_login` and `itop_password`. Use an account with REST access and synchronization rights for the target classes and organizations. With token authentication, set `synchro_user` to the account login.
- **Ownership.** Set `ionos_org_id` to the customer's numeric iTop ID and `ionos_provider_id` to the IONOS provider organization's ID. Set `ionos_ip_org_id` only if a different organization owns the TeemIP addresses. See [address ownership](#address-ownership) for constraints.
- **Scope.** The defaults `ionos_products=all` and `ionos_api_bases=all` discover the services in use. Keep Compute in any narrower selection. Use one configuration per customer. The optional `ionos_contract_number` scopes Compute requests. Regional services use the token's permissions.

From the **Base root**, run `php exec.php --collect_only` to produce the inventory report, or `php exec.php --configure_only` to check the iTop target and refresh existing eligible source definitions. For the actual import, run:

```sh
php exec.php
```

A regular run creates a synchronization source when an enabled feature first has records. If that inventory later becomes empty, the source remains so its withdrawal policy can take effect. Schedule the import more frequently than `json_placeholders/full_load_interval` (seven days by default). Check the exit code: independent sources can finish even when one service fails. The collector masks configured secrets in console output and configuration dumps. Keep logs private. If you enable `eventissue_log_level`, the Base can send raw iTop error responses directly to EventIssue. Restrict access to those records and review their retention period.

### Import Object Storage buckets

To see contract-owned or user-owned buckets under **Cloud infrastructure → Storage and backup**, add S3 credentials to the private `conf/params.local.xml`. Bucket collection requires PHP DOM and cURL with AWS Signature Version 4 support. Keep `objectstoragemanagement` selected when narrowing `ionos_products`. The usual IONOS token continues to serve the management API.

```xml
<ionos_s3_credentials type="array">
    <credential>
        <owner_type>contract</owner_type>
        <access_key>YOUR_ACCESS_KEY</access_key>
        <secret_key>YOUR_SECRET_KEY</secret_key>
    </credential>
</ionos_s3_credentials>
```

A single contract user can list the contract-owned buckets. To also inventory personal buckets, add a `credential` with `owner_type` set to `user` for each owner you want to cover. One key pair can serve both roles. Key rotation preserves the bucket records. If access fails or a credential is removed, the existing owner inventory is preserved. A successful empty list can retire that owner's previous buckets after the synchronization interval. Bucket contents stay private. [IONOS bucket ownership](https://docs.ionos.com/cloud/backup-and-storage/ionos-object-storage/concepts/bucket-types)

### Address ownership

Use the customer organization for TeemIP addresses when you need all bridge links. NAT, VPN, network and application load balancer address fields and the NAS service address restrict selection to the owning organization. With a separate address owner, the collector leaves the NFS service address unset. Managed database services also require a unique address name across organizations. If the same private address belongs to multiple organizations, the collector warns and leaves that reference unset.

### Prepare IPv4 blocks for each virtual datacenter

To import LAN subnets into TeemIP, create or reuse covering IPv4 blocks in the address organization and link them under **IP blocks and subnets** on the owning Cloud. A missing block produces a warning and the LAN still imports. Once you link the block, the next run uses it automatically.

### Virtual machines and reservations

An existing VM reservation can be adopted on first import when its name, customer and hosting Cloud match uniquely. Boot image information can fill empty operating system fields while preserving values your team already maintains.

Open the VM’s **GPU cards** tab to see individual cards, their vendor, model and attachment mode. Two cards of the same model have distinct provider IDs. A complete GPU list can retire a missing card after the synchronization interval. An incomplete list preserves that VM’s previous inventory.

### Server interfaces and host addresses

Open a VM's **Network Interfaces** tab to follow its NICs to their LANs. With TeemIP, you can also open their IP address records. TeemIP IPv6 Management enables IPv6 hosts and allocations.

## Inspect the package contents

Each release provides a ZIP, its SHA-256 checksum and a separate CycloneDX 1.7 inventory.
Check the checksum before installation. The inventory identifies the source commit and ZIP hash.
The [Collector license](LICENSE) is GPL-3.0-only. The separately installed Combodo Data
Collector Base uses AGPL-3.0-or-later.

From a source checkout, run `composer sbom` to build and inspect the Collector Module Package
from the current commit. Use Git Bash on Windows or Bash on Linux (x86-64) with PHP 8.3,
Git, curl, tar, unzip and SHA-256 utilities. The first run downloads Syft and the CycloneDX CLI.
Subsequent runs verify the cached tools and can run offline.

Open the CycloneDX JSON in `.tmp/sbom/` alongside the ZIP and its checksum. It distinguishes
packaged collectors and libraries from the separately installed Combodo Base. External version
requirements describe compatibility. The command needs no IONOS or iTop credentials.

## Contributing

For local development, see the [verification commands](https://github.com/rudnerbjoern/iTop-br-ionos-cloud-collector/blob/main/.dev/tests/README.md#verification) and [release guide](https://github.com/rudnerbjoern/iTop-br-ionos-cloud-collector/blob/main/scripts/README.md).
