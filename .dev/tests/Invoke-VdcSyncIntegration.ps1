<#
.SYNOPSIS
Runs the installed model suites and one collector import per profile by default, without and with TeemIP.
.PARAMETER SourceLifecycleOnly
Run first-use, withdrawal and manual source deletion with the distributed launch sequence.
.PARAMETER NfsOnly
Run the regional NFS cluster, share reconciliation and lifecycle fixture.
.PARAMETER AllocationOnly
Run the VDC IPv6 allocation fixture, including native link reconciliation with TeemIP.
.PARAMETER SubnetOnly
Run the LAN IPv4 subnet placement fixture on Bare or Bridge.
.PARAMETER SecurityGroupsOnly
Run the explicit security group membership and firewall ownership fixture.
.PARAMETER ClassicLoadBalancerOnly
Run the Classic Load Balancer inventory, NIC membership, partial page and lifecycle fixture.
.PARAMETER PccOnly
Run the private cross-connect membership, failure and lifecycle fixture.
.PARAMETER LanOnly
Run the VDC and LAN fixture, including native LAN retirement, retained relationships and reactivation.
.PARAMETER VmOnly
Run the VM synchronization fixture after provisioning its Cloud dependencies.
.PARAMETER ValkeyOnly
Run the In-Memory DB v2 cluster and primary endpoint fixture.
.PARAMETER MongoDbOnly
Run the regional MongoDB v2 service, engine, schema and endpoint fixture.
.PARAMETER PostgreSqlOnly
Run the PostgreSQL service, LAN and native reported database fixtures.
.PARAMETER DatabaseBackupOnly
Run the shared backup configuration fixture for all four regional database engines.
.PARAMETER MariaDbOnly
Run the managed MariaDB cluster, database engine, initial schema and LAN synchronization fixtures.
.PARAMETER VolumeOnly
Run the block volume, VM attachment, backup unit and native retirement fixtures.
.PARAMETER NicOnly
Run the NIC fixture after provisioning its Cloud, LAN and VM dependencies.
.PARAMETER ReservationOnly
Run the public IPv4 reservation fixture. Combine with NicOnly to verify the existing NIC link scenarios in the same installation.
.PARAMETER NatOnly
Run only the NAT source fixture after provisioning its Cloud and LAN dependencies.
.PARAMETER AlbOnly
Run the native application load balancer, forwarding rules, HTTP actions and target group import fixture.
.PARAMETER NlbOnly
Run the load balancer fixture after provisioning its Cloud and LAN dependencies. Combine with NatOnly to exercise both network imports.
.PARAMETER VpnOnly
Run the regional VPN synchronization fixture after provisioning its Cloud and LAN dependencies.
.PARAMETER BasePath
Extracted, unconfigured Combodo Data Collector Base 1.5.1 sources.
.PARAMETER DevelopmentPath
Sibling iTop 3.3 development environment containing the reserved Docker test runner.
.PARAMETER DatamodelPath
Sibling IONOS provider data model repository for the IONOS variants.
.PARAMETER CloudDatamodelPath
Sibling provider-neutral cloud data model repository, including the optional TeemIP bridge.
#>
[CmdletBinding()]
param(
    [Parameter(Mandatory)][string]$BasePath,
    [switch]$NfsOnly,
    [switch]$SourceLifecycleOnly,
    [switch]$AllocationOnly,
    [switch]$LanOnly,
    [switch]$SubnetOnly,
    [switch]$PccOnly,
    [switch]$SecurityGroupsOnly,
    [switch]$ClassicLoadBalancerOnly,
    [switch]$VmOnly,
    [switch]$VolumeOnly,
    [switch]$DatabaseBackupOnly,
    [switch]$MariaDbOnly,
    [switch]$PostgreSqlOnly,
    [switch]$MongoDbOnly,
    [switch]$ValkeyOnly,
    [switch]$NicOnly,
    [switch]$ReservationOnly,
    [switch]$NatOnly,
    [switch]$NlbOnly,
    [switch]$AlbOnly,
    [switch]$VpnOnly,
    [string]$DevelopmentPath = "$PSScriptRoot/../../../itop-development-3-3",
    [string]$DatamodelPath = "$PSScriptRoot/../../../iTop-br-ionos-cloud-datamodel",
    [ValidateSet('All', 'Generic', 'GenericBridge', 'Both', 'Bare', 'Bridge')][string]$Variant = 'Both',
    [string]$CloudDatamodelPath = "$PSScriptRoot/../../../iTop-br-cloud-datamodel"
)
$ErrorActionPreference = 'Stop'
if (([int]$MariaDbOnly.IsPresent + [int]$PostgreSqlOnly.IsPresent + [int]$MongoDbOnly.IsPresent + [int]$ValkeyOnly.IsPresent) -gt 1) { throw 'Select one database fixture.' }
if (($MariaDbOnly -or $PostgreSqlOnly -or $MongoDbOnly -or $ValkeyOnly) -and ($AllocationOnly -or $LanOnly -or $VmOnly -or $VolumeOnly -or $NicOnly -or $ReservationOnly -or $NatOnly -or $NlbOnly -or $VpnOnly)) {
    throw 'Run the managed database fixtures separately from other suites.'
}
if ($VolumeOnly -and ($AllocationOnly -or $LanOnly -or $VmOnly -or $NicOnly -or $ReservationOnly -or $NatOnly -or $NlbOnly -or $VpnOnly)) {
    throw 'Run the block volume fixture separately.'
}
if ($LanOnly -and ($AllocationOnly -or $VmOnly -or $NatOnly -or $NlbOnly -or $VpnOnly)) { throw 'Run the LAN fixture separately.' }
if ($VmOnly -and ($NatOnly -or $NlbOnly -or $VpnOnly)) { throw 'Select either the VM fixture or the network fixtures.' }
if ($AllocationOnly -and ($VmOnly -or $NatOnly -or $NlbOnly -or $VpnOnly)) { throw 'Run the VDC IPv6 fixture separately.' }
if (($NicOnly -or $ReservationOnly) -and ($AllocationOnly -or $LanOnly -or $VmOnly -or $NatOnly -or $NlbOnly -or $VpnOnly)) {
    throw 'Run the NIC and reservation fixtures separately from other suites.'
}
if ($AlbOnly -and ($PSBoundParameters.Keys | Where-Object { $_ -like '*Only' -and $_ -ne 'AlbOnly' -and $PSBoundParameters[$_] })) { throw 'Run the ALB fixture separately.' }
if ($SubnetOnly -and ($PSBoundParameters.Keys | Where-Object { $_ -like '*Only' -and $_ -ne 'SubnetOnly' -and $PSBoundParameters[$_] })) { throw 'Run the subnet fixture separately.' }
if ($SecurityGroupsOnly -and ($PSBoundParameters.Keys | Where-Object { $_ -like '*Only' -and $_ -ne 'SecurityGroupsOnly' -and $PSBoundParameters[$_] })) { throw 'Run the security group fixture separately.' }
if ($ClassicLoadBalancerOnly -and ($PSBoundParameters.Keys | Where-Object { $_ -like '*Only' -and $_ -ne 'ClassicLoadBalancerOnly' -and $PSBoundParameters[$_] })) { throw 'Run the Classic Load Balancer fixture separately.' }
if ($PccOnly -and ($PSBoundParameters.Keys | Where-Object { $_ -like '*Only' -and $_ -ne 'PccOnly' -and $PSBoundParameters[$_] })) { throw 'Run the PCC fixture separately.' }
if ($DatabaseBackupOnly -and ($PSBoundParameters.Keys | Where-Object { $_ -like '*Only' -and $_ -ne 'DatabaseBackupOnly' -and $PSBoundParameters[$_] })) { throw 'Run the database backup fixture separately.' }
if ($NfsOnly -and ($PSBoundParameters.Keys | Where-Object { $_ -like '*Only' -and $_ -ne 'NfsOnly' -and $PSBoundParameters[$_] })) { throw 'Run the NFS fixture separately.' }
if ($SourceLifecycleOnly -and ($PSBoundParameters.Keys | Where-Object { $_ -like '*Only' -and $_ -ne 'SourceLifecycleOnly' -and $PSBoundParameters[$_] })) { throw 'Run the source lifecycle fixture separately.' }
$base = (Resolve-Path -LiteralPath $BasePath).Path
$development = (Resolve-Path -LiteralPath $DevelopmentPath).Path
$model = (Resolve-Path -LiteralPath $CloudDatamodelPath).Path
$collector = Split-Path -Parent (Split-Path -Parent $PSScriptRoot)
$scratch = Join-Path $development ('.tmp/vdc-sync-' + [guid]::NewGuid().ToString('N'))
$cloudBundle = Join-Path $scratch 'cloud-bundle'
$inputs = Join-Path $cloudBundle '.dev'
$null = New-Item -ItemType Directory -Path "$inputs/tests", "$inputs/base/conf", "$inputs/module"

if ($DatabaseBackupOnly) { [IO.File]::WriteAllText("$inputs/database-backup-only", '1') }
if ($NfsOnly) { [IO.File]::WriteAllText("$inputs/nfs-only", '1') }
if ($SourceLifecycleOnly) { [IO.File]::WriteAllText("$inputs/source-lifecycle-only", '1') }
if ($AllocationOnly) { [IO.File]::WriteAllText("$inputs/allocation-only", '1') }
if ($AlbOnly) { [IO.File]::WriteAllText("$inputs/alb-only", '1') }
if ($SubnetOnly) { [IO.File]::WriteAllText("$inputs/subnet-only", '1') }
if ($SecurityGroupsOnly) { [IO.File]::WriteAllText("$inputs/security-groups-only", '1') }
if ($ClassicLoadBalancerOnly) { [IO.File]::WriteAllText("$inputs/classic-load-balancer-only", '1') }
if ($PccOnly) { [IO.File]::WriteAllText("$inputs/pcc-only", '1') }
if ($LanOnly) { [IO.File]::WriteAllText("$inputs/lan-only", '1') }
if ($MongoDbOnly) { [IO.File]::WriteAllText("$inputs/mongodb-only", '1') }
if ($ValkeyOnly) { [IO.File]::WriteAllText("$inputs/valkey-only", '1') }
if ($PostgreSqlOnly) { [IO.File]::WriteAllText("$inputs/postgresql-only", '1') }
if ($MariaDbOnly) { [IO.File]::WriteAllText("$inputs/mariadb-only", '1') }
if ($VolumeOnly) { [IO.File]::WriteAllText("$inputs/volume-only", '1') }
if ($VmOnly) { [IO.File]::WriteAllText("$inputs/vm-only", '1') }
if ($NicOnly) { [IO.File]::WriteAllText("$inputs/nic-only", '1') }
if ($ReservationOnly) { [IO.File]::WriteAllText("$inputs/reservation-only", '1') }
if ($NatOnly) { [IO.File]::WriteAllText("$inputs/nat-only", '1') }
if ($NlbOnly) { [IO.File]::WriteAllText("$inputs/nlb-only", '1') }
if ($VpnOnly) { [IO.File]::WriteAllText("$inputs/vpn-only", '1') }

function Copy-RuntimeBundle([string]$Source, [string]$Destination) {
    $descriptorPath = Join-Path $Source 'extension.xml'
    [xml]$descriptor = Get-Content -LiteralPath $descriptorPath -Raw
    Copy-Item -LiteralPath $descriptorPath -Destination $Destination
    foreach ($module in $descriptor.extension.modules.module) {
        $name = [string]$module.id
        if ($name -cnotmatch '^[a-z0-9]+(?:-[a-z0-9]+)*$') { throw 'Unexpected data model module ID.' }
        Copy-Item -LiteralPath (Join-Path $Source $name) -Destination $Destination -Recurse
    }
    return [string]$descriptor.extension.extension_code
}
$extensionCode = Copy-RuntimeBundle $model $cloudBundle
# The development runner installs the extension's locked PHPUnit in its disposable volume.
foreach ($file in 'composer.json', 'composer.lock', 'phpunit.xml.dist') {
    Copy-Item -LiteralPath "$model/$file" -Destination $cloudBundle
}
Copy-Item -LiteralPath "$PSScriptRoot/vdc-sync.php" -Destination "$inputs/tests"
Copy-Item -LiteralPath "$PSScriptRoot/integration" -Destination "$inputs/tests" -Recurse
Copy-Item -LiteralPath "$base/core", "$base/exec.php" -Destination "$inputs/base" -Recurse
Copy-Item -LiteralPath "$base/conf/params.distrib.xml" -Destination "$inputs/base/conf"
# Only the public runtime is needed. Local parameters, exports and tokens stay outside the fixture.
Copy-Item -LiteralPath "$collector/collectors/main.php", "$collector/collectors/params.distrib.xml",
    "$collector/collectors/src", "$collector/collectors/json" -Destination "$inputs/module" -Recurse
$variants = switch ($Variant) {
    'All' { 'Generic', 'Bare', 'Bridge', 'GenericBridge' }
    'Both' { 'Bare', 'Bridge' }
    default { $Variant }
}
$combinedAcceptance = $Variant -eq 'Both' -and !($PSBoundParameters.Keys | Where-Object { $_ -like '*Only' -and $PSBoundParameters[$_] })
if ($combinedAcceptance) {
    # Discover both PHPUnit tests in one suite. The collector probe also runs the provider model checks.
    Copy-Item -LiteralPath "$model/.dev/tests/support" -Destination "$inputs/tests" -Recurse
    Get-ChildItem -LiteralPath "$model/.dev/tests/integration" -File |
        Copy-Item -Destination "$inputs/tests/integration"
    [IO.File]::WriteAllText("$inputs/combined-acceptance", '1')
}
if ('Bare' -in $variants -or 'Bridge' -in $variants) {
    $addon = (New-Item -ItemType Directory -Path "$scratch/ionos-bundle").FullName
    $null = Copy-RuntimeBundle (Resolve-Path -LiteralPath $DatamodelPath).Path $addon
    if ($combinedAcceptance) {
        $null = New-Item -ItemType Directory -Path "$addon/.dev"
        Copy-Item -LiteralPath "$DatamodelPath/.dev/tests" -Destination "$addon/.dev" -Recurse
    }
}
foreach ($mode in $variants) {
    [IO.File]::WriteAllText("$inputs/bridge-mode", $mode)
    $options = @{
        Suite = 'Extensions'
        ExtensionPath = $cloudBundle
        ExtensionSuite = 'Integration'
        Profile = 'Vanilla'
    }
    $dependencies = @()
    if ($mode -in @('Bare', 'Bridge')) { $dependencies += $addon }
    if ($mode -in @('Bridge', 'GenericBridge')) { $dependencies += Join-Path $development 'extensions/teemip-core-ip-mgmt' }
    if ($dependencies.Count -gt 0) { $options.DependencyPath = $dependencies }
    & "$development/scripts/tests/Invoke-Tests.ps1" @options
    Copy-Item -LiteralPath "$development/.tmp/test-results/extensions/$extensionCode/integration.xml" `
        -Destination "$scratch/result-$mode.xml"
}
Write-Output "VDC synchronization reports: $scratch"
