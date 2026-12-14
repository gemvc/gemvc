# GEMVC Mesh — roadmap

**HTTP Mesh foundation (Phases 0–6): COMPLETED — PUBLISHED AND VALIDATED.** Technical preview. Invariants: [ARCHITECTURE.md](ARCHITECTURE.md). Evidence: [PROJECT-STATUS.md](PROJECT-STATUS.md).

Phase numbers stay as listed. A proposed priority change (Documentation Federation before RabbitMQ/Kafka) is **not** an approved reordering until the owner says so.

| Phase | Name | Status |
|---|---|---|
| 0 | Mesh Architecture | **Completed** |
| 1 | Mesh Contracts | **Completed** — `gemvc/mesh-contracts` 0.4.1 |
| 2 | Mesh Identity | **Completed** — `gemvc/mesh-identity` 0.1.3 |
| 3 | Mesh HTTP | **Completed** — `gemvc/mesh-http` 0.2.1 |
| 4 | Mesh Registry | **Completed** — `gemvc/mesh-registry` 0.1.0 |
| 5 | Decentralized Mesh Sync | **Completed** — `gemvc/mesh-sync` 0.1.0 |
| 6 | User delegation, JWT adapter, Aggregator | **Completed** — 6C/6D/6E published |
| 7 | RabbitMQ commands | **Not started** — proposed `gemvc/mesh-rabbitmq` |
| 8 | Kafka events | **Not started** — proposed `gemvc/mesh-kafka` |
| 9 | Documentation Federation | **Not started** — proposed `gemvc/mesh-docs` |
| — | Fast Internal Trust | **Proposed — deferred** |

Do not reopen completed implementation phases. Do not start Phases 7–9 without owner approval.

## Phase 6 (closed)

| Sub-phase | Result |
|---|---|
| 6A–6B | Owner-accepted Option C / D2 Delegator Grant. Design record: [USER-IDENTITY-DELEGATION-DESIGN.md](USER-IDENTITY-DELEGATION-DESIGN.md) |
| 6C | Additive contracts 0.4.1, identity 0.1.3, http 0.2.1 Profile D |
| 6D | Library 5.22.5 `TOKEN_AUDIENCE`; `gemvc/mesh-auth-gemvc` 0.1.0 |
| 6E | `gemvc/mesh-aggregator` 0.1.0 Packagist `3810477` |

## Phase 7 — RabbitMQ commands — NOT STARTED

Proposed package: `gemvc/mesh-rabbitmq`.

Purpose: reliable asynchronous **command** delivery between authorized Mesh services.

Preliminary requirements (architecture review before any code):

- Reuse existing `MessagePublisher` / `MessageHandler` contracts. Reuse Mesh Identity and signed payload statements.
- Authenticate producers and verify applicable producer authority. Preserve operation and destination restrictions.
- Optional Mesh Registry discovery where appropriate.
- Use established RabbitMQ. Do not implement a custom broker.
- At-least-once delivery (do **not** claim exactly-once business execution).
- Publisher confirms, consumer acknowledgements, bounded retries and backoff, dead-letter handling.
- Business idempotency, durable message identity, payload integrity, connection recovery.
- Observability and correlation context.
- Explicit authorization for delayed execution. **Publication-time authorization is not execution-time authorization.** Do not treat historical user identity as current user authorization.

Before implementation: focused review of existing contracts and reusable RabbitMQ packages. Document compatibility gaps before modifying published packages.

## Phase 8 — Kafka events — NOT STARTED

Proposed package: `gemvc/mesh-kafka`.

Purpose: authenticated event publication, consumption, and streaming. Keep this **distinct** from asynchronous commands (Phase 7).

Preliminary requirements:

- Reuse `EventPublisher`, `EventHandler`, `EventCursor` and signed event/payload contracts.
- Producer identity verification, event integrity, explicit topic authorization.
- Schema identifiers and evolution, partition keys, partition-level ordering (not global ordering).
- Consumer groups, offset management, replay, duplicate handling, consumer failure recovery.
- Backpressure and bounded processing, observability and trace propagation.
- Optional Registry metadata.

Do not claim global event ordering or exactly-once business effects. Do not implement a custom distributed event broker.

## Phase 9 — Documentation Federation — NOT STARTED

Proposed package: `gemvc/mesh-docs`.

Purpose: automatic discovery and federation of API documentation across authorized Mesh services.

**Proposed candidate for the next implementation phase**, before RabbitMQ and Kafka. Phase identifiers stay 7 / 8 / 9 until the owner approves a revised order.

Investigate and reuse (do not invent a second OpenAPI generator if this already exists):

- `gemvc/documentation`
- Existing GEMVC OpenAPI generation
- `DocumentationSource`, `DocumentationFederation`, `SchemaSource`, `ClientArtifactSource`
- Mesh Registry and synchronized service metadata

Preliminary requirements:

- Automatic discovery of available service documentation; independent documentation sources.
- OpenAPI federation with service namespace preservation.
- External Aggregator route mapping; authentication and authorization metadata.
- JSON Schema federation and schema versioning.
- Documentation fingerprints and revisions; incremental refresh and caching; conflict detection.
- Removal of obsolete service documentation.
- Separation of public vs internal documentation; no accidental exposure of internal operations.
- Support for multiple Aggregators; documentation access without a permanent master.
- Evaluate whether future SDK / client artifact generation can reuse existing contracts.

## Out of this roadmap until owner approval

Fast Internal Trust and the operational backlog: [DEFERRED-IMPROVEMENTS.md](DEFERRED-IMPROVEMENTS.md).
