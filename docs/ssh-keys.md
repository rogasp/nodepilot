# SSH Key Management

## Purpose

Nodepilot stores managed SSH keys as inventory records so servers can reference a reviewed key instead of a free-text key name.
This issue establishes secure metadata and selection flow before any remote command execution is implemented.

## Operator Experience

The SSH key UI now supports two explicit create flows:

1. Generate a new keypair in Nodepilot.
2. Register an existing private key reference.

If you choose generation, the operator only provides:

- a human-readable name
- the key algorithm
- optional notes
- whether the key should be active

Nodepilot then generates the keypair on the application host, stores the private key outside the database, and fills the fingerprint, public key, and private key reference automatically.

If you choose the existing-reference flow, the operator provides:

- a human-readable name
- the key algorithm
- the public key
- the fingerprint
- the storage driver
- the private key reference
- optional notes

## Security Model

The `ssh_keys` table stores:

- operator-facing metadata
- the public key that must be installed on the target server
- a private key reference
- the storage driver used to resolve that private key reference

The database intentionally does not store private key material in plaintext.

## Current Fields

| Field | Type | Purpose |
| --- | --- | --- |
| `name` | string | Human-readable key name |
| `slug` | string, unique | Stable identifier |
| `algorithm` | string | Key algorithm such as `ed25519`, `rsa`, or `ecdsa` |
| `fingerprint` | string, unique | Operator-verifiable fingerprint |
| `public_key` | text | Public key that must be authorized on the target server |
| `private_key_reference` | string | Filesystem path or secret reference for the private key |
| `storage_driver` | string | How the private key reference should be resolved |
| `generated_by_system` | boolean | Whether Nodepilot generated the key material |
| `is_active` | boolean | Whether the key should be selectable for new servers |
| `notes` | text, nullable | Operational notes |

## Supported Storage Drivers

The initial model supports these storage driver values:

- `system_path`
- `encrypted_file`
- `external_secret`

These values define where the private key is expected to live. They do not mean the database contains the private key.

## Onboarding Flow

The current intended onboarding flow is:

1. Create a new managed SSH key record or register an existing private key reference.
2. Verify the fingerprint and public key.
3. Install the public key into `~/.ssh/authorized_keys` for the target SSH user.
4. Create or edit a server and select the managed SSH key.
5. Use later connection and probing flows to validate that the key works.

## What To Fill In

When generating a new key in Nodepilot:

- `Name`: a friendly label such as `Lab root key` or `Mail relay key`
- `Algorithm`: usually `Ed25519`
- `Notes`: optional operator notes
- `Active`: whether the key should be selectable for new servers

When registering an existing key reference:

- `Name`: a friendly label
- `Algorithm`: the real key algorithm
- `Public key`: the exact public key line to install on the target host
- `Fingerprint`: the fingerprint you use to verify the key
- `Storage driver`: where Nodepilot should expect the private key reference to live
- `Private key reference`: a path or secret reference, not the private key content itself
- `Notes`: optional operator notes

## Target Server Setup

For the remote SSH user:

- ensure the account exists
- ensure `~/.ssh` exists with secure permissions
- append the managed public key to `~/.ssh/authorized_keys`
- ensure `authorized_keys` has correct ownership and permissions
- verify that the SSH daemon accepts public key authentication for that user

## Out Of Scope For This Issue

This issue does not yet automate:

- private key upload/import through the UI
- key rotation workflows
- connection testing

Those behaviors can be added later on top of the current inventory and selection model.
