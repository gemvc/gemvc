# GEMVC Mesh — framework index

This file is the library-repo pointer. The operational identity document lives in [`gemvc/mesh-identity`](https://github.com/gemvc/mesh-identity) as `docs/ARCHITECTURE.md`. Wire rules live in [`gemvc/mesh-contracts`](https://github.com/gemvc/mesh-contracts) as `docs/WIRE.md`. Synchronization protocol lives in [`gemvc/mesh-sync`](https://github.com/gemvc/mesh-sync) as `docs/PROTOCOL.md`.

Library family HMAC (`InternalTrust`, `ServiceCall`, `GEMVC_INTERNAL_SECRET`) is a different product. It is not GEMVC Mesh workload authentication.

## Published packages

Phase 5 workload HTTP is complete. Phase 6C user delegation is published as additive 0.4.1 / 0.1.3 / 0.2.1. Phase 6D publishes optional library `TOKEN_AUDIENCE` and the optional JWT adapter. Registry and sync remain 0.1.0. Phase 6E publishes optional `gemvc/mesh-aggregator` 0.1.0 (technical preview).

| Package | Version | Commit | Role |
|---|---|---|---|
| `gemvc/library` | 5.22.5 | `c77090c4a790a261db9d21c8648454088b531bf6` | Optional `TOKEN_AUDIENCE` mint and verify. No mesh package dependency |
| `gemvc/mesh-contracts` | 0.4.1 | `04d7977b97904fe8689c17120f0ada1ab50bb3be` | Payloads, membership types, invocation DTOs, additive Delegator Grant and user-delegation contracts |
| `gemvc/mesh-identity` | 0.1.3 | `f700ecbdf570717562b3d034d71d9c85d4c76b6e` | RS256 enrollment, workload authentication, Delegator Grants, user-delegation statements. Requires `^0.4.1` |
| `gemvc/mesh-http` | 0.2.1 | `592ccce1acdb348ed9f0a66072917c54f1c13fc9` | Authenticated HTTP plus optional Profile D. Profile W matches 0.2.0. Independent of Registry |
| `gemvc/mesh-registry` | 0.1.0 | `30e12401563daa056c70c4be6eb4589a7e1f1dd4` | Local Registry file + writer/reader. No sync require |
| `gemvc/mesh-sync` | 0.1.0 | `eb3ba45c1d3f8d7158f1ca9ceb4ca4f45776d9f8` | Direct Broadcast+ACK Registry synchronization. Optional `HttpSyncClient` via mesh-http |
| `gemvc/mesh-auth-gemvc` | 0.1.0 | `52f967d666b0f376edf1f3053bd987b3f8225aff` | Optional GEMVC JWT → `UserAuthenticator`. Requires library `^5.22.5`, contracts `^0.4.1`, identity `^0.1.3`. No HTTP/Registry/Sync require |
| `gemvc/mesh-aggregator` | 0.1.0 | `3810477adbd66e37ca3a3a9baf994359bee3ae57` | Optional default-deny HTTP ingress onto Mesh HTTP and Profile D. Independent processes. Not a Master Aggregator. Requires contracts `^0.4.1`, identity `^0.1.3`, http `^0.2.1`. Library, registry, sync, and JWT adapter are optional |

`gemvc/library` does not depend on any mesh package. `gemvc/mesh-auth-gemvc` is optional and is not required by contracts, identity, HTTP, registry, or sync. `gemvc/mesh-aggregator` does not require `gemvc/library`.

The seven published Mesh packages are: `mesh-contracts`, `mesh-identity`, `mesh-http`, `mesh-registry`, `mesh-sync`, `mesh-auth-gemvc`, `mesh-aggregator`. Together with optional `gemvc/library` JWT audience support they form an independently installable HTTP microservice Mesh and ingress gateway ecosystem. Internal Mesh hops do not require Aggregator.

Identity documentation on `main` after 0.1.2 includes [Fast Internal Trust](https://github.com/gemvc/mesh-identity/blob/main/docs/adr/ADR-FAST-INTERNAL-TRUST.md) (**Proposed — Deferred**). HMAC-SHA256 and Ed25519 are not implemented.

## Invariants

- Application payloads are independent of serialization formats and of communication protocols.
- Operational mesh packages depend on both contracts and identity. Identity verification is transport-independent.
- Transport-specific bindings belong to adapters. Identity compares an opaque binding string. A version 2 policy does not accept a version 1 binding.
- Both `http` and `https` are supported. Plain HTTP is allowed on an explicitly authorized private network and still requires authentication. Plain HTTP has no confidentiality and no TLS server authentication. A private address is not identity.
- Live workload authentication and durable payload authenticity have different security semantics.
- HTTP keeps request and response size limits. Message and event adapters must apply their own caps.
- A request proof does not authenticate the response. mesh-http implements the response statement specified in contracts `docs/WIRE.md`.
- User delegation (Profile D) is optional. It does not forward a GEMVC JWT. The optional adapter is `gemvc/mesh-auth-gemvc` 0.1.0. Aggregator is optional ingress, not a required hop.
- A current membership check is not publication-time authorization.
- Synchronization is optional. After discovery, business nodes invoke each other directly. There is no leader and no shared Registry volume.
- Revoke events are issuer-signed. Nodes reject a Revoke published as an ordinary member event.
- `FileSyncStore` is fail-closed on `network_id` / `issuer_key_id` epoch mismatch.

## Roadmap

| Status | Item |
|---|---|
| **Shipped** | contracts 0.4.1, identity 0.1.3, http 0.2.1, registry 0.1.0, sync 0.1.0 |
| **Shipped (Phase 6C)** | User delegation: Delegator Grant, Profile D HTTP, irreversible grant revocation. Design record: [USER-IDENTITY-DELEGATION-DESIGN.md](USER-IDENTITY-DELEGATION-DESIGN.md) |
| **Shipped (Phase 6D)** | `gemvc/library` 5.22.5 optional `TOKEN_AUDIENCE`; `gemvc/mesh-auth-gemvc` 0.1.0 strict profile plus explicit legacy missing-audience |
| **Shipped (Phase 6E)** | `gemvc/mesh-aggregator` 0.1.0 technical preview, published on Packagist at `3810477`. Independent Aggregators, default-deny allowlist, public ingress only onto public destinations, static catalog and dynamic local Registry as distinct routing modes |
| **Not started** | `mesh-rabbitmq`, `mesh-kafka`, distributed replay storage, streaming, Documentation Federation |
| **Deferred** | Fast Internal Trust HMAC-SHA256 (needs measured performance and a separate owner approval) |

RabbitMQ, Kafka, Fast Internal Trust, distributed replay, streaming, and Documentation Federation are not started.

## Laboratory

Docker qualification lives in `gemvc-mesh-lab` (unpublished). It consumes Packagist only. Destructive identity reset is explicit (`bootstrap-sync.sh`). Ordinary restart keeps identities and persisted stores.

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
