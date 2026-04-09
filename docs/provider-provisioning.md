# Provider-Backed Provisioning

## Summary

Nodepilot should support provider-backed server creation without becoming tied to a single cloud vendor.
Hetzner Cloud is the first target implementation, and UpCloud is now the second concrete provider, but the design must allow additional providers with different APIs, workflows, and capability boundaries.

The key rule is that provider-backed provisioning extends the existing inventory and SSH-based management model.
It does not replace it.

`servers` remains the canonical inventory record for managed machines.
Provider integrations are optional creation and metadata layers that feed into the normal SSH bootstrap and management flow.

## Design Goals

- support multiple infrastructure providers over time
- allow providers to expose different capabilities without forcing fake parity
- keep provisioning logic out of Filament resources
- preserve SSH as the mandatory bootstrap and fallback transport
- keep auditability and lifecycle state explicit
- allow manual inventory records and provider-created records to coexist cleanly

## Non-Goals

- full multi-cloud abstraction for every provider feature
- enforcing one universal schema for every provider-specific option
- replacing SSH bootstrap with provider-native automation in the first phase
- exposing destructive provider operations such as delete, rebuild, or resize in the first phase

## Core Principles

### Inventory stays canonical

Nodepilot manages servers through the `servers` table and the existing server resource.
Provider-backed provisioning should result in a normal server inventory record, not a parallel resource model.

That means a server created through Hetzner must still end up as a normal Nodepilot server with:

- a stable inventory identity
- SSH connectivity details
- a bootstrap path
- runtime telemetry and action history handled through the existing model

### Provider support is capability-driven

Different providers will support different operations.
Some can create, delete, resize, and rebuild servers.
Some may only allow create and inspect.
Some may expose SSH key injection, private networking, placement groups, or user data.

Nodepilot should not assume all providers can do the same things.
Instead, each provider integration should declare its supported capabilities explicitly.

Examples of capability flags:

- `create_server`
- `list_regions`
- `list_instance_types`
- `list_images`
- `inject_ssh_key`
- `attach_private_network`
- `set_user_data`
- `delete_server`
- `resize_server`
- `rebuild_server`

The UI and orchestration layer should react to capabilities instead of hard-coding provider assumptions.

### Provider abstraction stops at the right boundary

Nodepilot should abstract the provisioning workflow, not erase provider differences.

Good abstraction:

- validate operator intent
- resolve provider credentials
- call the provider integration
- normalize the result needed by Nodepilot inventory
- persist lifecycle state and metadata

Bad abstraction:

- pretending every provider has identical network, image, or lifecycle semantics
- flattening provider-specific choices until the UI cannot express real constraints

The system should expose a common provisioning contract with provider-specific input schemas where necessary.

### SSH remains mandatory

Even for provider-created machines, Nodepilot should continue to rely on SSH for:

- first managed contact after provisioning
- bootstrap and setup tasks
- package installation
- ongoing break-glass and fallback operations

Provider APIs may help create the machine, but they do not replace the SSH control plane.

## Proposed Architecture

The provisioning flow should follow this shape:

1. An admin starts a provisioning request from the UI.
2. The application validates the provider-specific request payload.
3. A provider credential service resolves the required credentials.
4. A provider driver creates the remote server.
5. Nodepilot normalizes the provider result into inventory and provisioning state.
6. A server inventory record is created or updated.
7. The new server enters an explicit bootstrap handoff state.
8. Existing SSH-based flows take over once the host is reachable and ready.

Recommended service boundaries:

- `ProvisioningManager`
- `ProviderRegistry`
- `ProviderDriver` interface
- `ProviderCredentialResolver`
- `ProvisionedServerRegistrar`
- `ProvisioningLifecycleService`

### Provider Registry

The registry resolves a provider key such as `hetzner_cloud` to a concrete driver.
The rest of the application should depend on the registry or manager, not on the Hetzner implementation directly.

### Provider Driver Contract

The first concrete contract should stay small.
For v1 of provisioning, the driver only needs to support creation-related workflows.

Suggested responsibilities:

- describe provider metadata and capabilities
- validate provider-specific create input
- create a server
- return normalized remote identifiers and connection-relevant metadata
- surface provider API failures clearly

Suggested normalized result shape:

- provider name
- provider server id
- server name
- public IPv4 and IPv6 if available
- private network addresses if available
- default SSH user if known
- selected region
- selected image
- selected instance type
- raw provider metadata for later inspection

### Provider Extension Contract

When adding a provider, the foundation should now be extended in one place before UI or driver work spreads outward.

The minimum contract is:

1. add the provider definition to the central provider catalog
2. declare provider capabilities explicitly
3. declare the provider's credential types and secret payload mapping
4. only then add the concrete provider driver and provider-specific UI flows

This ordering matters because it prevents new providers from being introduced as isolated Hetzner-shaped exceptions.

The foundation layer should answer these questions for every provider:

- what is the operator-facing provider label?
- is the provider already implemented or still only a planned candidate?
- is it a full provisioning provider or a manage-only provider?
- does it support hourly billing?
- which credential types does it expect?
- which capability flags are valid for it?

The provider catalog now also owns the shared metadata that generic flows need before a provider-specific page even exists:

- provider page names for provisioning and adoption entry points
- provider metadata paths for shared inventory rendering such as instance type, image, public IPs, labels, and status
- provider location label and country metadata used by generic server views

That keeps shared Filament resources from baking in Hetzner-specific metadata paths or route names.

### Provider Project Operations

Not every provider-backed operation belongs inside the provisioning driver.
Some flows operate on already-linked remote servers from shared pages such as the server view.

Nodepilot therefore separates provider project operations into a dedicated provider project manager layer.

Current responsibilities include:

- deleting a linked remote server when the provider supports remote delete
- clearing Nodepilot-managed labels from a linked remote server during local-only record deletion

This keeps generic server actions provider-driven instead of hard-coding Hetzner service calls into shared views.

## Current Provider Status

Implemented today:

- Hetzner Cloud: create, adopt, delete, shared metadata rendering, project label cleanup
- UpCloud: create, delete, shared metadata rendering, project label cleanup

Not yet implemented:

- UpCloud adoption and existing-server discovery
- Linode provider flows
- Contabo manage-only linking flows

The important rule is that implemented providers must expose only the capabilities that are actually wired end to end.
UpCloud therefore exposes provisioning and delete flows, but not adoption yet.

## Lifecycle Model

Provider-backed provisioning needs explicit states so operators can tell the difference between cloud success and Nodepilot readiness.

Suggested lifecycle states:

- `requested`
- `submitting`
- `provisioning`
- `provisioned`
- `awaiting_ssh`
- `bootstrap_pending`
- `managed`
- `failed`

State meaning:

- `requested`: operator input accepted locally but no provider call started yet
- `submitting`: provider request is currently being sent
- `provisioning`: provider accepted the request and remote creation is in progress
- `provisioned`: remote server exists and provider identifiers are known
- `awaiting_ssh`: Nodepilot is waiting for SSH reachability or access prerequisites
- `bootstrap_pending`: SSH is available and the server is ready for the standard Nodepilot bootstrap flow
- `managed`: the server has entered the normal inventory and management lifecycle
- `failed`: provisioning or handoff failed and requires operator review

The important design distinction is that `provisioned` is not the same thing as `managed`.
A provider may report success before the host is reachable or ready for Nodepilot bootstrap.

## Inventory Model Implications

The existing `servers` table is still correct as the main inventory record, but provider-backed machines need additional metadata.
That work belongs in the schema follow-up issue, but the design direction should be:

- keep existing inventory fields for SSH management
- add optional provider identity fields to `servers`
- store lifecycle state explicitly
- keep provider-specific detail flexible without polluting the core inventory model

Reasonable additions to `servers`:

- `provisioning_source` or `provider_name`
- `provider_server_id`
- `provisioning_state`
- `provisioned_at`
- `managed_at`

Reasonable flexible metadata storage:

- `provider_metadata_json`

If request history or retries become important, a separate provisioning request table may be introduced later.
The first design should not require it, but it should leave room for it.

## Credentials Model

Provider credentials should not be stored ad hoc in resource forms.
They should be resolved through a dedicated credential service and written only through a controlled admin workflow.

Design constraints:

- credentials are admin-only
- secrets are masked after initial entry
- application code reads credentials through a service boundary
- multiple providers may require different credential shapes

Examples:

- Hetzner Cloud uses an API token
- another provider may require project id plus token
- another provider may require region-scoped or account-scoped credentials

That is another reason to avoid hard-coding a Hetzner-only storage model into the general provisioning layer.

## UI Model

The first UI should not be a generic giant form with every possible provider field.
The better model is:

1. operator chooses a provider
2. UI loads the provider capability and input schema
3. Nodepilot renders only the fields relevant to that provider and supported action

For the first phase with Hetzner as the only implementation, the UI can still be built with a single Hetzner-backed create flow.
However, the page and services should already assume that provider-specific forms will exist later.

## Near-Term Provider Candidates

The current provider expansion path should stay deliberately narrow.
Nodepilot should not chase every VPS vendor at once before the provider foundation is hardened.

The current shortlist is:

- UpCloud: first candidate after the generic provider foundation work lands
- Linode: second candidate for full hourly-billed provisioning support
- Contabo: manage-only candidate, where the likely model is linking and managing pre-purchased servers rather than creating them from Nodepilot

Why this ordering:

- UpCloud is the first preferred candidate because it fits the existing cloud-style provisioning model and is already operationally relevant.
- Linode is also a strong hourly-billed provider, but should follow the first non-Hetzner provider implementation so the abstraction can settle.
- Contabo should be treated differently from hourly cloud providers unless later research shows their product model fits direct create/destroy provisioning well enough.

Additional hourly-billed providers worth considering later, but not yet queued as implementation priorities:

- DigitalOcean
- Vultr
- Scaleway
- OVHcloud Public Cloud

The important rule is that the generic provider foundation must be good enough before more provider-specific issues are actively implemented.

Current issue mapping:

- `#62` Foundation: generalize provisioning and adoption for multiple providers
- `#63` Add UpCloud provisioning provider support
- `#64` Add Linode provisioning provider support
- `#65` Add Contabo manage-only provider integration

## Failure and Idempotency Model

Provisioning work is especially sensitive to partial success.
The design must account for:

- provider request failed before a server was created
- provider created a server but Nodepilot failed before inventory registration completed
- inventory record exists but SSH handoff failed
- provider returned success but required metadata was incomplete or unexpected

Rules:

- provider calls must surface a durable remote identifier when available
- provider success should be recorded before bootstrap starts
- inventory registration should be idempotent when rerun for the same provider server id
- operator-facing state should distinguish provider failure from bootstrap failure

## Audit Model

Provider-backed provisioning should continue to use the existing audit pattern.
The first provisioning-related action types should likely include:

- `provider.provision_server`
- `provider.register_inventory`
- `server.bootstrap_prepare`

This keeps the existing audit log useful even as the system adds cloud-backed creation.

## Hetzner as First Provider

Hetzner Cloud is the first provider to implement, not the permanent shape of the abstraction.

The first Hetzner scope should stay intentionally narrow:

- create server
- select from a reviewed subset of regions, images, and instance types
- inject SSH access required for Nodepilot follow-up
- register the machine in Nodepilot inventory
- show the resulting bootstrap state

The first Hetzner implementation should not force early support for:

- deletion
- rebuilds
- resize flows
- load balancers
- volumes
- advanced networking orchestration

## Recommended Delivery Order

The follow-up issues should be tackled in this order:

1. define lifecycle and provider abstraction boundaries
2. add secure provider credential storage
3. extend server inventory with provider metadata and lifecycle state
4. implement the Hetzner driver and provisioning manager flow
5. add the admin UI for provisioning requests and bootstrap handoff visibility

## Decision Summary

- Nodepilot should support multiple providers, not just Hetzner
- providers should declare capabilities explicitly
- `servers` remains the canonical managed inventory record
- provider success and Nodepilot-managed readiness are separate lifecycle states
- SSH remains mandatory for bootstrap and ongoing fallback access
- Hetzner is the first implementation, not the architecture