# GEMVC Mesh — project status

**HTTP Mesh foundation: COMPLETED — PUBLISHED AND VALIDATED.** Technical preview. Baseline and invariants: [ARCHITECTURE.md](ARCHITECTURE.md).

Measured results below are laboratory observations. They are **not** production capacity. Docker Desktop is not a capacity proof. Estimates and architectural expectations are labeled as such.

## Published baseline (frozen)

| Package | Version | Published reference |
|---|---|---|
| gemvc/library | 5.22.5 | `c77090c4a790a261db9d21c8648454088b531bf6` |
| gemvc/mesh-contracts | 0.4.1 | `04d7977b97904fe8689c17120f0ada1ab50bb3be` |
| gemvc/mesh-identity | 0.1.3 | `f700ecbdf570717562b3d034d71d9c85d4c76b6e` |
| gemvc/mesh-http | 0.2.1 | `592ccce1acdb348ed9f0a66072917c54f1c13fc9` |
| gemvc/mesh-registry | 0.1.0 | `30e12401563daa056c70c4be6eb4589a7e1f1dd4` |
| gemvc/mesh-sync | 0.1.0 | `eb3ba45c1d3f8d7158f1ca9ceb4ca4f45776d9f8` |
| gemvc/mesh-auth-gemvc | 0.1.0 | `52f967d666b0f376edf1f3053bd987b3f8225aff` |
| gemvc/mesh-aggregator | 0.1.0 | `3810477adbd66e37ca3a3a9baf994359bee3ae57` |

Aggregator GitHub `main` documentation may be ahead of tag `0.1.0` (`eef0135` vs frozen `3810477`). Do not retag.

## Composer (Packagist only, 2026-12-14)

Standalone `composer require gemvc/mesh-aggregator:0.1.0`: four packages (aggregator + contracts + identity + http). Library, registry, sync, and `mesh-auth-gemvc` **absent**. Autoload of `AggregatorGateway` succeeded.

Complete ecosystem require of aggregator 0.1.0 + library 5.22.5 + auth-gemvc 0.1.0 + registry 0.1.0 + sync 0.1.0 resolved the baseline table plus transitives (`firebase/php-jwt` v7.3.0, APM, helper, http-client, connection-*, response-*, `symfony/dotenv`). No path/VCS repositories for `gemvc/*`.

## Installed Aggregator footprint (measured file bytes, not Git tree)

| Location | mesh-aggregator | vendor |
|---|---|---|
| Standalone Composer | 190843 | 1267047 |
| Ecosystem Composer | 190843 | 4522863 |
| Docker Packagist image (`du -sb`) | 190843 | 4587059 |

## PHPUnit / PHPStan / PHP versions (package CI, not Docker capacity)

| Package | PHP | Result (do not reopen) |
|---|---|---|
| `mesh-auth-gemvc` 0.1.0 | 8.2 and 8.5 | `composer validate --strict`, 29 PHPUnit tests, PHPStan level 9 |
| `mesh-aggregator` 0.1.0 | 8.2 and 8.5 | GitHub Actions run `49187379116`: 41 tests, PHPStan level 9 |
| `gemvc/library` | 8.2 and 8.5 | Push workflow `ci.yml` runs PHPUnit. The earlier statement that Library had no push PHPUnit workflow is obsolete. The two suite cases named in that statement were corrected before 5.22.6. |

## Docker laboratory (`gemvc-mesh-lab`)

Unpublished. Packagist consumption. Reports under that repo `reports/PHASE-6E.md`, `aggregator-published.json`, `sync-three-node-isolated.json`, `sync-ten-node-isolated.json`.

| Evidence | Result | Kind |
|---|---|---|
| Published-package Composer install | Pass | Measured |
| Dynamic Registry register / discover / revision | Pass (A–F) | Measured |
| Signed Registry removal | Pass (G–H) | Measured |
| Stale registration rejection | Pass (I) | Measured |
| Independent Aggregators | Pass (local stores; both route; both stop after removal) | Measured |
| Direct internal Mesh with Aggregators stopped | Pass (Mesh 200, ingress 404) | Measured |
| Strict native GEMVC JWT (`TOKEN_AUDIENCE`) | Pass (200 / missing 401 / refresh 401 / missing aud 401) | Measured |
| HTTPS user delegation (Profile D) | Pass | Measured |
| Destination / grant / workload revocation | Fail-closed (500/502 as mapped; not a grant-specific status code) | Measured |
| Isolated three-node sync | Pass | Measured |
| Lost-ACK recovery (isolated 3-node) | Pass (pending survived restart; retry without double-apply) | Measured |
| Isolated ten-node sync | Pass (`payment_failed=0`, `pending=0`, `known_peers=9`) | Measured |
| Issuer-signed membership revocation | Isolated 3-node lab profile | Measured (see lab `sync-issuer-revoke-isolated.json`) |
| Host-curl TLS n=25 Aggregator vs direct Mesh | Direct median 12.377 ms / p95 24.534; public 13.242 / 22.384; JWT 14.544 / 24.885 | **Measured lab latency, not capacity** |
| 100-node agreement | In-process simulation | **Not Docker**; not capacity |
| Periodic reconcile default 3600s | Architectural default; lab overlays 5s | Expectation vs lab overlay |

Earlier shared 10-node stack showed contaminated `payment_failed`. Isolated volumes are the clean qualification.

Earlier path-overlay Aggregator runs (`PHASE-6E2.md`) are **superseded** by Packagist 0.1.0.

## Remaining work

Phases 7–9 not started. Fast Internal Trust deferred. See [ROADMAP.md](ROADMAP.md) and [DEFERRED-IMPROVEMENTS.md](DEFERRED-IMPROVEMENTS.md).
