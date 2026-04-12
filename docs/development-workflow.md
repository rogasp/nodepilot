# Development Workflow

## Purpose

This document defines how Nodepilot work is planned, implemented, tested, verified, and closed.
It is intentionally strict so the project remains deliberate, well documented, and easy to review.

## Working Principles

- All code, repository documentation, and GitHub issues are written in English.
- Collaboration in chat can happen in Swedish.
- Work is driven by GitHub issues.
- Each issue should stay focused on one deliverable.
- Implementation should favor a deliberate pace over fast, loosely reviewed changes.

## Issue Lifecycle

Each issue should move through the following lifecycle:

1. Planned: the issue exists in GitHub with scope, acceptance criteria, documentation expectations, and verification notes.
2. In progress: implementation work has started and progress is checked in frequently.
3. Ready for review: code, documentation, and tests for the issue are complete.
4. Ready for verification: changes are pushed and the user is asked to verify the issue outcome.
5. Closed: the user has explicitly verified the issue and approved closing it.

Issues must not be closed before explicit user verification.

## Delivery Expectations Per Issue

Each issue should include the following when applicable:

- implementation that satisfies the issue scope
- documentation updates that describe the delivered behavior
- automated tests that verify the delivered behavior
- manual verification notes when user confirmation is required

The implementation should not silently expand scope beyond the active issue.

## Commit And Push Policy

- Work is committed and pushed at least once when an issue is solved.
- Additional commits during implementation are acceptable when they represent a stable checkpoint.
- An issue is only considered ready for verification after the relevant commits are pushed.

## Branch And Release Policy

Nodepilot uses a simple branch model until the first release is shipped:

- `main` is the active integration branch.
- New work starts from `main` on a short-lived issue branch.
- The default is 1 issue per branch and pull request.
- Multiple tightly related issues may share a branch only when they form one coherent deliverable.
- The `V1` milestone is release scope, not a separate long-lived branch.

Recommended branch naming:

- `feature/<issue-number>-short-slug`
- `fix/<issue-number>-short-slug`
- `docs/<issue-number>-short-slug`
- `chore/<issue-number>-short-slug`

After `v1.0.0` is released:

- create `support/1.x` from the release tag
- use `support/1.x` for `1.x` production patches
- merge or cherry-pick those fixes back to `main`

If release stabilisation needs isolation near a real release date, use a temporary release branch such as `release/v1.0.0-rc1`. That branch should be short-lived and should not replace the long-term `support/1.x` maintenance branch.

## Testing Policy

All routine project commands must be run through Laravel Sail.

Common commands:

```bash
./vendor/bin/sail up -d
./vendor/bin/sail artisan test --env=testing
./vendor/bin/sail composer test
composer lint
composer lint:fix
./vendor/bin/sail artisan migrate
```

Critical rule:

- always pass `--env=testing` when running `artisan test` through Sail in this repository
- in this workspace, `./vendor/bin/sail artisan test` can still boot the local application environment, which is not acceptable for routine test runs

Testing expectations:

- Add or update automated tests for every implementation issue.
- Run the relevant test scope before handing the issue over for verification.
- If an issue is documentation-only, document why no broader automated coverage is needed and still perform an appropriate verification step.
- Keep `composer lint` clean before every push. If Pint reports violations, run `composer lint:fix` before pushing.

Local hook setup:

```bash
git config core.hooksPath .githooks
```

After this one-time setup, pushes are blocked locally if Pint fails.

## Documentation Policy

Documentation is part of the deliverable, not follow-up work.

- Update repository documentation for every behavior, workflow, or operational change that affects future work.
- Keep documentation concise, accurate, and aligned with the current implementation.
- Prefer focused documents in the `docs` directory for project guidance.
- When live debugging leads to an operator-visible behavior change or a new standing rule, record it in a focused decision log document under `docs/` before moving on.

## Incident Guardrails

When several operational problems appear close together, work the incidents in a fixed order instead of blending diagnosis, design, and cleanup into one stream.

Recommended sequence:

1. isolate one active symptom
2. verify one root cause with a concrete check
3. apply the smallest fix that addresses that cause
4. verify the live result
5. document any standing decision or operator-facing rule change
6. then continue to the next symptom

This prevents chat history from becoming the only source of truth for decisions made during live troubleshooting.

## Definition Of Done

An issue is done when all of the following are true:

- the agreed scope is implemented
- documentation is updated in English
- relevant automated tests have been added or updated
- relevant verification commands have been run through Sail
- changes are committed and pushed
- the user has reviewed and verified the outcome

## Review And Verification Flow

Before asking for verification, provide a concise summary of:

- what changed
- which tests were run through Sail
- any limitations, assumptions, or follow-up items

After the user verifies the issue, the issue can be closed in GitHub.

## Dependabot Pull Requests

Dependabot pull requests use a lighter review path than feature work, but they still require an explicit decision.

Recommended handling:

1. Confirm the pull request only updates dependency manifest or lock files.
2. Read the release notes summary for the dependency, especially for runtime or security-sensitive packages.
3. Require green CI before merge.
4. Prefer squash merge.
5. Treat patch and minor updates with green CI as normal low-risk merges.
6. Treat major version updates, broad dependency sets, or failed CI as manual review items.

For Nodepilot specifically:

- patch or minor dependency bumps with green CI can normally be merged
- runtime-critical packages such as Laravel, Filament, Livewire, Vite, and Axios still deserve a quick release-notes review before merge
- security-related dependency updates should be prioritised

After merging a dependency update pull request, sync the local branch and dependency tree:

```bash
git pull --ff-only origin main
./vendor/bin/sail npm ci
```

Use the Sail command when Node.js or npm is not installed directly on the host machine.
