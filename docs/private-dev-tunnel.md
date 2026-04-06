# Private Development Tunnel

## Purpose

This document describes the current low-risk workaround for exposing a local Nodepilot development instance on `t7500` to the Contabo test server without making the app public.

The intended use case is operator testing from the Contabo server only.

## Security Model

The tunnel uses reverse SSH port forwarding.

The key rule is:

- bind the forwarded port on the Contabo server to `127.0.0.1`

That keeps the forwarded application reachable only from the Contabo server itself.
It does not create a public internet listener.

## Current Working Command

For the local Nodepilot web app on `t7500`, the working source port is `80`.

Use:

```bash
ssh -N -R 127.0.0.1:18080:127.0.0.1:80 contabo-1
```

This means:

- `t7500` keeps running Nodepilot on `127.0.0.1:80`
- the Contabo server gets a local-only listener on `127.0.0.1:18080`
- requests to `127.0.0.1:18080` on the Contabo server are forwarded to the local Nodepilot instance on `t7500`

## Why Port `80` Is Correct

There are two different ports involved:

1. the source port on `t7500` where Nodepilot is actually served
2. the forwarded port on the Contabo server where the tunnel is exposed locally

Current mapping:

- source on `t7500`: `127.0.0.1:80`
- local forwarded port on Contabo: `127.0.0.1:18080`

The tunnel does not mean Nodepilot itself moved to port `18080`.
That port exists only on the Contabo side of the reverse forward.

## Verification

After starting the tunnel on `t7500`, verify it on the Contabo server:

```bash
curl -I http://127.0.0.1:18080
```

Expected result:

- an HTTP `200 OK` response from the Nodepilot Laravel app

## Behavior Notes

This command is expected to look idle when it works.

Because it uses `ssh -N`, it opens the SSH session and then waits while keeping the tunnel alive.
No shell is started and no regular output is expected.

For troubleshooting, use:

```bash
ssh -vv -N -R 127.0.0.1:18080:127.0.0.1:80 contabo-1
```

## Important Restrictions

Do not change the bind address to `0.0.0.0` unless you intentionally want the forwarded port to be reachable from outside the Contabo host.

This is the safe form:

```bash
ssh -N -R 127.0.0.1:18080:127.0.0.1:80 contabo-1
```

This is not the safe form for the current use case:

```bash
ssh -N -R 0.0.0.0:18080:127.0.0.1:80 contabo-1
```

The current goal is private test access from the Contabo server only.

## Relationship To WireGuard

This reverse tunnel is a workaround, not the target network design.

It is useful because:

- the current WireGuard topology allows `t7500` to initiate outbound connectivity reliably
- the Contabo server can consume the forwarded port locally
- no public exposure is required while WireGuard peer-to-peer routing is still unresolved

## Future Direction

If the WireGuard routing path is fixed later, direct private access over WireGuard is preferable.
Until then, this reverse SSH tunnel is the documented testing path for Contabo-to-`t7500` access.