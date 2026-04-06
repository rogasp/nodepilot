# Server Resource

## Purpose

The `ServerResource` is the first Filament CRUD resource in Nodepilot.
It provides the initial management UI for the server inventory model.

## Available Pages

- list servers
- create server
- view server
- edit server

Delete actions are intentionally not exposed in the UI during this issue, even though the authorization layer already has a delete ability.

## Editable Fields

The resource currently allows editing these inventory fields:

- `name`
- `slug`
- `description`
- `host`
- `port`
- `connection_type`
- `ssh_user`
- `ssh_key_id`
- `environment`
- `is_active`
- `tags`

The resource auto-generates `slug` from `name` by default, but the slug can still be customized manually.

## Observed Fields

The following fields are treated as observed machine metadata instead of manual operator input:

- `has_docker`
- `last_status`
- `last_seen_at`

The edit form stays focused on editable inventory data.
Observed runtime metadata is now surfaced on the server view page instead of using the edit form as the primary inspection surface.

The detail view now surfaces both observed runtime metadata and the latest persisted status snapshot when one exists. The current presentation shows:

- Docker capability
- observed server status
- observed last seen timestamp
- latest snapshot contact timestamp
- Docker version and Docker Compose version when available
- status freshness: `Fresh`, `Stale`, or `Missing`
- operating system and kernel version
- uptime
- load average
- memory usage
- root filesystem usage

The server view also exposes an `Action History` tab backed by recent `server_actions` rows for the current server. That history is intended to keep operator context close to where actions are triggered. The current presentation shows:

- action type as a human-readable label
- action status with visual distinction for success, failure, and running work
- target name and target type
- initiating user or `System` for background-initiated work
- started and finished timestamps
- short duration summary when both timestamps are present
- a compact default overview without dumping large raw output inline
- a per-action `View` option from the row menu when the operator needs full `error_text` or `output_text`

The server view `Compose Projects` tab now exposes registered Docker Compose projects for the current server. The tab shows project metadata together with any linked known container snapshots when `docker_project_id` associations already exist.

If no snapshot exists yet, the view explicitly renders `Missing` and `Not collected yet` instead of showing empty values.
If the latest snapshot is older than 15 minutes, the status is shown as `Stale`.

These values are displayed as read-only metadata in the resource and are intended to be updated by later connection and probing flows.

## Validation Rules

- `name` is required and limited to 255 characters
- `slug` is required, lowercase, alpha-dash, limited to 255 characters, and unique
- `host` is required and limited to 255 characters
- `port` is required, numeric, and must be between 1 and 65535
- `ssh_user` is required and limited to 255 characters
- `environment` is required and limited to the current v1 options: `home`, `lab`, `prod`, `test`
- `connection_type` is required and currently limited to `ssh`
- `auth_method` is fixed internally to `ssh_key`
- `ssh_key_id` is required and must reference an active managed SSH key
- `tags` is optional and stored as a JSON array
- `is_active` is a required boolean value

## Authorization Behavior

- `viewer` can access the list page
- `viewer` can access the view page
- `viewer` cannot access the create page
- `viewer` cannot access the edit page
- `admin` can access list, create, view, and edit pages

## Manual Refresh

Admins can now trigger a `Test Connection` action from the view page.
The action runs the existing read-only SSH status probe, stores a fresh status snapshot, updates the server's observed connection fields, and refreshes the latest known Docker container snapshots when Docker is detected.

The current operator flow is synchronous so the user gets immediate success or failure feedback in the page.
A reusable queueable job also exists for later flows that should run the same refresh process asynchronously.
The same refresh also updates the observed Docker capability flag automatically when Docker is detected on the server.

## Container Logs

Admins can also open a dedicated `Container Logs` page from the server view when Docker is enabled and known container snapshots exist.
The page only allows read-only log access for known containers and shows intentionally bounded output.

The resource behavior relies on the existing `ServerPolicy`.
