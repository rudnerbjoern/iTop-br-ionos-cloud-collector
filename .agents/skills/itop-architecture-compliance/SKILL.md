---
name: itop-architecture-compliance
description: Automatically apply the project's local iTop Architecture Baseline when receiving requests to implement, modify, fix, refactor, review, test or validate Extension or Data Collector projects. Consult this Skill before planning or implementing changes, even when the user does not explicitly request architecture compliance.
---

# Apply the iTop Architecture Baseline

Follow the project's AGENTS.md and development instructions throughout. Respect confidentiality, access and authorization boundaries. For read-only analysis and review, apply the relevant steps without changing files or systems.

External contributors without authorized handbook access follow the public project instructions and verification commands. Lack of internal access alone does not block their contributions. Authorized internal reviewers assess these changes against the applicable baseline before acceptance and integration.

Authorized internal agents must apply the following workflow automatically, even if the local baseline is missing or inaccessible.

## Locate

From the project root, locate `.dev/architecture-handbook/`. Match the local version and full commit to the authorized baseline record for the deliverable and revision. Use the checkout read-only. Report missing access, an absent checkout or a mismatch as outstanding until resolved and follow AGENTS.md. Never substitute or update the baseline independently.

## Read

Use the local handbook's section titles, identifiers and cross-references to find the rules and technical references relevant to the request. Inspect the corresponding Project Skeleton implementation where applicable. Check remembered guidance and earlier conversations against the actual sources.

## Assess and plan

Distinguish mandatory rules, recommendations, permissions and examples. Determine which constraints and checks apply to the deliverable type, maturity, dependencies, approved transitions and valid exceptions. Identify missing prerequisites and decisions requiring authorization. For a conflict with a mandatory rule, follow AGENTS.md and the handbook's decision and exception provisions before proceeding with the affected work.

Plan the change and verification together. Prefer existing project mechanisms and applicable skeleton implementations. Do not invent requirements or introduce new mechanisms.

For implementation and defect work, consult the local rules on native and integration tests, test isolation, regression testing and commit and request messages. Derive cases from acceptance criteria and check for reusable tests and existing issues. Select the test level by dependency, risk and testability.

## Implement

Make only authorized changes within the applicable constraints. Preserve unrelated functionality and existing designs. Leave exception approval and baseline adoption to the authorized decision-makers.

Prefer test-driven development (TDD) for independently testable behaviour. Use short Red–Green–Refactor cycles. Run the smallest useful test, confirm the expected failure, implement the required behaviour and rerun it. Refactor code and tests, then repeat affected checks. Run relevant validators and static analysis at each step. A setup failure leaves the behaviour unverified.

For reproducible defects, prefer a regression test before the fix. Reuse sufficient coverage. Use local integration checks for runtime dependencies. Keep a permitted, unambiguous issue reference in new or substantially revised regression tests and related commit and request drafts where possible. Retain relevant tests after closure. Never invent an issue or create one without authorization.

## Verify

Check that assertions protect the required behaviour and detect any regression under review. Review changes to tests and exclusions. Never weaken, remove, skip or disable tests or assertions just to pass. Complete the full applicable project validation before a pull or merge request.

Run the applicable project commands, validators and tests. Use PHPUnit for PHP tests. Distinguish static checks and applicable native and unit tests from Integration Tests, which run only in the local development and acceptance environment. Distinguish local results from actual CI execution. Do not add validators or test infrastructure without authorization.

## Report

Summarize changes or review findings, checks actually run, outcomes and remaining limitations. Identify failed, blocked and unexecuted checks. Keep work open while mandatory requirements remain unresolved. Create permanent reports or evidence documents only when explicitly required.
