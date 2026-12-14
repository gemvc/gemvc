# GEMVC Mesh — deferred improvements and known limitations

These items are **not** mandatory dependencies for the next development phase. Do not expand them into implementation projects without owner approval. Do not reopen completed audits.

Invariants: [ARCHITECTURE.md](ARCHITECTURE.md). Fast Internal Trust ADR (package repo): [ADR-FAST-INTERNAL-TRUST.md](https://github.com/gemvc/mesh-identity/blob/main/docs/adr/ADR-FAST-INTERNAL-TRUST.md) (**Proposed — Deferred**). HMAC-SHA256 and Ed25519 are not implemented.

## Fast Internal Trust — PROPOSED — DEFERRED

Preserve the existing ADR. Evaluate only in a future dedicated phase, and only if benchmarks establish a meaningful need:

- RS256 performance under realistic load
- HMAC-based authenticated internal communication
- Ed25519 alternatives
- Pairwise or directional key relationships
- Key derivation and distribution
- Rotation and revocation
- Replay protection
- Network and destination binding
- Compatibility with existing Mesh Identity

Do not implement a second independent identity system. Do not trust internal IP addresses or service names as authentication. Library family HMAC (`InternalTrust` / `ServiceCall`) is a different product and is not this work.

## Operational backlog (deferred)

- Distributed replay protection
- Distributed Delegator Grant revocation, if justified
- Automatic identity and peer provisioning
- Workload credential rotation automation
- Secure multi-hop user delegation (currently disabled)
- External OIDC/JWKS authentication adapters
- Opaque-token introspection
- Long-running worker isolation qualification
- OpenSwoole and FrankenPHP Mesh runtime qualification
- Multipart and streaming payload support
- Production load and concurrency testing
- Network partition and recovery testing at larger scale
- Production deployment and operational hardening guides
- External load balancing and client failover
- Secure backup and recovery of local Registry and revocation state

## Known limitations (not automatic release blockers)

- Two pre-existing GEMVC library suite failures, unchanged by Mesh work: `InitPhase2FileSafetyTest::testF23OpenSwooleConstructorHasNoComposerSideEffects` (`InitSwoole.php` contains `installPackage(`) and `Phase1bCrossPackageAutoloadTest::testLocalSiblingSourcesAreNotVendorCopiesWhenBothPresent` (sibling `cli-dev` `DbInit.php` matches the installed vendor copy). Library GitHub has no push PHPUnit workflow; `release-qualification.yml` is `workflow_dispatch` only.
- Process-local or host-local replay protection (`FileReplayGuard` in the lab). Not a distributed replay store.
- Local Delegator Grant revocation checkpoints. A compromised **authorized** delegator remains a trust-boundary issue.
- Dual-store Registry/SyncStore recovery on `startup()`, not one atomic fsync.
- Eventual consistency: partition-related revocation delays are expected.
- Operator-provisioned peer membership. Destructive identity reset is explicit (`bootstrap-sync.sh`); ordinary restart keeps stores.
- Lost-ACK laboratory flake on a contaminated shared 10-node stack; isolated three-node harness passed.
- 100-node evidence is in-process simulation, not Docker Desktop capacity.
- Docker Desktop results are not production capacity measurements. Host-curl latency samples are lab observations.
- Apache per-request isolation is not long-running worker qualification. Multiple Aggregators do not imply automatic client failover.
- Apache multipart and `php://input` streaming Mesh payloads are not qualified.
- Hosting-server `Date` / `Server` / `X-Powered-By` may appear after Aggregator sanitization; they are not hop-by-hop Mesh artifacts.
- Grant revocation may surface as 401/403, 503 `revoked_or_untrusted_destination`, or 502 `invalid_authenticated_response` — not a dedicated grant-revoke HTTP vocabulary.
