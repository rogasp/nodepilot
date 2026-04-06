# SSH Key Management

## Purpose

Nodepilot stores managed SSH keys as inventory records so servers can reference a reviewed key instead of a free-text key name.
This issue establishes secure metadata and selection flow before any remote command execution is implemented.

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

1. Register or review a managed SSH key record.
2. Verify the fingerprint and public key.
3. Install the public key into `~/.ssh/authorized_keys` for the target SSH user.
4. Create or edit a server and select the managed SSH key.
5. Use later connection and probing flows to validate that the key works.

## Target Server Setup

For the remote SSH user:

- ensure the account exists
- ensure `~/.ssh` exists with secure permissions
- append the managed public key to `~/.ssh/authorized_keys`
- ensure `authorized_keys` has correct ownership and permissions

## Out Of Scope For This Issue

This issue does not yet automate:

- keypair generation
- private key upload/import through the UI
- key rotation workflows
- connection testing

Those behaviors can be added later on top of the current inventory and selection model.
