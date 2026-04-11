# Public Repository Readiness

## Purpose

This checklist defines the minimum repository-level work that must be complete before Nodepilot is treated as a public project rather than a private internal codebase.

It covers the GitHub settings and operating decisions that cannot be enforced only through application code.

Nodepilot is public and source-available, but not OSI open source. The repository must therefore keep its licensing model and contribution rights explicit.

## Launch Checklist

The following items are launch blockers:

- Review all repository secrets, environment secrets, deployment tokens, and workflow variables. Remove anything that is not required for public operation.
- Enable private vulnerability reporting before changing repository visibility.
- Confirm that the default branch is `main` and protect it with the rules defined in [docs/release-governance.md](docs/release-governance.md).
- Require pull requests for all routine changes to `main`.
- Restrict administrator bypass to project administrators handling emergencies.
- Review existing GitHub Actions workflows and ensure they do not expose secrets to fork-based pull requests.
- Verify that the repository description, README, templates, and issue flow no longer assume a private audience.
- Confirm that the maintainer group is explicitly defined before public launch.
- Confirm that the repository license, commercial-use boundary, and contribution terms are published and internally approved.
- Review dependency licenses for compatibility with the repository licensing model before each major dependency change.

The following items are strongly recommended before launch:

- Create GitHub environments for production-affecting workflows.
- Configure CODEOWNERS if maintainer ownership becomes split across areas.
- Enable branch deletion after merge to keep the branch list clean.
- Add signed release tags once the first public release exists.

## Maintainer Boundaries

The project should distinguish three responsibilities:

- Maintainers: review pull requests, merge approved work, triage issues, and prepare releases.
- Administrators: manage repository settings, secrets, environments, and emergency branch protection bypass.
- Contributors: submit issues and pull requests but do not merge or change repository settings.

One person may temporarily hold more than one role, but the responsibilities should remain distinct.

## Public Safety Review

Before each major repository-operations change, review the following:

- No workflow prints secrets, tokens, or full environment files.
- Pull requests from forks do not receive write-capable tokens.
- Release automation does not publish artifacts from unreviewed branches.
- The security reporting path is private.
- Support requests, bugs, features, and roadmap work have a documented intake path.
- The source-available license boundary is documented clearly enough that normal internal users and third-party service providers can distinguish their rights.

## Collaboration Surfaces

The project should use the following defaults until maintainership load justifies expansion:

- Issues: enabled and used for bugs, feature requests, and scoped questions.
- Pull requests: enabled and required for all normal changes to `main`.
- Discussions: enabled for questions and broader design discussion that do not fit cleanly into a scoped implementation issue.
- Projects: enabled. Rationale: optional roadmap visualization is allowed, but milestones and labels remain the primary planning source of truth.
- Wiki: enabled, but repository documentation remains the authoritative source for implementation and operational guidance.
- Sponsorships: deferred. Rationale: establish release cadence and maintainer process first.

Any future change to these defaults should update this document and the support guidance.

## Pre-Launch Verification

Before making the repository public, a maintainer should complete this review:

1. Confirm all checklist blockers are complete.
2. Confirm the CI workflow passes on `main`.
3. Confirm issue templates, PR template, and contributor documentation are present.
4. Confirm at least one maintainer other than the author can review and merge.
5. Confirm the release process has been dry-run from a tagged commit.
6. Confirm the security reporting path is private and tested.

If any item is incomplete, keep the repository private and track the remaining work through follow-up issues.