# VM interface identity and withdrawal

## Context

The provider assigns a UUID to each NIC. Operators can rename a NIC, change its MAC address or move it to another LAN while its VM continues to run. Different virtual datacenters can use the same LAN number and private host address. An iTop interface may also have been created manually.

## Decision

Use the NIC UUID as the row key of the native synchronization source. For a new replica, iTop reconciles on the VM and the provider NIC ID. The collector resolves the VM and LAN within the same customer and provider Cloud before it submits the row. The synchronization source locks the provider ID. An operator can reserve a particular interface by supplying its VM and provider ID.

Treat membership of the NIC inventory and membership of each address family as separate observations. A complete server and NIC traversal establishes which interfaces exist. An explicit list establishes the assigned hosts for that family. A failed page, conflicting placement or incomplete lookup withholds the affected source from synchronization. This matters because a single native execution can age every replica in that source.

On Bridge, a completed lookup can establish that several hosts match. The collector reports the ambiguity and the last verified assignment, exposes the observed literal on the NIC and stops refreshing the previous pair. The native source applies its full-load interval to that pair. When resolution succeeds again, the native link identifies its two endpoints and the literal can expire.

The reported prefix belongs to the assignment. Store its decimal length as short text so the native source can write an empty value when a later observation omits the prefix. In iTop 3.3 a staging SQL NULL skips the field update, and MariaDB rejects an empty string in an integer staging column. Text allows the same assignment to move from `/24` to an unspecified prefix while preserving the distinct reported value `/0`.

TeemIP checks address uniqueness across an organization when it creates a host. Two Clouds can therefore have separate eligible subnets containing the same private address while TeemIP can create only one host. A host in another Cloud's subnet cannot satisfy the assignment. When the evidence does not establish a unique destination for creation, retain the literal on each affected interface. [TeemIP IPv4 creation check](https://github.com/TeemIP/teemip-core-ip-mgmt/blob/3.3.1/teemip-ip-mgmt/src/Model/_IPv4Address.php) · [TeemIP IPv6 creation check](https://github.com/TeemIP/teemip-core-ip-mgmt/blob/3.3.1/teemip-ipv6-mgmt/src/Model/_IPv6Address.php)

## Consequences

Two interfaces with the same display name can coexist on one VM. Renames, MAC changes and LAN moves preserve the imported interface's iTop ID. On withdrawal, iTop deletes a source-created NIC and its dependent assignments. For an adopted interface, iTop removes the replica and retains the interface. TeemIP owns address status on detachment and the address object survives the loss of its last link.

The native engine can retain an old assignment until its withdrawal interval elapses. Operators can therefore see an unresolved observation alongside a previously verified link during that interval.

The [NET-1 specification](../../modeling-backlog.md#net-1--vm-interfaces-lan-membership-and-addresses) describes the two installation profiles and the acceptance cases.
