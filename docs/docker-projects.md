# Docker Compose Projects

## Purpose

Nodepilot now has a dedicated inventory model for known Docker Compose projects on a server.
This is separate from live container snapshots so operators can register intended project boundaries even before runtime discovery is automated.

## Schema

The `docker_projects` table currently stores:

| Field | Type | Purpose |
| --- | --- | --- |
| `server_id` | foreign key | Owning server inventory record |
| `name` | string | Human-readable Compose project name |
| `path` | string | Absolute path to the project directory on the server |
| `compose_file` | string, nullable | Compose file name or relative path used for the project |
| `is_managed` | boolean | Whether Nodepilot should later treat the project as operationally managed |
| `last_deployed_at` | timestamp, nullable | Most recent known deployment timestamp |

The current schema enforces uniqueness on `server_id + path` so a project path is only registered once per server.

## Relationships

The current model layer exposes:

- `Server::dockerProjects()`
- `DockerProject::server()`
- `DockerProject::containerSnapshots()`
- `ContainerSnapshot::dockerProject()`

The `container_snapshots.docker_project_id` column is now backed by a nullable foreign key so container rows can be linked to a registered Compose project later without redesigning the snapshot schema.

## Intended Usage

At this stage, Docker Compose projects are inventory records only.
They can be registered and related to a server, and the schema is ready for future linking to live container snapshots and later operational actions.

## Operator Surface

Docker Compose projects are now visible in two operator-facing places:

- a dedicated Filament `Docker Projects` resource for inventory browsing and management
- the server view `Compose Projects` tab for server-scoped inspection

The server view tab currently shows:

- project name
- project path
- compose file
- managed versus inventory-only state
- last deployed timestamp when known
- linked known container snapshots when `container_snapshots.docker_project_id` is populated

## Current Limitations

This issue does not yet:

- auto-discover Compose projects from remote servers
- infer project links for container snapshots automatically
- run deployment or restart actions for registered projects

Those behaviors will be layered on in later Docker issues.