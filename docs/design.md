# Reading an inventory report

Run `php scripts/inventory.php` with the IONOS settings in `conf/params.local.xml`. The command prints the path to its report under `.tmp/inventory/<run>/`. Start with `coverage.md` for counts by product and collection. Open `inventory.json` for the individual observations. [Collector setup](../README.md#local-inventory)

## Understand the result

Check the top-level `complete` flag, then locate the scope by `product`, API `base`, collection `template` and concrete `path`. Each scope reports its own `status`, `complete`, number of `pages` read and observed `items`.

| Scope result           | How to read it                                                                                                                                              |
| ---------------------- | ----------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `present`              | The collection completed with rows. The resource catalog identifies assets, relationships and provider reference data.                                      |
| `empty`                | The collection completed with zero rows for this parent and API base.                                                                                       |
| `no_parents`           | The parent list completed empty. There was no child request to make.                                                                                        |
| `parent_incomplete`    | The parent list was incomplete. A child of a known parent can have its own result, while other children remain unobserved.                                  |
| Other incomplete scope | Inspect the status, HTTP code when available, and page count. A failed later page can leave useful rows in `items`. Absence in such a list is inconclusive. |

For example, a rule list can contain rows from page one and still have `complete: false` after page two fails. A separate, complete rule list for another gateway describes that gateway alone. Products outside the configured selection have no coverage in the report.

Use the run timestamps, selected bases and plan fingerprint when comparing reports. Counts are observations: a disk can appear under its datacenter and again under its attached VM. Each IP observation retains the source field, address family, host and any reported prefix.

For supported resources see the [resource catalog](resource-catalog.md). For how iTop handles identities, partial inventories and withdrawals see the [native synchronization lifecycle](https://github.com/rudnerbjoern/iTop-br-cloud-datamodel/blob/main/docs/architecture/adoc/06_runtime_view.adoc#collector-import-lifecycle) and [coverage rules](https://github.com/rudnerbjoern/iTop-br-cloud-datamodel/blob/main/docs/architecture/adoc/08_concepts.adoc#inventory-coverage).
