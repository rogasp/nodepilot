# Manual E2E Issue Draft: Hetzner Server Lifecycle Roundtrip

## Suggested Issue Title

Manual E2E: provision Hetzner server, remove local record, re-link it, then delete it completely

## Purpose

This issue validates the full operator-facing lifecycle for a Hetzner-backed server in the Nodepilot UI.
The test is intentionally manual and should be executed by a human in the UI while technical verification happens between each step.

The goal is not only to confirm that each button works, but also to verify that Nodepilot leaves the system in the expected state after every transition.

## Scope

The manual flow under test is:

1. Provision a new Hetzner server from Nodepilot.
2. Remove that server from Nodepilot only.
3. Re-add or re-link that same Hetzner server in Nodepilot.
4. Delete the server completely, including the Hetzner resource.

## Out Of Scope

- provider-level billing verification
- deep workload validation on the remote host
- Docker workload deployment beyond minimal visibility checks
- automated browser E2E coverage in this issue

## Preconditions

Before starting the manual test, confirm all of the following:

- a working Hetzner Cloud credential is configured in Nodepilot
- the selected SSH key is present in Nodepilot and trusted on the target host
- queue and scheduler services are running
- the operator performing the test has admin access
- the target naming convention for the temporary test server is agreed up front

Recommended temporary naming pattern:

- server name: `e2e-hetzner-lifecycle-01`
- slug: `e2e-hetzner-lifecycle-01`

## Manual Test Flow

### Step 1. Provision Hetzner server in Nodepilot

UI action:

- create a new Hetzner server from the provisioning page

Expected immediate result:

- Nodepilot creates the inventory record
- Nodepilot creates the Hetzner server
- the server appears in the Nodepilot server list
- the server detail page is reachable

Verification checkpoint after Step 1:

- the Nodepilot server record exists
- provisioning source is `hetzner_cloud`
- provider server id is stored
- expected SSH host and port are present
- if push transport is selected, token and install intent are present as expected
- the linked Hetzner server exists remotely
- no unexpected failed jobs were created during provisioning

### Step 2. Delete the local Nodepilot record only

UI action:

- from the server view, use the local delete action only

Expected immediate result:

- the Nodepilot inventory record is removed
- the Hetzner server still exists remotely
- any best-effort local cleanup tied to the Nodepilot record is executed

Verification checkpoint after Step 2:

- the Nodepilot server record no longer exists
- the Hetzner resource still exists and is reachable through the provider API
- provider labels reflect the intended post-detach state
- managed SSH `known_hosts` entry for the host has been cleaned up if applicable
- no stale queued work keeps targeting the deleted record

### Step 3. Re-add or re-link the same Hetzner server in Nodepilot

UI action:

- adopt or link the existing Hetzner server back into Nodepilot

Expected immediate result:

- the Hetzner server is visible again in Nodepilot inventory
- the inventory record is linked to the existing provider server rather than creating a duplicate resource

Verification checkpoint after Step 3:

- exactly one Nodepilot record exists for the server under test
- it points to the existing Hetzner provider server id
- connection details match the real server
- expected labels are restored on the Hetzner side
- no duplicate local inventory record was created
- no unexpected failed jobs were created during re-linking

### Step 4. Delete the server completely

UI action:

- from the server view, use the Hetzner delete action

Expected immediate result:

- Nodepilot removes the local inventory record
- Hetzner deletes the provider resource

Verification checkpoint after Step 4:

- the Nodepilot server record no longer exists
- the Hetzner server no longer exists
- provider labels are gone with the provider resource
- managed SSH `known_hosts` entry has been cleaned up
- no ready or delayed queue jobs remain that target the removed server
- failed jobs do not contain a new lifecycle-related error for this flow

## How This Issue Will Be Executed

The UI actions are performed manually by the user.
Between each step, a technical verification pass is performed before continuing.

Working agreement for the test session:

1. user performs exactly one UI action
2. user stops and reports the result
3. technical verification is run against Nodepilot state, queue state, provider state, and managed SSH state
4. only after the checkpoint passes do we continue to the next step

## Suggested Verification Commands Between Steps

These are examples of the kinds of checks expected between manual UI actions:

- inspect the Nodepilot `servers` record for the test host
- inspect recent `server_actions`
- inspect queue state and failed jobs
- inspect provider state for the Hetzner server id
- inspect managed SSH `known_hosts` state when the host is deleted or re-used

The exact commands can be chosen during the session based on the server id and host that the UI flow produces.

## Acceptance Criteria

- the full four-step lifecycle can be executed manually in the UI without ambiguous system state
- the checkpoint after each step can be verified with concrete evidence
- local delete does not remove the Hetzner server
- re-linking attaches the existing Hetzner server instead of duplicating it
- full delete removes both local and provider state
- no stale queue work or managed SSH state is left behind after the final delete

## Verification Notes

- this issue is only complete after the full manual flow has been executed by the user in the UI
- each checkpoint must be recorded as pass or fail before the next step starts
- any failure should stop the flow and open a narrower follow-up issue instead of expanding this one midstream

## Session Notes

### 2026-04-09: Provisioning bootstrap SSH race observed

Observation:

- during manual step 1, the newly provisioned Hetzner server initially failed SSH with `connect to host ... port 22: Connection timed out`
- a follow-up raw SSH check from the Nodepilot runtime succeeded shortly afterward
- this indicates the failure happened while the server was still becoming reachable after Hetzner provisioning, not because of a persistent SSH configuration problem

Follow-up issue note:

- the first-install or first-refresh path should tolerate early post-provision SSH unavailability without immediately recording a hard failure
- initial bootstrap should allow several bounded retries before surfacing the problem as operator action

Implementation status:

- implemented after this session for the automatic push-agent bootstrap path
- newly provisioned `awaiting_ssh` servers now get up to 5 bounded bootstrap retries
- if that retry budget is exhausted, the server is marked `bootstrap_pending` and the operator is expected to retry manually from the UI once SSH is ready

Suggested first implementation shape:

1. allow up to 5 bootstrap retries for newly provisioned servers while they are still in an `awaiting_ssh` state
2. treat those retries as expected transitional behavior rather than a failed steady-state operation
3. if all retries are exhausted, surface a clear operator prompt to retry or restart the bootstrap job manually
