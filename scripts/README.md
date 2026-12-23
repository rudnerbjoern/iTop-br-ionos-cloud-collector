# Release preparation

Work on `release/X.Y.Z` in this repository. Follow the [local verification guide](../.dev/tests/README.md#verification) to install the locked dependencies and provision the pinned Collector Base. Replace `X.Y.Z` with the intended version.

```bash
php scripts/prepare-release.php X.Y.Z
php scripts/release-version.php release/X.Y.Z
node --test .dev/ci/release.test.mjs
```

Preparation updates `VERSION` and runs the native tests. Verify the version change, installation guidance and compatibility with Collector Base and both iTop models. Record local integration results and functional acceptance in the release PR. Obtain explicit Product Owner authorization for the validated merge.

## GitHub publication

**Merging an authorized same-repository release PR into protected `main` triggers automatic publication.** The [release workflow](../.github/workflows/release.yml) checks the merged PR, the successful `CI / PR checks` result and the exact merge commit. It compares the release branch with `VERSION` and reruns [CI](../.github/workflows/ci.yml) on that commit. The publishing job validates the package, checksum and separate CycloneDX 1.7 JSON inventory before pushing the annotated `vX.Y.Z` tag. GitHub combines the [installation instructions](../.github/release-notes.md) with the [label-based summary](../.dev/tests/README.md#request-labels).

- Protect `main` against direct pushes, force pushes and deletion. Require `PR checks` from GitHub Actions and restrict merge access.
- Allow the pinned actions and local reusable CI. Only the publishing job needs `contents: write`. Allow it to create release tags and restrict updates and deletion of `v*` tags. Check that the release token can create tags under the effective rules.
- Enable immutable releases in the repository settings. Confirm that the published tag targets the authorized revision and that the downloaded ZIP matches its checksum. Verify the SHA-256 digests of the ZIP, checksum and SBOM against the locally verified artifacts.

To recover an interrupted release, retry the original run or dispatch the workflow from `main` with the merged PR number (`request`) and full merge SHA (`commit`). A retry preserves matching uploads and replaces incomplete uploads in a draft. Conflicting tags or assets stop publication.

## Package verification

From a clean Linux checkout at the annotated tag with no existing `dist` directory, run the following commands.

```bash
bash .dev/ci/package-release.sh vX.Y.Z HEAD
(cd dist && sha256sum -c is4it-br-ionos-cloud-collector-X.Y.Z.zip.sha256)
```

The archive name follows the Composer package ID. The ZIP root contains `collectors/`, `VERSION`, `LICENSE`, `README.md`, `conf/params.example.xml` and `scripts/inventory.php`. Include applicable notices and locked production dependencies. Collector Base, private settings and development dependencies stay outside the package.
