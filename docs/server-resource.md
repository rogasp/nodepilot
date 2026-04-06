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
- `auth_method`
- `ssh_key_name`
- `environment`
- `is_active`
- `tags`

The resource auto-generates `slug` from `name` by default, but the slug can still be customized manually.

## Observed Fields

The following fields are treated as observed machine metadata instead of manual operator input:

- `has_docker`
- `last_status`
- `last_seen_at`

These values are displayed as read-only metadata in the resource and are intended to be updated by later connection and probing flows.

## Validation Rules

- `name` is required and limited to 255 characters
- `slug` is required, lowercase, alpha-dash, limited to 255 characters, and unique
- `host` is required and limited to 255 characters
- `port` is required, numeric, and must be between 1 and 65535
- `ssh_user` is required and limited to 255 characters
- `environment` is required and limited to the current v1 options: `home`, `lab`, `prod`, `test`
- `connection_type` is required and currently limited to `ssh`
- `auth_method` is required and currently limited to `ssh_key`
- `ssh_key_name` is optional and limited to 255 characters
- `tags` is optional and stored as a JSON array
- `is_active` is a required boolean value

## Authorization Behavior

- `viewer` can access the list page
- `viewer` can access the view page
- `viewer` cannot access the create page
- `viewer` cannot access the edit page
- `admin` can access list, create, view, and edit pages

The resource behavior relies on the existing `ServerPolicy`.
