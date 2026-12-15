# GEMVC Mesh — development handover

> Current guide: [DEVELOPING.md](DEVELOPING.md). mesh-docs 0.2.0, mesh-http 0.2.2, mesh-contracts 0.4.2, and gemvc/documentation 1.3.0 are published. The resume note below is the Phase 0–6 record. Phases 7 and 8 are still not started.

## RESUME DEVELOPMENT HERE

The HTTP Mesh foundation is complete. Do not reopen completed implementation phases.

The next development session begins with owner approval of the remaining phase priority.

Recommended candidate: Documentation Federation architecture review, before implementing RabbitMQ or Kafka.

No future phase has been implemented yet.

Read [ARCHITECTURE.md](ARCHITECTURE.md) then [ROADMAP.md](ROADMAP.md). Do not modify published production packages without owner approval. Do not publish new versions unless asked. Do not push without explicit owner approval.

---

## 1. Current project status

**COMPLETED — PUBLISHED AND VALIDATED** for the HTTP Mesh foundation (Phases 0–6). Technical preview. Phases 7–9 not started. Fast Internal Trust deferred.

## 2. Published package versions and references

See the table in [ARCHITECTURE.md](ARCHITECTURE.md). Frozen Aggregator tag: `0.1.0` = `3810477adbd66e37ca3a3a9baf994359bee3ae57`.

## 3. Completed qualification evidence

[PROJECT-STATUS.md](PROJECT-STATUS.md). Lab detail: `gemvc-mesh-lab/reports/PHASE-6E.md`.

## 4. Permanent architectural decisions

[ARCHITECTURE.md](ARCHITECTURE.md) § Invariants. Design record for user delegation: [USER-IDENTITY-DELEGATION-DESIGN.md](USER-IDENTITY-DELEGATION-DESIGN.md) (implemented; do not treat as an open proposal). Fast Internal Trust ADR remains proposed-deferred in mesh-identity.

## 5. Remaining implementation phases

| ID | Package | Status |
|---|---|---|
| 7 | `gemvc/mesh-rabbitmq` | Not started |
| 8 | `gemvc/mesh-kafka` | Not started |
| 9 | `gemvc/mesh-docs` | Not started (recommended review candidate) |

Keep phase identifiers until the owner approves a revised order.

## 6. Deferred improvements

[DEFERRED-IMPROVEMENTS.md](DEFERRED-IMPROVEMENTS.md).

## 7. Known limitations

Same file. Not automatic release blockers. Do not reopen completed audits.

## 8. Repository locations

| Path | Role |
|---|---|
| `/Users/ali/projects/gemvc` | `gemvc/library` — this documentation SSoT |
| `/Users/ali/projects/connection-contracts` etc. | Unrelated ecosystem packages |
| `/Users/ali/projects/mesh-contracts` | Contracts 0.4.1 |
| `/Users/ali/projects/mesh-identity` | Identity 0.1.3 |
| `/Users/ali/projects/mesh-http` | HTTP 0.2.1 |
| `/Users/ali/projects/mesh-registry` | Registry 0.1.0 |
| `/Users/ali/projects/mesh-sync` | Sync 0.1.0 |
| `/Users/ali/projects/mesh-auth-gemvc` | JWT adapter 0.1.0 |
| `/Users/ali/projects/mesh-aggregator` | Aggregator 0.1.0 |
| `/Users/ali/projects/gemvc-mesh-lab` | Unpublished Docker laboratory |
| `/Users/ali/projects/documentation` | `gemvc/documentation` (Phase 9 reuse candidate) |

## 9. Laboratory profiles

`/Users/ali/projects/gemvc-mesh-lab` consumes Packagist. Identities under `identities/` are gitignored.

| Profile | Compose / script |
|---|---|
| Workload HTTP | `compose.yaml` |
| Sync 3-node isolated | `compose.sync-3-isolated.yaml` + `scripts/php/run-sync-3-isolated.php` |
| Sync 10-node isolated | `compose.sync-10-isolated.yaml` + `scripts/php/run-sync-10-isolated.php` |
| HTTPS delegation | `compose.delegation.yaml` |
| Strict JWT | `compose.jwt-delegation.yaml` |
| Published Aggregator 0.1.0 | `compose.aggregator-published.yaml` + `scripts/php/run-aggregator-published.php` |

Do not start RabbitMQ, Kafka, or Documentation Federation from the lab.

## 10. Git status at handover (local, do not push unless asked)

Recorded 2026-12-14. Re-run `git status` before new work.

| Repo | Branch | Notes |
|---|---|---|
| `gemvc` (`gemvc/library`) | Handover checkpoint `d70acfdf56df` | That checkpoint records documentation commits `5737e9f`, `094b60c`, and `d70acfd`. Later commits on `main` are outside this handover snapshot. Do not retag 5.22.5. |
| `mesh-aggregator` | `main` matches origin | Docs-only `eef0135` on main; tag `0.1.0` still `3810477` |
| `gemvc-mesh-lab` | `main` (no origin tracking in this workspace) | Qualification commit `173d8c9`; leftover untracked `reports/discovery-*` and `reports/packagist-7.json` are not this handover |
| Published mesh-* / library tags | Unchanged | Do not retag |

## 11. Recommended next action

Owner decides remaining phase priority. Recommended session start: **Documentation Federation architecture review** against `gemvc/documentation` and existing Mesh Registry metadata. No code until that review records compatibility gaps.

## 12. Decisions requiring owner approval

- Starting Phase 7, 8, or 9
- Changing phase order (Documentation Federation before RabbitMQ/Kafka)
- Changing an architectural invariant
- Implementing Fast Internal Trust or any deferred operational item
- Modifying published production packages or publishing new versions
- Retagging any Mesh or library release
- Pushing `gemvc` documentation commits
- Expanding laboratory into new protocols
