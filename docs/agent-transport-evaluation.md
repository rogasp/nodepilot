# Agent Transport Evaluation

## Summary

Nodepilot v1 is intentionally SSH-first.
That remains the correct default for the current product scope, but it should not be read as an argument against a future agent.

An agent-based transport could eventually improve collection efficiency, reduce repeated remote process startup cost, and enable event-driven updates.
However, it would also introduce a second operational surface with its own packaging, trust, upgrade, and failure modes.

For the current state of Nodepilot, the recommended next step is to defer full adoption and treat an agent as a narrow prototype only after the current SSH-backed operator workflows are more complete.
The long-term direction can still be hybrid, with SSH retained permanently for bootstrap and fallback while an agent takes on the workflows where it is clearly better.

## Current Architecture Baseline

The current execution path is already transport-aware at the service boundary:

1. Application services and jobs choose a typed `SshCommand`.
2. `SshExecutionService` records the audit lifecycle.
3. `SshCommandRunner` executes the command for the target server.
4. The audit log is marked succeeded or failed based on the transport result.

This matters because most of the application already depends on the command boundary and audit flow, not on the concrete process-based SSH implementation.

That is the seam a future agent must preserve.

## Current SSH Strengths

The current SSH transport is still the right fit for v1 because it:

- has no additional software footprint on managed servers
- reuses a standard operator primitive that most Linux hosts already support
- matches the current whitelist model of typed, code-defined commands
- keeps the trust model simple: Nodepilot initiates outbound access with a managed key
- works for both read-only probes and bounded Docker actions today
- already benefits from the `SshCommandRunner` abstraction and audit logging

Measured probe costs also support staying on SSH for now, provided polling remains profile-based instead of indiscriminate.

## Current SSH Weaknesses

SSH has real limits that become more visible as Nodepilot grows:

- every probe pays connection and remote process startup overhead
- repeated polling is inherently pull-based rather than event-driven
- richer remote workflows become harder to model if they require local state or streaming semantics
- repeated host capability checks are inefficient when the remote environment changes rarely
- handling higher-frequency updates across many servers will eventually put pressure on the scheduler and queue model

These are good reasons to keep the transport boundary flexible, and they are also early signals that Nodepilot may eventually need an agent for selected workflows.
They are not, however, good enough reasons to replace SSH immediately.

## Agent Transport Potential Benefits

An agent would be most useful if it is solving one of these concrete problems:

- reducing repeated probe overhead by caching slow-changing host facts locally
- pushing status or lifecycle events to Nodepilot instead of waiting for the next poll
- collecting Docker and Compose runtime state with lower latency than repeated SSH calls
- enabling richer log or state streaming without exposing arbitrary remote shell execution
- supporting future privileged actions through a narrower, reviewed local control plane

The important design constraint is that the agent should not become a general remote shell.
It should remain a typed command executor or event source with a very small protocol surface.

## Agent Transport Risks

An agent introduces a second operations problem in addition to the application itself:

- packaging and distribution for different Linux environments
- installation and upgrade strategy on managed hosts
- agent authentication and server enrollment
- key rotation or credential replacement for agent registration
- health monitoring for the agent itself
- compatibility handling across agent and control-plane versions
- rollback and recovery when the agent is unavailable or misconfigured

Those costs are justified only if they unlock capabilities that the existing SSH path cannot provide cleanly enough.

## Comparison For Current Nodepilot Scope

| Dimension | SSH transport now | Agent transport later |
| --- | --- | --- |
| Deployment burden | None beyond SSH key installation | Requires install, upgrade, and health model on every host |
| Trust model | Outbound SSH from Nodepilot with reviewed key | Mutual trust, enrollment, and protocol auth required |
| Audit integration | Already implemented through `SshExecutionService` | Must preserve the same audit lifecycle |
| Read-only status probes | Good enough with measured refresh profiles | Better if local caching or push updates are needed |
| Docker inventory | Good enough at low cadence | Better if high-frequency inventory becomes necessary |
| Container actions | Already works with typed commands | Useful only if action latency, privilege, or richer workflow becomes limiting |
| Event-driven updates | Not native | Strong fit |
| Operational complexity | Low | High |

For the current product scope, SSH wins on simplicity and sufficiency today.
For the longer-term product direction, the agent becomes more compelling as soon as Nodepilot needs lower-latency updates, richer Compose lifecycle control, or a safer privilege boundary for remote operations.

## Minimum Viable Agent Responsibilities

If Nodepilot prototypes an agent, the first version should be deliberately narrow.
It should only be responsible for:

- answering a typed request for runtime status data
- answering a typed request for Docker container inventory data
- optionally emitting a bounded set of lifecycle events such as container state changes
- executing a small whitelist of reviewed operational actions already represented by application command types
- returning structured stdout-like payloads and explicit error details

It should not initially be responsible for:

- arbitrary shell execution
- full configuration management
- package installation or system mutation outside reviewed Nodepilot actions
- acting as a general tunnel or proxy for the UI

## Trust Model Recommendation

Any future agent should use an enrollment model that is stricter than the current SSH trust-on-first-use flow.
That stricter model is a reason to design the agent carefully, not a reason to avoid having one.

Recommended baseline:

- each agent instance has its own stable identity
- the control plane only accepts registered agents for known servers
- commands are authenticated and authorized per server identity
- the agent only accepts typed requests understood by its local command registry
- the control plane still records every execution through the same audit service used today

If this cannot be done without materially increasing operator complexity, the agent should remain deferred.

## Deployment Model Recommendation

The first viable deployment model should optimize for operability, not novelty.

Preferred order:

1. package the agent as a single binary or minimal service unit for Linux hosts
2. support manual installation first, because it matches Nodepilot's current operational maturity
3. keep SSH available as the fallback transport during any prototype phase
4. avoid making the agent mandatory for existing hosts during early rollout

Requiring an immediate fleet-wide migration would add risk without corresponding product value.

## Which Workflows Benefit First

Not every current SSH-backed workflow deserves an agent first.
The highest-potential early candidates are:

1. runtime status refresh, because it is periodic and sensitive to fleet-wide polling cost
2. Docker inventory refresh, because it is another recurring probe with potentially higher payload volume
3. event-driven container state changes, because SSH polling is weakest when freshness matters

The lowest-priority candidates for early agent work are:

1. one-off operator actions such as restart or log access, because SSH already handles these adequately
2. server onboarding, because adding agent enrollment would make the first-run experience more complex

## Recommended Migration Path

The current abstraction should remain the compatibility anchor.

Recommended path:

1. keep the application services dependent on `SshExecutionService` and `SshCommandRunner`
2. continue splitting refresh work into smaller typed command boundaries
3. if an agent is prototyped, add a second runner implementation rather than changing callers
4. select transport per server or per capability behind the existing execution service
5. keep audit logging transport-neutral so UI and history semantics do not change
6. preserve SSH fallback until the agent proves operationally better for a specific workflow

One likely future refinement is to rename the transport interface if SSH stops being the only backing mechanism.
But that rename is not required before the design is validated.

## Recommendation

Nodepilot should defer full agent adoption for now, but it should continue designing toward a future where SSH and agent transport coexist.

The best next move is:

- keep SSH as the production transport for the current product phase
- continue reducing probe cost through profile separation and typed command boundaries
- prototype an agent as soon as there is a concrete need for push updates, local caching, or tighter privilege handling
- treat the prototype as workflow-specific, not fleet-wide infrastructure

That leads to the recommendation: do not adopt fleet-wide now, but actively prepare for a narrow agent prototype in the telemetry-oriented parts of the system.

## Follow-Up Issue Shape

If and when this moves forward, follow-up issues should stay narrow:

1. define a transport-neutral command protocol for runtime status and Docker inventory only
2. prototype agent enrollment and identity for one server in a non-production environment
3. add a second runner implementation that preserves the existing audit lifecycle
4. compare measured latency and operational overhead against the current SSH path

If the prototype does not materially improve freshness, efficiency, or privilege separation, Nodepilot should keep the SSH-centric hybrid model and stop expanding the agent role there.