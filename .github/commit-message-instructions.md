# Commit messages and pull requests

This collector imports IONOS Cloud inventory through Combodo Data Collector Base and native iTop 3.3 synchronization. Prefer capability scopes such as `inventory`, `synchronization`, `networking` or `databases`. Use `ci` or `release` for delivery automation.

## Commit header and request title

Write in English. Use at most 80 characters including the literal icon shortcode.

```text
:<icon>: <type>(<scope>): <imperative outcome>
```

Choose the pair for the primary outcome. Accompanying tests or documentation do not change the type of a feature or fix.

| Icon | Type | Primary purpose |
| --- | --- | --- |
| `:sparkles:` | `feat` | Add a capability |
| `:bug:` | `fix` | Correct behaviour |
| `:recycle:` | `refactor` | Restructure without changing behaviour |
| `:zap:` | `perf` | Improve performance |
| `:test_tube:` | `test` | Add or correct tests |
| `:memo:` | `docs` | Update documentation |
| `:package:` | `build` | Change builds, packaging or dependencies |
| `:gear:` | `ci` | Change delivery automation |
| `:wrench:` | `chore` | Maintain the repository |

Use a lowercase type and one concise lowercase scope. Prefer a functional capability. Reserve technical scopes for technical or cross-cutting work. Avoid filenames, programming languages and full module identifiers. Start the outcome with a lowercase imperative verb, describe the effect and omit the final period.

## Commit messages

Inspect the staged diff only. Omit the body for a self-explanatory change. Otherwise use `Why:` for the reason and `Changes:` for material effects. Summarize behaviour instead of listing files.

## Pull requests

Compare the complete proposal with `main` and use the [pull request template](pull_request_template.md). Base both title and description on that comparison, including all relevant commits. Use only applicable sections and omit empty headings.

- **Why** explains the problem and intended outcome.
- **Changes** summarizes the combined effect on users and maintainers.
- **Verification** distinguishes static checks, Native Tests, local Integration Tests and actual CI runs. Report only checks performed and their actual results. Identify relevant gaps explicitly.

Use the [branch prefix and label mapping](../.dev/tests/README.md#request-labels) when creating an authorized PR. The branch prefix for documentation is `doc/` while the commit type is `docs`.

Use the [project checks](../.dev/tests/README.md#verification) that cover the change. Describe affected API resources, configuration, source definitions, reconciliation keys and any differences between Bare and TeemIP. For release work include the branch version check and offline publication tests.

## Shared context and authorization

Explain relevant dependencies and configuration or synchronization steps. During alpha, do not promise upgrade or migration support. Distinguish automatic installation steps from actions users must take. For incompatible changes, include a footer starting with `BREAKING CHANGE:` with the affected contract and required action.

Preserve actual planning and issue references. Use `Refs: #<issue>` for related work and `Fixes: #<issue>` only when closing the issue is intended. Qualify cross-repository references as `owner/repository#<issue>`.

Never invent changes, rationale, references or verification results. Keep credentials, personal and customer data, CMDB records, generated configuration and sensitive diagnostics private. Follow the project's branch and review rules. Generating text does not authorize any Git operation, opening a request, merging or publishing. Never commit on `main` or push directly to it. Preserve the release authorization rules in [AGENTS.md](../AGENTS.md).
