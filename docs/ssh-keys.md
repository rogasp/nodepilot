# SSH Key Management

## Purpose

Nodepilot stores managed SSH keys as inventory records so servers can reference a reviewed key instead of a free-text key name.
This issue establishes secure metadata and selection flow before any remote command execution is implemented.

## Operator Experience

The SSH key UI now focuses on the managed-key flow:

1. Create a new SSH key in Nodepilot.
2. Let Nodepilot store the private key internally.
3. Copy the public key from the saved record and install it on the target server.

When creating a key, the operator only provides:

- a human-readable name
- the key algorithm
- optional notes
- whether the key should be active

Nodepilot generates the keypair, stores the private key internally for later outbound SSH use, and stores the public key and fingerprint so the operator can review them safely in the UI.

## Security Model

The `ssh_keys` table stores:

- operator-facing metadata
- the public key that must be installed on the target server
- a private key reference
- the storage driver used to resolve that private key reference

The database intentionally does not store private key material in plaintext.
The target server should only receive the public key in `~/.ssh/authorized_keys`.
Nodepilot keeps the private key in its own managed storage and uses it later when it initiates outbound SSH sessions.

## Current Fields

| Field | Type | Purpose |
| --- | --- | --- |
| `name` | string | Human-readable key name |
| `slug` | string, unique | Stable identifier |
| `algorithm` | string | Key algorithm such as `ed25519`, `rsa`, or `ecdsa` |
| `fingerprint` | string, unique | Operator-verifiable fingerprint |
| `public_key` | text | Public key that must be authorized on the target server |
| `private_key_reference` | string | Internal system-managed reference for the private key |
| `storage_driver` | string | How Nodepilot resolves the private key internally |
| `generated_by_system` | boolean | Whether Nodepilot generated the key material |
| `is_active` | boolean | Whether the key should be selectable for new servers |
| `notes` | text, nullable | Operational notes |

## Supported Storage Drivers

The initial model supports these storage driver values:

- `system_path`
- `encrypted_file`
- `external_secret`

These values are internal implementation details used by Nodepilot. They do not mean the database contains the private key, and they are not intended to be operator-facing configuration.

## Onboarding Flow

The current intended onboarding flow is:

1. Create a new managed SSH key record in Nodepilot.
2. Review the fingerprint and copy the public key.
3. Install the public key into `~/.ssh/authorized_keys` for the target SSH user.
4. Create or edit a server and select the managed SSH key.
5. Use later connection and probing flows to validate that the key works.

## What To Fill In

When generating a new key in Nodepilot:

- `Name`: a friendly label such as `Lab root key` or `Mail relay key`
- `Algorithm`: usually `Ed25519`
- `Notes`: optional operator notes
- `Active`: whether the key should be selectable for new servers

After the key is created, use the saved SSH key record to copy the public key and verify the fingerprint.

## Target Server Setup

For the remote SSH user:

- ensure the account exists
- ensure `~/.ssh` exists with secure permissions
- append the managed public key to `~/.ssh/authorized_keys`
- ensure `authorized_keys` has correct ownership and permissions
- verify that the SSH daemon accepts public key authentication for that user

Do not place the private key on the target server. Nodepilot keeps that private key internally and uses it later when it initiates outbound SSH sessions.

## Out Of Scope For This Issue

This issue does not yet automate:

- key rotation workflows
- connection testing

Those behaviors can be added later on top of the current inventory and selection model.
