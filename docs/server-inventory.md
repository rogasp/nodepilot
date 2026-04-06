# Server Inventory Model

## Purpose

The `servers` table stores the inventory records for machines managed by Nodepilot.
It is the foundation for later status collection, Docker visibility, controlled actions, and audit logging.

## Current Fields

| Field | Type | Purpose |
| --- | --- | --- |
| `id` | bigint | Primary key |
| `name` | string | Human-readable server name |
| `slug` | string, unique | Stable identifier for URLs and internal references |
| `description` | text, nullable | Free-form operator notes |
| `host` | string | Hostname or IP address used for connection |
| `port` | unsigned small integer | Remote SSH port, defaults to `22` |
| `connection_type` | string | Connection strategy, currently expected to be `ssh` |
| `ssh_user` | string | Remote username used for the SSH session |
| `auth_method` | string | Authentication strategy, currently expected to be `ssh_key` |
| `ssh_key_id` | foreign key, nullable | Reference to a managed SSH key record |
| `environment` | string | Environment grouping such as `home`, `lab`, `prod`, or `test` |
| `has_docker` | boolean | Whether Docker is expected to be available |
| `is_active` | boolean | Whether the record is currently managed by the panel |
| `last_seen_at` | timestamp, nullable | Most recent successful contact timestamp |
| `last_status` | string, nullable | Short status marker from the most recent contact cycle |
| `tags` | json, nullable | Optional labels such as `vpn`, `docker`, or `db` |
| `created_at` / `updated_at` | timestamps | Standard Laravel timestamps |

## Design Notes

- `slug` is unique because later Filament resources and related records need a stable identifier.
- `environment` is stored as a string for now so we can validate allowed values in the application layer before locking the database schema further.
- `connection_type` and `auth_method` are explicit even though v1 only supports SSH, because they make the model easier to evolve without changing its purpose.
- `ssh_key_id` points to a managed SSH key record so server onboarding can use a reviewed key reference instead of a free-text key name.
- `tags` is stored as JSON to keep inventory labels flexible without introducing extra tables in v1.
- `last_seen_at` and `last_status` are nullable because a server can exist in inventory before the first successful contact.

## Application Model

The `App\Models\Server` model currently casts:

- `port` to integer
- `has_docker` to boolean
- `is_active` to boolean
- `last_seen_at` to datetime
- `tags` to array

Further validation rules and Filament forms will be added in later issues.
