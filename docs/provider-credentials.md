# Provider Credentials

## Purpose

Nodepilot needs a generic way to store provider authentication details without tying the application model to a single vendor.
Hetzner Cloud is the first implementation target, but the credential model must support additional providers later.

This document describes the provider credential foundation that sits between admin-managed secrets and future provisioning drivers.

## Design Rules

- provider credentials are stored separately from `servers`
- secrets are stored encrypted at rest
- provider-specific secrets are resolved through a dedicated service boundary
- the operator can identify a credential by provider and account label without needing to see the stored secret again
- different providers may use different credential types

## Current Model

The `provider_credentials` table stores:

| Field | Type | Purpose |
| --- | --- | --- |
| `name` | string | Human-readable credential name |
| `slug` | string, unique | Stable internal identifier |
| `provider_key` | string | Provider identifier such as `hetzner_cloud` |
| `credential_type` | string | Authentication shape such as `api_token` |
| `account_label` | string | Operator-facing account or token owner label |
| `credentials_json` | encrypted array | Provider secret payload stored encrypted |
| `is_active` | boolean | Whether the credential is selectable for active use |
| `notes` | text, nullable | Optional operator notes |

## Security Model

The UI allows an admin to enter a provider secret, but it should not act like a secret vault browser.
After creation, the stored secret is represented by a masked summary instead of showing the raw value again.

The application resolves decrypted provider secrets through `ProviderCredentialResolver`, not by scattering direct queries throughout provider code.

## Current Implemented Providers

Supported credential shapes right now are:

- provider: `hetzner_cloud`
- credential type: `api_token`
- provider: `upcloud`
- credential type: `api_token`

That scope is still intentionally small.
The table and resolver are generic enough for later providers, but the current implementation only needs bearer-style API token paths.

## Why This Is Separate From Server Inventory

Provider credentials are account-level or provider-level concerns.
They are not properties of a single server record.

Keeping them separate allows Nodepilot to:

- reuse a provider credential across multiple provisioning requests
- support future providers with different credential shapes
- keep `servers` focused on managed inventory and runtime lifecycle

## Next Step

The next provisioning issue should extend server inventory with provider metadata and lifecycle state, then the Hetzner driver can consume the credential resolver through the provider service layer.

## Candidate Provider Credential Notes

These notes are intentionally provisional.
They exist to keep future provider work aligned with the generic credential model instead of assuming every provider will look like Hetzner.

Current candidate providers:

- UpCloud
- Linode
- Contabo

Expected direction:

- UpCloud is now modeled as a full provisioning provider with an API token credential and the same general bootstrap handoff shape as Hetzner.
- Linode should likely follow the same general credential pattern as other hourly cloud providers: API-backed credentials resolved through the provider credential service.
- Contabo may need either API-backed credentials for inventory linking or a lighter manage-only model if full remote provisioning is not a good fit.

Design rule:

- provider credential handling must remain capability-driven and provider-specific
- the credential model must allow future providers to define their own secret labels, credential types, and payload mapping without editing unrelated provider code
- manage-only providers must not be forced into the same credential or lifecycle expectations as full provisioning providers

The provider catalog is now the source of truth for:

- provider credential types
- operator-facing secret labels and helper text
- payload key mapping used by the credential resolver foundation

That means adding the next provider credential shape should begin in the catalog definition rather than by editing unrelated generic resource code.

Current prioritization:

- first non-Hetzner provider candidate: UpCloud, now implemented for create/delete provisioning flows
- second full provisioning candidate: Linode
- separate manage-only candidate: Contabo