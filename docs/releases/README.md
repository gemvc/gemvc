# Releases & changelog

**Audience:** humans checking what changed in a version (framework users and maintainers). **AI assistants: skip unless the task is about a specific version or migration.**

## File roles

| File | Use when |
|------|----------|
| [RELEASE_NOTES.md](RELEASE_NOTES.md) | Narrative what/why/migration. Top banner (logo + Full Changelog compare) points at the **latest** tag range. |
| [CHANGELOG.md](CHANGELOG.md) | Short Keep-a-Changelog “is feature X in version Y?” |
| `github-X.Y.Z.md` | **Ephemeral** paste body for the GitHub Release UI. Create before publish; **delete after** the release is live. Not an archive — GitHub + RELEASE_NOTES/CHANGELOG are canonical. |

These narrative files are large (~1–2k lines). They are **not** part of the AI mandatory path (`INDEX` → `CANONICAL` → `CORE_REFERENCE`). Do not load them for ordinary coding tasks.

**Env name note (APM):** older release text may have said `TRACEKIT_API_URL`; current TraceKit provider env is **`TRACEKIT_ENDPOINT`**. Prefer unified `APM_*` from `gemvc/apm-contracts` — see [apm.md](../guides/apm.md).

## Release doc checklist

1. Bump version mentions: root [README](../../README.md), [docs/README](../README.md), this file, front doors / `llms.txt` / [ARCHITECTURE.md](../ARCHITECTURE.md) / `docs/ai/*` as needed
2. Prepend [CHANGELOG](CHANGELOG.md) + [RELEASE_NOTES](RELEASE_NOTES.md); refresh RELEASE_NOTES banner compare (`prev...new`)
3. Update topical guides + AI pack if APIs / env / CLI changed
4. Drop finished rows from [`.cursor/improvements/`](../../.cursor/improvements/) (maintainer backlog); document shipped work in guides
5. Optionally draft `github-X.Y.Z.md` → paste into GitHub Release → **delete the file** after publish

Current published framework version: **5.22.5**. That tag is the release. Edits in this working tree are not a release, and **5.22.6 is not published**. See [CHANGELOG](CHANGELOG.md) and [RELEASE_NOTES](RELEASE_NOTES.md). Optional `TOKEN_AUDIENCE`. Live OpenSwoole was not run for 5.22.4. 5.22.5 did not add an OpenSwoole runtime claim.

S5, on PHP 8.5.6 only, accepted a library run whose direct production packages were helper 1.1.0, http-client 1.2.0, connection-contracts 2.0.0, connection-pdo 2.0.0, apm-contracts 1.6.0, apm-tracekit 2.2.0, cli-base 1.0.1, response-contracts 1.0.0, response-json 1.0.0, firebase/php-jwt v7.0.0, and symfony/dotenv v6.4.0. The raw `--prefer-lowest` process failed while PHPUnit was 10.1.0 and hyperf/support was v3.1.0. The accepted run used PHPUnit 10.5.67 and hyperf/support v3.1.65, with those GEMVC packages left at the versions above, and reported 2,224 tests, 6,225 assertions, and 31 skips because `../cli-dev` was absent. v3.1.65 was not shown to be the earliest Hyperf fix. That run is not a claim that every transitive minimum passed, and it is not a PHP 8.2 result.

**5.22.4:** OpenSwoole emits the stored HTTP 400 on parse failure and does not dispatch that request.

**5.22.3:** Database spans set `db.system` from the live PDO driver.

**5.22.1:** `gemvc/connection-openswoole` is opt-in (`suggest`) for OpenSwoole only.

**5.21.0:** Primary mock examples are `app/mockResponse/{Service}/{method}.{ext}`; `mockResponse()` is deprecated.

**5.20.0:** Default JSON responses live in `gemvc/response-json`.

**5.19.0:** Migrated `UniversalQueryExecuter` and Composer dependencies to `gemvc/connection-contracts ^2.0`, `gemvc/connection-pdo ^2.0`, and `gemvc/connection-openswoole ^2.0` (contract-level transactions + broken-connection `$discard` eviction). See [RELEASE_NOTES](RELEASE_NOTES.md).

**5.18.3:** Database layer bug fixes across transactions, `QueryBuilder` (`WhereTrait`, `Select`, `Insert`, `Update`), `Table` / `ViewTable`, `PropertyCaster`, MySQL/PostgreSQL dialects, and `SchemaGenerator` / `TableGenerator`. See [RELEASE_NOTES](RELEASE_NOTES.md).

**5.18.2:** Guaranteed APM flush on unhandled errors, web responses, and worker exit (`Bootstrap`, `FrankenPhpWorker`, `OpenSwooleServer`, `ClassicResponseEmitter`), truncated SQL spans, and bumped `apm-contracts ^1.6` / `apm-tracekit ^2.2`. See [RELEASE_NOTES](RELEASE_NOTES.md).

**5.18.1:** APM hot-path & latency fixes (post-response flush with `fastcgi_finish_request()`, cached standalone APM in `ApmTracingTrait` & `UniversalQueryExecuter`, dead-code cleanup). See [RELEASE_NOTES](RELEASE_NOTES.md).

**5.18.0:** REST-safe input normalization (no HTML-encoding of JSON/passwords, CRLF header stripping, no superglobal mutation), JSON `PUT`/`PATCH` in `StandardHttpRequest`, compact production JSON (`JSON_PRETTY_PRINT` in dev only), unified `HttpKernel` / `RouteResolver` / `ResponseEmitterInterface`, pluggable `RateLimiter::setCustomStore()`, and PSR-4 `ControllerTracingProxy`. See [security.md](../guides/security.md), [http-lifecycle.md](../guides/http-lifecycle.md), and [RELEASE_NOTES](RELEASE_NOTES.md).

**5.17.0:** Opt-in GraphQL (`GraphQlRunner`), JWT hardening + RS256 mint/verify (`TokenVerifierInterface`), `RateLimitStoreInterface`, `gemvc/dev-ui` dev extraction, `Table::payloadFields()`, and JSON response examples (`app/response_example/`). See [graphql.md](../guides/graphql.md), [security.md](../guides/security.md), [api-documentation.md](../guides/api-documentation.md).

**5.16.0:** ServiceCall + `GEMVC_SERVICES_JSON` (family service calls). See [RELEASE_NOTES](RELEASE_NOTES.md) and [http-client.md](../guides/http-client.md#servicecall-phase-2b).

**5.15.0:** Family trust — `requireInternalService()` / HMAC (`InternalTrust`). See [RELEASE_NOTES](RELEASE_NOTES.md) and [security.md](../guides/security.md#family-trust-phase-2a).

**5.14.0:** FrankenPHP classic + worker; `StandardHttpRequest` (deprecated `ApacheRequest` alias); Caddyfile path security. See [RELEASE_NOTES](RELEASE_NOTES.md) and [frankenphp.md](../guides/frankenphp.md).

**5.13.0:** Unified `ApiService` / `ProtectedApiService` for Apache, Nginx, and OpenSwoole; `validateOrFail`; `ApiServiceSharedTrait` (`requireAuth`, rate limits, `callController`); `SwooleApiService` / `ProtectedSwooleApiService` deprecated thin subclasses. See [RELEASE_NOTES](RELEASE_NOTES.md) and [api.md](../guides/api.md).

**5.12.0:** RateLimiter drivers `apcu` | `redis` | `both` | `none`, `requireRateLimitApcu|Redis|Both()`, fail-closed + `FAIL_MODE` (no auto store fallback); `ProtectedApiService` / `ProtectedSwooleApiService`; `Table`/`Select::forUpdate()` + atomic transfer docs. See [RELEASE_NOTES](RELEASE_NOTES.md) and [model.md — Atomic money transfers](../guides/model.md#atomic-money-transfers-pessimistic-lock).

**5.11.0:** first-class SQL views via **`ViewTable`** / `ViewGenerator`, `db:migrate` for views, and **`db:migrate --all`**. Guide: [database.md — ViewTable](../guides/database.md#sql-views-via-viewtable-recommended).
