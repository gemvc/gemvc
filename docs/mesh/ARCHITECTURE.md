# GEMVC Mesh — framework index

**HTTP Mesh foundation: COMPLETED — PUBLISHED AND VALIDATED.** Mesh packages remain a **technical preview**. They are not a production capacity claim.

This file is the architectural single source of truth in `gemvc/library`. Operational depth lives in the package repos: identity [`docs/ARCHITECTURE.md`](https://github.com/gemvc/mesh-identity/blob/main/docs/ARCHITECTURE.md), contracts [`docs/WIRE.md`](https://github.com/gemvc/mesh-contracts/blob/main/docs/WIRE.md), sync [`docs/PROTOCOL.md`](https://github.com/gemvc/mesh-sync/blob/main/docs/PROTOCOL.md).

Library family HMAC (`InternalTrust`, `ServiceCall`, `GEMVC_INTERNAL_SECRET`) is a different product. It is not GEMVC Mesh workload authentication.

| Document | Role |
|---|---|
| This file | Published baseline, invariants, Aggregator mapping |
| [ROADMAP.md](ROADMAP.md) | Completed phases 0–6 and remaining 7–9 |
| [PROJECT-STATUS.md](PROJECT-STATUS.md) | Qualification evidence vs estimates |
| [DEFERRED-IMPROVEMENTS.md](DEFERRED-IMPROVEMENTS.md) | Fast Internal Trust and operational backlog |
| [DEVELOPMENT-HANDOVER.md](DEVELOPMENT-HANDOVER.md) | Resume point for the next session |
| [USER-IDENTITY-DELEGATION-DESIGN.md](USER-IDENTITY-DELEGATION-DESIGN.md) | Phase 6 design record (implemented) |

Future phases must preserve the invariants below unless the owner explicitly approves an architectural change.

## Published packages

The HTTP Mesh foundation (Phases 0–6) is complete, published on Packagist, and laboratory-validated. All Mesh packages are **technical preview**.

| Package | Version | Published reference | GitHub | Packagist | Role / requires |
|---|---|---|---|---|---|
| `gemvc/library` | 5.22.5 | `c77090c4a790a261db9d21c8648454088b531bf6` | [gemvc/gemvc](https://github.com/gemvc/gemvc) | [gemvc/library](https://packagist.org/packages/gemvc/library) | Optional `TOKEN_AUDIENCE`. **No** mesh package dependency |
| `gemvc/mesh-contracts` | 0.4.1 | `04d7977b97904fe8689c17120f0ada1ab50bb3be` | [mesh-contracts](https://github.com/gemvc/mesh-contracts) | [mesh-contracts](https://packagist.org/packages/gemvc/mesh-contracts) | Framework-independent payloads, membership, invocation, Delegator Grant. PHP ≥8.2 |
| `gemvc/mesh-identity` | 0.1.3 | `f700ecbdf570717562b3d034d71d9c85d4c76b6e` | [mesh-identity](https://github.com/gemvc/mesh-identity) | [mesh-identity](https://packagist.org/packages/gemvc/mesh-identity) | RS256 enrollment, workload auth, grants, delegation statements. Requires contracts `^0.4.1` |
| `gemvc/mesh-http` | 0.2.1 | `592ccce1acdb348ed9f0a66072917c54f1c13fc9` | [mesh-http](https://github.com/gemvc/mesh-http) | [mesh-http](https://packagist.org/packages/gemvc/mesh-http) | Authenticated HTTP + optional Profile D. Independent of Registry. Requires contracts `^0.4.1`, identity `^0.1.3` |
| `gemvc/mesh-registry` | 0.1.0 | `30e12401563daa056c70c4be6eb4589a7e1f1dd4` | [mesh-registry](https://github.com/gemvc/mesh-registry) | [mesh-registry](https://packagist.org/packages/gemvc/mesh-registry) | Local Registry file. Requires contracts `^0.4.1`, identity `^0.1.3`. No sync require |
| `gemvc/mesh-sync` | 0.1.0 | `eb3ba45c1d3f8d7158f1ca9ceb4ca4f45776d9f8` | [mesh-sync](https://github.com/gemvc/mesh-sync) | [mesh-sync](https://packagist.org/packages/gemvc/mesh-sync) | Direct Broadcast+ACK. Optional `HttpSyncClient`. Requires contracts `^0.4.1`, identity `^0.1.3` |
| `gemvc/mesh-auth-gemvc` | 0.1.0 | `52f967d666b0f376edf1f3053bd987b3f8225aff` | [mesh-auth-gemvc](https://github.com/gemvc/mesh-auth-gemvc) | [mesh-auth-gemvc](https://packagist.org/packages/gemvc/mesh-auth-gemvc) | Optional GEMVC JWT → `UserAuthenticator`. Requires library `^5.22.5`, contracts `^0.4.1`, identity `^0.1.3` |
| `gemvc/mesh-aggregator` | 0.1.0 | `3810477adbd66e37ca3a3a9baf994359bee3ae57` | [mesh-aggregator](https://github.com/gemvc/mesh-aggregator) | [mesh-aggregator](https://packagist.org/packages/gemvc/mesh-aggregator) | Optional default-deny ingress. Requires contracts `^0.4.1`, identity `^0.1.3`, http `^0.2.1`. Library, registry, sync, JWT adapter optional |

`gemvc/library` does not depend on any mesh package. `gemvc/mesh-auth-gemvc` is optional and is not required by contracts, identity, HTTP, registry, or sync. `gemvc/mesh-aggregator` does not require `gemvc/library`.

The seven published Mesh packages are: `mesh-contracts`, `mesh-identity`, `mesh-http`, `mesh-registry`, `mesh-sync`, `mesh-auth-gemvc`, `mesh-aggregator`. Together with optional `gemvc/library` JWT audience support they form an independently installable HTTP microservice Mesh and ingress gateway ecosystem. Internal Mesh hops do not require Aggregator.

Identity documentation on `main` after 0.1.2 includes [Fast Internal Trust](https://github.com/gemvc/mesh-identity/blob/main/docs/adr/ADR-FAST-INTERNAL-TRUST.md) (**Proposed — Deferred**). HMAC-SHA256 and Ed25519 are not implemented.

## Invariants

Do not weaken these without an explicit owner architectural change.

- GEMVC Library remains independent of Mesh. Mesh Contracts remains framework-independent.
- All operational Mesh packages depend on shared Mesh Contracts and Mesh Identity. There are no parallel identity or authentication implementations.
- Mesh capabilities are optional. Any authorized GEMVC instance may host multiple Mesh capabilities. Configuration alone does not establish authorization.
- No mandatory Master Node, central Registry, or central Aggregator. Internal services communicate directly. Multiple Aggregators may coexist independently; they are not automatic failover.
- Registry synchronization uses Direct Broadcast + authenticated ACK. Recipients do not rebroadcast received changes. Delivery obligations are persisted and retried. Startup reconciliation uses canonical registry fingerprints. Periodic reconciliation defaults to **3600 seconds** and is configurable. Sync is eventual consistency, not distributed consensus.
- User identity and workload identity remain independent. User delegation requires an authority-signed Delegator Grant. Original external bearer credentials are not forwarded. Delegated HTTP requires HTTPS by default. Multi-hop user delegation is disabled (`hop_limit` must be `0`).
- Destination resource authorization remains mandatory. An ingress allowlist is not resource ownership.
- Application payloads remain serialization-independent and protocol-independent. There is no mandatory JSON-only transport.
- Reuse established technologies rather than reinventing brokers, cryptography, consensus, or streaming infrastructure.
- Identity verification is transport-independent.
- Transport-specific bindings belong to adapters. Identity compares an opaque binding string. A version 2 policy does not accept a version 1 binding.
- Both `http` and `https` are supported for workload hops. Plain HTTP is allowed on an explicitly authorized private network and still requires authentication. A private address is not identity.
- Live workload authentication and durable payload authenticity have different security semantics.
- HTTP keeps request and response size limits. Message and event adapters must apply their own caps.
- A request proof does not authenticate the response. mesh-http implements the response statement specified in contracts `docs/WIRE.md`.
- User delegation (Profile D) is optional. The optional adapter is `gemvc/mesh-auth-gemvc` 0.1.0. Aggregator is optional ingress, not a required hop.
- A current membership check is not publication-time authorization.
- Synchronization is optional. After discovery, business nodes invoke each other directly. There is no leader and no shared Registry volume.
- Revoke events are issuer-signed. Nodes reject a Revoke published as an ordinary member event.
- `FileSyncStore` is fail-closed on `network_id` / `issuer_key_id` epoch mismatch.

## Roadmap (summary)

Phases 0–6 are complete. Phases 7–9 are **not started**. Fast Internal Trust is **proposed — deferred**. Details: [ROADMAP.md](ROADMAP.md). Evidence: [PROJECT-STATUS.md](PROJECT-STATUS.md). Backlog: [DEFERRED-IMPROVEMENTS.md](DEFERRED-IMPROVEMENTS.md).

## Laboratory

Docker qualification lives in unpublished `gemvc-mesh-lab`. It consumes Packagist only. Destructive identity reset is explicit (`bootstrap-sync.sh`). Ordinary restart keeps identities and persisted stores. Profiles: `compose.yaml`, `compose.sync.yaml`, `compose.sync-3-isolated.yaml`, `compose.sync-10-isolated.yaml`, `compose.delegation.yaml`, `compose.jwt-delegation.yaml`, `compose.aggregator-published.yaml`.

Library 5.22.5 GitHub has no push PHPUnit workflow. The only library workflow is `workflow_dispatch` `release-qualification.yml`, which would fail two pre-existing suite cases that are not JWT/`TOKEN_AUDIENCE` regressions: `InitPhase2FileSafetyTest::testF23OpenSwooleConstructorHasNoComposerSideEffects` (`InitSwoole.php` contains `installPackage(`) and `Phase1bCrossPackageAutoloadTest::testLocalSiblingSourcesAreNotVendorCopiesWhenBothPresent` (sibling `cli-dev` `DbInit.php` matches the installed vendor copy). Adapter 0.1.0 GitHub Actions on PHP 8.2 and 8.5 passed `composer validate --strict`, 29 PHPUnit tests, and PHPStan level 9.

## Aggregator routing and headers

- Static `MESH_PEER_*` destinations and dynamic local Registry replicas are distinct authorizations. Registry removal does not revoke an independently configured static route. Dynamic qualification must omit static destination URLs so removal cannot fall through to static fallback.
- Multiple Aggregator processes are independent. They are not automatic client failover and not a load balancer.
- Apache/mod_php per-request construction is not proof of long-running same-worker isolation. Container reuse is not same-worker proof.
- Replay guards and grant-revocation checkpoints are local files. They are not a distributed replay store.
- Aggregator 0.1.0 is a technical preview. Production capacity has not been established.
- Destination resource authorization remains mandatory. An ingress allowlist is not resource ownership.
- Operator corruption of `FileRegistryStore` (hand-copied snapshots) is outside normal protocol recovery. Stale lower revisions on the wire remain stale.
- HTTP `Date` and `Server` are **not** hop-by-hop headers. Hop-by-hop examples include `Connection`, `Keep-Alive`, `Proxy-Authenticate`, `Proxy-Authorization`, `TE`, `Trailers`, `Transfer-Encoding`, and `Upgrade`. Hosting-server headers (`Date`, `Server`, `X-Powered-By`) are distinct from downstream Mesh headers the Aggregator strips (`X-Gemvc-*` and related authentication artifacts).

## Aggregator gateway error mapping

`AggregatorGateway` maps failures to `GatewayErrorKind` plus an HTTP status. This is not a grant-revocation vocabulary:

| Kind | HTTP | Typical cause |
|---|---|---|
| `invalid_authentication` | 401 | External auth / replay |
| `insufficient_permissions` | 403 | Ingress authorization |
| `unexposed_operation` | 404 | Not on the allowlist |
| `invalid_request` | 400 | Invalid contract |
| `oversized_request` | 413 | Body limit |
| `no_eligible_destination` | 503 | Empty catalog / Registry |
| `revoked_or_untrusted_destination` | 503 | `MembershipRejected` (destination membership) |
| `downstream_timeout` | 504 | Transport timeout |
| `transport_failure` | 502 | Other transport / generic failure |
| `routing_loop` | 502 | Self destination |
| `invalid_authenticated_response` | 502 | Downstream `AuthenticationFailed` (response not Mesh-authenticated) |

A **502 `invalid_authenticated_response`** means the Aggregator did not accept a Mesh-authenticated downstream response. It is **not** an explicit grant-revocation status. Grant revocation may produce 401/403, 503 `revoked_or_untrusted_destination`, or 502 `invalid_authenticated_response` depending on whether ingress, destination membership, or response verification failed.

## Limits that remain

- Dual-store crash between SyncStore commit and LocalRegistry remirror is recovered on `startup()`, not one atomic fsync.
- 100-node evidence is in-process, not Docker Desktop capacity.
- Classic SAPI replay is operator-owned (`FileReplayGuard` in the lab).
- Multipart Mesh payloads are not claimed on Apache/`php://input`.
- Aggregator 0.1.0 is published on Packagist. GitHub `main` documentation may be ahead of the frozen 0.1.0 tag.
