# Contributing To Nodepilot

## Scope

Nodepilot is developed through scoped GitHub issues and deliberate pull requests.
Contributions are welcome when they stay aligned with the project goals and documented workflow.
Because Nodepilot uses a community-license plus commercial-license model, contributions must be compatible with that licensing structure.

## Before You Start

- Read [README.md](README.md) for project context.
- Read [docs/development-workflow.md](docs/development-workflow.md) for delivery rules.
- Read [LICENSE](LICENSE) and [COMMERCIAL-LICENSE.md](COMMERCIAL-LICENSE.md) for licensing boundaries.
- Check whether an issue already exists for the work you want to do.
- Open or reference an issue before starting non-trivial implementation.

## Local Setup

Install dependencies and prepare the application:

```bash
composer install
cp .env.example .env
php artisan key:generate
npm install
./vendor/bin/sail up -d
```

Run tests through Sail:

```bash
./vendor/bin/sail artisan test --env=testing
```

Do not omit `--env=testing`.

## Branch And Commit Expectations

- Create a branch from `main`.
- Use an issue-linked branch name such as `feature/80-public-readiness`.
- Keep commits scoped and readable.
- Update documentation when behavior, workflow, or operator guidance changes.

## Pull Request Expectations

Every pull request should:

- reference the issue it addresses
- explain the user-visible or operator-visible change
- describe the verification performed
- include tests when behavior changes
- stay within the agreed issue scope

If a change is documentation-only, state that explicitly in the pull request.

## Review Standards

- Pull requests to `main` require maintainer approval.
- Authors do not self-approve.
- CI must pass before merge.
- Follow-up work should be tracked in issues rather than silently folded into an unrelated pull request.

## Contribution License Terms

By intentionally submitting code, documentation, or other material for inclusion in Nodepilot, you agree that the maintainers may use and distribute your contribution under both:

- the community terms in [LICENSE](LICENSE)
- separate commercial licenses for hosted, managed-service, or higher-scale use

Do not submit a contribution unless you have the right to grant those permissions.

## Project Fit

Nodepilot intentionally favors focused operational control over breadth.
Changes that expand the product toward a general-purpose hosting panel or unrestricted remote shell are unlikely to be accepted.