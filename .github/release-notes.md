# Install the IONOS Cloud collector

Use PHP 8.3 CLI with cURL, DOM, mbstring and SimpleXML. Install [Combodo Data Collector Base 1.5.1](https://github.com/Combodo/itop-data-collector-base/tree/1.5.1) outside the web root. On iTop 3.3 install the [Cloud data model](https://github.com/rudnerbjoern/iTop-br-cloud-datamodel) and the [IONOS add-on](https://github.com/rudnerbjoern/iTop-br-ionos-cloud-datamodel), both 0.4.0 or later.

## Verify the download

Download the ZIP and its matching `.zip.sha256` file to the same directory. Replace `X.Y.Z` with the release version. Stop if verification fails.

### Linux

```bash
sha256sum -c is4it-br-ionos-cloud-collector-X.Y.Z.zip.sha256
```

### Windows PowerShell

```powershell
$zip = 'is4it-br-ionos-cloud-collector-X.Y.Z.zip'
$expected = (Get-Content -LiteralPath "$zip.sha256" -Raw).Split(' ')[0]
if ((Get-FileHash -LiteralPath $zip -Algorithm SHA256).Hash -ne $expected) {
    throw 'SHA-256 mismatch'
}
```

## Installation

1. Extract the verified ZIP to a separate directory. The package supplies the Collector module for an existing Base installation. Keep the README, licence and notices outside the Base directory.
2. Check for conflicts before merging the packaged `collectors/` tree into the Base's `collectors/` directory. Include `collectors/main.php` and any bundled production dependencies in `collectors/vendor/`.
3. Copy `VERSION` to `collectors/VERSION` in the Base installation. Preserve other collectors, configuration, data and logs.
4. For a new installation copy `conf/params.example.xml` to `conf/params.local.xml` at the Base root. Configure the IONOS token, iTop connection and organizations there as described in the packaged README. Restrict access to this file.
