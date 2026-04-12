# Release And Governance

## Purpose

This document defines how Nodepilot handles branch protection, pull request approval, releases, and issue triage in a public repository.

## Default Branch Policy

- The default branch is `main`.
- Direct pushes to `main` are not part of the normal workflow.
- All routine changes to `main` go through a pull request.
- Emergency administrator fixes are allowed only when production recovery or repository safety requires immediate action.
- Any emergency direct push must be followed by a documented follow-up issue or pull request describing what happened.

## Branch Strategy

- Short-lived feature branches are the standard workflow.
- Before the first major release, `main` is the only integration branch.
- The `V1` milestone defines release scope; it is not a long-lived integration branch.
- Branch names should use one of these prefixes:
  - `feature/<issue-number>-short-slug`
  - `fix/<issue-number>-short-slug`
  - `docs/<issue-number>-short-slug`
  - `chore/<issue-number>-short-slug`
- Every pull request should reference the issue that defines its scope.

Grouping rule:

- The default is 1 issue per branch and pull request.
- Multiple tightly related issues may share a branch only when they implement one coherent change that should be reviewed and released together.
- Unrelated issues should not be grouped only for convenience.

## Pull Request Governance

The default protection for `main` should require:

- at least 1 maintainer approval
- no self-approval for the author
- passing required CI checks
- stale approval dismissal after new commits
- resolved review conversations before merge
- linear review history through pull requests rather than direct commits

Maintainers may request more than one approval for higher-risk work, but 1 approval is the minimum baseline.

## Merge Strategy

- Use squash merges by default.
- Do not use rebase merges for routine work.
- Do not use merge commits for routine work.

Rationale: squash merges keep issue-scoped work readable on `main` while preserving discussion and review context in the pull request.

## Required Status Checks

The following checks should be required for merge:

- `test`
- `lint`
- `build`

These checks are provided by the repository CI workflow in [.github/workflows/ci.yml](../.github/workflows/ci.yml).

## Release Flow

Nodepilot should use a maintainer-driven release process:

1. Merge issue-scoped work into `main` through reviewed pull requests.
2. Confirm required CI checks are green on `main`.
3. Update release notes with a concise summary of operator-visible changes.
4. Create an annotated tag using semantic versioning.
5. Publish the GitHub release from the tagged commit.
6. Announce any upgrade notes or known risks in the release text.

The initial release mode is manual. Automation can be expanded later once the project has a stable public cadence.

## Post-Release Support Branches

Nodepilot should not use a long-lived `v1` integration branch before the first release.

Instead:

1. Build the unreleased version on `main` using short-lived issue branches.
2. When `v1.0.0` is released, create a support branch from the exact release tag.
3. Name that branch `support/1.x`.
4. Use `support/1.x` only for production fixes that must ship to the `1.x` line.
5. Merge or cherry-pick every `support/1.x` fix back to `main` so future work does not reintroduce known defects.

This keeps pre-release development simple while preserving a clean patch path after v1 reaches production.

## Release Branches

- A release branch is optional and temporary.
- Create a release branch only near a real release freeze, for example `release/v1.0.0-rc1`, when stabilisation work must be isolated from ongoing development.
- Release branches are not the long-term maintenance branch for a shipped major version.
- After release, ongoing patch work belongs on the matching `support/<major>.x` branch.

## Release Gates

A release is eligible only when all of the following are true:

- required CI checks pass on the release commit
- user-facing documentation is current
- upgrade or operational caveats are documented
- unresolved release-blocking defects are either fixed or explicitly called out

## Changelog Expectations

Each release should summarize:

- new capabilities
- behavior changes
- fixes with operator impact
- any manual upgrade or deployment steps

Issue numbers should be referenced where that adds clarity.

## Issue Labels And Triage

Nodepilot should keep a small, deliberate label set:

- `bug`: incorrect behavior or regression
- `enhancement`: scoped product or technical improvement
- `documentation`: documentation-only change
- `p1`, `p2`, `p3`: priority order
- `phase:*`: roadmap grouping by delivery stream
- `blocked`: cannot progress without an external dependency or upstream decision

Triage expectations:

1. New issues get a type label and a priority label.
2. Issues that fit an active milestone also get the milestone.
3. Questions that reveal missing docs should produce follow-up documentation work.
4. Broad ideas should be split into issue-sized deliverables before implementation starts.

## Community Routing

- Bugs: issue templates in GitHub Issues
- Feature requests: issue templates in GitHub Issues
- Scoped usage questions: GitHub Discussions by default, with Issues reserved for work that should be tracked to implementation
- Roadmap planning: milestones, labeled issues, and optional GitHub Projects views
- Sensitive security reports: private vulnerability reporting as described in [SECURITY.md](../SECURITY.md)