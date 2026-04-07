# Hetzner Provisioning Service

## Purpose

Nodepilot now has a dedicated Hetzner Cloud provisioning driver behind the generic provider provisioning boundary.
This is the first concrete provider implementation for creating new servers through a cloud API.

The service layer exists so the application can call a provider-backed creation flow without mixing raw HTTP logic into Filament pages or inventory registration code.

## Current Service Shape

The provisioning stack now has these responsibilities:

- `ProvisioningManager`: provider-agnostic entry point for provisioning calls
- `ProviderRegistry`: resolves a provider key to a registered driver
- `ProviderDriver`: contract for provider-backed provisioning behavior
- `HetznerCloudProvisioningDriver`: Hetzner-specific API implementation for create-server flows

## Current Hetzner Scope

The first Hetzner implementation intentionally only covers server creation.

The driver currently:

- validates create input
- resolves the active Hetzner API token through `ProviderCredentialResolver`
- calls the Hetzner Cloud `POST /servers` API
- surfaces provider API failures with a clear provisioning exception
- returns normalized server data required for later inventory registration

## Normalized Result

The driver returns a normalized `ProvisionedServerData` object containing:

- provider key
- provider server id
- server name
- preferred host
- public IPv4 and IPv6 when available
- private network addresses when available
- default SSH user
- region
- image
- instance type
- provisioning state
- raw provider metadata

This keeps later inventory registration and UI work decoupled from the raw Hetzner response shape.

## Current Input Shape

The create-server driver currently expects reviewed input like:

- `name`
- `server_type`
- `image`
- `location` or `datacenter`
- optional `ssh_user`
- optional `ssh_keys`
- optional `user_data`
- optional `labels`

That shape is still service-oriented, not operator-facing UI design.
The later admin provisioning flow should build on this boundary instead of bypassing it.

## Current Limitations

This step does not yet:

- create a provisioning request history model
- support non-create provider actions such as rebuild, delete, or resize

## Admin Provisioning Flow

Nodepilot now exposes an admin-only Hetzner provisioning action from the Servers list.

The current operator flow:

- collects reviewed Hetzner create input in Filament
- requires a Nodepilot SSH key, reuses the matching Hetzner SSH key when possible, and creates it in Hetzner once when missing
- optionally attaches one existing Hetzner private network that matches the selected location zone
- registers the created machine directly into `servers`
- stores provider metadata on the server record
- sets the initial provisioning state to `awaiting_ssh`
- records a `server.provision` audit log entry on success

After the server is created, the next operator step is to open the server record and run the normal SSH connectivity/bootstrap checks.

## Current Limitations

This step still does not:

- create a provisioning request history model separate from server audit events
- support non-create provider actions such as rebuild, delete, or resize
- recover automatically if the remote provider creates the server but local inventory registration fails afterwards

Those follow-up steps belong to later provisioning issues.