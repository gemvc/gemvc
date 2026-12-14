# Changelog

All notable changes to GEMVC Framework will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.0.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

> Full narratives: [RELEASE_NOTES.md](RELEASE_NOTES.md). Docs live under [`docs/`](../README.md).

## [Unreleased]

## [5.22.6]

### Fixed

- Three startup-template call sites parenthesize `new` before `->` so PHP 8.2 can parse them. The constructed object and the method call are unchanged.

### Changed

- CI lints `src/stubs` with `php -n -l`. Stub files and `phpstan.neon` are unchanged.
- The Phase 8a2 fixture maps `App\CLI\Commands\` to `app/CLI/commands/`.
- The cross-package checker classifies three environment-dependent skips and still fails an unknown skip or a skipped required sibling test.

### Qualified

- Standalone CI on PHP 8.2 and PHP 8.5.
- Linux cross-package qualification, including all 21 required sibling-dependent tests.
- Direct production dependency floors. This is not a raw transitive `--prefer-lowest` result.
- Release qualification on PHP 8.2, 8.3, 8.4, and 8.5: PHPUnit, PHPStan level 9, MySQL and PostgreSQL live smoke, APCu TTL and rate-limit policy, Compose configuration validation, live Compose startup, and Linux HTTP smokes for Apache, Nginx, FrankenPHP classic, FrankenPHP worker, and OpenSwoole.

### Limits

- Windows, the macOS Apache private-file probe, a production Docker image build, and distributed Mesh were not qualified. The live Compose smoke used a path-repository-compatible service rewrite. A classified skip is not a passed test. Mesh remains Technical Preview. This version does not release other packages.

## [5.22.5] - 2026-12-13

### Added

- Optional `TOKEN_AUDIENCE`. When set, `JWTToken` mints RFC 7519 `aud` and `verify()` requires a matching audience (string or array containing the expected value). When unset, tokens are minted and verified without an audience check. Issuer validation is unchanged and is not treated as audience validation.

## [5.22.4] - 2026-12-11

### Fixed

- OpenSwoole emits the HTTP 400 already stored by `SwooleRequest` when request parsing fails, and does not dispatch that request.

### Notes

- Live OpenSwoole runtime validation was not performed for this release.

## [5.22.3] - 2026-12-11

### Fixed

- Database spans set `db.system` from the live PDO driver (`mysql`, `pgsql`, or `sqlite`) instead of labeling every traced query as MySQL.

## [5.22.2] - 2026-12-11

### Changed

- Removed completed phase and release working documents from the library tree. Product guides remain under `docs/`.

## [5.22.1] - 2026-12-11

### Changed

- `gemvc/connection-openswoole` is a Composer `suggest` for OpenSwoole only. Apache, Nginx, and FrankenPHP installs do not require it.

## [5.22.0] - 2026-12-10

### Fixed

- `ErrorHandler` path case and `gemvc init` root without `gemvc/dev-ui`.
- CLI init, Docker, and command-directory reliability (see [RELEASE_NOTES.md](RELEASE_NOTES.md)).

## [5.21.2] - 2026-12-09

### Added

- `composer.json` `suggest` for `gemvc/response-mcp`.

## [5.21.1] - 2026-12-08

### Changed

- Deprecated core `Gemvc\Http\HtmlResponse` in favor of opt-in `gemvc/response-html`.

## [5.21.0] - 2026-12-08

### Added

- Convention-based `app/mockResponse/{Service}/{method}.{ext}` examples.

### Deprecated

- `ApiService::mockResponse()` and `app/response_example/`.

## [5.20.3] - 2026-12-07

### Security

- Hardened `Bootstrap::handleWebRequest()` against LFI/traversal and non-public dispatch.

## [5.20.2] - 2026-12-07

### Changed

- Marked in-tree documentation generators deprecated in favor of `gemvc/documentation`. Removed stale PHPStan ignore annotations.

## [5.20.1] - 2026-12-07

### Added

- Ecosystem catalog for `response-*` and `gemvc/documentation` in `composer.json` `suggest` and [ecosystem.md](../guides/ecosystem.md).

## [5.20.0] - 2026-12-07

### Changed

- Default JSON responses come from `gemvc/response-json`. Emitters and docs use `gemvc/response-contracts`.

## [5.19.2] - 2026-12-06

### Changed

- Sanitization-driven `ApiDocGenerator` and documentation UI hardening.

## [5.19.1] - 2026-12-06

### Changed

- Service-layer dispatch hardening, strict types across `src/`, and Table/Request generator decomposition. See [RELEASE_NOTES.md](RELEASE_NOTES.md).

## [5.19.0] - 2026-12-05

### Changed (Breaking — `connection-contracts ^2.0`)

- **Migrated to `gemvc/connection-contracts` `^2.0`, `gemvc/connection-pdo` `^2.0`, and `gemvc/connection-openswoole` `^2.0`** — `UniversalQueryExecuter` now runs transactions directly through `ConnectionInterface` (`beginTransaction()`, `commit()`, `rollback()`, `inTransaction()`) and passes `$isBroken` (`$discard`) to `ConnectionManagerInterface::releaseConnection()` so broken connections are evicted instead of recycled into pools/caches
- **Strict typing & Composer metadata** — enabled `declare(strict_types=1);` in `UniversalQueryExecuter` and `JsonResponse`, bumped `branch-alias` to `5.19.x-dev`, and updated `ApmModel` fallback version to `5.19.0`

### Fixed

- Validate nested Composer autoload sections, documentation parameter names/shapes, schema column names, and pagination row types before use.
- Align CLI and SELECT type declarations with their existing contracts; remove redundant connection-manager method detection.
- Use PHPStan's Redis definitions without duplicate class analysis and normalize RedisManager boolean, integer, and array responses to its declared return types.
- Remove an obsolete PHPStan ignore pattern and assert expected CLI output in startup-path tests.

## [5.18.3] - 2026-12-03

### Fixed

- **Database layer & transactions (`UniversalQueryExecuter`, `PdoQuery`)** — forced transaction rollback on destruction (`secure(true)`), CTE leading-keyword detection, accurate duplicate-key vs foreign-key error classification across MySQL / PostgreSQL / SQLite (no longer misclassifying generic SQLSTATE `23000`), and error preservation prior to executor initialization
- **QueryBuilder (`WhereTrait`, `Select`, `Insert`, `Update`, `Delete`, `SqlEnumCondition`)** — fixed `orWhere` generating invalid `AND OR` SQL, prevented bind parameter collisions on repeated columns, fixed empty/associative `whereIn` arrays, reset `Insert` columns/values safely, deduplicated repeated `Update::set()` assignments, reset previous `Select` results, and fixed `IS NOT NULL` spacing
- **ORM, Dialects & Schema (`Table`, `ViewTable`, `PropertyCaster`, `SoftDeleteOperationsTrait`, `MysqlDialect`, `PostgresDialect`, `SchemaGenerator`, `TableGenerator`)** — fixed `orderBy` chaining, dotted columns, uninitialized UUID primary keys, SQLite soft-delete/pagination, blocked all write methods on read-only `ViewTable`, fixed JSON `null` defaults & PostgreSQL booleans, backtick escaping & numeric formatting, composite index preservation, foreign-key validation, and transaction rollback on early return

## [5.18.2] - 2026-12-03

### Fixed

- **Guaranteed APM flush across runtimes & errors** — ensured APM traces flush on unhandled errors, non-API/web responses, and worker exit across `Bootstrap`, `FrankenPhpWorker`, `OpenSwooleServer`, and `ClassicResponseEmitter`
- **Bounded SQL span attributes (`UniversalQueryExecuter`)** — truncated oversized SQL strings recorded on APM database spans
- **Updated APM constraints** — bumped `gemvc/apm-contracts` to `^1.6` and `gemvc/apm-tracekit` to `^2.2` in `composer.json`

## [5.18.1] - 2026-12-03

### Fixed

- **Non-blocking APM flush (`ClassicResponseEmitter`)** — emits `$response->show()` and calls `fastcgi_finish_request()` (when available under PHP-FPM) before `ApiRequestDispatcher::flushApm()`, preventing APM trace I/O from adding to client response latency
- **Cached standalone APM (`ApmTracingTrait` & `UniversalQueryExecuter`)** — caches the standalone `ApmFactory::create(null)` instance per object so `startApmSpan()` and `endApmSpan()` operate on the same provider instance without repeated factory instantiation on every query/operation
- **Hot-path APM cleanup** — removed dead `JsonResponse::endModelSpanIfStarted()` hook from `show()`/`showSwoole()`, delegated `Controller::startTraceSpan()` to `ApmTracingTrait::startApmSpan()`, and removed unused `ApmFactory` import from `Bootstrap`

## [5.18.0] - 2026-12-03

### Fixed

- **REST-safe input normalization (`StandardHttpRequest` & `SwooleRequest`)** — removed `FILTER_SANITIZE_FULL_SPECIAL_CHARS` so REST JSON payloads, passwords containing `<>&"'`, company names (`AT&T`), and query strings (`a=1&b=2`) are preserved intact; strips null bytes (`\0`) on values and CR/LF/NUL (`\r`, `\n`, `\0`) on HTTP headers to prevent CRLF header injection
- **`StandardHttpRequest` JSON `PUT` / `PATCH` parsing & superglobal immutability** — added case-insensitive `application/json` body parsing for `PUT` and `PATCH` (falling back to `parse_str`), stopped mutating `$_SERVER`/`$_POST`/`$_GET`, and added optional `?string $rawInput = null` constructor override for tests
- **`JsonResponse::show()` valid JSON preservation** — removed `html_entity_decode()` from `show()` so literal HTML entities (e.g. `&quot;`) never corrupt JSON output; enabled `JSON_PRETTY_PRINT` only in `dev` (`ProjectHelper::isDevEnvironment()`), emitting compact JSON in production

### Added

- **Unified `HttpKernel`, `RouteResolver` & `ResponseEmitterInterface`** — introduced `Gemvc\Core\HttpKernel` (`boot()`, `dispatch()`, `handle()`), `Gemvc\Core\RouteResolver` (`MODE_API_PREFIX` / `MODE_DIRECT`), and `Gemvc\Http\Emitter\{ResponseEmitterInterface, ClassicResponseEmitter, SwooleResponseEmitter}` (100% BC; prepares clean multi-runtime separation)
- **Pluggable custom rate-limit store** — `RateLimiter::setCustomStore(?RateLimitStoreInterface $store)` and `RateLimiter::getCustomStore()` (honored by `enforceFromEnv()` and `requireRateLimit()` unless `REQUEST_RATE_LIMIT_DRIVER=none`)
- **Explicit PHP requirement** — declared `"php": "^8.2"` in `composer.json`

### Changed

- **Unified multi-runtime bootstraps & workers** — `Bootstrap`, `FrankenPhpBootstrap`, and `SwooleBootstrap` are now thin wrappers over `HttpKernel` + `RouteResolver`; `FrankenPhpWorker` deduplicates `run()` via `handleOnce()` and emits through `ClassicResponseEmitter`; `OpenSwooleServer` emits through `SwooleResponseEmitter` and returns canonical `Response::internalError()` envelopes on unhandled exceptions
- **PSR-4 & strict typing** — extracted `ControllerTracingProxy` to `src/core/ControllerTracingProxy.php` and enabled `declare(strict_types=1);` in modified core/HTTP classes

### Documentation

- Updated [README.md](../../README.md) with 5.18.0 highlights and concise behavioral upgrade notes + workarounds
- Updated [security.md](../guides/security.md), [http-lifecycle.md](../guides/http-lifecycle.md), and [CORE_REFERENCE.md](../ai/CORE_REFERENCE.md)

## [5.17.0] - 2026-11-30

### Fixed

- **JWTToken / Request::auth hardening** — failed `verify()` now always sets `isTokenValid = false`; HS256 `create()` requires a non-empty `TOKEN_SECRET`; `token_id` is a 32-char hex id (`bin2hex(random_bytes(16))`); `verify()` uses `isset`/int casts; `GetType()` decodes base64url; Bearer extraction is case-insensitive and sets `$error` on bad format; `authorize()` trims roles, allows 1-character roles, and uses strict `in_array`; `userId()` / `userRole()` return **403** for a present-but-invalid token (401 remains missing token); `setJwtToken()` sets `isAuthenticated`; HTTP 403 bodies no longer leak firebase/php-jwt exception text
- **`Request::sortable()` copy-paste bug** — fixed `sort_by_asc` error branch referencing undefined `$this->get['sort_by']`

### Added

- **RS256 minting & pluggable `TokenVerifierInterface`** — `JWTToken::createAsymmetric*()` (`TOKEN_PRIVATE_KEY*`) + `Gemvc\Http\Auth\{TokenVerifierInterface, Hs256TokenVerifier, Rs256TokenVerifier, TokenVerifierFactory}` supporting `TOKEN_VERIFY_ALG=HS256|RS256` (`TOKEN_PUBLIC_KEY*`) and custom JWKS/OIDC verifiers via `TokenVerifierFactory::setDefault()` (no HS256↔RS256 fallback)
- New tokens include `iat`. When `TOKEN_ISSUER` is set (and not `undefined`), `verify()` requires matching `iss`.
- **GraphQL Phase 1** — `Gemvc\GraphQL\GraphQlRunner` (`POST /api/Graphql/query`); spec `{data,errors}` envelope; `webonyx/graphql-php` via Composer `suggest` (fail-closed if missing)
- **Payload contract** — `Table::payloadFields()` / `payloadFieldNames()` (API-visible public fields; not SQL). `createList` SELECT is still `get_object_vars`; list JSON is filtered by the payload contract
- **Response examples** — optional `app/response_example/{ShortName}.{method}.json`; `ApiService::mockResponse()` resolves PHP override > JSON fixture > inference for `create|read|list|update` from payload fields > `[]`. `delete` is not inferred (returns deleted id).
- **Contract-based `RateLimitStoreInterface`** — extracted `Gemvc\Core\RateLimit\{RateLimitStoreInterface, ApcuRateLimitStore, RedisRateLimitStore}` behind `RateLimiter` (zero API changes)

### Changed

- **Dev UI extracted to `gemvc/dev-ui` (`^1.0`, `--dev`)** — moved `Developer`, `Assistant`, `Monitoring`, and Dev UI `system_pages` out of production `gemvc/library` into optional `gemvc/dev-ui` (`composer require --dev gemvc/dev-ui`)
- **SOLID core cleanup (zero API changes)** — extracted `ApiRequestDispatcher` (shared across `Bootstrap`, `FrankenPhpBootstrap`, `SwooleBootstrap`), `RequestSchemaValidator`, and `RequestObjectMapper`; removed zero-risk dead private methods and unused imports

### Documentation

- Streamlined markdown guides & AI entry points, removed drifting mirrors (`core-reference.jsonc`, `phpdoc-reference.php`), and moved core contracts into inline PHPDoc in `src/`
- [security.md](../guides/security.md) JWT/RS256/`TokenVerifierInterface`; [graphql.md](../guides/graphql.md); [database.md](../guides/database.md); [api-documentation.md](../guides/api-documentation.md); [ecosystem.md](../guides/ecosystem.md)

## [5.16.0] - 2026-08-03

### Added

- **Phase 2b Mesh DX** — `Gemvc\Http\ServiceCall` over `ApiCall` / `AsyncApiCall` (no second HTTP stack)
- `Gemvc\Core\ServiceMap` — parse `GEMVC_SERVICES_JSON` (name → base URL); unknown service fails loudly
- `withInternalTrust()` / `withoutInternalTrust()`; production requires one of them for mapped siblings
- Single-encode JSON pipeline (sign the exact bytes sent on the wire)
- Default transport sync (`ApiCall`); explicit `->async()` / `->fireAndForget()`
- Unit tests: `tests/Unit/Http/ServiceCallTest.php`

### Documentation

- [http-client.md — ServiceCall](../guides/http-client.md#servicecall-phase-2b); [security.md](../guides/security.md#family-trust-phase-2a)

## [5.15.0] - 2026-08-03

### Added

- **Family trust (Phase 2a)** — `ApiService::requireInternalService()` / `InternalTrust` HMAC-SHA256 (`METHOD\npath\ntimestamp\nbody_hash`) with skew window; headers `X-Gemvc-Internal-Timestamp` / `X-Gemvc-Internal-Signature`
- `InternalServiceException` — **401** `ERR_INTERNAL_TRUST_FAILED` / **500** `ERR_INTERNAL_TRUST_MISCONFIGURED` (fail-closed when secret missing); caught by `Bootstrap`, `SwooleBootstrap`, `FrankenPhpBootstrap`
- Env: `GEMVC_INTERNAL_SECRET`, optional `GEMVC_INTERNAL_SECRET_PREVIOUS`, `GEMVC_INTERNAL_TRUST_SKEW_SECONDS` (default 60)
- `Request::$rawBody` for body hashing (set by `StandardHttpRequest` / `SwooleRequest`)
- `InternalTrust::callerHeaders()` / `sign()` for outbound family calls
- Unit tests: `tests/Unit/Core/InternalTrustTest.php`

### Documentation

- Guides: [api.md](../guides/api.md) · [security.md](../guides/security.md#family-trust-phase-2a)

## [5.14.0] - 2026-08-03

### Added

- **FrankenPHP classic runtime** — `src/startup/frankenphp/` (`StandardHttpRequest` + `Bootstrap` + PDO), `Caddyfile` path denies (not `.htaccess`), `gemvc init --frankenphp` / menu option 4, `WebserverDetector` + Docker Compose support
- **FrankenPHP worker mode** — `worker.php`, `FrankenPhpBootstrap` / `FrankenPhpWorker` (no `die()`), `Caddyfile.worker`, `SecurityManager::emitForbidden()` defense-in-depth; isolation docs aligned with OpenSwoole
- Guide: [frankenphp.md](../guides/frankenphp.md)
- Docker smoke: `tests/smoke/frankenphp-smoke.sh` (classic + worker `/api/Index/ping` on `dunglas/frankenphp:1-php8.4-bookworm`)

### Changed

- Renamed request adapter **`ApacheRequest` → `StandardHttpRequest`** (shared by Apache, Nginx PHP-FPM, FrankenPHP). `ApacheRequest` remains a **deprecated** thin subclass for one minor
- `JsonResponse::show()` no longer calls `die()` (worker-safe; classic `Bootstrap` may still terminate after `show()`)
- FrankenPHP Docker Caddyfile path: `/etc/frankenphp/Caddyfile`; pinned image `dunglas/frankenphp:1-php8.4-bookworm`

### Documentation

- Canonical OpenSwoole runtime guide: [openswoole.md](../guides/openswoole.md)
- Four-server front doors; FrankenPHP classic + worker; `StandardHttpRequest` rename across guides/AI pack

## [5.13.0] - 2026-08-03

### Added

- `ApiServiceSharedTrait` — shared `requireAuth`, `requireRateLimit*`, `callController`, magic `$this->XController`
- `ApiService` / `SwooleApiService`: `validateOrFail()` / `validateStringOrFail()` — throw `ValidationException` on both runtimes
- `SwooleBootstrap` catches `ValidationException` → `Response::badRequest()` (constructor + method)
- Unit tests: `ValidateOrFailTest.php`, `SwooleApiServiceSharedTraitTest.php`

### Changed

- **Unified API runtime (Phases 0–3):** prefer `ApiService` / `ProtectedApiService` on **all** servers (including OpenSwoole)
- `SwooleApiService` is now a **deprecated** thin subclass of `ApiService` (keeps `safeValidatePosts` / `safeValidateStringPosts` for legacy return style)
- `ProtectedSwooleApiService` is now a **deprecated** thin subclass of `ProtectedApiService`
- On the Swoole subclass path, `validatePosts()` / `validateStringPosts()` now **throw** `ValidationException` (same as `ApiService`); migrate `if ($err = $this->validatePosts(...)) return $err` → `safeValidatePosts()` or `validateOrFail()` / `definePostSchema()`

### Documentation

- Phases 0–3 of ApiService runtime unification; AI pack / guides recommend unified bases; Nginx = shared `StandardHttpRequest` (no `NginxRequest`). See [api.md](../guides/api.md).

## [5.12.0] - 2026-08-01

### Added

- `Gemvc\Core\ProtectedApiService` — Apache/Nginx API base that calls `requireAuth($roles)` in the constructor (authenticated CRUD by default)
- `Gemvc\Core\ProtectedSwooleApiService` — OpenSwoole twin
- Unit tests: `tests/Unit/Core/ProtectedApiServiceTest.php`
- `REQUEST_RATE_LIMIT_FAIL_MODE=closed|open` (default `closed`) for RateLimiter when storage is unavailable
- `REQUEST_RATE_LIMIT_DRIVER=apcu|redis|both|none` (default `apcu`) — Redis via `RedisManager`; `both` = simultaneous dual check (not failover)
- `ApiService` / `SwooleApiService`: `requireRateLimitApcu()`, `requireRateLimitRedis()`, `requireRateLimitBoth()` to override global driver per call
- `Select::forUpdate()` / `Table::forUpdate()` — append `FOR UPDATE` for pessimistic locks (use with `beginTransaction()`)

### Changed

- RateLimiter: unavailable chosen backend(s) → **fail-closed** (HTTP 429) by default; `REQUEST_RATE_LIMIT_FAIL_MODE=open` for local/dev; **no automatic Redis↔APCu fallback**
- Docs: drivers, explicit overrides, anti-fallback rationale, proxy guidance for multi-node; atomic money transfer pattern

### Documentation

- AI pack, `api.md`, front doors: prefer `Protected*` for authenticated services; keep `ApiService` / `SwooleApiService` for public endpoints
- Rate-limit drivers, fail mode, overrides in api/security/installation/AI front doors
- Atomic money transfers: [model.md](../guides/model.md#atomic-money-transfers-pessimistic-lock)

## [5.11.0] - 2026-08-01

### Added

- `Gemvc\Database\ViewTable` — first-class SQL **VIEW** base class (`defineView()`, `viewDependsOn()`, `createViewQuery` / `replaceViewQuery` / `dropViewQuery`)
- `Gemvc\Database\ViewGenerator` — CREATE/REPLACE/DROP VIEW (no column inference from PHP props)
- `Gemvc\Database\TableMigrateOrder` — FK-safe table order + views last for `db:migrate --all`
- Dialect view DDL: `viewExists()`, `createOrReplaceViewSql()`, `dropViewSql()` (MySQL / PostgreSQL / SQLite)
- `gemvc db:migrate --all` — migrate all `app/table/*Table.php` classes in safe order
- `gemvc db:migrate ViewTableClass` — creates/replaces a VIEW (never a physical table from view props)
- Unit tests: `tests/Unit/Database/ViewTableTest.php`

### Changed

- `DbMigrate` routes `instanceof ViewTable` to `ViewGenerator`; normal `Table` path unchanged
- `TableGenerator` refuses to CREATE/UPDATE physical tables for `ViewTable` instances
- Developer assistant migrate UI migrates views via `ViewGenerator`
- Row insert/update/delete (and soft-delete helpers) hard-fail on `ViewTable` (read-only)

### Documentation

- Guides (`database.md`, `cli-reference.md`), AI pack, `docs/.cursor/rules`, skills updated for ViewTable

## [5.10.0] - 2026-07-26

### Added

- `Gemvc\Core\RateLimiter` — optional APCu rate limiting: IP and/or JWT scopes, temporary block after exceed, `error_log` on exceed
- `ApiService::requireRateLimit()` / `SwooleApiService::requireRateLimit()` — same DX as `requireAuth()` (constructor or per-method); throws `RateLimitException` → HTTP **429**
- `Gemvc\Core\RateLimitException` caught by `Bootstrap` / `SwooleBootstrap`
- `Response::tooManyRequests()` / `JsonResponse::tooManyRequests()` (429)
- Global env (optional): `REQUEST_RATE_LIMIT_PER_SEC`, `REQUEST_RATE_LIMIT_BLOCK_SECONDS`, `REQUEST_RATE_LIMIT_SCOPE=both|ip|token`
- APCu stubs (`src/stubs/Apcu.php`) for Intelephense / PHPStan
- Unit tests for RateLimiter (including full-cache purge → retry → fail-closed)

### Behavior (as shipped in 5.10.0)

- APCu missing: fail-open (allow) + one-time warning — **superseded in 5.12.0** by fail-closed + `REQUEST_RATE_LIMIT_FAIL_MODE` / multi-driver
- APCu full / write fail: purge `gemvc:rl:*` keys, retry once; if still failing → fail-closed (429)

### Documentation

- API / security / AI pack / example `.env` notes for rate limiting

## [5.9.1] - 2026-07-22

### Added

- `ApiService::requireAuth()` / `SwooleApiService::requireAuth()` — service-wide auth guard (throws `AuthException`)
- `Gemvc\Core\AuthException` caught by `Bootstrap` / `SwooleBootstrap`

### Fixed

- `Request::authorize()` returns **403** Forbidden for wrong role (was incorrectly 401)

### Documentation

- Documentation reorganized under `docs/` with AI pack at `docs/ai/`
- Docs aligned to source: contracts-first APM (`gemvc/apm-contracts`), cli-dev templates, Apache vs Swoole URL sections, `TRACEKIT_ENDPOINT`

## [5.9.0] - 2026-07

### Added

- PostgreSQL / SQLite support: `gemvc init --db=…`, SQL dialects for `db:migrate`
- Decimal type end-to-end; `gemvc/helper` ^1.1 schema types
- Development CLI moved to optional `gemvc/cli-dev` ^1.1
- Requires `gemvc/connection-pdo` ^1.1

## [5.8.1] - 2026-06

### Changed

- Helper utilities extracted / aligned with `gemvc/helper` package

## [5.8.0] - 2026-06

### Added

- Table fluent API: `whereIn` / `whereNotIn`

## [5.7.1] - 2026-05

### Fixed

- TableGenerator type mapping accuracy

## [5.7.0] - 2026-05

### Changed

- CLI foundation extracted to `gemvc/cli-base`

## [5.6.7] - 2026-05-17

### Fixed

- **PHP 8.5** – Replace deprecated `PDO::MYSQL_ATTR_INIT_COMMAND` with `Pdo\Mysql::ATTR_INIT_COMMAND` when available (falls back on PHP < 8.5)
  - `src/CLI/commands/DbConnect.php` and `src/CLI/commands/commands/DbConnect.php` (`connect()`, `connectAsRoot()`)
  - `src/core/Developer/DeveloperTable.php` (database creation via root PDO connection)
- **CLI** – Use blue ANSI color instead of cyan for cross-platform terminal output (macOS Terminal, Windows, Linux)
  - `Command::write()` color map: `blue` for accents; `cyan` kept as alias to blue
  - Replaced `\033[1;36m` (bold cyan) with `\033[1;34m` (bold blue) in init, Docker, and database CLI commands
  - Affects: `DbDescribe`, `DbList`, `InitProject`, `InitApache`, `InitNginx`, `InitSwoole`, `OptionalToolsInstaller`, `AbstractInit`, `DockerComposeInit`, `DockerContainerBuilder` (and duplicates under `commands/commands/`)

### Benefits

- No PHP 8.5 deprecation warnings when using CLI database commands or Developer database setup
- CLI prompts and table output render correctly on macOS Terminal (cyan is unreliable there)
- Fully backward compatible on PHP 8.2–8.4

### Documentation

- **CHANGELOG.md**, **RELEASE_NOTES.md**, **SECURITY.md**, **CLI.md** updated for 5.6.7

## [5.6.6] - 2026-02-18

### Security

- **SecurityManager** – Path normalization to prevent bypass of path access rules
  - Normalize request path before checking blocked paths/extensions
  - Collapse multiple slashes (e.g. `//app` → `/app`) so double-slash cannot bypass
  - Decode URL-encoded segments once (e.g. `%2fapp`, `%2e%2e`) before comparison
  - Resolve `.` and `..` segments to prevent path traversal (e.g. `/api/../app` → `/app`)
  - Location: `src/core/SecurityManager.php`
- **StandardHttpRequest** – Input and body handling hardening
  - Read `php://input` once per request and reuse for JSON POST, PUT, and PATCH (stream is single-read; previously PUT/PATCH could receive empty body)
  - `sanitizeInput()`: when `filter_var(..., FILTER_SANITIZE_FULL_SPECIAL_CHARS)` returns `false`, return empty string instead of passing unsanitized value
  - `sanitizeRequestURI()`: use the filtered URL result when valid instead of the original string
  - `sanitizeQueryString()`: do not assign `false` to `$_SERVER['QUERY_STRING']` when filter fails; use empty string
  - Recursive sanitization for POST, GET, PUT, PATCH so deeply nested array values are sanitized (XSS prevention)
  - Location: `src/http/StandardHttpRequest.php`
- **SwooleRequest** – Request URI sanitization
  - `sanitizeRequestURI()`: return the filtered URL when `filter_var(..., FILTER_SANITIZE_URL)` succeeds instead of the original URI
  - Location: `src/http/SwooleRequest.php`

### Benefits

- Path access security (OpenSwoole) cannot be bypassed via `//app`, `/%2e%2e/app`, or `/api/../app`
- PUT/PATCH request bodies are correctly parsed on Apache when body is read for validation
- No unsanitized string or URI is returned when sanitization fails; safe defaults are used
- Nested JSON/form arrays are fully sanitized against XSS

## [5.6.5] - 2026-02-09

### Changed
- **Core** - Centralized paths and environment via `ProjectHelper` (DRY) across Bootstrap, SwooleBootstrap, SwooleServerConfig, GemvcErrorHandler, DeveloperController, DeveloperModel, DeveloperTable, ApmModel
  - Paths: `appDir()`, `getLibrarySystemPagesPath()` for API service, web 404, system pages, app/api, app/table
  - Environment: `isDevEnvironment()`, `getAppEnv()`, `getBaseUrl()`, `getApiBaseUrl()`
- **HotReloadManager** - Watches app directory only (via `ProjectHelper::appDir()`); runs in dev only; check interval 15s → 5s
- **ProjectHelper** - Added `disableOpcacheIfDev()`; called from `Bootstrap::__construct()` and OpenSwoole `workerStart` so file changes take effect in dev without restart
- **Documentation** - CHANGELOG, ARCHITECTURE.md, CLI.md updated for 5.6.5 (see RELEASE_NOTES.md)

### Benefits
- Single source of truth for paths and env in core
- Hot reload scoped to app code; faster cycle (5s)
- OPcache disabled in dev so edits are picked up (Apache/Nginx and OpenSwoole)

## [5.6.4] - 2026-01-29

### Changed
- **Apache entrypoint (index.php)** - Dotenv: `load()` → `overload()` for Docker compatibility
  - File copied to application root; `.env` can now override container-set environment variables when needed
  - Location: `src/startup/apache/index.php`
- **ProjectHelper::loadEnv()** - Dotenv: `load()` → `overload()` for root and app `.env`
  - Root `.env`: `$dotenv->overload($rootEnvFile)`
  - App `.env`: `$dotenv->overload($appEnvFile)`
  - Location: `src/helper/ProjectHelper.php` (lines 41–52)

### Benefits
- Docker compatibility: `.env` can override container-provided environment variables
- Consistent behavior between Apache entrypoint and ProjectHelper
- Backward compatible for apps without pre-set env vars

### Security
- No security vulnerabilities reported
- All existing security features maintained (90% automatic security)

## [5.6.2] - 2026-01-27

### Added
- **Request::setApm() Method** - New helper method for cleaner APM assignment
  - Provides a more precise and type-safe way to set APM instance on Request object
  - Method signature: `setApm(\Gemvc\Core\Apm\ApmInterface $apm): void`
  - Centralizes APM assignment logic with proper type checking
  - Location: `src/http/Request.php`

### Changed
- **Bootstrap.php** - Updated to use `Request::setApm()` method
  - `initializeApm()` now uses `$this->request->setApm($this->apm)` instead of direct assignment
  - `recordExceptionInApm()` fallback code also uses `setApm()` method
  - Provides cleaner, more maintainable code
  - Location: `src/core/Bootstrap.php`

- **SwooleBootstrap.php** - Updated to use `Request::setApm()` method
  - `initializeApm()` now uses `$this->request->setApm($this->apm)` instead of direct assignment
  - Consistent with Bootstrap.php implementation
  - Location: `src/core/SwooleBootstrap.php`

### Benefits
- Cleaner API for APM assignment
- Better type safety with explicit method signature
- Centralized logic for APM assignment
- More maintainable codebase
- Consistent pattern across Bootstrap classes

### Security
- No security vulnerabilities reported
- All existing security features maintained (90% automatic security)

## [5.6.1] - 2026-01-26

### Fixed
- **PHPStan Level 9 Compliance** - Resolved all static analysis errors across multiple files
  - **AsyncApiCall.php** - Fixed return type issues and removed unused properties
    - Removed unused `$responseCallbacks` property (never read, only written)
    - Fixed `getInternalClient()` return type to exclude null (guaranteed non-null after initialization)
    - Removed unnecessary `method_exists()` checks for `setMaxConcurrency()` and `setUserAgent()` (both clients implement these methods)
  - **ApiCall.php** - Fixed return type and removed unused properties
    - Removed unused `$rawBody` property (never read, only written)
    - Removed unused `$formFields` property (never read, only written)
    - Fixed `getInternalClient()` return type with proper PHPStan type assertion
  - **Controller.php** - Fixed method signature conflict with trait
    - Updated `recordApmException()` to support both single-parameter (backward compatible) and two-parameter (trait usage) calls
    - Resolves PHPStan error: "Method invoked with 2 parameters, 1 required"
  - **ApmModel.php** - Fixed mixed type access and dead catch warnings
    - Added proper type checks for payload array access (is_array, is_string)
    - Fixed `strlen()` call with mixed type by ensuring string type before usage
    - Added PHPStan ignore comment for valid dead catch (constructor can throw even after class_exists check)

### Changed
- **Type Safety Improvements** - Enhanced type safety across HTTP client classes
  - Better null handling in lazy-loaded client instances
  - Improved type assertions for PHPStan Level 9 compliance
  - Cleaner code with removed unused properties

### Security
- No security vulnerabilities reported
- All existing security features maintained (90% automatic security)

## [5.5.0] - 2026-01-22

### Added
- **gemvc/http-client Package Integration** - HTTP client package now integrated into framework core
  - `ApiCall` class now uses `Gemvc\Http\Client\HttpClient` internally
  - `AsyncApiCall` class now uses `AsyncHttpClient` or `SwooleHttpClient` based on environment
  - Automatic environment detection via `WebserverDetector::isSwoole()`
  - Enhanced error handling with exception classification
  - Better retry mechanisms and SSL support
  - Package version: `^1.2`

- **Automatic Environment Detection** - AsyncApiCall automatically selects optimal client
  - Uses `SwooleHttpClient` (native coroutines) when running in Swoole environment
  - Uses `AsyncHttpClient` (curl_multi) when running in Apache/Nginx environment
  - Zero configuration required - detection happens automatically
  - Performance optimized for each environment

### Changed
- **ApiCall Class** - Refactored to use `HttpClient` internally
  - All public methods delegate to internal client
  - Configuration automatically synced between wrapper and internal client
  - Response data automatically synced back to wrapper
  - All existing public properties and methods remain unchanged
  - Location: `src/http/ApiCall.php`

- **AsyncApiCall Class** - Refactored to use `AsyncHttpClient` or `SwooleHttpClient`
  - Automatic environment detection via `WebserverDetector::isSwoole()`
  - Swoole: Uses native coroutines for optimal performance
  - Apache/Nginx: Uses curl_multi for concurrent execution
  - All public methods delegate to internal client
  - Configuration automatically synced
  - Handles method differences between clients (e.g., `addPostForm`, `addPostMultipart`, `addPostRaw`)
  - Location: `src/http/AsyncApiCall.php`

- **composer.json** - Added `gemvc/http-client` as required dependency
  - Version constraint: `^1.2`
  - Automatically installed with framework

### Benefits
- Automatic environment detection for optimal performance
- Optimized Swoole performance (native coroutines)
- Better error handling and retry mechanisms
- Cleaner codebase architecture (delegation pattern)
- Future-proof design (package can be updated independently)
- 100% backward compatible - all existing code continues to work

### Fixed
- No breaking changes - All existing code continues to work without modification
- All 41 ApiCall tests passing
- All 149 AsyncApiCall tests passing
- No linting errors introduced

### Security
- No security vulnerabilities reported
- All existing security features maintained (90% automatic security)
- HTTP client package uses same security mechanisms
- SSL/TLS support maintained and enhanced

## [5.4.4] - 2026-01-14

### Added
- **Framework Services in Core** - Moved framework-specific services to `src/core/`
  - `ApmController` and `ApmModel` → `src/core/Apm/`
  - `GemvcAssistantController` and `GemvcAssistantModel` → `src/core/Assistant/`
  - `DeveloperController`, `DeveloperModel`, `DeveloperTable` → `src/core/Developer/`
  - `GemvcMonitoringController` and `GemvcMonitoringModel` → `src/core/Monitoring/`
  - Framework services are now properly encapsulated in core framework
  - Initial project structure is much cleaner with only user-facing examples

### Changed
- **Initial Project Structure** - Significantly cleaner `init_example/` directory
  - Removed framework implementation files from user projects
  - API files (`Apm.php`, `GemvcAssistant.php`, `GemvcMonitoring.php`) now delegate to core controllers
  - Users now see only `User` service as complete example (API, Controller, Model, Table)
  - Framework services work via thin API wrappers that delegate to core
  - Better separation: framework code in `src/core/`, user examples in `app/`

### Benefits
- Cleaner initial app - users see only User service as complete example
- Framework services hidden - implementation details in core, not copied to user projects
- Better separation - framework code in `src/core/`, user examples in `app/`
- Easier maintenance - framework services updated in one place
- Focused learning - users see one complete example instead of multiple services

### Fixed
- No breaking changes - All API endpoints remain functional
- Framework services continue to work exactly as before
- API wrappers maintain backward compatibility

### Security
- No security vulnerabilities reported
- All existing security features maintained
- Framework services maintain same security standards

## [5.4.3] - 2026-01-14

### Added
- **APM Batch Sending Mechanism** - Time-based batch sending for APM traces
  - Replaces `AsyncApiCall` with synchronous `ApiCall()` for better reliability
  - Automatic batch queue management with 5-second intervals
  - Shutdown handler ensures all traces are sent on application termination
  - Significantly improved trace delivery reliability
  - Location: `gemvc/apm-tracekit` package (v2.0+)

### Changed
- **Bootstrap.php** - Added APM flush before response
  - `apm->flush()` call before `die()` statement
  - Captures HTTP response code for APM tracing
  - Stores response code in `Request::$_http_response_code` property
  - Added APM flush in error handling path
  - Location: `src/core/Bootstrap.php`

- **OpenSwooleServer.php** - Added APM flush after response
  - `apm->flush()` call after response is sent
  - Captures HTTP response code before sending response (Swoole limitation)
  - Stores response code in `Request::$_http_response_code` property
  - Ensures traces are added to batch queue after response
  - Location: `src/core/OpenSwooleServer.php`

- **Request.php** - Added HTTP response code property
  - `$_http_response_code` property for APM tracing
  - Required for Swoole environment where `http_response_code()` is unreliable
  - Used to pass response code to APM `flush()` method
  - Location: `src/http/Request.php`

### Fixed
- **PHPStan Level 9 Compliance** - Resolved all static analysis errors
  - Removed unnecessary `@phpstan-ignore-next-line` comments
  - Fixed `DatabaseManagerFactory` PHPDoc type annotation (`class-string` to `class-string<\Gemvc\Database\Connection\OpenSwoole\SwooleConnection>`)
  - Simplified null checks in `OpenSwooleServer.php`
  - All files now pass PHPStan Level 9 analysis

### Security
- No security vulnerabilities reported
- All existing security features maintained (90% automatic security)
- APM batch sending uses same security mechanisms as before

## [5.4.2] - 2026-06-05

### Fixed
- **OpenSwoole Dockerfile build failure** - Fixed `.dockerignore` preventing `composer.json` and `composer.lock` from being copied
  - Removed `composer.json` and `composer.lock` from `.dockerignore` file
  - Fixes `docker compose up -d --build` command failures
  - Dockerfile now correctly copies composer files needed for dependency installation
  - Location: `src/startup/swoole/.dockerignore`

### Removed
- **Unnecessary composer.json** - Removed redundant `composer.json` from `src/startup/swoole/` directory
  - File was not needed as the main project `composer.json` is used
  - Simplifies project structure and prevents confusion
  - Location: `src/startup/swoole/composer.json`

### Security
- No security vulnerabilities reported
- All existing security features maintained (90% automatic security)

## [5.4.1] - 2026-06-05

### Fixed
- **OpenSwoole Dockerfile healthcheck endpoint** - Fixed healthcheck URL from `/index/index` to `/api`
  - Healthcheck now correctly uses the standard GEMVC API healthcheck endpoint
  - Fixes Docker healthcheck failures in OpenSwoole containers
  - Aligns with GEMVC documentation and standard API endpoint structure
  - Location: `src/startup/swoole/Dockerfile`

### Added
- **TraceKit as default dependency** - `gemvc/apm-tracekit` is now included as a required dependency in `composer.json`
  - TraceKit is the default APM provider for GEMVC Framework
  - No additional `composer require` needed for TraceKit integration
  - Simplifies APM setup for new projects
  - Zero-configuration APM setup with TraceKit out of the box

### Security
- No security vulnerabilities reported
- All existing security features maintained (90% automatic security)

## [5.4.0] - 2026-01-04

### Added
- **Native APM Integration with Request Propagation** 🚀
  - APM initialization moved to `Bootstrap.php` and `SwooleBootstrap.php` for early tracing
  - Root trace automatically created at request start (captures full request lifecycle)
  - Trace context propagation via `$request->apm` through all layers
  - All spans share the same `traceId` for complete request visibility
  - Exception tracking automatically records all exceptions in traces
  - Fire-and-forget pattern for non-blocking trace sending (after HTTP response)

- **Controller Tracing** (Environment-Controlled)
  - `ApiService::callController()` method for automatic controller method tracing
  - Controlled via `APM_TRACE_CONTROLLER=1` environment variable
  - Automatic spans for controller method calls
  - Captures method name, HTTP response code, execution time, and response data
  - Zero code changes needed - same code works with/without tracing
  - `callWithTracing()` deprecated in favor of `callController()` (better naming)

- **Database Query Tracing** (Environment-Controlled)
  - Automatic APM spans for all database queries via `UniversalQueryExecuter`
  - Controlled via `APM_TRACE_DB_QUERY=1` environment variable
  - Captures query type (SELECT, INSERT, UPDATE, DELETE), execution time, rows affected, and SQL statement
  - Request propagation chain: `Table` → `ConnectionManager` → `PdoQuery` → `UniversalQueryExecuter`
  - `Table::setRequest()` method for trace context propagation
  - `Controller::createModel()` helper automatically sets Request on models

- **ApmTracingTrait** - Unified APM Tracing Methods
  - Centralized APM tracing logic for reuse across all layers
  - `startApmSpan()` - Start a new APM span with attributes
  - `endApmSpan()` - End a span with status and attributes
  - `recordApmException()` - Record exceptions in spans
  - `traceApm()` - Convenience method for wrapping operations in spans
  - Used by `ApiService` and available for custom tracing in Models/Controllers

- **Comprehensive APM Documentation**
  - `GEMVC_APM_INTEGRATION.md` - Complete APM integration guide
  - Architecture overview, configuration, usage examples, best practices
  - Performance considerations, troubleshooting, and advanced usage
  - Sample rate documentation (`TRACEKIT_SAMPLE_RATE` environment variable)
  - Updated `README.md` with prominent APM integration section
  - Updated `ARCHITECTURE.md` with APM architecture flow diagrams

- **Unit Tests for APM Integration**
  - `ControllerCreateModelTest` - Tests Request propagation to models via `createModel()`
  - `TableRequestPropagationTest` - Tests Request propagation through database layers
  - `UniversalQueryExecuterApmTest` - Tests APM tracing in database queries
  - Comprehensive coverage of APM tracing functionality

### Changed
- **Bootstrap.php** / **SwooleBootstrap.php** - APM initialization moved to constructor
  - Early APM initialization ensures root trace captures full request lifecycle
  - Explicit `$request->apm` setting for guaranteed trace context propagation
  - Exception handlers updated to set `$request->apm` for fallback APM instances

- **ApiService** - APM initialization removed (now handled by Bootstrap)
  - `callController()` method introduced as recommended way to invoke controllers
  - `callWithTracing()` deprecated (kept for backward compatibility)
  - Uses `ApmTracingTrait` for unified tracing methods
  - Fixed static method calls to use `AbstractApm` instead of interface

- **Controller** - APM initialization removed (now retrieved from `$request->apm`)
  - `getApm()` method retrieves APM from Request object
  - `createModel()` helper method for automatic Request propagation to models
  - `createList()` and `_listObjects()` updated to use `createModel()`

- **Table** - Request propagation support
  - `setRequest()` method for trace context propagation
  - Request automatically propagated to `ConnectionManager` when set

- **ConnectionManager** - Request propagation support
  - `setRequest()` method for trace context propagation
  - Request automatically propagated to `PdoQuery` when set

- **PdoQuery** - Request propagation support
  - `setRequest()` method for trace context propagation
  - Request automatically propagated to `UniversalQueryExecuter` when set

- **UniversalQueryExecuter** - Database query tracing
  - Constructor accepts optional `Request` parameter for trace context
  - APM tracing implemented in `execute()` method (controlled by `APM_TRACE_DB_QUERY`)
  - Captures comprehensive query metadata (type, time, rows, SQL)

- **JsonResponse** - Implements `JsonSerializable` interface
  - Internal APM properties (`_apm_span`, `_apm_model_name`, `_apm_method_name`) excluded from JSON output
  - Clean API responses without internal tracing metadata
  - `jsonSerialize()` method explicitly controls serialized properties

- **Property Naming Convention** - All new Request properties follow `$_request` pattern
  - `Table::$_request` (was `$request`)
  - `ConnectionManager::$_request` (was `$request`)
  - `PdoQuery::$_request` (was `$request`)
  - `UniversalQueryExecuter::$_request` (was `$request`)

### Fixed
- **ApiService::callController()** - Fixed static method calls
  - Changed `ApmInterface::determineStatusFromHttpCode()` to inline status determination
  - Changed `ApmInterface::limitStringForTracing()` to `AbstractApm::limitStringForTracing()`
  - Resolves "Cannot call abstract method" errors

- **JsonResponse JSON Output** - Removed internal APM properties from responses
  - `_apm_span`, `_apm_model_name`, `_apm_method_name` no longer appear in API responses
  - Clean JSON output for all endpoints

### Testing
- Added comprehensive test coverage for APM integration
  - `ControllerCreateModelTest` - Tests Request propagation to models
  - `TableRequestPropagationTest` - Tests Request propagation through database layers
  - `UniversalQueryExecuterApmTest` - Tests APM tracing in database queries
  - All tests passing with PHPUnit

### Security
- No security vulnerabilities reported
- All existing security features maintained (90% automatic security)
- APM tracing is read-only (no data modification)
- Trace data sent asynchronously (fire-and-forget pattern)

## [5.3.0] - 2026-01-03

### Added
- **Developer Assistant - Server Monitoring Page** 📊
  - Real-time server monitoring dashboard with interactive charts
  - RAM Usage chart with system memory metrics (used, total, free)
  - Docker Container RAM chart with container memory limits and PHP memory usage
  - Docker Container CPU chart with CPU usage percentage and throttling detection
  - CPU Usage chart with load averages (1min, 5min, 15min) and core count
  - Network Bandwidth chart showing received and sent data
  - Database Latency chart with min/max/average latency metrics
  - Expandable Database Connections table showing active connections and process list
  - Configurable refresh intervals (2s, 3s, 5s, 10s, or custom)
  - Pause/Resume functionality to temporarily stop monitoring
  - Manual refresh button for immediate data updates
  - Page Visibility API integration (pauses when tab is hidden)
  - Real-time chart updates with circular buffer (60 data points)
  - Color-coded charts (green/orange/red) based on usage thresholds
  - Canvas-based line charts with smooth rendering
  - Accessible at `/index/developer#monitoring` (dev environment only)
  - Requires developer/admin authentication
  - Uses existing `/api/GemvcMonitoring/*` endpoints for data

- **Monitoring JavaScript Module** (`monitoring.js`)
  - Self-contained IIFE module for monitoring functionality
  - Chart rendering with HTML5 Canvas
  - Data fetching and processing from GemvcMonitoring API
  - Event listener management with proper cleanup
  - LocalStorage integration for saving refresh interval preferences
  - Automatic canvas dimension initialization and resize handling
  - Error handling and graceful degradation

### Changed
- **SPA (spa.php)** - Added monitoring page route and rendering
  - New `renderMonitoring()` function for monitoring page
  - Monitoring module initialization and cleanup
  - Navigation link added to Developer Assistant menu

- **GemvcMonitoring API** - Enhanced with Docker container metrics
  - `dockerRam()` endpoint for Docker container memory usage
  - `dockerCpu()` endpoint for Docker container CPU usage and throttling detection

### Fixed
- **Database Latency Chart** - Changed line color to consistent orange for better visibility

### Security
- No security vulnerabilities reported
- All existing security features maintained (90% automatic security)
- Monitoring endpoints require proper authentication (`['developer','admin']` roles)

## [5.2.5] - 2026-01-02

### Fixed
- **Critical: URL Routing with Query Parameters** - Fixed routing bug that prevented API endpoints with query parameters from working
  - Modified `Bootstrap.php` and `SwooleBootstrap.php` to strip query strings before parsing URL segments
  - Query parameters remain fully accessible via `$request->get` array
  - Fixes error: "API method 'database?table=users' does not exist"
  - All API endpoints with query parameters now work correctly
  - Developer Assistant "View Structure" button now functional

- **Developer Assistant SPA Endpoint Updates** - Fixed all SPA endpoint references after service refactoring
  - Updated 10 endpoint references from `/index/*` to `/GemvcAssistant/*`
  - Welcome page, Services page, Tables page, and Database page now fully functional
  - All interactive features (export, import, create service, migrate) working
  - Improved error handling with actual server error messages

- **PHPStan Level 9 Compliance** - Resolved 78 PHPStan Level 9 errors across entire codebase
  - **Type Assertions** (25 fixes) - Added proper type checking for mixed parameters from request arrays
  - **Return Type Annotations** (12 fixes) - Fixed incorrect PHPDoc return types and added generic types
  - **Null Safety** (15 fixes) - Removed redundant null checks and added proper null guards
  - **Array Offset Access** (10 fixes) - Added type checking before accessing array offsets
  - **Property Type Issues** (8 fixes) - Fixed type covariance and corrected property types
  - **ReflectionClass Generic Types** (5 fixes) - Added proper generic type annotations
  - **Other Type Issues** (3 fixes) - Fixed dead catch blocks, string operations, and ternary operators

### Changed
- **Bootstrap.php** - Enhanced URL parsing to strip query strings before routing
- **SwooleBootstrap.php** - Enhanced URL parsing to strip query strings before routing
- **SPA (spa.php)** - Updated all API endpoint references to new modular service structure
- **Error Handling** - Improved error message extraction in SPA for better debugging
- **Type Safety** - All controllers, models, and tables now have proper type assertions

### Security
- No security vulnerabilities reported
- All existing security features maintained (90% automatic security)
- Type safety improvements reduce potential runtime errors

## [5.2.4] - 2026-01-01

### Changed
- **CLI Initialization Optimization** - Cleaned up startup file structure
  - Removed unused duplicate files from root `src/startup/` directory
  - Centralized `appIndex.php` in `src/startup/common/` (already done in 5.2.3)
  - All webserver-specific files now properly organized in `src/startup/{apache|nginx|swoole}/`
  - Common files centralized in `src/startup/common/`
  - Improved code maintainability and reduced duplication

### Fixed
- **Startup File Structure** - Removed redundant root-level startup files
  - Deleted unused `src/startup/index.php` (duplicate of `swoole/index.php`)
  - Deleted unused `src/startup/Dockerfile` (webserver-specific ones exist)
  - Deleted unused `src/startup/.gitignore` (webserver-specific ones exist)
  - Deleted unused `src/startup/.dockerignore` (webserver-specific ones exist)
  - Deleted unused `src/startup/docker-compose.yml` (created dynamically)
  - Deleted unused `src/startup/example.env` (webserver-specific ones exist)
  - Deleted unused `src/startup/phpstan.neon` (already in `common/`)
  - All files were unused fallbacks that were never accessed due to webserver-specific directories existing

### Security
- No security vulnerabilities reported
- All existing security features maintained (90% automatic security)

## [5.2.3] - 2025-12-31

### Added
- **APM Contracts System** - Pluggable Application Performance Monitoring
  - Integration with `gemvc/apm-contracts` package
  - `ApmFactory` for creating APM instances
  - `ApmInterface` for provider-agnostic APM operations (tracing)
  - `ApmToolkitInterface` for provider-agnostic toolkit operations (management)
  - `AbstractApmToolkit` base class with common toolkit functionality
  - Automatic APM initialization in `ApiService` and `Controller`
  - Request tracing with root spans and child spans
  - Database query tracing via `UniversalQueryExecuter`
  - Exception recording for error tracking
  - Support for multiple APM providers (TraceKit, Datadog, etc.)

- **Apm Service** (`/api/Apm/*`) - Complete APM provider management
  - Test endpoints for APM tracing
  - Status and configuration endpoints
  - Provider-agnostic registration and verification (works with any APM provider)
  - Health check heartbeat
  - Metrics, alerts, and webhook management
  - Subscription and plans information
  - Uses `ApmToolkitInterface` and `AbstractApmToolkit` for provider-agnostic operations

- **GemvcAssistant Service** (`/api/GemvcAssistant/*`) - Developer/admin tools
  - Table data export/import (CSV/SQL)
  - Database management interface
  - Configuration management
  - Service creation and listing
  - Table migration management
  - Moved from `Index.php` for better separation of concerns

- **GemvcMonitoring Service** (`/api/GemvcMonitoring/*`) - Server monitoring
  - RAM/memory usage metrics
  - CPU usage and load metrics
  - Network interface statistics
  - Database connection monitoring
  - Database pool statistics
  - Database latency metrics

- **ServerMonitorHelper** - Cross-platform server resource monitoring
  - `getMemoryUsage()` - RAM metrics (current, peak, system)
  - `getCpuLoad()` - CPU load average (1min, 5min, 15min)
  - `getCpuCores()` - CPU core count
  - `getCpuUsage()` - CPU usage percentage
  - Supports Linux, Windows, and macOS

- **NetworkHelper** - Network interface statistics
  - `getNetworkStats()` - All network interfaces with totals
  - `getNetworkInterfaces()` - List of available interfaces
  - `getInterfaceStats()` - Statistics for specific interface
  - Cross-platform support (Linux, Windows, macOS)

- **ProjectHelper::isApmEnabled()** - Check if APM is enabled
  - Returns APM provider name or null
  - Replaces deprecated `isTraceKitEnabled()`

### Changed
- **ApiService** - Now automatically initializes APM via `ApmFactory`
- **Controller** - Retrieves APM instance from Request for shared tracing
- **JsonResponse** - Uses APM contracts for response tracing
- **Bootstrap** / **SwooleBootstrap** - Updated exception recording to use APM contracts
- **UniversalQueryExecuter** - Database query tracing via APM contracts
- **Request Object** - Added `$apm` property (deprecated `$tracekit` for backward compatibility)
- **Example Files** - Moved from `src/startup/user/` to `src/startup/common/init_example/`
- **Documentation** - Comprehensive updates across all documentation files

### Deprecated
- `ProjectHelper::isTraceKitEnabled()` - Use `ProjectHelper::isApmEnabled()` instead
- `Request::$tracekit` - Use `Request::$apm` instead

### Fixed
- **Resource Leak in AsyncApiCall** - Fixed `curl_close()` missing after `curl_multi_remove_handle()`
  - Prevents file descriptor exhaustion in long-running processes
  - Critical fix for Swoole environments

- **PHPStan Level 9 Compliance** - Fixed all remaining type errors
  - Added type checks for `NetworkHelper` and `ServerMonitorHelper`
  - Fixed ternary operator warnings in `JsonResponse`
  - Added `@phpstan-ignore-next-line` for abstract static method calls
  - Enhanced `ProjectHelper` type safety

### Security
- No security vulnerabilities reported
- All existing security features maintained (90% automatic security)
- New services require proper authentication (`['developer','admin']` roles)

## [5.2.0] - 2024-12-27

### Added
- **AsyncApiCall class** - High-performance concurrent HTTP client for PHP 8.4
  - Concurrent request execution using `curl_multi`
  - Fire-and-forget mode for non-blocking background tasks (perfect for APM logging)
  - Connection pooling and automatic connection management
  - Batch request processing with configurable concurrency limits
  - Support for GET, POST, PUT, form data, multipart, and raw body requests
  - Response callbacks for individual request handling
  - Full PHPStan Level 9 compliance
  - Comprehensive documentation with usage examples

- **DockerContainerBuilder class** - Intelligent Docker container management
  - Pre-flight checks for Docker Desktop status
  - Automatic port availability detection and conflict resolution
  - Container and image name conflict detection
  - Smart port suggestion system
  - Interactive CLI for conflict resolution
  - Support for OpenSwoole, Apache, and Nginx webservers
  - Automatic environment variable configuration
  - Port mapping updates in docker-compose.yml

- **Apache PHP 8.4 Alpine support**
  - New base image `gemvc/apache:latest` with PHP 8.4 FPM
  - Alpine Linux base for minimal image size (~116MB vs ~500MB)
  - Pre-configured Apache with essential modules (rewrite, deflate, ssl, proxy)
  - Optimized PHP configuration (opcache, performance settings)
  - Composer pre-installed
  - Security hardening included

- **OpenSwoole Dockerfile multi-stage optimization**
  - Multi-stage build process for optimized production images
  - Classmap-authoritative autoloader for faster performance
  - Improved layer caching for faster builds
  - Reduced final image size
  - Production-ready optimizations

- **Enhanced ProjectHelper**
  - Improved type safety with PHPStan Level 9 compliance
  - Better error handling for composer.lock parsing
  - Enhanced version detection from composer.lock

- **Developer Assistant - Services Management Page** 🎨
  - Web-based API Services Manager interface
  - View all API services and their endpoints in a beautiful UI
  - Create new services directly from the web interface
  - Service creation options:
    - Full CRUD (Service + Controller + Model + Table)
    - Service Only
    - Service + Controller
    - Service + Model
  - Real-time endpoint listing with method types (GET, POST, PUT, DELETE)
  - Parameter documentation display (required/optional fields)
  - Endpoint count per service
  - Accessible at `/index/developer#services` (dev environment only)
  - Requires developer/admin authentication

- **Developer Assistant - Tables Layer Management Page** 🗄️
  - Web-based Tables Layer management interface
  - View all table classes and their database table names
  - Migration status display (Migrated/Not Migrated)
  - Foreign key relationship visualization
  - One-click table migration/update from web interface
  - Table class descriptions and metadata
  - Accessible at `/index/developer#tables` (dev environment only)
  - Requires developer/admin authentication
  - Automatic database connection handling for Docker/web environments

### Changed
- **PHPStan Level 9 compliance** - All code now passes the highest static analysis level
  - Fixed 27 type safety issues across the codebase
  - Enhanced property type declarations
  - Improved return type annotations
  - Better null safety handling
  - Resolved type inference problems in Controller, ProjectHelper, SetAdmin, and DockerContainerBuilder

- **Docker container management**
  - Enhanced port detection logic for Apache/Nginx webservers
  - Improved service name detection (prioritizes 'web' for Apache/Nginx)
  - Better port mapping updates in docker-compose.yml
  - Smarter conflict resolution workflow

- **Controller layer**
  - Fixed return type from `array<object>` to `array<array<string, mixed>>` for better type safety
  - Removed redundant type checks
  - Improved object-to-array conversion for PHP 8.4+ compatibility

- **DockerContainerBuilder**
  - Enhanced Apache port handling (correctly handles 8080:80 mappings)
  - Improved service name detection for better port updates
  - Better error messages and user feedback

### Fixed
- Fixed PHPStan Level 9 type errors in `ProjectHelper::getVersion()`
  - Added proper type checks for packages array
  - Enhanced version string validation

- Fixed PHPStan Level 9 type errors in `Controller::_listObjects()`
  - Corrected return type annotation
  - Removed unreachable code
  - Fixed object-to-array conversion type safety

- Fixed PHPStan Level 9 type errors in `DockerContainerBuilder`
  - Added proper null checks for string operations
  - Fixed port update logic for Apache service
  - Enhanced service name detection

- Fixed PHPStan Level 9 type errors in `SetAdmin` command
  - Added proper type checks for database results
  - Enhanced null safety for database queries
  - Fixed mixed type casting issues

- Fixed port detection in `DockerContainerBuilder::setInitialServerPort()`
  - Now correctly identifies Apache 'web' service
  - Properly extracts public port from docker-compose.yml
  - Better handling of 8080:80 port mappings

- Fixed Apache Dockerfile compatibility
  - Ensured compatibility with PHP 8.4 Alpine base image
  - Verified all commands and paths work correctly

### Security
- No security vulnerabilities reported in this release
- All existing security features maintained (90% automatic security)

---

## Migration Notes

### Upgrading from 5.3.0 to 5.4.0

This release is **fully backward compatible**. No action required.

**What's New**:
- Native APM integration with automatic request tracing
- Controller tracing via `callController()` method (environment-controlled)
- Database query tracing (environment-controlled)
- Request propagation through all layers for complete trace visibility
- `ApmTracingTrait` for unified APM tracing across all layers
- `Controller::createModel()` helper for automatic Request propagation
- Comprehensive APM integration documentation

**Benefits**:
- Zero-configuration APM tracing (works out of the box)
- Complete request visibility from Bootstrap to Database
- Environment-controlled tracing (enable/disable via env vars)
- Non-blocking trace sending (no performance impact)
- Same code works with/without tracing (no code changes needed)

**Optional Configuration**:
- Enable controller tracing: Set `APM_TRACE_CONTROLLER=1` in `.env`
- Enable database tracing: Set `APM_TRACE_DB_QUERY=1` in `.env`
- Configure sample rate: Set `TRACEKIT_SAMPLE_RATE=1.0` (0.0 to 1.0)

**Usage**:
- Use `$this->callController()` in API services for controller tracing
- Use `$this->createModel()` in controllers for automatic Request propagation
- See `GEMVC_APM_INTEGRATION.md` for complete documentation

**Breaking Changes**:
- None - `callWithTracing()` still works but is deprecated (use `callController()` instead)

### Upgrading from 5.2.5 to 5.3.0

This release is **fully backward compatible**. No action required.

**What's New**:
- Server Monitoring Dashboard in Developer Assistant
- Real-time charts for RAM, CPU, Network, and Database metrics
- Docker container metrics (RAM and CPU)
- Configurable refresh intervals and pause/resume functionality
- Database connections table

**Benefits**:
- Real-time server performance monitoring
- Visual insights into system resources
- Docker container-specific metrics
- Better debugging and performance analysis capabilities

**Usage**:
- Access monitoring at `/index/developer#monitoring` (dev environment only)
- Configure refresh intervals as needed
- Use pause/resume for detailed analysis

### Upgrading from 5.2.4 to 5.2.5

This release is **fully backward compatible**. No action required.

**What Changed**:
- Internal routing improvements (transparent to users)
- Type safety improvements (no API changes)
- SPA endpoint updates (automatic, no user action needed)

**Benefits**:
- Fixed routing bugs affecting endpoints with query parameters
- Better type safety and error detection
- Improved error messages in Developer Assistant
- Full PHPStan Level 9 compliance

### Upgrading from 5.1.4 to 5.2.0

This release maintains **full backward compatibility** with 5.1.4. No breaking changes were introduced.

#### Optional New Features

1. **AsyncApiCall** (New - Optional)
   - If you want to use concurrent API calls, you can now use `AsyncApiCall`
   - Existing `ApiCall` class continues to work as before
   - See `src/http/AsyncApiCall.php` for usage examples

2. **DockerContainerBuilder** (Enhanced)
   - Existing docker-compose.yml files work without changes
   - New pre-flight checks provide better conflict resolution
   - No action required unless you want to use new features

3. **Apache Base Image** (Updated)
   - If using Apache, ensure you're using `gemvc/apache:latest`
   - Base image now uses PHP 8.4 Alpine
   - Existing Dockerfiles continue to work

4. **PHPStan Level 9** (Now Supported)
   - You can now safely use PHPStan Level 9 in your projects
   - Framework code is fully compliant
   - No changes required unless you want to enable Level 9

5. **Developer Assistant Web Interface** (New - Dev Environment)
   - Access the new Services page at `/index/developer#services`
   - Access the new Tables page at `/index/developer#tables`
   - Requires `APP_ENV=dev` and developer/admin authentication
   - Provides visual interface for service creation and table management
   - No CLI changes required - existing CLI commands still work

#### No Action Required

- All existing code continues to work
- No API changes
- No configuration changes needed
- No database migrations required

---

## Links

- [GitHub Repository](https://github.com/gemvc/gemvc)
- [Documentation](https://gemvc.de)
- [Issue Tracker](https://github.com/gemvc/gemvc/issues)

---

**Note**: This changelog follows the [Keep a Changelog](https://keepachangelog.com/) standard.

