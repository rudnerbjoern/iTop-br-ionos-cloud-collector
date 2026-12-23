# Instructions for AI agents

These instructions apply to every AI agent working in this repository.
Treat MUST and MUST NOT as mandatory requirements.

## Development checks

Start with the [README](README.md) and follow the [verification commands](.dev/tests/README.md#verification). Keep external instructions self-contained. Authorized internal contributors must automatically apply the [architecture compliance skill](.agents/skills/itop-architecture-compliance/SKILL.md) before planning, changing or reviewing this project. If automatic activation fails, read and apply the skill directly. Verify the approved tag and commit at `.dev/architecture-handbook/`, consult it read-only, apply its requirements and keep internal evidence private. Public builds and tests run independently of that checkout.

Keep custom implementation under `collectors/` and leave Collector Base unchanged. Use the pinned Base and locked development dependencies. Keep PHPUnit scenarios in `.dev/tests/native/`, fixture support in `.dev/tests/support/` and installed-target scenarios in `.dev/tests/integration/`. Keep engineering checks separate. Retain the staged secret scan, PHPStan level 8 and the blocking CI checks. Check maintained JSON for duplicate keys and applicable schema and semantic constraints.

## Local SBOM

Use Git Bash on Windows or Bash on Linux. Run `composer sbom` and `composer test:sbom`.
Use the shared package build for HEAD and for the verified release revision. Keep the ZIP, checksum, SBOM and
verified tools under `.tmp/`. Check shipped files for libraries without recognizable metadata.
Treat Base as an external requirement. Never publish local evidence with the package.

## Shared architecture

The [shared cloud inventory architecture](https://github.com/rudnerbjoern/iTop-br-cloud-datamodel/blob/main/docs/architecture/README.md) is the sole source of implementation-specific requirements for all three repositories.

- Before designing, implementing or reviewing a change, agents MUST read the applicable chapters and decisions and follow the reference implementations identified there.
- Agents MUST record approved implementation decisions in the shared architecture. Elsewhere, link to the relevant decision when describing behavior or verification.
- If a requirement is missing, conflicts with the architecture or requires a deviation, agents MUST obtain the owner's explicit decision before implementing it.

## Alpha development

This project is in alpha. Backward compatibility with earlier project versions
and upgrade paths between project versions are out of scope during alpha.

## Publication and shared examples

Keep real operational data and internal information private. Before publishing
or sending material externally, including to external review models, check
issues, comments, PRs, commits, documentation, fixtures, logs, screenshots and
attachments for sensitive content.

Use independently generated synthetic values for customer and internal data
such as IDs, IP addresses, hostnames, resource names and account details.
Preserve the formats, relationships and edge cases needed to understand the
example. Use documentation address ranges for synthetic public IPs and reserved
example domains for hostnames. Omit secrets and credentials entirely. Replace
real output with a synthetic reproduction when its content cannot be shared.

Publicly documented IONOS information may be quoted or linked. Keep customer
values synthetic even when the IONOS fields that carry them are public.

## Project identity and scope

This repository owns the external IONOS Cloud inventory collector. Keep runtime files under `collectors/` for Combodo Data Collector Base and exclude credentials and inventory exports from packages.

- You MUST derive branch names, commit messages, and pull request content from
  the actual changes in this repository and the authorized task.
- You MUST NOT copy project names, issue identifiers, capability scopes, or
  planning conventions from unrelated repositories or previous tasks.
- You MUST write branch names, commit messages, and pull request content in English.

## Docker acceptance

For Cloud Docker acceptance, use the collector's existing
`.dev/tests/Invoke-VdcSyncIntegration.ps1` with `-Variant Both`. Run the full suite
once without TeemIP (Bare) and once with TeemIP (Bridge).
Run both installed model suites and one collector import per profile. Before executing
the full acceptance command, verify that it specifies `-Variant Both` without
any `-...Only` switch. Use the same command after a correction. Run individual Docker
scenarios only when the owner explicitly requests them.

## Backlog maintenance

Agents MUST retain [the backlog](docs/backlog.md) and its entry template even when no open items remain. An empty backlog is never grounds for deleting the file.

## Release notes

- Follow the [release preparation instructions](scripts/README.md). Verify the installation guidance and dependencies before opening a release PR. Describe version-specific changes and compatibility in the PR.

- `.github/release-notes.md` MUST contain only general installation instructions. Write them once and update them only when the installation procedure changes.
- The GitHub release workflow generates the notes for each release. NEVER add feature descriptions, changelog entries, or version-specific notes to this file.

## Authorization and working files

- You MUST obtain explicit user authorization before staging, committing,
  pushing, or creating a pull request. Existing authorization for the respective
  operation remains valid; you MUST NOT request it again unnecessarily.
- You MUST NOT interpret an instruction to edit files as authorization to stage,
  commit, push, or create a pull request.
- You MUST preserve unrelated user changes.
- You MUST treat staged files as reviewed by the user. Preserve the index and never unstage files.
- You MUST store temporary project files in `.tmp/`.
- You MUST follow `.editorconfig` and `.gitattributes` when editing files.

## Before creating a branch

- You MUST inspect the current branch and working tree before creating or
  switching branches. You MUST preserve existing user changes.
- You MUST create or use a separate task branch before committing. You MUST NOT
  commit on or push directly to `main`.
- You MUST format branch names as `<type>/<description>` using lower-case
  letters, digits, and hyphens in the description.
- For release preparation, you MUST instead use `release/<version>`, where
  `<version>` is the target version in `X.Y.Z` format without a `v` prefix,
  for example `release/3.3.1`. This is an explicit exception to the description
  format above. You MUST NOT use `build/` or `chore/` for release preparation.
- You MUST select exactly one prefix according to the primary task outcome:

  | Prefix      | Primary outcome                                      |
  | ----------- | ---------------------------------------------------- |
  | `feat/`     | New project capability                               |
  | `fix/`      | Corrected behavior                                   |
  | `doc/`      | Documentation-only change                            |
  | `ci/`       | GitHub Actions or CI infrastructure                  |
  | `refactor/` | Restructuring without intended behavior changes      |
  | `perf/`     | Performance improvement                              |
  | `test/`     | Test coverage or validation behavior                 |
  | `build/`    | Dependencies, packaging, or build tooling            |
  | `release/`  | Prepare a specific release version and its metadata  |
  | `chore/`    | Maintenance that fits none of the preceding outcomes |

- For branches other than `release/<version>`, you MUST make the description
  identify the affected project capability or
  tooling, for example `feat/cloud-inventory` or `ci/release-packaging`.
- You MUST NOT use generic descriptions such as `updates`, `changes`, or `work`.

## Before creating a commit

- You MUST read `.github/commit-message-instructions.md` before generating a
  commit message and apply every requirement in that file.
- You MUST inspect the staged diff and generate the message only for that scope.
  You MUST NOT include unstaged changes or planned work in the message.
- You MUST use this header format:

  ```text
  :<icon>: <type>(<scope>): <imperative outcome>
  ```

- You MUST validate the matching icon and type, lower-case capability scope,
  lower-case imperative summary, absence of a final period, and maximum raw
  header length of 80 characters, including the icon shortcode.
- You MUST use `docs` as the commit type for documentation, even though the
  corresponding branch prefix is `doc/`.
- You MUST commit only the exact staged scope approved by the user.
- You MUST NOT invent issue references, motivation, effects, or verification results.

## Before creating or updating a pull request

- You MUST read `.github/commit-message-instructions.md` and
  `.github/pull_request_template.md` before generating pull request content.
- You MUST use the repository's `.github/pull_request_template.md` as the template
  for every pull request you create or update. You MUST preserve its applicable
  section headings and fill them with information about the actual change.
  You MUST NOT replace it with a generic or independently invented PR template.
- You MUST inspect the complete pull request diff against `main`.
- For authorized PR creation, follow the [request labels](.dev/tests/README.md#request-labels). Use only existing labels and preserve other labels.
- You MUST target `main` and use the same header format and validation rules for
  the pull request title as for commit messages.
- You MUST describe the complete final pull request scope in the title. You MUST
  NOT derive the title solely from the latest commit when other changes are included.
- You MUST use `.github/pull_request_template.md` for the description and apply
  the motivation, material effects, reference, breaking-change, and verification
  rules from `.github/commit-message-instructions.md` to its content.
- You MUST distinguish local checks, simulated checks, executed GitHub Actions
  runs, and testing in an installed iTop instance. You MUST NOT mark an unperformed
  check as passed.
- You MUST update the title and description if the final change scope changes.
- You MUST NOT merge a pull request without explicit user authorization or bypass
  the required `PR checks` completion check.
- Before requesting or executing a merge of a same-repository `release/X.Y.Z`
  pull request into `main`, you MUST state that merging automatically publishes
  the release tag, ZIP package, and GitHub Release. You MUST ensure the branch
  version matches the collector version and the required PR checks
  have succeeded. You MUST treat authorization to merge that release PR as
  authorization for its automatic publication.
