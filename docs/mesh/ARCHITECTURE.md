# GEMVC Mesh — framework index

This file is the library-repo pointer. The operational identity document lives in [`gemvc/mesh-identity`](https://github.com/gemvc/mesh-identity) as `docs/ARCHITECTURE.md`. Wire rules live in [`gemvc/mesh-contracts`](https://github.com/gemvc/mesh-contracts) as `docs/WIRE.md`.

Library family HMAC (`InternalTrust`, `ServiceCall`, `GEMVC_INTERNAL_SECRET`) is a different product. It is not GEMVC Mesh workload authentication.

## Published packages

| Package | Version | Commit | Role |
|---|---|---|---|
| `gemvc/mesh-contracts` | 0.4.0 | `fe96a95a1e084b2d9dd23bd2e22d145a5ba15a68` | Payloads, membership types, invocation/message/event DTOs, manifest version 2 |
| `gemvc/mesh-identity` | 0.1.2 | `8eae9063cb637c498ab3dffcbcca547c57f7ccf7` | RS256 enrollment, membership, workload authentication. Requires `^0.4` |

Identity documentation on `main` after 0.1.2 includes [Fast Internal Trust](https://github.com/gemvc/mesh-identity/blob/main/docs/adr/ADR-FAST-INTERNAL-TRUST.md) (**Proposed — Deferred**). HMAC-SHA256 and Ed25519 are not implemented.

`gemvc/library` does not depend on either mesh package.

## Invariants

- Application payloads are independent of serialization formats and of communication protocols.
- Operational mesh packages depend on both contracts and identity. Identity verification is transport-independent.
- Transport-specific bindings belong to adapters. Identity compares an opaque binding string. A version 2 policy does not accept a version 1 binding.
- Both `http` and `https` are supported. Plain HTTP is allowed on an explicitly authorized private network and still requires authentication. Plain HTTP has no confidentiality and no TLS server authentication. A private address is not identity.
- Live workload authentication and durable payload authenticity have different security semantics.
- HTTP keeps request and response size limits. Message and event adapters must apply their own caps.
- A request proof does not authenticate the response.
- A current membership check is not publication-time authorization.

## Not shipped

There is no production HTTP mesh transport. HTTP response authentication is specified in contracts `docs/WIRE.md` and is not implemented. Streaming, distributed replay storage, registry, aggregator, RabbitMQ, and Kafka adapters do not exist. Do not treat those names as installed packages.

## Deferred

Fast Internal Trust (optional HMAC-SHA256 for an explicitly configured peer) remains **Proposed — Deferred**. Implementation needs measured performance and a separate owner approval.
