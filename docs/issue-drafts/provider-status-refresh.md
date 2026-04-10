# Refresh Provider Metadata Periodically And On Demand

## Summary

Provider-backed servers currently store provider lifecycle metadata at provision/adoption time, but that metadata is not refreshed regularly afterwards. This makes fields like Provider status drift away from the actual provider state.

## Problem

- `Provider status` looks more current than it really is.
- Operators cannot see when provider metadata was last refreshed.
- There is no manual refresh action from the server view.
- Provider metadata can become stale even while runtime telemetry remains healthy.

## Proposed Scope

- Add a scheduled refresh that fetches provider server metadata about once per day for provider-backed servers.
- Persist a timestamp for the most recent provider metadata refresh.
- Replace the explanatory helper text under Provider status with the latest refresh timestamp.
- Add a manual `Refresh provider metadata` action from the server view.
- Update provider metadata fields such as status, region/location, instance type, image, public IPs, and labels when refreshed.

## Notes

- This should remain separate from SSH/runtime telemetry health.
- `Observed status` and runtime snapshots should continue to reflect Nodepilot reachability/runtime state.
- Provider refresh failures should be logged and surfaced without breaking the server record.