# Issue Draft: Do Not Show Bootstrap Retry As Failed

## Suggested Issue Title

Bootstrap retry should not surface as failed while automatic recovery is still in progress

## Problem

During first bootstrap on a newly provisioned Hetzner server, Nodepilot can hit transient SSH unavailability before the host is fully reachable.

The retry behavior now works technically:

- the install job retries automatically
- the server can still recover successfully without operator intervention

But the operator experience is still wrong:

- the UI can briefly show a red `failed` state even though the system is behaving as designed
- this looks like a real failure even when the automatic retry succeeds shortly afterward

That creates unnecessary alarm and makes the system feel unreliable.

## Goal

When Nodepilot is still within the allowed bootstrap retry window, the operator should see a non-failure state.

The UI should communicate something closer to:

- awaiting SSH
- retry scheduled
- bootstrap in progress

Only after the retry budget is exhausted should the UI shift to an operator-action-needed state.

## Scope

This issue is limited to the operator-facing state shown during automatic bootstrap retries for the push-agent install path.

It should cover:

1. server action status presentation
2. audit log status presentation
3. any server detail or operations UI that currently shows the transient retry as `failed`
4. copy and color treatment for the retrying state

## Out Of Scope

- changing the bootstrap retry budget itself
- changing SSH connect timeout values
- redesigning the entire audit log model
- broader queue monitoring redesign

## Expected Behavior

### While automatic bootstrap retries remain

- the state should not be shown as failed
- the state should indicate that retry is in progress or scheduled
- the operator should understand that no manual action is needed yet

### After bootstrap retries are exhausted

- the state may move to `bootstrap_pending` or equivalent operator-action-needed state
- the UI should clearly tell the operator to retry installation manually once SSH is ready

## Acceptance Criteria

- transient bootstrap SSH failures do not appear as red `failed` states while automatic retries are still pending
- the operator can distinguish between:
  - automatic recovery in progress
  - real failure requiring manual intervention
- once the retry budget is exhausted, the operator sees a clear manual retry path
- the server detail page and audit log stay consistent with each other

## Suggested Implementation Direction

Possible implementation shapes:

1. introduce an explicit action status such as `pending` for retry-scheduled bootstrap attempts
2. avoid marking the underlying `ServerAction` as failed when the exception is transient and the job is being re-released
3. add a retry-specific label in the server UI, for example `Awaiting SSH` or `Bootstrap retry scheduled`

The key rule is simple:

- do not show `failed` unless the system has actually stopped trying and now needs the operator

## Verification Notes

Manual verification should reproduce this flow:

1. provision a new Hetzner server with automatic push-agent bootstrap enabled
2. observe the early SSH-unavailable period
3. confirm that the UI does not show a misleading failed state during the retry window
4. confirm that a successful retry resolves to a healthy outcome without showing a false red failure in the meantime
