# Licensing Model

## Purpose

This document explains the intended licensing boundary for Nodepilot in plain language.
It is a companion to [LICENSE](../LICENSE) and [COMMERCIAL-LICENSE.md](../COMMERCIAL-LICENSE.md), not a replacement for them.

## Project Model

Nodepilot is source-available.
It is not released as an OSI-approved open source project.

The project is meant to allow normal self-hosted use while reserving third-party hosted-service rights for separate commercial licensing.

## What The Community Terms Allow

Under the community terms in [LICENSE](../LICENSE), users may:

- run Nodepilot for their own personal infrastructure
- run Nodepilot for their own company's internal infrastructure
- modify Nodepilot for their own internal needs
- create organization-specific additions for internal use

The community terms are intended to cover ordinary self-hosted and internal operation, not third-party service resale.

## What Requires A Commercial License

A separate commercial license is required for use cases such as:

- offering Nodepilot as a hosted service to third parties
- running Nodepilot as a managed service for customers
- white-labeling or reselling Nodepilot as a service
- operating above the community-license limit of 100 managed servers per individual or legal entity

The key boundary is not general business use.
The key boundary is third-party service use and higher-scale commercial exploitation.

## Responsibility And Risk

Nodepilot is provided on an "as is" basis under [LICENSE](../LICENSE).

That means:

- there is no warranty that the software is fit for any particular purpose
- there is no promise that it is error-free, secure, or uninterrupted
- operators are responsible for how they deploy, configure, and use it
- use of the software is at the operator's own risk

This repository includes documentation and operational guidance, but those materials do not transfer operational responsibility from the user to the maintainers.

## Third-Party Dependencies

Nodepilot includes third-party packages that remain under their own licenses.
Those licenses continue to apply to those components.

When evaluating new dependencies, maintainers should prefer licenses that are compatible with the project's source-available and commercial-licensing model.

## Contributions

Because Nodepilot uses both community and commercial licensing, contributors must only submit material they have the right to contribute under that model.
The contribution terms are described in [CONTRIBUTING.md](../CONTRIBUTING.md).