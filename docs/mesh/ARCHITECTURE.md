# GEMVC Mesh — framework index

This file is the library-repo pointer. The operational identity document lives in [`gemvc/mesh-identity`](https://github.com/gemvc/mesh-identity) as `docs/ARCHITECTURE.md`. Wire rules live in [`gemvc/mesh-contracts`](https://github.com/gemvc/mesh-contracts) as `docs/WIRE.md`. Synchronization protocol lives in [`gemvc/mesh-sync`](https://github.com/gemvc/mesh-sync) as `docs/PROTOCOL.md`.

Library family HMAC (`InternalTrust`, `ServiceCall`, `GEMVC_INTERNAL_SECRET`) is a different product. It is not GEMVC Mesh workload authentication.

## Published packages

Phase 5 is complete. All five operational mesh packages are on Packagist and were qualified in the Docker laboratory.

| Package | Version | Commit | Role |
|---|---|---|---|
| `gemvc/mesh-contracts` | 0.4.0 | `fe96a95a1e084b2d9dd23bd2e22d145a5ba15a68` | Payloads, membership types, invocation/message/event DTOs, manifest version 2 |
| `gemvc/mesh-identity` | 0.1.2 | `8eae9063cb637c498ab3dffcbcca547c57f7ccf7` | RS256 enrollment, membership, workload authentication. Requires `^0.4` |
| `gemvc/mesh-http` | 0.2.0 | `0270605f1bb9ac322f28af4e0e370660e03ca402` | Authenticated HTTP invoker, inbound auth, response statements. Optional. Independent of Registry |
| `gemvc/mesh-registry` | 0.1.0 | `30e12401563daa056c70c4be6eb4589a7e1f1dd4` | Local Registry file + writer/reader. No sync require |
| `gemvc/mesh-sync` | 0.1.0 | `eb3ba45c1d3f8d7158f1ca9ceb4ca4f45776d9f8` | Direct Broadcast+ACK Registry synchronization. Optional `HttpSyncClient` via mesh-http |

`gemvc/library` does not depend on any mesh package.

Identity documentation on `main` after 0.1.2 includes [Fast Internal Trust](https://github.com/gemvc/mesh-identity/blob/main/docs/adr/ADR-FAST-INTERNAL-TRUST.md) (**Proposed — Deferred**). HMAC-SHA256 and Ed25519 are not implemented.

## Invariants

- Application payloads are independent of serialization formats and of communication protocols.
- Operational mesh packages depend on both contracts and identity. Identity verification is transport-independent.
- Transport-specific bindings belong to adapters. Identity compares an opaque binding string. A version 2 policy does not accept a version 1 binding.
- Both `http` and `https` are supported. Plain HTTP is allowed on an explicitly authorized private network and still requires authentication. Plain HTTP has no confidentiality and no TLS server authentication. A private address is not identity.
- Live workload authentication and durable payload authenticity have different security semantics.
- HTTP keeps request and response size limits. Message and event adapters must apply their own caps.
- A request proof does not authenticate the response. mesh-http 0.2.0 implements the response statement specified in contracts `docs/WIRE.md`.
- A current membership check is not publication-time authorization.
- Synchronization is optional. After discovery, business nodes invoke each other directly. There is no leader and no shared Registry volume.
- Revoke events are issuer-signed. Nodes reject a Revoke published as an ordinary member event.
- `FileSyncStore` is fail-closed on `network_id` / `issuer_key_id` epoch mismatch.

## Roadmap

| Status | Item |
|---|---|
| **Shipped** | contracts 0.4.0, identity 0.1.2, http 0.2.0, registry 0.1.0, sync 0.1.0 |
| **Next (not started)** | `gemvc/mesh-aggregator` |
| **Not started** | `mesh-rabbitmq`, `mesh-kafka`, distributed replay storage, streaming |
| **Deferred** | Fast Internal Trust HMAC-SHA256 (needs measured performance and a separate owner approval) |

Do not treat aggregator, RabbitMQ, or Kafka names as installed packages.

## Laboratory

Docker qualification lives in `gemvc-mesh-lab` (unpublished). It consumes Packagist only. Destructive identity reset is explicit (`bootstrap-sync.sh`). Ordinary restart keeps identities and persisted stores.

## Limits that remain

- Dual-store crash between SyncStore commit and LocalRegistry remirror is recovered on `startup()`, not one atomic fsync.
- 100-node evidence is in-process, not Docker Desktop capacity.
- Classic SAPI replay is operator-owned (`FileReplayGuard` in the lab).
- Multipart Mesh payloads are not claimed on Apache/`php://input`.
