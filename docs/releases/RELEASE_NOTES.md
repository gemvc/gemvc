![gemvc_let](https://github.com/user-attachments/assets/d79203d4-f90f-44e4-9f53-ecc0f233609e)
**Full Changelog**: https://github.com/gemvc/gemvc/compare/5.22.5...5.22.6
# GEMVC Framework - Release Notes

## Version 5.22.6 - PHP 8.2 templates and qualification

**Type**: Patch. Minimum PHP remains 8.2. Production Composer constraints are unchanged. No new framework feature.

**Previous tag**: `5.22.5`

### Highlights

- Three startup-template call sites parenthesize `new` before `->` in `IndexController` and `Apm`, so those templates parse on PHP 8.2. The constructed object and the method call are unchanged.
- CI lints `src/stubs` with `php -n -l`. Stub files and `phpstan.neon` are unchanged.
- Standalone CI passed on PHP 8.2 and PHP 8.5.
- Linux cross-package qualification passed. All 21 required sibling-dependent tests passed. The JUnit checker classifies three environment-dependent skips and fails an unknown skip or a skipped required sibling test.
- The Phase 8a2 fixture maps `App\CLI\Commands\` to `app/CLI/commands/`.
- Direct production dependency floors were verified. That run is not a raw transitive `--prefer-lowest` result.
- Release qualification passed on PHP 8.2, 8.3, 8.4, and 8.5 for library and CLI Dev: PHPUnit, PHPStan level 9, MySQL and PostgreSQL live smoke, APCu TTL and rate-limit policy, Compose configuration validation, live Compose startup, and Linux HTTP smokes for Apache, Nginx, FrankenPHP classic, FrankenPHP worker, and OpenSwoole.

### Limits

- Windows was not qualified.
- The macOS Apache private-file probe was not qualified. A Linux Apache HTTP smoke does not replace it.
- The live Compose smoke used a path-repository-compatible service rewrite. A production Docker image build was not qualified.
- A classified skip is not a passed test.
- Distributed Mesh was not qualified. Mesh remains Technical Preview.
- This patch does not release Mesh Contracts, CLI Base, or any other ecosystem package.

## Version 5.22.5 - Optional TOKEN_AUDIENCE

**Release Date**: 13 December 2026

**Type**: Patch release (backward-compatible when `TOKEN_AUDIENCE` is unset)

**Tag**: `5.22.5`

Packagist published this tag on 2026-12-13. This note does not claim a new OpenSwoole, FrankenPHP, or Mesh qualification run.

### Highlights

- Optional `TOKEN_AUDIENCE`. When set, `JWTToken` mints RFC 7519 `aud` and `verify()` requires a matching audience. When unset, mint and verify do not check audience. Issuer validation is unchanged.

## Version 5.22.4 - OpenSwoole parse failure response

**Release Date**: 11 December 2026

**Type**: Patch release (100% backward-compatible in `5.x`)

**Tag**: `5.22.4`

### Highlights

- When `SwooleRequest` stores a 400 for a failed parse, `OpenSwooleServer` emits that response and returns.
- The dispatcher is not called for that request. The next request on the same kernel is handled normally.
- Apache, Nginx, and FrankenPHP request handling is unchanged.

### Validation

- Live OpenSwoole runtime validation was not performed for this release. Docker and the OpenSwoole extension were not available in the publication environment.
- The focused PHPUnit coverage for the parse-failure path passed. That is not a live worker smoke.

---

## Version 5.22.3 - Database span driver name

**Release Date**: 11 December 2026

**Type**: Patch release (100% backward-compatible in `5.x`)

**Tag**: `5.22.3`

### Highlights

- Database APM spans set `db.system` from the live PDO driver through `DialectResolver` (`mysql`, `pgsql`, or `sqlite`).
- An unknown or missing driver still falls back to `mysql`.
- Driver detection stays inside the existing tracing `try`, so a tracing failure cannot fail the query.

---

## Version 5.22.2 - Documentation cleanup

**Release Date**: 11 December 2026

**Type**: Patch release

**Tag**: `5.22.2`

### Highlights

- Removed completed phase and release working documents. Product documentation stays under `docs/`.

---

## Version 5.22.1 - OpenSwoole connection package is opt-in

**Release Date**: 11 December 2026

**Type**: Patch release

**Tag**: `5.22.1`

### Highlights

- `gemvc/connection-openswoole` is listed under Composer `suggest`. `gemvc init --swoole` still installs it. Apache, Nginx, and FrankenPHP do not require it.

---

## Version 5.22.0 - ErrorHandler path and init without Dev UI

**Release Date**: 10 December 2026

**Type**: Minor / tooling release

**Tag**: `5.22.0`

### Highlights

- Corrected `ErrorHandler` path case and `gemvc init` when `gemvc/dev-ui` is absent.
- CLI init, Docker, and command-directory reliability work from this series. Library suggests `gemvc/cli-dev ^2.0`.

---

## Version 5.21.2 - Suggest `gemvc/response-mcp`

**Release Date**: 9 December 2026

**Type**: Patch release

**Tag**: `5.21.2`

### Highlights

- `composer.json` `suggest` includes `gemvc/response-mcp`.

---

## Version 5.21.1 - Opt-in `gemvc/response-html` & Core `HtmlResponse` Deprecation

**Release Date**: 8 December 2026

**Type**: Patch release (100% backward-compatible in `5.x`)

**Tag**: `5.21.1`

### Highlights

- **Pure REST API Core + Opt-in HTML Package (`gemvc/response-html`):**
  - GEMVC core remains strictly focused on REST API services (defaulting only to `gemvc/response-contracts` + `gemvc/response-json`).
  - Developers who need server-rendered HTML web pages can opt in via `composer require gemvc/response-html`, which provides `Gemvc\Response\Html\HtmlResponse` + `TemplateEngine` (auto-escaped `{{ var }}`, `{!! raw !!}`, `@extends`, `@section`, `@yield`, `@include`, `@if`/`@else`/`@endif`, `@foreach`/`@endforeach`, isolated `.php` views, and fluent `with()`/`withData()`/`withLayout()`).
  - Marked legacy `Gemvc\Http\HtmlResponse` as `@deprecated since 5.21.1` (remains fully functional in `5.x` for `dev-ui` and system pages; slated for removal in `6.0.0`).
- **Composer Discovery & Documentation Sync:**
  - Added `gemvc/response-html` to `composer.json` `suggest`.
  - Updated `docs/guides/ecosystem.md` and `docs/ai/CANONICAL.md` to document `gemvc/response-html`.

---

## Version 5.21.0 - Convention-Based `app/mockResponse/{Service}/{method}.{ext}` & Legacy `mockResponse()` Deprecation

**Release Date**: 8 December 2026

**Type**: Minor release (100% backward-compatible in `5.x`)

**Tag**: `5.21.0`

### Highlights

- **Convention-Based `app/mockResponse/{Service}/{method}.{ext}` (`MockResponseFileLoader`):**
  - Drop format-native mock files per service folder matching the method's `DocumentableResponseInterface` return type (`create.json`, `catalog.toon`, `export.csv`, `feed.xml`, `page.html`, `chat.sse`, `stream.ndjson`, `getUser.proto`) — no `mockResponse()` method needed at the bottom of Service classes.
  - Strictly validated against path traversal, symlinks, and oversized payloads (64 KB cap).
  - Scaffolded automatically on `gemvc init` (`AbstractInit` + `init_example/mockResponse/User/`) and removed 67 lines of `mockResponse()` boilerplate from `init_example/api/User.php`.
  - Also shipped in standalone **`gemvc/documentation` `v1.1.0`**.
- **Format-Aware Zero-Config CRUD Inference (`ResponseExampleResolver::inferRawPayload()`):**
  - Non-JSON `DocumentableResponseInterface` endpoints (`ToonResponse`, `CsvResponse`, `XmlResponse`) automatically receive clean, envelope-free `Table::payloadFields()` rows when no mock file is present.
- **Smooth `5.x → 6.0` Deprecation Path:**
  - `ApiService::mockResponse()` subclass overrides and `app/response_example/{Short}.{method}.json` continue to work in `5.x`, are marked `@deprecated since 5.21.0`, and emit `E_USER_DEPRECATED` when a subclass override or legacy fixture is actually used (not on every docs request), before removal in `6.0.0`.
- **Documentation Sync:** Updated `api-documentation.md`, `api.md`, `CANONICAL.md`, and `llms.txt`.

---

## Version 5.20.3 - Web Dispatch Security Hardening

**Release Date**: 8 December 2026

**Type**: Security patch release (100% backward-compatible)

**Tag**: `5.20.3`

### Highlights

- **Hardened `Bootstrap::handleWebRequest()`:**
  - Enforces strict PHP identifier validation on `$serviceName` (`isValidWebServiceName()`) before class lookup or static page inclusion.
  - Enforces `realpath()` directory containment (`resolveStaticWebPagePath()`) for `./app/web/pages/*.php` to block path traversal and symlink-escape LFI.
  - Rejects `abstract`/interface/trait classes via `ReflectionClass` before instantiation.
  - Filters web methods via `ReflectionMethod` (`isDispatchableWebMethod()`), blocking magic (`__*`), non-public, `static`, and required-argument methods with `404`.

---

## Version 5.20.2 - Core Hygiene, PHPStan Cleanup & Documentation Migration Notices

**Release Date**: 8 December 2026

**Type**: Patch release (100% backward-compatible)

**Tag**: `5.20.2`

### Highlights

- **PHPStan Level 9 Hygiene:** Eliminated 28 `@phpstan-ignore-next-line` annotations across `Controller`, `NoCors`, `HtmlResponse`, and `SecurityManager` (57% reduction in `src/`) using proper runtime/type narrowing.
- **Composer Archive Cleanup:** Removed stale non-existent file entries from `composer.json` `archive.exclude`.
- **Documentation Package Migration Path:** Marked legacy internal documentation UI/generator classes (`ApiDocGenerator`, `Documentation`, `HtmlHelper`, `ParameterTableGenerator`, `ParameterValidator`) as `@deprecated since 5.20.0` in favor of standalone `gemvc/documentation` (kept fully functional in `5.x`; `ResponseExampleResolver`/`ResponseExampleLoader` remain active in core for `ApiService::mockResponse()`).

---

## Version 5.20.1 - Ecosystem Response & Documentation Package Discovery

**Release Date**: 8 December 2026

**Type**: Patch release (100% backward-compatible)

**Tag**: `5.20.1`

### Highlights

- **Composer `suggest` & Ecosystem Guide (`composer.json`, `docs/guides/ecosystem.md`):**
  - Advertise all 7 newly published pluggable packages on Packagist: `gemvc/documentation`, `gemvc/response-toon`, `gemvc/response-file`, `gemvc/response-csv`, `gemvc/response-xml`, `gemvc/response-ai`, and `gemvc/response-grpc`.
  - Verified full suite: PHPStan Level 9 (`0 errors`) and PHPUnit (`1,818 tests, 4,488 assertions`).

---

## Version 5.20.0 - Pluggable Response Contracts & Default `gemvc/response-json` Package

**Release Date**: 8 December 2026

**Type**: Minor release (100% backward-compatible)

**Tag**: `5.20.0`

### Highlights

- **Pluggable Response Contract Architecture (`gemvc/response-contracts ^1.0`):**
  - `Gemvc\Http\ResponseInterface` now extends `Gemvc\Response\Contracts\ResponseInterface` (`getStatusCode`, `getContentType`, `getHeaders`, `show`, `showSwoole`).
  - `ApiRequestDispatcher`, `HttpKernel`, `SwooleBootstrap`, `FrankenPhpBootstrap`, `OpenSwooleServer`, `FrankenPhpWorker`, `ClassicResponseEmitter`, `SwooleResponseEmitter`, and `ControllerTracingProxy` now accept and trace any `Gemvc\Response\Contracts\ResponseInterface` implementation.
  - `ApiDocGenerator` reflects method return types for `DocumentableResponseInterface` (`ResponseDocSpec`) so any installed response package (`JsonResponse`, `HtmlResponse`, `ToonResponse`, `FileResponse`, `CsvResponse`, `XmlResponse`, `AiStreamResponse`, `GraphQlResponse`, `GrpcResponse`) is automatically documented without core changes.
- **Default JSON Response Package (`gemvc/response-json ^1.0`):**
  - Extracted standalone `gemvc/response-json` implementing `ResponseInterface` + `DocumentableResponseInterface` with fluent custom/multi-value headers (`withHeader`, `withHeaders`) and `withPrettyPrint`.
  - `Gemvc\Http\JsonResponse` now delegates directly to `Gemvc\Response\Json\JsonResponse` with 100% backward compatibility.

---

## Version 5.19.2 - Sanitization-Driven Auto-Documentation & DocGenerator Hardening

**Release Date**: 8 December 2026

**Type**: Patch release (100% backward-compatible)

**Tag**: `5.19.2`

### Highlights

- **Complete Sanitization → Auto-Documentation Pipeline (`ApiDocGenerator`):**
  - Extract body schemas from `definePostSchema()`, `definePutSchema()`, `definePatchSchema()`, `validateOrFail()`, and `validatePosts()`, enriched with string length constraints from `validateStringPosts()` / `validateStringOrFail()`.
  - Fix `sortable([...])` parsing to support both canonical list syntax (`['id', 'name', 'price']`) and associative syntax, and extract `filterable()` / `findable()` / `sortable()` on any service method (not only `list`).
  - Align class/method discovery with `ApiRequestDispatcher` (skip abstract/non-`ApiService` classes, magic `__*`, `static` methods such as `mockResponse`, required-argument methods, and framework base helpers; include endpoints inherited from user base services).
  - Fix `TypeError` on undocumented methods in `getHttpMethodFromDoc()`, merge `@parameter` into `urlparams`, and resolve default `app/api` via `ProjectHelper::appDir()` fallback.
- **Documentation UI, XSS Hardening & Postman Export (`Documentation`, `ParameterTableGenerator`, `HtmlHelper`, `documentation.js`):**
  - Remove duplicate inline JavaScript injection in `Documentation::getJavaScript()` (fixes first service toggling open and immediately closed on load).
  - Preserve `JSON_HEX_TAG` escaping for embedded `documentationData` and escape dynamic values across `HtmlHelper`, `ParameterTableGenerator`, and `documentation.js`.
  - Fix `ParameterTableGenerator::generateParameterSection()` calling `generateBasicParameterTable()` and skip empty `Filters`/`Sort`/`Search` subsections.
  - Upgrade Postman collection export to include `get_parameters`, `query_parameters` (`filter_by`, `find_like`, `sort_by`), and `raw` JSON body matching `Content-Type: application/json`.

---

## Version 5.19.1 - Service Layer Security Hardening, Strict Types & Core Refactoring

**Release Date**: 8 December 2026

**Type**: Patch release (100% backward-compatible)

**Tag**: `5.19.1`

### Highlights

- **Service Layer & Dispatcher Security Hardening (`ApiRequestDispatcher`, `ApiService`, `HtmlResponse`):**
  - Validate service and method names as safe PHP identifiers (prevents path traversal and file-existence probing).
  - Inspect `ReflectionClass` (`!isAbstract()`, `!isInterface()`, `isSubclassOf(ApiService::class)`) before instantiating services.
  - Filter HTTP-dispatchable methods via `ReflectionMethod` — blocks magic (`__*`), non-public, `static`, required-argument, and inherited framework helper methods (`requireAuth`, `requireInternalService`, `requireRateLimit*`, `getErrors`, `hasErrors`, `clearErrors`, `parseJsonPostData`, `mockResponse`) while preserving `index()` and user base-service inheritance.
  - Record unexpected constructor `\Throwable` exceptions in APM and re-throw them consistently across classic SAPIs, FrankenPHP, and OpenSwoole instead of returning HTTP 404 with raw error messages.
  - Add `HtmlResponse::getStatusCode(): int` and fix `ApiRequestDispatcher::resolveResponseCode()` for `HtmlResponse`.
  - Initialize deprecated `ApiService::$error = null`, make `ApiService::index()` namespace-agnostic, and make `ApiService::parseJsonPostData()` OpenSwoole-safe via `$request->rawBody`.
  - Fix PHP 8.2/8.3 syntax compatibility in `src/startup/common/appIndex.php` (`(new IndexController(...))->...()`).
- **Quality & Static Analysis (PHPStan Level 9):**
  - Enable `declare(strict_types=1);` across 100% of `src/` and bring `SwooleWebSocketHandler` under PHPStan Level 9 with zero `@phpstan-ignore`.
- **Core SRP Refactoring:**
  - Decompose `Table`, `Request`, `TableGenerator`, and `AbstractInit` into 9 focused traits with zero breaking changes.
- **Documentation Sync:**
  - Audit and sync guides, READMEs, AI context files, and skills with the current codebase.

---

## Version 5.19.0 - `connection-contracts` v2.0 Migration

**Release Date**: 5 December 2026

**Type**: Minor release with breaking dependency upgrade

**Tag**: `5.19.0`

### Overview

- **Contract-Based Transactions & Broken-Connection Discard:** Migrated `UniversalQueryExecuter` and `composer.json` to `gemvc/connection-contracts ^2.0`, `gemvc/connection-pdo ^2.0`, and `gemvc/connection-openswoole ^2.0` (with `2.0.1` pooling fixes: `O(1)` tracking via `spl_object_id`, coroutine-isolated errors, `getActiveConnection()` reconnect check, pool slot leak prevention, and idle pool flush).
- **Safe Connection Eviction:** Failed transaction starts and broken connections now call `releaseConnection($connection, true)` (`$discard = true`), closing/evicting broken sockets instead of returning them to the pool or request cache.
- **Strict Typing Hygiene:** Enabled `declare(strict_types=1);` in `UniversalQueryExecuter` and `JsonResponse`.

### Release validation fixes

- Validate malformed Composer autoload structures, documentation parameter entries, schema column names, and pagination row types.
- Correct CLI/SELECT type metadata, remove redundant manager detection, and resolve PHPStan Redis stub duplication with explicit Redis response handling.
- Assert normal CLI output in startup-path tests; add regression coverage for malformed inputs.

### Migration

- Custom `ConnectionManagerInterface` / `ConnectionInterface` implementations must upgrade to `gemvc/connection-contracts ^2.0` (`ConnectionInterface::release()` and `ConnectionManagerInterface::releaseConnection(ConnectionInterface $connection, bool $discard = false)`). Standard `gemvc/connection-pdo` and `gemvc/connection-openswoole` users receive compatible `^2.0` versions automatically via Composer.

---

## Version 5.18.3 - Database Layer Bug Fixes

**Release Date**: Thursday, 3 December 2026  
**Type**: Patch Release (100% backward compatible)  
**Tag**: `5.18.3`

### Overview

- **Transactions & Error Classification (`UniversalQueryExecuter`, `PdoQuery`):** Forced rollback of open transactions on object destruction, CTE query keyword detection, accurate duplicate-key vs foreign-key error detection across MySQL, PostgreSQL, and SQLite, and preserved connection errors before executor initialization.
- **QueryBuilder Fixes (`WhereTrait`, `Select`, `Insert`, `Update`, `Delete`, `SqlEnumCondition`):** Fixed `orWhere` SQL generation, prevented parameter bind collisions on repeated columns, fixed empty/associative `whereIn` handling, safe `Insert` column resets, deduplicated `Update::set()`, reset stale `Select` results, and fixed `IS NOT NULL` spacing.
- **ORM, Dialects & Schema (`Table`, `ViewTable`, `PropertyCaster`, `SoftDeleteOperationsTrait`, `MysqlDialect`, `PostgresDialect`, `SchemaGenerator`, `TableGenerator`):** Fixed `orderBy` chaining, dotted column filters, uninitialized UUID primary keys, SQLite soft-delete & pagination, enforced read-only write guards on `ViewTable`, fixed JSON `null` defaults & Postgres booleans, backtick escaping, composite indexes, and DDL rollback on early return.

---

## Version 5.18.2 - Guaranteed APM Flush & Bounded SQL Spans

**Release Date**: Thursday, 3 December 2026  
**Type**: Patch Release (100% backward compatible)  
**Tag**: `5.18.2`

### Overview

- **Complete APM Flush Coverage:** Flushes APM traces reliably on unhandled exceptions, non-API/web exits, and worker shutdown across `Bootstrap`, `FrankenPhpWorker`, `OpenSwooleServer`, and `ClassicResponseEmitter`.
- **Truncated SQL Spans:** Prevents oversized SQL statements from bloating APM span payloads in `UniversalQueryExecuter`.
- **APM Package Constraints:** Bumped `gemvc/apm-contracts` to `^1.6` and `gemvc/apm-tracekit` to `^2.2`.

---

## Version 5.18.1 - APM Performance & Hot-Path Cleanup

**Release Date**: Thursday, 3 December 2026  
**Type**: Patch Release (100% backward compatible)  
**Tag**: `5.18.1`

### Overview

- **Post-Response APM Flush (`ClassicResponseEmitter`):** Emits `$response->show()` and calls `fastcgi_finish_request()` (when available under PHP-FPM) before flushing APM traces so trace serialization/I/O never adds client latency.
- **Cached Standalone APM (`ApmTracingTrait` & `UniversalQueryExecuter`):** Caches the standalone `ApmFactory::create(null)` provider per object instance so `startApmSpan()` and `endApmSpan()` share the same provider instead of instantiating a new provider on every DB query or span call.
- **Dead-Code & Duplication Removal:** Removed dead `JsonResponse::endModelSpanIfStarted()` from `show()`/`showSwoole()`, deduplicated `Controller::startTraceSpan()` via `ApmTracingTrait::startApmSpan()`, and cleaned unused imports in `Bootstrap` and `JsonResponse`.

---

## Version 5.18.0 - REST-Safe HTTP Normalization, JSON PUT/PATCH, Unified Bootstrap & Custom RateLimit Store

**Release Date**: Thursday, 3 December 2026  
**Type**: Minor Release (interface backward compatible; see behavioral notes below)  
**Tag**: `5.18.0`

### Overview

- **REST-Safe Input Normalization (`StandardHttpRequest` & `SwooleRequest`):** Removed `FILTER_SANITIZE_FULL_SPECIAL_CHARS` from REST payload normalization so passwords, JSON strings (`AT&T`, quotes, `<`/`>`), and query strings (`a=1&b=2`) are no longer corrupted. Both adapters now strip null bytes (`\0`) and trim whitespace on values, and strip CR/LF/NUL (`\r`, `\n`, `\0`) on HTTP headers to prevent CRLF header injection.
- **JSON `PUT` / `PATCH` & Non-Mutating Superglobals (`StandardHttpRequest`):** Added case-insensitive `application/json` body parsing for `PUT` and `PATCH` (with `application/x-www-form-urlencoded` fallback), stopped mutating `$_SERVER`/`$_POST`/`$_GET`, and added an optional `?string $rawInput = null` constructor parameter for direct unit testing.
- **Production-Ready `JsonResponse`:** `JSON_PRETTY_PRINT` is now enabled only when `ProjectHelper::isDevEnvironment()` is true (compact JSON in production), and `html_entity_decode()` was removed from `JsonResponse::show()` so strings containing literal HTML entities (e.g. `&quot;`) never produce invalid JSON.
- **Unified `HttpKernel`, `RouteResolver` & `ResponseEmitterInterface`:** Introduced `Gemvc\Core\HttpKernel` (`boot()`, `dispatch()`, `handle()`), `Gemvc\Core\RouteResolver` (`MODE_API_PREFIX` / `MODE_DIRECT`), and `Gemvc\Http\Emitter\{ResponseEmitterInterface, ClassicResponseEmitter, SwooleResponseEmitter}`. `Bootstrap`, `FrankenPhpBootstrap`, and `SwooleBootstrap` are now thin wrappers over `HttpKernel`; `FrankenPhpWorker` deduplicates `run()` via `handleOnce()`; `OpenSwooleServer` emits through `SwooleResponseEmitter` and returns canonical `Response::internalError()` envelopes on unhandled exceptions.
- **Pluggable Custom Rate-Limit Store:** Added `RateLimiter::setCustomStore(?RateLimitStoreInterface $store)` and `getCustomStore()` (mirroring `TokenVerifierFactory::setDefault()`), enabling custom cache backends and clean test doubles without breaking existing `apcu`/`redis`/`both`/`none` behavior.
- **PSR-4 & Packaging Hygiene:** Extracted `ControllerTracingProxy` to `src/core/ControllerTracingProxy.php`, declared `"php": "^8.2"` in `composer.json`, and enabled `declare(strict_types=1);` across modified core/HTTP classes.

### Behavioral Notes & Migration

1. **No automatic HTML-encoding of REST inputs:** If any endpoint renders user input into HTML (`HtmlResponse` or custom views), escape at output time with `htmlspecialchars($value, ENT_QUOTES | ENT_HTML5, 'UTF-8')`.
2. **Legacy HTML-encoded database values:** If an older deployment stored values like `AT&amp;T` and relied on `JsonResponse::show()` decoding them on classic SAPIs, run a one-time DB cleanup migration or decode in your Model getter.
3. **Superglobals untouched:** Read normalized values from `$this->request->post`, `$this->request->get`, and `$this->request->getHeader(...)` instead of raw `$_POST`/`$_GET`/`$_SERVER`.
4. **Compact JSON in production:** Standard JSON parsers are unaffected; if snapshot tests expect pretty-printed output, set `APP_ENV=dev` in the test environment.

---

## Version 5.17.0 - GraphQL Phase 1, RS256/TokenVerifier, RateLimitStore & `gemvc/dev-ui`

**Release Date**: Monday, 30 November 2026  
**Type**: Minor Release (backward compatible)  
**Tag**: `5.17.0`

### Overview

- **Opt-in GraphQL (Phase 1):** `Gemvc\GraphQL\GraphQlRunner` (`POST /api/Graphql/query`) + `JsonResponseBridge::dataOrThrow()`, powered by optional `webonyx/graphql-php` (fail-closed HTTP 500 if not installed). Guide: [graphql.md](../guides/graphql.md).
- **JWT Hardening, RS256 Mint/Verify & Pluggable `TokenVerifierInterface`:** `JWTToken` adds `createAsymmetric*()` (`TOKEN_PRIVATE_KEY*`) and delegates verification to `Gemvc\Http\Auth\{TokenVerifierInterface, Hs256TokenVerifier, Rs256TokenVerifier, TokenVerifierFactory}` (`TOKEN_VERIFY_ALG=HS256|RS256`, `TOKEN_PUBLIC_KEY*`, or custom JWKS/OIDC verifier via `setDefault()`). Default remains HS256. Guide: [security.md](../guides/security.md).
- **Contract-Based `RateLimitStoreInterface`:** Extracted `ApcuRateLimitStore` and `RedisRateLimitStore` behind `RateLimiter` with zero public API changes.
- **Dev UI Extracted to `gemvc/dev-ui` (`^1.0`):** Moved dev-only `Developer`, `Assistant`, `Monitoring`, and SPA `system_pages` out of production `gemvc/library` into optional `composer require --dev gemvc/dev-ui`.
- **Payload Contract & Response Examples:** `Table::payloadFields()` / `payloadFieldNames()` define API-visible public columns; `ApiService::mockResponse()` resolves PHP override > `app/response_example/{ShortName}.{method}.json` > safe inference for `create|read|list|update` > `[]`. Guides: [database.md](../guides/database.md) · [api-documentation.md](../guides/api-documentation.md).
- **SOLID Core Cleanup & Lean Inline Docs:** Extracted `ApiRequestDispatcher`, `RequestSchemaValidator`, and `RequestObjectMapper` (zero API changes); moved core contracts into inline PHPDoc in `src/` and trimmed duplicate markdown docs.

### Migration

No breaking changes for production APIs. If you use the Dev UI (`Developer` / `GemvcAssistant` / `GemvcMonitoring`) locally, install `composer require --dev gemvc/dev-ui`. Optional: `composer require webonyx/graphql-php` for GraphQL.

---

## Version 5.16.0 - ServiceCall mesh DX (Phase 2b)

**Release Date**: Monday, 3 August 2026  
**Type**: Minor Release (backward compatible)  
**Tag**: `5.16.0`

### Overview

Caller-side mesh DX on top of Phase 2a family trust:

- `ServiceCall::to('auth')` resolves base URLs from `GEMVC_SERVICES_JSON`
- Default sync via **`ApiCall`**; explicit `->async()` / `->fireAndForget()` via **`AsyncApiCall`**
- `withInternalTrust()` attaches HMAC; production mapped calls require `withInternalTrust()` or `withoutInternalTrust()`
- JSON payload encoded **once** — same bytes signed and sent

```php
ServiceCall::to('auth')
    ->post('/api/Auth/oauthLogin', $payload)
    ->withInternalTrust()
    ->run();
```

See [http-client.md — ServiceCall](../guides/http-client.md#servicecall-phase-2b).

### Migration

1. Add `GEMVC_SERVICES_JSON` alongside existing `GEMVC_INTERNAL_SECRET`
2. Prefer `ServiceCall` over hand-rolled `callerHeaders` + `ApiCall`
3. In production, always call `withInternalTrust()` or `withoutInternalTrust()`

---

## Version 5.15.0 - Family trust (Phase 2a)

**Release Date**: Monday, 3 August 2026  
**Type**: Minor Release (backward compatible)  
**Tag**: `5.15.0`

### Overview

Machine-to-machine **family trust** for internal microservice endpoints — orthogonal to end-user JWT.

- Call `$this->requireInternalService()` on family-only API methods
- HMAC-SHA256 over `METHOD\npath\ntimestamp\nsha256(rawBody)` with a 60s skew window
- Headers: `X-Gemvc-Internal-Timestamp`, `X-Gemvc-Internal-Signature`
- Fail-closed when `GEMVC_INTERNAL_SECRET` is missing (**500** `ERR_INTERNAL_TRUST_MISCONFIGURED`); bad trust → **401** `ERR_INTERNAL_TRUST_FAILED`
- Works on Apache, Nginx, FrankenPHP, and OpenSwoole via shared trait + all bootstraps

Caller helper: `InternalTrust::callerHeaders(...)`. Prefer **`ServiceCall`** (shipped in **5.16.0**) for mapped siblings — see [http-client.md — ServiceCall](../guides/http-client.md#servicecall-phase-2b).

See [security.md — Family trust](../guides/security.md#family-trust-phase-2a). Prefer **`ServiceCall`** for mapped siblings — [http-client.md](../guides/http-client.md#servicecall-phase-2b).

### Migration

1. Set the same `GEMVC_INTERNAL_SECRET` on every family member
2. Guard internal methods with `requireInternalService()`
3. Prefer `ServiceCall::to(...)->withInternalTrust()->run()` for outbound family calls (or `InternalTrust::callerHeaders` for one-off URLs)

No change required for public JWT-only endpoints.

---

## Version 5.14.0 - FrankenPHP runtime + `StandardHttpRequest`

**Release Date**: Monday, 3 August 2026  
**Type**: Minor Release (backward compatible; `ApacheRequest` deprecated alias retained)  
**Tag**: `5.14.0`

### Overview

GEMVC’s fourth HTTP runtime is **FrankenPHP** (classic + worker), with edge security in the **Caddyfile** (never `.htaccess`). The shared PHP-FPM-style adapter is renamed **`StandardHttpRequest`** (formerly `ApacheRequest`) so the name matches Apache, Nginx, and FrankenPHP classic/worker usage.

- **FrankenPHP classic:** `index.php` → `StandardHttpRequest` → `Bootstrap` → PDO (`APP_ENV_SERVER=frankenphp`)
- **FrankenPHP worker:** `worker.php` → `FrankenPhpWorker` / `FrankenPhpBootstrap` (no `die()`), per-request object graph (same isolation rules as [openswoole.md](../guides/openswoole.md)), optional `SecurityManager::emitForbidden()`
- **`gemvc init --frankenphp`** (menu option 4) scaffolds both `Caddyfile` and `Caddyfile.worker`
- **`StandardHttpRequest`:** preferred name; **`ApacheRequest extends StandardHttpRequest`** is deprecated for one minor
- **`JsonResponse::show()`:** no longer calls `die()` (required for worker mode; classic Bootstrap may still terminate after send)
- Docker pin: `dunglas/frankenphp:1-php8.4-bookworm`; Caddyfile at `/etc/frankenphp/Caddyfile`
- Smoke: `tests/smoke/frankenphp-smoke.sh` validates `/api/Index/ping` for classic + worker

### Migration

1. Prefer `use Gemvc\Http\StandardHttpRequest` and `new StandardHttpRequest()` in new code and startups.
2. Existing `ApacheRequest` imports keep working via the deprecated subclass — plan to rename before the alias is removed in a later minor.
3. Under FrankenPHP **worker** mode: never call `die()` / `exit()` after writing a response; do not store request identity in `static`s or `$_ENV`.
4. Enable worker with `frankenphp run --config Caddyfile.worker` (or swap the image Caddyfile).

See [frankenphp.md](../guides/frankenphp.md), [http-lifecycle.md](../guides/http-lifecycle.md), [security.md](../guides/security.md).

---

## Version 5.13.0 - Unified `ApiService` for all servers

**Release Date**: Monday, 3 August 2026  
**Type**: Minor Release (mostly backward compatible; see migration for legacy Swoole `validatePosts`)  
**Tag**: `5.13.0`

### Overview

One developer-facing API base for Apache, Nginx, and OpenSwoole. Auth, rate-limit, validation throw helpers, and `callController` / magic `$this->XController` share one implementation. Old Swoole class names remain as **deprecated** thin subclasses.

- **Phases 0–3** of ApiService runtime unification — shipped (see [api.md](../guides/api.md))
- **`ApiServiceSharedTrait`:** `requireAuth`, `requireRateLimit*`, `callController`, magic controllers
- **`validateOrFail()` / `validateStringOrFail()`** on both paths; `SwooleBootstrap` catches `ValidationException` → 400
- **Recommended:** `extends ApiService` / `ProtectedApiService` on **all** servers
- **Deprecated aliases:** `SwooleApiService extends ApiService`; `ProtectedSwooleApiService extends ProtectedApiService`
- **Nginx fact:** shared `ApacheRequest` + `Bootstrap` (PHP-FPM) — no `NginxRequest`
- Docs/AI pack updated to recommend the unified bases

### Recommended usage

```php
class User extends ProtectedApiService  // or ApiService for public endpoints
{
    public function create(): JsonResponse
    {
        if (!$this->request->definePostSchema(['email' => 'email'])) {
            return $this->request->returnResponse();
        }
        // or: $this->validateOrFail(['email' => 'email']);
        return $this->callController(new UserController($this->request))->create();
    }
}
```

### Migration (OpenSwoole)

1. Prefer renaming bases to `ApiService` / `ProtectedApiService` (optional — aliases still work).
2. If you used return-style validation:

```php
// Before (legacy)
if ($err = $this->validatePosts([...])) {
    return $err;
}

// After — either throw helpers / definePostSchema, or:
if ($err = $this->safeValidatePosts([...])) {
    return $err;
}
```

`validatePosts()` / `validateStringPosts()` on `SwooleApiService` now **throw** `ValidationException` (same as `ApiService`).

Bootstrap delivery is unchanged: Apache/Nginx may terminate after send; OpenSwoole always returns from `SwooleBootstrap`.

See [api.md](../guides/api.md), [apm.md](../guides/apm.md), [http-lifecycle.md](../guides/http-lifecycle.md).

---

## Version 5.12.0 - Rate-limit drivers, Protected API bases, `forUpdate`

**Release Date**: Saturday, 1 August 2026  
**Type**: Minor Release (Backward Compatible)  
**Tag**: `5.12.0`

### Overview

- **RateLimiter drivers:** `REQUEST_RATE_LIMIT_DRIVER=apcu|redis|both|none` (default `apcu`); Redis via `RedisManager`; `both` = simultaneous dual check (**not** failover); **no automatic Redis↔APCu fallback**
- **FAIL_MODE:** unavailable chosen backend(s) → fail-closed **429** unless `REQUEST_RATE_LIMIT_FAIL_MODE=open`
- **Overrides:** `requireRateLimitApcu()` / `requireRateLimitRedis()` / `requireRateLimitBoth()` on `ApiService` / `SwooleApiService`
- **Protected API bases:** `ProtectedApiService` / `ProtectedSwooleApiService` (auth in constructor)
- **`forUpdate()`:** `Table::forUpdate()` / `Select::forUpdate()` for pessimistic locks with `beginTransaction()` / `commit()` / `rollback()` on the same Table instance
- Docs: atomic money transfers — [model.md](../guides/model.md#atomic-money-transfers-pessimistic-lock)

```env
REQUEST_RATE_LIMIT_DRIVER=apcu
REQUEST_RATE_LIMIT_PER_SEC=20
REQUEST_RATE_LIMIT_BLOCK_SECONDS=60
REQUEST_RATE_LIMIT_SCOPE=both
REQUEST_RATE_LIMIT_FAIL_MODE=closed
```

```php
$this->requireRateLimit();
$this->requireRateLimitApcu(30, 'ip');
$this->requireRateLimitRedis(5, 'ip', 120);
$this->requireRateLimitBoth(10);

$rows = $this->select('id,balance')->whereIn('id', [$a, $b])->orderBy('id', true)->forUpdate()->noLimit()->run();
```

See [api.md](../guides/api.md#rate-limiting), [security.md](../guides/security.md#rate-limiting-optional), [model.md — Atomic money transfers](../guides/model.md#atomic-money-transfers-pessimistic-lock).

---

## Version 5.11.0 - First-class SQL views (`ViewTable`) + `db:migrate --all`

**Release Date**: Saturday, 1 August 2026  
**Type**: Minor Release (Backward Compatible)  
**Tag**: `5.11.0`

---

## Overview

- **`ViewTable`** — dedicated base for SQL **VIEW** read models (not a plain `Table` with a flag).
- Compose views from other Table classes in `defineView()`; column props + `$_type_map` match SELECT **aliases** (flat).
- **`db:migrate YourViewTable`** runs `CREATE OR REPLACE VIEW` (SQLite: DROP + CREATE). Never invents a physical table from view properties.
- **`db:migrate --all`** migrates every `app/table/*Table.php` in FK-safe order, then views via `viewDependsOn()`.
- Row insert/update/delete on `ViewTable` hard-fail — writes stay on base Tables; nest JSON in the Model if needed.

---

## Quick start

```php
use Gemvc\Database\ViewTable;

class UserAccessTable extends ViewTable
{
    public int $user_id;
    public string $email;
    public string $role_name;

    protected array $_type_map = [
        'user_id' => 'int',
        'email' => 'string',
        'role_name' => 'string',
    ];

    public function getTable(): string
    {
        return 'user_access';
    }

    /** @return list<class-string<\Gemvc\Database\Table>> */
    public function viewDependsOn(): array
    {
        return [UserTable::class, RoleTable::class];
    }

    public function defineView(): string
    {
        $u = (new UserTable())->getTable();
        $r = (new RoleTable())->getTable();
        return <<<SQL
            SELECT u.id AS user_id, u.email, r.name AS role_name
            FROM {$u} u
            INNER JOIN {$r} r ON r.user_id = u.id
        SQL;
    }
}
```

```bash
gemvc db:migrate UserTable
gemvc db:migrate RoleTable
gemvc db:migrate UserAccessTable
# or:
gemvc db:migrate --all
```

| Piece | Role |
|--------|------|
| `ViewTable` | Read model + view lifecycle helpers |
| `ViewGenerator` | VIEW DDL used by migrate |
| `TableMigrateOrder` | Ordering for `--all` |

See [database.md — ViewTable](../guides/database.md#sql-views-via-viewtable-recommended) and [cli-reference.md](../guides/cli-reference.md).

---

## Version 5.10.0 - APCu rate limiting (`requireRateLimit`)

**Release Date**: Saturday, 26 July 2026  
**Type**: Minor Release (Backward Compatible)  
**Tag**: `5.10.0`

> Later **5.12.0** adds `REQUEST_RATE_LIMIT_DRIVER` (`apcu`|`redis`|`both`|`none`), Redis store, dual `both`, `requireRateLimitApcu|Redis|Both()`, and fail-closed + `FAIL_MODE`.

---

## Overview

- Optional **APCu** rate limiting with a simple API-layer DX matching `requireAuth()` (Redis / multi-driver / FAIL_MODE in **5.12.0**).
- `requireRateLimit()` on `ApiService` / `SwooleApiService` — constructor (whole service) or single method.
- Limits by **IP**, **JWT token**, or **both**; on exceed: temporary block, `error_log`, HTTP **429**.
- Optional Bootstrap global via `REQUEST_RATE_LIMIT_PER_SEC` (recommended default when enabling: **20**/sec, block **60**s).
- As shipped in 5.10.0: APCu missing → **fail-open** (allow + one-time warning). APCu full → purge `gemvc:rl:*`, retry, then fail-closed (429). Counters are per PHP instance.

---

## Quick start

```php
class User extends ApiService
{
    public function __construct(Request $request)
    {
        parent::__construct($request);
        $this->requireRateLimit();                 // 20/sec, IP + JWT
        // $this->requireRateLimit(10, 'ip');
        // $this->requireRateLimit(5, 'token', 120);
    }
}
```

```env
# Optional — every API request (Bootstrap); see 5.12.0 for DRIVER= / FAIL_MODE=
REQUEST_RATE_LIMIT_PER_SEC=20
REQUEST_RATE_LIMIT_BLOCK_SECONDS=60
REQUEST_RATE_LIMIT_SCOPE=both
```

| Piece | Role |
|--------|------|
| `RateLimiter` | Static APCu counters / blocks (per instance in 5.10) |
| `RateLimitException` | Caught → 429 |
| `Response::tooManyRequests()` | JSON 429 |

Requires the **APCu** PHP extension in production. See [api.md](../guides/api.md#rate-limiting) and [security.md](../guides/security.md#rate-limiting-optional).

---

## Version 5.9.1 - `requireAuth()` service-wide guard + 401/403 fix + Documentation Organisation

**Release Date**: July 2026  
**Type**: Patch Release (Backward Compatible)  
**Tag**: `5.9.1`

---

## Overview

- New `requireAuth()` on `ApiService`/`SwooleApiService` — call it **once**, typically as the first line of your service's constructor, to protect *every* method of that service. No more repeating `if(!$this->request->auth($roles)){ return $this->request->returnResponse(); }` in each method.
- New `Gemvc\Core\AuthException`, thrown by `requireAuth()` on failure and caught centrally by `Bootstrap`/`SwooleBootstrap`, which convert it straight into the correct `401 Unauthorized` or `403 Forbidden` response.
- Fixed `Request::authorize()`: an authenticated caller with the wrong role was incorrectly getting `401 Unauthorized` — it now correctly returns `403 Forbidden`.
- Auth HTTP codes (as implemented): **401** = no token / cannot extract Authorization; **403** = token present but invalid (verify failed), or valid token with wrong role.
- **Documentation Organisation**: all guides under [`docs/`](../README.md). AI path: [`docs/ai/INDEX.md`](../ai/INDEX.md) → [`CANONICAL.md`](../ai/CANONICAL.md) → [`CORE_REFERENCE.md`](../ai/CORE_REFERENCE.md). Docs emphasize the **ecosystem** (`gemvc/helper`, `gemvc/http-client`, **`gemvc/apm-contracts`** + providers), flagship `createList`, and source-accurate Apache vs OpenSwoole differences.

---

## `requireAuth()` — guard a whole service in one line

```php
// app/api/User.php
class User extends ApiService
{
    public function __construct(Request $request)
    {
        parent::__construct($request);
        $this->requireAuth(['admin']); // every method below now requires role 'admin'
    }

    public function create(): JsonResponse { /* no auth boilerplate needed */ }
    public function update(): JsonResponse { /* no auth boilerplate needed */ }
    public function delete(): JsonResponse { /* no auth boilerplate needed */ }
}
```

```php
public function requireAuth(?array $roles = []): void
```

- `null` or `[]` → require authentication only (any logged-in user)
- `['admin', 'editor']` → require authentication **and** one of these roles
- On failure, throws `AuthException` — nothing to check or return
- Can also be called inside a single method instead, to protect just that one method

### Why calling it in a constructor actually works

`Bootstrap`/`SwooleBootstrap` build the service object (`new $service($request)`) and invoke the requested method (`$serviceInstance->$method()`) inside the **same** try/catch block. A constructor can't `return` early to stop the framework from calling the target method — but it *can* throw. Throwing `AuthException` during construction means the requested method is never reached, and `Bootstrap`/`SwooleBootstrap` immediately produce the correct error response instead:

| Failure reason | HTTP code |
|---|---|
| No token / cannot extract `Authorization` | `401 Unauthorized` |
| Token present but invalid (bad signature, expired, …) | `403 Forbidden` |
| Valid token, missing required role | `403 Forbidden` |

Under OpenSwoole, this is handled without `die()`/uncaught exceptions — `SwooleBootstrap` catches `AuthException` (both around service construction and around the method call) and returns the correct response without disturbing the persistent worker process.

### Backward compatible

Existing code that still does:

```php
if ($err = $this->requireAuth($roles)) {
    return $err;
}
```

keeps working exactly the same from the client's point of view — the exception is thrown (and the response produced) before that `if` is ever reached — it's just no longer necessary to write.

---

## Version 5.9.0 - CLI split, decimal type, PostgreSQL/SQLite support, `gemvc/helper` ^1.1

**Release Date**: July 2026  
**Type**: Minor Release (Backward Compatible for production deploys)  
**Tag**: `5.9.0`

---

## Overview

- Development CLI moved to optional [`gemvc/cli-dev`](https://github.com/gemvc/cli-dev) **^1.1**
- Bundled [`gemvc/helper`](https://github.com/gemvc/helper) **^1.1** — schema validation types (`decimal`, `hex`, `uuid`, `slug`, `positive_int`, `timestamp`, `jsonb`)
- **Decimal type** end-to-end in library: DB migrations + hydration + Request fixes (validation stays in helper)
- **PostgreSQL and SQLite support**: `gemvc init --db=postgres|sqlite|mysql` (interactive menu too) generates a correctly configured `.env` + Docker service; `db:migrate` now generates correct, engine-specific DDL for all three via a new SQL dialect abstraction
- Requires [`gemvc/connection-pdo`](https://github.com/gemvc/connection-pdo) **^1.1**

---

## Decimal type (money / fixed precision)

Use **`public string`** properties — never `float` for currency.

```php
// app/table/ProductTable.php
public string $price;

protected array $_type_map = [
    'price' => 'decimal',       // DECIMAL(10,2)
    'tax'   => 'decimal:12,4', // DECIMAL(12,4)
];

// app/api/Product.php
$this->request->definePostSchema(['price' => 'decimal']);
$price = $this->request->decimalValuePost('price');
```

| Layer | Package | Role |
|-------|---------|------|
| HTTP validation | `gemvc/helper` | `TypeChecker::check('decimal')` |
| Migrations | `TableGenerator` | `decimal` → `DECIMAL(10,2)` |
| SELECT hydrate | `PropertyCaster` | Returns decimal as **string** |
| Request | `decimalValuePost/Get`, schema fix | Zero values (`"0.00"`) allowed for required decimals |

---

## PostgreSQL and SQLite support

`gemvc/library` now works end-to-end (project scaffolding + CLI connections + migrations) against **MySQL**, **PostgreSQL**, and **SQLite** — not just MySQL.

### 1. Pick a database at `gemvc init`

```bash
# Interactive menu (asks after webserver selection)
gemvc init

# Or non-interactive flags
gemvc init --swoole --db=postgres --non-interactive
gemvc init --apache --sqlite --non-interactive
gemvc init --nginx --mysql --non-interactive   # default, unchanged behavior
```

- Generates a correctly configured `.env` (`DB_DRIVER`, `DB_PORT`, `DB_USER`, `DB_CHARSET` set per engine; SQLite gets a `database/` folder + `.gitignore` entry instead of host/port/user)
- Docker Compose service selection is driver-aware: `postgres:16-alpine` + `pgadmin` for Postgres, no DB container at all for SQLite (embedded file, nothing to run)
- Omitting `--db`/the menu still defaults to `mysql` — **zero behavior change** for existing scripts/CI

### 2. `db:migrate` now generates correct DDL for all three engines

A new SQL dialect abstraction (`Gemvc\Database\Dialect\SqlDialectInterface`, with `MysqlDialect`/`PostgresDialect`/`SqliteDialect` implementations, auto-selected via `DialectResolver::resolve($pdo)` from the live PDO driver) replaced the MySQL-only inline SQL previously hardcoded in `TableGenerator` and `SchemaGenerator`. No code changes needed in your `Table` classes — `$_type_map`, `defineSchema()`, and `db:migrate` work exactly as before, just against whichever `DB_DRIVER` your `.env` specifies.

```bash
gemvc db:migrate UserTable            # works against mysql, pgsql, or sqlite automatically
gemvc db:migrate UserTable --sync-schema
```

**Known limitations** (documented, not silently broken — the CLI reports a clear skip message instead of emitting invalid SQL):
- SQLite's `ALTER TABLE` cannot change an existing column's type/nullability/default, or drop a primary key, without a full table rebuild — those specific operations are skipped with a warning; adding/removing whole columns, new tables, and indexes all work normally.
- No `FULLTEXT INDEX` equivalent for PostgreSQL/SQLite in this pass (MySQL unaffected).

### Composer

```json
"require": {
    "gemvc/connection-pdo": "^1.1"
}
```

`gemvc/connection-pdo` **^1.1** already produces correct Postgres/SQLite connections for the runtime/web path (driven by `DB_DRIVER`) — this release brings the **CLI** (`DbConnect`, `db:migrate`) up to the same level.

---

## What stays in `gemvc/library`

- `gemvc init` / webserver setup (`InitProject`, `InitApache`, `InitSwoole`, `InitNginx`)
- `db:migrate`, `DbConnect`
- `bin/gemvc` entry point

## Moved to `gemvc/cli-dev` (install with `--dev`)

- `create:*`, `admin:*`
- `db:init`, `db:list`, `db:describe`, `db:drop`, `db:unique`
- `OptionalToolsInstaller` (PHPStan/PHPUnit prompts during `init` when cli-dev is present)
- Codegen templates (`templates/cli/`)

---

## Composer

```json
"require": {
    "gemvc/helper": "^1.1",
    "gemvc/connection-pdo": "^1.1"
},
"suggest": {
    "gemvc/cli-dev": "Development CLI commands — composer require --dev gemvc/cli-dev"
}
```

Library does **not** hard-require `gemvc/cli-dev` (no Composer cycle).

---

## Migration

```bash
composer update gemvc/library
composer require --dev gemvc/cli-dev:^1.1
```

Requires **`gemvc/helper` ^1.1** and **`gemvc/connection-pdo` ^1.1** (both installed automatically). For decimal columns use `string` properties and `'decimal'` in `$_type_map`. Existing MySQL projects need no changes — `DB_DRIVER` defaults to `mysql` when unset.

Production (`composer install --no-dev`): `init` and `db:migrate` still work; dev commands omitted.

**Breaking**: None for production-only installs. Dev workflows need `gemvc/cli-dev` added once.

---

## Version 5.8.1 - Extract helper utilities to `gemvc/helper`

**Release Date**: 04.juni.2026  
**Type**: Patch Release (Backward Compatible)  
**Tag**: `5.8.1`

---

## Overview

Helper classes are now a separate bundled package [`gemvc/helper`](https://github.com/gemvc/helper) **1.0.0**, following the same pattern as `gemvc/cli-base`. The `Gemvc\Helper\` namespace and public API are unchanged.

---

## Changes

### Composer

- Added required dependency: `"gemvc/helper": "^1.0"`
- Removed `src/helper/` from the library repository
- Removed `Gemvc\Helper\` PSR-4 autoload entry (provided by `gemvc/helper`)

### `ProjectHelper`

- `getLibrarySystemPagesPath()` in `gemvc/helper` resolves `gemvc/library` via `InstalledVersions` (required when helper lives in `vendor/gemvc/helper`)

### Tests

- Helper unit/integration tests moved to the `gemvc/helper` package repository

---

## Benefits

- **Smaller library core** — helper utilities versioned independently
- **No app code changes** — `use Gemvc\Helper\...` imports unchanged
- **Future helper cleanup** (TraceKit legacy removal, etc.) ships in `gemvc/helper` only

---

## Migration Guide

### From 5.8.0 to 5.8.1

```bash
composer update gemvc/library
```

`gemvc/helper` is installed automatically. Do **not** `composer require gemvc/helper` separately unless you maintain a fork.

**Breaking Changes**: None for documented `Gemvc\Helper\` usage. Undocumented direct reliance on `src/helper/` file paths in the monorepo will break — use the Composer package instead.

---

## Version 5.8.0 - Table fluent API: `whereIn` and `whereNotIn`

**Release Date**: 04.juni.2026  
**Type**: Minor Release (Backward Compatible)  
**Tag**: `5.8.0`

---

## Overview

This release adds **`whereIn()`** and **`whereNotIn()`** to the `Table` fluent query builder, matching capabilities already available on `Gemvc\Database\Query\WhereTrait` (Select/Update/Delete query objects).

---

## Changes

### `Gemvc\Database\Table`

- **`whereIn(string $column, array $values): self`** — bound `IN (...)` clause; empty `$values` adds no condition.
- **`whereNotIn(string $column, array $values): self`** — bound `NOT IN (...)` clause; same empty-array behavior.
- Parameter names use `str_replace('.', '_', $column)` for qualified columns (e.g. `users.role_id`).
- Suffix from `_arr_where` count avoids bind collisions when chaining multiple IN/NOT IN clauses.

### Documentation

- Updated `AI_API_REFERENCE.md`, `AI_CONTEXT.md`, `GEMVC_PHPDOC_REFERENCE.php`, and `gemvc-api-reference.jsonc`.

---

## Benefits

- **Parity** between `Table` fluent selects and standalone QueryBuilder
- **Prepared statements** for all IN list values (no string concatenation of user data)
- **Predictable chaining** with existing `whereEqual`, `whereLike`, joins, etc.

---

## Migration Guide

### From 5.7.1 to 5.8.0

This release is **fully backward compatible**.

**Example:**

```php
$rows = $this->select()
    ->whereIn('status', ['active', 'pending'])
    ->whereNotIn('id', [10, 20, 30])
    ->run();
```

**Breaking Changes**: None

---

## Version 5.7.1 - TableGenerator type mapping accuracy improvements

**Release Date**: 30.mai.2026  
**Type**: Patch Release (Backward Compatible)  
**Tag**: `5.7.1`

---

## Overview

This patch release improves SQL type generation accuracy in `TableGenerator` by correctly handling nullable mapped PHP types and by preventing unintended `_id` coercion for non-integer IDs.

---

## Changes

### `TableGenerator::mapTypeToSqlType()`

- Nullable mapped types now normalize before matching (e.g., `?string` -> `string`, `?int` -> `int`).
- `_id` suffix columns are forced to `INT(11)` **only** when the PHP/base type is `int` or `integer`.
- Non-integer `_id` fields (e.g., UUID/external identifiers) preserve their declared string mapping.

---

## Benefits

- **Correct schema mapping for nullable types** (`?string` no longer falls back to `TEXT`)
- **Safer data integrity for non-integer IDs** (no unintended cast to `INT`)
- **Backward-compatible behavior for classic integer foreign keys**

---

## Migration Guide

### From 5.7.0 to 5.7.1

This release is **fully backward compatible**.

**What you should do:**
- Run `composer update` to pull `gemvc/library` 5.7.1.
- Re-run table generation/migrations if you rely on nullable mapped types or string-based `_id` columns.

**Breaking Changes**: None

---

## Version 5.7.0 - CLI foundation extracted to `gemvc/cli-base`

**Release Date**: 18.05.2026  
**Type**: Minor Release (Backward Compatible)  
**Tag**: `5.7.0`

---

## Overview

This release moves shared CLI infrastructure into the Composer package **[`gemvc/cli-base`](https://github.com/gemvc/cli-base)** (^1.0.1). The framework library keeps framework-specific commands (`init`, `db:migrate`, Docker wizards, templates) while terminal I/O, filesystem helpers, and codegen abstract bases live in the dedicated package. (Later: most other `db:*` / `create:*` / `admin:*` commands moved to **`gemvc/cli-dev`**.)

**Install / upgrade:**

```bash
composer require gemvc/library:^5.7 --with-all-dependencies
```

---

## Changes

### New dependency: `gemvc/cli-base`

| In **cli-base** (`Gemvc\CLI\`) | Stays in **library** (`src/CLI/`) |
|-------------------------------|-----------------------------------|
| `Command`, `CliColor`, `CliLine` | `AbstractInit`, `InitProject`, `InitApache`, `InitSwoole`, … |
| `FileSystemManager` | `DockerComposeInit`, `DockerContainerBuilder` |
| `Commands\CliBoxShow` | All concrete `db:*`, `create:*`, admin commands |
| `Commands\AbstractBaseGenerator`, `AbstractBaseCrudGenerator` | `InstallationTest` (framework install smoke checks) |
| `InstallControl` (package install verification) | `templates/cli/`, `CommandCategories` |

### CLI output

- Colored output uses the **`CliColor` enum** (`write($message, CliColor::Blue)`), not string color names.
- **`CliBoxShow`** / **`CliLine`** used for boxed output (e.g. `db:describe`, init wizards).
- Blue accents instead of cyan for reliable rendering on macOS Terminal.

### PHPStan (library repo)

- Removed `phpstan-tests.neon`; analysis targets **`src/`** only via `phpstan.neon`.
- Added Composer script: **`composer phpstan`**.

### Packaging (`cli-base` 1.0.1)

- **`.gitattributes` `export-ignore`** — `tests/` and dev files are no longer shipped in Composer installs of `gemvc/cli-base`.

---

## Benefits

- **Smaller, clearer CLI layer** in the main library
- **Reusable CLI foundation** for future GEMVC packages
- **Dedicated tests and docs** in `gemvc/cli-base` (`AI-Assistant.md`, PHPUnit)
- **Same `gemvc` binary and commands** for end users

---

## Migration Guide

### From 5.6.7 to 5.7.0

This release is **backward compatible** for application code (`app/api`, `app/controller`, etc.).

**What changed:**
- Shared CLI classes now come from **`gemvc/cli-base`** (Composer dependency).
- Duplicate copies removed from `src/CLI/` in the library.
- CLI colors use **`CliColor` enum** in `write()` (not string color names).

**What you should do:**
- Run `composer update` to pull `gemvc/library` 5.7.0 and `gemvc/cli-base` ^1.0.1.
- **Custom CLI commands:** extend `Gemvc\CLI\Command`; use `CliColor`, not `'green'` / `'cyan'` strings.
- **AI assistants:** `vendor/gemvc/cli-base/AI-Assistant.md` + [cli.md](../guides/cli.md).

**Breaking Changes**: None for `app/` code. Internal library CLI duplicates removed (provided by vendor).

**Requires:** `gemvc/cli-base` ^1.0.1

**Minimum PHP Version**: 8.2+

---

## Version 5.6.7 - PHP 8.5 Compatibility & CLI Terminal Colors

**Full Changelog (5.6.6…5.6.7)**: https://github.com/gemvc/gemvc/compare/5.6.6...5.6.7

**Release Date**: 2026-05-17  
**Type**: Patch Release (Backward Compatible)

---

## Overview

This patch release removes PHP 8.5 deprecation warnings for MySQL PDO init-command attributes and improves CLI colored output on macOS Terminal by using blue instead of cyan. No API or configuration changes are required.

---

## Changes

### PHP 8.5 – PDO MySQL init command attribute

- **Deprecation fix**: Driver-specific `PDO::MYSQL_ATTR_INIT_COMMAND` is deprecated in PHP 8.5 in favor of `Pdo\Mysql::ATTR_INIT_COMMAND`.
- **Implementation**: Use `Pdo\Mysql::ATTR_INIT_COMMAND` when running on PHP 8.5+ and the class exists; otherwise fall back to `PDO::MYSQL_ATTR_INIT_COMMAND`.
- **Locations**:
  - `src/CLI/commands/DbConnect.php` – `connect()`, `connectAsRoot()` (and duplicate under `commands/commands/`)
  - `src/core/Developer/DeveloperTable.php` – root connection for `CREATE DATABASE`

### CLI – Terminal colors (macOS / cross-platform)

- **Problem**: macOS Terminal does not render cyan ANSI codes reliably; prompts and `db:describe` table borders could appear wrong or invisible.
- **Solution**: Use blue (`\033[34m` / `\033[1;34m`) instead of cyan across CLI output.
- **`Command.php`**: `write()` supports `blue`; `cyan` is an alias mapping to the same blue code for backward compatibility.
- **Updated commands**: Init wizards, Docker setup, `db:describe`, `db:list`, and related duplicate command files.

---

## Benefits

- **PHP 8.5 ready** – No deprecation noise from CLI or Developer database setup
- **Better CLI UX on Mac** – Readable colors on macOS Terminal, Windows, and Linux
- **Backward compatible** – PHP 8.2–8.4 unchanged; no migration steps

---

## Migration Guide

### From 5.6.6 to 5.6.7

This release is **fully backward compatible**. No action required.

**What Changed**:
- PDO MySQL connection options in CLI `DbConnect` and `DeveloperTable`
- CLI ANSI accent color from cyan to blue

**Breaking Changes**: None

**Minimum PHP Version**: 8.2+  
**Recommended PHP Version**: 8.4+ (8.5 supported)

For detailed changes, see [CHANGELOG.md](CHANGELOG.md).

---

## Version 5.6.6 - Security Hardening & Path Normalization

**Release Date**: 2026-02-18  
**Type**: Patch Release (Backward Compatible)

---

## Overview

This patch release hardens the framework's security by implementing strict path normalization in `SecurityManager` to prevent access rule bypasses. It also improves input sanitization and request body handling in `ApacheRequest` (fixing empty body issues with PUT/PATCH) and sanitizes request URIs in `SwooleRequest`.

---

## Security & Changes

### SecurityManager – Path Normalization
- **Path access rules enforcement**: 
  - Normalizes request paths before checking blocked paths/extensions.
  - Collapses multiple slashes (e.g. `//app` → `/app`).
  - Decodes URL-encoded segments once (e.g. `%2fapp`, `%2e%2e`) before comparison.
  - Resolves `.` and `..` segments to prevent path traversal (e.g. `/api/../app` → `/app`).
  - **Benefit**: Prevents bypassing security rules via obfuscated paths.
  - Location: `src/core/SecurityManager.php`

### ApacheRequest – Input Hardening
- **Stream Handling**: Reads `php://input` once per request and reuses it for JSON POST, PUT, and PATCH.
  - Fixes issues where PUT/PATCH streams could be empty if read multiple times.
- **Sanitization**:
  - `sanitizeInput()` returns empty string instead of `false` when filter fails.
  - `sanitizeRequestURI()` uses the filtered URL result when valid.
  - `sanitizeQueryString()` uses empty string of `false` on failure.
  - **Recursive Sanitization**: deeply nested array values in POST, GET, PUT, PATCH are fully sanitized.
  - Location: `src/http/ApacheRequest.php`

### SwooleRequest – URI Sanitization
- **Sanitization**: `sanitizeRequestURI()` returns the filtered URL when valid instead of the original URI.
- Location: `src/http/SwooleRequest.php`

---

## Benefits

- **Stronger Security**: Path normalization prevents common bypass techniques (double slashes, encoding, traversal).
- **Reliability**: PUT/PATCH bodies are correctly parsed on Apache.
- **Safety**: Fail-safe defaults (empty strings) when sanitization filters fail.
- **XSS Prevention**: Deep recursive sanitization for all input arrays.

---

## Migration Guide

### From 5.6.5 to 5.6.6

This release is **fully backward compatible**. No action required.

**What Changed**:
- Security hardening in `SecurityManager`, `ApacheRequest`, and `SwooleRequest`.

**Breaking Changes**: None

---

## Version 5.6.5 - Hot Reload & ProjectHelper Refactor (Core DRY)

**Release Date**: 2026-02-09  
**Type**: Patch Release (Backward Compatible)

---

## Overview

This patch release centralizes paths and environment handling via `ProjectHelper` across the library core (DRY), improves hot reload so it watches only the app directory and runs with a 5-second interval in dev, and disables OPcache in development so file changes take effect without restart (Apache/Nginx and OpenSwoole). Documentation is updated to match.

---

## Changes

### Core – ProjectHelper (DRY)

- **Paths** – Bootstrap, SwooleBootstrap, DeveloperController, DeveloperModel, DeveloperTable, ApmModel now use:
  - `ProjectHelper::appDir()` for API service path, web 404 path, app/api, app/table
  - `ProjectHelper::getLibrarySystemPagesPath()` for system pages (e.g. developer UI templates)
- **Environment** – SwooleServerConfig, GemvcErrorHandler, DeveloperController, DeveloperModel, GemvcAssistantModel, ApmModel now use:
  - `ProjectHelper::isDevEnvironment()` for dev checks
  - `ProjectHelper::getAppEnv()` for `APP_ENV` (e.g. developer info, APM)
  - `ProjectHelper::getBaseUrl()` / `getApiBaseUrl()` for base URL and API base URL
- **ApmModel** – Single constant `APM_NOT_ENABLED_MESSAGE` for the “APM not enabled…” message (DRY).

### HotReloadManager

- **Scope** – Watches **app directory only** via `ProjectHelper::appDir()` (no longer watches `vendor/gemvc/library/src`).
- **When** – Starts only when `ProjectHelper::isDevEnvironment()` is true.
- **Interval** – Check interval reduced from 15 seconds to **5 seconds**.

### ProjectHelper – OPcache in dev

- **New method** – `ProjectHelper::disableOpcacheIfDev()`:
  - No-op when not in dev.
  - In dev: calls `opcache_reset()` and `opcache_disable()` when available (with `@` to avoid notices if OPcache is not loaded).
- **Bootstrap** – `Bootstrap::__construct()` calls `disableOpcacheIfDev()` early so each request in dev runs without OPcache.
- **OpenSwoole** – In `workerStart`, when in dev, each worker calls `disableOpcacheIfDev()` so file changes are picked up without restart.

---

## Documentation

- **CHANGELOG.md** – Added [5.6.5] entry for core DRY, hot reload, and OPcache changes.
- **ARCHITECTURE.md** – Updated `HotReloadManager` and `ProjectHelper` descriptions to reflect app-only watch, 5s interval, and `disableOpcacheIfDev()`.
- **CLI.md** – In ProjectHelper section, added “Also used by Core” and listed: `isDevEnvironment()`, `getAppEnv()`, `getBaseUrl()`, `getApiBaseUrl()`, `getLibrarySystemPagesPath()`, `disableOpcacheIfDev()`.

---

## Benefits

- **Single source of truth** – Paths and env in core come from `ProjectHelper` only.
- **Faster dev cycle** – Hot reload watches app code only; 5s interval.
- **No restart in dev** – OPcache disabled in dev (Bootstrap + OpenSwoole workers) so edits take effect immediately.
- **Backward compatible** – No API or behavior change for existing apps.

---

## Security

- No security vulnerabilities reported in this release.
- All existing security features maintained (90% automatic security).

---

## Migration Guide

### From 5.6.4 to 5.6.5

This release is **fully backward compatible**. No action required.

**What changed**:
- Core uses `ProjectHelper` for paths and env; hot reload is app-only with 5s interval; OPcache is disabled in dev.
- Docs (CHANGELOG, ARCHITECTURE, CLI) updated to match.

**Breaking changes**: None

---

## Version 5.6.3 - Dotenv Overload for Docker Compatibility

**Release Date**: 2026-01-29  
**Type**: Patch Release (Backward Compatible)

---

## Overview

This patch release fixes environment variable loading so that applications work correctly in Dockerized environments. We changed `Dotenv::load()` to `Dotenv::overload()` in the Apache entrypoint and in `ProjectHelper::loadEnv()`, so that `.env` values can override existing environment variables (e.g. set by the container). This ensures consistent behavior when the same code runs in Docker and on a host.

---

## Changes

### Apache Entrypoint (index.php)

- **Updated Dotenv usage** - `$dotenv->load()` → `$dotenv->overload()`
  - File copied to application root; now uses `overload()` for Docker compatibility
  - Location: `src/startup/apache/index.php`

### ProjectHelper::loadEnv()

- **Updated Dotenv usage** - `$dotenv->load()` → `$dotenv->overload()` for both root and app `.env`
  - Root `.env`: `$dotenv->overload($rootEnvFile)`
  - App `.env`: `$dotenv->overload($appEnvFile)`
  - Location: `src/helper/ProjectHelper.php` (lines 41–52)

---

## Benefits

- **Docker compatibility** - `.env` can override container-provided environment variables when needed
- **Consistent behavior** - Same loading semantics in Apache entrypoint and `ProjectHelper`
- **No breaking change** - Existing apps without pre-set env vars behave as before

---

## Security

- No security vulnerabilities reported in this release
- All existing security features maintained (90% automatic security)

---

## Migration Guide

### From 5.6.2 to 5.6.3

This release is **fully backward compatible**. No action required.

**What Changed**:
- Apache `index.php` and `ProjectHelper::loadEnv()` now use `Dotenv::overload()` instead of `load()`
- Improves behavior in Dockerized deployments

**Breaking Changes**: None

---

## Version 5.6.2 - APM Assignment API Improvement

**Release Date**: 2026-01-27  
**Type**: Patch Release (Backward Compatible)

---

## Overview

This patch release introduces a cleaner, more precise API for setting APM instances on the Request object. We've added a dedicated `setApm()` method to the Request class and updated both Bootstrap classes to use this new method instead of direct property assignment. This improvement provides better type safety, cleaner code, and a more maintainable codebase.

---

## Added

### Request::setApm() Method

- **New Helper Method** - `setApm(\Gemvc\Core\Apm\ApmInterface $apm): void`
  - Provides a type-safe, explicit way to set APM instance on Request object
  - Replaces direct property assignment (`$request->apm = $apm`) with method call
  - Centralizes APM assignment logic in one place
  - Better for developers who want to set APM in other classes
  - Location: `src/http/Request.php`

**Usage Example:**
```php
// Before (still works, but less precise)
$request->apm = $apmInstance;

// Now (recommended, cleaner and more precise)
$request->setApm($apmInstance);
```

---

## Changes

### Bootstrap Classes Refactoring

#### Bootstrap.php
- **Updated `initializeApm()`** - Now uses `Request::setApm()` method
  - Changed from: `$this->request->apm = $this->apm;`
  - Changed to: `$this->request->setApm($this->apm);`
- **Updated `recordExceptionInApm()`** - Fallback code also uses `setApm()`
  - Changed from: `$this->request->apm = $apm;`
  - Changed to: `$this->request->setApm($apm);`
- Location: `src/core/Bootstrap.php`

#### SwooleBootstrap.php
- **Updated `initializeApm()`** - Now uses `Request::setApm()` method
  - Changed from: `$this->request->apm = $this->apm;`
  - Changed to: `$this->request->setApm($this->apm);`
- Location: `src/core/SwooleBootstrap.php`

---

## Benefits

- **Cleaner API** - Explicit method call instead of property assignment
- **Better Type Safety** - Method signature enforces `ApmInterface` type
- **Centralized Logic** - All APM assignment goes through one method
- **More Maintainable** - Easier to modify APM assignment behavior in the future
- **Consistent Pattern** - Both Bootstrap classes use the same approach
- **Developer-Friendly** - More precise and better for use in other classes

---

## Security

- **No security vulnerabilities** reported in this release
- All existing security features maintained (90% automatic security)

---

## Configuration

No configuration changes required. All improvements are automatic and backward compatible.

**For Developers:**
- You can now use `$request->setApm($apm)` instead of `$request->apm = $apm`
- Direct property assignment (`$request->apm = $apm`) still works for backward compatibility
- The new method is recommended for cleaner, more type-safe code

---

## Performance

- No performance impact from these changes
- Method call overhead is negligible
- Same functionality with cleaner code

---

## Migration Guide

### From 5.6.1 to 5.6.2

This release is **fully backward compatible**. No action required.

**What Changed**:
- Added `Request::setApm()` method for cleaner APM assignment
- Updated Bootstrap and SwooleBootstrap to use the new method
- Direct property assignment still works (backward compatible)

**Benefits**:
- Cleaner API for APM assignment
- Better type safety
- More maintainable codebase
- Consistent pattern across framework

**Action Required**:
- **None** - automatic upgrade recommended
- Optional: Update custom code to use `$request->setApm($apm)` instead of direct assignment
- Direct property assignment continues to work for backward compatibility

**Breaking Changes**:
- None - 100% backward compatible

---

## Acknowledgments

Thank you to the community for maintaining high code quality standards.

---

## Full Changelog

For detailed changes, see [CHANGELOG.md](CHANGELOG.md).

---

## Links

- **Documentation**: https://gemvc.de
- **GitHub**: https://github.com/gemvc/gemvc
- **Issues**: https://github.com/gemvc/gemvc/issues

---

**Upgrade Command**:
```bash
composer update gemvc/library
```

**Breaking Changes**: None  
**Deprecations**: None  
**Minimum PHP Version**: 8.2+  
**Recommended PHP Version**: 8.4+

---

**Full Changelog**: https://github.com/gemvc/gemvc/compare/5.6.0...5.6.1
## Version 5.6.1 - PHPStan Level 9 Compliance Fixes

**Release Date**: 2026-01-26  
**Type**: Patch Release (Backward Compatible)

---

## Overview

This patch release focuses on resolving all PHPStan Level 9 static analysis errors across the framework. We've fixed type safety issues, removed unused properties, and improved method signatures to ensure full compliance with the highest static analysis level. All changes are backward compatible and require no code modifications.

---

## Bug Fixes

### PHPStan Level 9 Compliance

#### AsyncApiCall.php
- **Removed unused property** - Deleted `$responseCallbacks` property that was never read
- **Fixed return type** - Updated `getInternalClient()` to properly exclude null from return type
- **Removed unnecessary checks** - Eliminated redundant `method_exists()` calls for methods guaranteed to exist

#### ApiCall.php
- **Removed unused properties** - Deleted `$rawBody` and `$formFields` properties that were never read
- **Fixed return type** - Enhanced `getInternalClient()` with proper PHPStan type assertion

#### Controller.php
- **Fixed method signature conflict** - Updated `recordApmException()` to support both:
  - Single-parameter call: `recordApmException($exception)` (backward compatible)
  - Two-parameter call: `recordApmException($spanData, $exception)` (for trait usage)
- **Resolves PHPStan error** - "Method invoked with 2 parameters, 1 required"

#### ApmModel.php
- **Fixed mixed type access** - Added proper type checks (`is_array()`, `is_string()`) before array offset access
- **Fixed strlen() with mixed** - Ensured string type before calling `strlen()`
- **Added PHPStan ignore** - Valid dead catch warning (constructor can throw even after `class_exists()` check)

---

## Changes

### Type Safety Improvements
- Enhanced null handling in lazy-loaded client instances
- Improved type assertions for PHPStan Level 9 compliance
- Cleaner codebase with removed unused properties

---

## Security

- **No security vulnerabilities** reported in this release
- All existing security features maintained (90% automatic security)

---

## Configuration

No configuration changes required. All improvements are automatic and backward compatible.

---

## Performance

- No performance impact from these changes
- Code cleanup may provide minor memory savings (removed unused properties)

---

## Migration Guide

### From 5.6.0 to 5.6.1

This release is **fully backward compatible**. No action required.

**What Changed**:
- PHPStan Level 9 compliance fixes
- Removed unused properties
- Fixed method signature conflicts
- Enhanced type safety

**Benefits**:
- Full PHPStan Level 9 compliance
- Cleaner codebase
- Better type safety
- No breaking changes

**Action Required**:
- **None** - automatic upgrade recommended
- Run `composer update gemvc/library` to get the new version
- All existing code continues to work without modification

**Breaking Changes**:
- None - 100% backward compatible

---

## Acknowledgments

Thank you to the community for maintaining high code quality standards with PHPStan Level 9.

---

## Full Changelog

For detailed changes, see [CHANGELOG.md](CHANGELOG.md).

---

## Links

- **Documentation**: https://gemvc.de
- **GitHub**: https://github.com/gemvc/gemvc
- **Issues**: https://github.com/gemvc/gemvc/issues

---

**Upgrade Command**:
```bash
composer update gemvc/library
```

**Breaking Changes**: None  
**Deprecations**: None  
**Minimum PHP Version**: 8.2+  
**Recommended PHP Version**: 8.4+

---

**Full Changelog**: https://github.com/gemvc/gemvc/compare/5.5.0...5.6.0
## Version 5.6.0 - Core APM Architecture Unification & DX Improvements

**Release Date**: 2026-01-22  
**Type**: Minor Release (Backward Compatible)

---

## Overview

This release focuses on standardizing the **Application Performance Monitoring (APM)** architecture across the framework core. We have unified the tracing logic using a centralized `ApmTracingTrait`, reducing code duplication and ensuring consistent behavior across `ApiService`, `Controller`, and `UniversalQueryExecuter`.

Additionally, we introduced **Magic Properties** in `ApiService` for a significantly improved Developer Experience (DX) when calling controllers.

---

## Added

### Magic Controller Access (DX Improvement)

- **Fluent Controller Access** - Access controllers as properties in `ApiService`
  - Syntax: `$this->UserController->method()`
  - Replaces verbose: `$this->callController(new UserController($this->request))->method()`
  - **Automatic Tracing**: The magic wrapper automatically handles APM tracing for the controller call
  - **Type Safety**: Includes `@property` annotations for IDE autocompletion
  - Location: `src/core/ApiService.php`

### Unified APM Architecture

- **ApmTracingTrait** - Centralized APM logic
  - Provides unified `startApmSpan`, `endApmSpan`, `traceApm`, and `recordApmException` methods
  - Adopted by `ApiService`, `Controller`, and `UniversalQueryExecuter`
  - Ensures consistent span attributes and error handling
  - Location: `src/core/Apm/ApmTracingTrait.php`

---

## Changes

### Controller Layer Refactoring

- **Refactored `Controller.php`** - Now uses `ApmTracingTrait`
  - Removed duplicate `getApm()` logic
  - Removed dead code (`getControllerName`)
  - Aliased legacy `startTraceSpan` methods for backward compatibility
  - Location: `src/core/Controller.php`

### Database Layer Refactoring

- **Refactored `UniversalQueryExecuter.php`** - Now uses `ApmTracingTrait`
  - Replaced manual APM environment checks with centralized logic
  - **Context Propagation**: Renamed internal property to `$_request` to avoid DB column conflicts while maintaining APM context
  - Removed redundant helper methods
  - Location: `src/database/UniversalQueryExecuter.php`

### Type Safety & Compliance

- **PHPStan Level 9** - `ApiService` checks
  - Added strict `instanceof Controller` checks in magic getter
  - Added proper type hinting for all dynamic properties

---

## Bug Fixes

- **Context Propagation Safety** - Fixed potential conflict in `UniversalQueryExecuter` where `$request` property could clash with database columns named "request". using `$_request` ensures safety.
- **Trace Continuity** - Ensured database traces are always correctly linked to the parent HTTP request trace via strict object propagation.

---

## Security

- **No security vulnerabilities** reported in this release
- All existing security features maintained

---

## Configuration

- **No configuration settings changed**
- APM behavior (enabled/disabled) is still controlled via `.env` variables (`APM_ENABLED`, etc.)

---

## Performance

- **Reduced Overhead** - Removed redundant method calls and checks in tracing logic
- **Optimized Tracing** - Centralized "should trace" checks are more efficient
- **Zero Impact** - Magic controller access uses lazy loading proxy with negligible overhead

---

## Migration Guide

### From 5.5.0 to 5.6.0

This release is **fully backward compatible**. No action required.

**Recommendation**:
- Update your `ApiService` code to use the new fluent syntax: `return $this->UserController->create();` for cleaner code.
- Old syntax `$this->callController(...)` continues to work perfectly.

---



## Version 5.5.0 - HTTP Client Package Integration with Environment Detection

**Release Date**: 2026-01-22  
**Type**: Minor Release (Backward Compatible)

---

## Overview

This release integrates the `gemvc/http-client` package into the framework core, providing automatic environment detection to select the optimal HTTP client implementation. `ApiCall` and `AsyncApiCall` classes now use the new package internally while maintaining 100% backward compatibility. The integration provides better error handling, improved performance in Swoole environments, and a cleaner codebase architecture.

---

## Added

### HTTP Client Package Integration

- **gemvc/http-client Package** - Now included as a required dependency
  - Provides `HttpClient` for synchronous requests (Apache/Nginx)
  - Provides `AsyncHttpClient` for asynchronous requests (Apache/Nginx)
  - Provides `SwooleHttpClient` for native Swoole coroutines (optimized)
  - Automatic environment detection via `WebserverDetector`
  - Enhanced error handling with exception classification
  - Better retry mechanisms and SSL support

### Automatic Environment Detection

- **AsyncApiCall Environment Detection** - Automatically selects optimal client
  - Uses `SwooleHttpClient` (native coroutines) when running in Swoole
  - Uses `AsyncHttpClient` (curl_multi) when running in Apache/Nginx
  - Zero configuration required - detection happens automatically
  - Performance optimized for each environment

---

## Changes

### ApiCall Class Refactoring

- **Internal Implementation** - Now uses `Gemvc\Http\Client\HttpClient` internally
  - All public methods delegate to internal client
  - Configuration automatically synced between wrapper and internal client
  - Response data automatically synced back to wrapper
  - All existing public properties and methods remain unchanged
  - Location: `src/http/ApiCall.php`

**Benefits:**
- Better error handling from package
- Improved retry mechanisms
- Cleaner codebase (delegation pattern)
- Future-proof (package can be updated independently)
- 100% backward compatible

### AsyncApiCall Class Refactoring

- **Internal Implementation** - Uses `AsyncHttpClient` or `SwooleHttpClient` based on environment
  - Automatic environment detection via `WebserverDetector::isSwoole()`
  - Swoole: Uses native coroutines for optimal performance
  - Apache/Nginx: Uses curl_multi for concurrent execution
  - All public methods delegate to internal client
  - Configuration automatically synced
  - Location: `src/http/AsyncApiCall.php`

**Benefits:**
- Automatic environment detection
- Optimized Swoole performance (native coroutines)
- Better error handling from package
- Cleaner codebase (delegation pattern)
- 100% backward compatible

### Dependencies

- **composer.json** - Added `gemvc/http-client` as required dependency
  - Version constraint: `^1.2`
  - Automatically installed with framework
  - No additional installation steps required

---

## Bug Fixes

- **No breaking changes** - All existing code continues to work without modification
- All 41 ApiCall tests passing
- All 149 AsyncApiCall tests passing
- No linting errors introduced

---

## Security

- **No security vulnerabilities** reported in this release
- All existing security features maintained (90% automatic security)
- HTTP client package uses same security mechanisms
- SSL/TLS support maintained and enhanced

---

## Configuration

No configuration changes required. All improvements are automatic and backward compatible.

**For Users:**
- No code changes needed - existing `ApiCall` and `AsyncApiCall` usage continues to work
- Environment detection happens automatically
- Swoole users automatically get optimized native coroutines
- Apache/Nginx users continue using curl_multi

**For Developers:**
- Package integration is transparent
- All existing APIs remain unchanged
- Can still use `ApiCall` and `AsyncApiCall` as before
- Internal implementation uses optimized package

---

## Performance

- **Swoole Optimization** - Native coroutines provide better performance in Swoole environment
- **No Performance Impact** - Backward compatible, same performance characteristics
- **Better Error Handling** - Improved retry mechanisms reduce failed requests
- **Cleaner Architecture** - Delegation pattern improves maintainability

---

## Migration Guide

### From 5.4.4 to 5.5.0

This release is **fully backward compatible**. No action required.

**What Changed**:
- `ApiCall` now uses `HttpClient` internally (transparent to users)
- `AsyncApiCall` now uses `AsyncHttpClient` or `SwooleHttpClient` with automatic detection
- `gemvc/http-client` package added as dependency

**Benefits**:
- Automatic environment detection for optimal performance
- Better error handling and retry mechanisms
- Cleaner codebase architecture
- Future-proof design (package updates independently)

**Action Required**:
- **None** - automatic upgrade recommended
- Run `composer update gemvc/library` to get the new version
- All existing code continues to work without modification

**Breaking Changes**:
- None - 100% backward compatible

---

## Acknowledgments

Thank you to the community for testing and feedback on the http-client package integration.

---

## Full Changelog

For detailed changes, see [CHANGELOG.md](CHANGELOG.md).

---

## Links

- **Documentation**: https://gemvc.de
- **GitHub**: https://github.com/gemvc/gemvc
- **Issues**: https://github.com/gemvc/gemvc/issues

---

**Upgrade Command**:
```bash
composer update gemvc/library
```

**Breaking Changes**: None  
**Deprecations**: None  
**Minimum PHP Version**: 8.2+  
**Recommended PHP Version**: 8.4+

---

## Version 5.4.4 - Installation Cleanup & Framework Services Refactoring

**Release Date**: 2026-01-15  
**Type**: Minor Release (Backward Compatible)

---

## Overview

This release significantly improves the initial project structure by moving framework-specific services from user projects into the core framework. The initial app is now much cleaner, containing only user-facing examples (User service) and thin API wrappers for framework services. All framework implementation details are now properly encapsulated in `src/core/`.

---

## Added

### Framework Services in Core

- **Apm Service** → `src/core/Apm/`
  - `ApmController.php` - APM testing and management
  - `ApmModel.php` - APM business logic
  - Moved from `init_example/controller/` and `init_example/model/`

- **GemvcAssistant Service** → `src/core/Assistant/`
  - `GemvcAssistantController.php` - Developer tools orchestration
  - `GemvcAssistantModel.php` - Assistant business logic
  - Moved from `init_example/controller/` and `init_example/model/`

- **Developer Service** → `src/core/Developer/`
  - `DeveloperController.php` - Developer welcome page and tools
  - `DeveloperModel.php` - Developer data logic
  - `DeveloperTable.php` - Developer database operations
  - Moved from `init_example/controller/`, `init_example/model/`, and `init_example/table/`

- **GemvcMonitoring Service** → `src/core/Monitoring/`
  - `GemvcMonitoringController.php` - Server monitoring orchestration
  - `GemvcMonitoringModel.php` - Monitoring business logic
  - Moved from `init_example/controller/` and `init_example/model/`

---

## Changes

### Initial Project Structure

**Before (5.4.3):**
```
app/
├── api/
│   ├── User.php
│   ├── Apm.php
│   ├── GemvcAssistant.php
│   └── GemvcMonitoring.php
├── controller/
│   ├── UserController.php
│   ├── IndexController.php
│   ├── ApmController.php          # Framework code in user project
│   ├── GemvcAssistantController.php  # Framework code in user project
│   ├── GemvcMonitoringController.php # Framework code in user project
│   └── DeveloperController.php    # Framework code in user project
├── model/
│   ├── UserModel.php
│   ├── ApmModel.php               # Framework code in user project
│   ├── GemvcAssistantModel.php    # Framework code in user project
│   ├── GemvcMonitoringModel.php   # Framework code in user project
│   └── DeveloperModel.php        # Framework code in user project
└── table/
    ├── UserTable.php
    └── DeveloperTable.php         # Framework code in user project
```

**After (5.4.4):**
```
app/
├── api/
│   ├── User.php                   # Full example (CRUD)
│   ├── Apm.php                    # Thin wrapper → core
│   ├── GemvcAssistant.php         # Thin wrapper → core
│   └── GemvcMonitoring.php        # Thin wrapper → core
├── controller/
│   ├── UserController.php         # Full example
│   └── IndexController.php        # Index controller
├── model/
│   └── UserModel.php              # Full example
└── table/
    └── UserTable.php              # Full example

src/core/                           # Framework services
├── Apm/
│   ├── ApmController.php
│   └── ApmModel.php
├── Assistant/
│   ├── GemvcAssistantController.php
│   └── GemvcAssistantModel.php
├── Developer/
│   ├── DeveloperController.php
│   ├── DeveloperModel.php
│   └── DeveloperTable.php
└── Monitoring/
    ├── GemvcMonitoringController.php
    └── GemvcMonitoringModel.php
```

### API Wrappers

All framework service API files (`Apm.php`, `GemvcAssistant.php`, `GemvcMonitoring.php`) now delegate to core controllers:

```php
// Example: app/api/Apm.php
public function test(): JsonResponse
{
    return (new ApmController($this->request))->test();
}
```

**Benefits:**
- Cleaner initial app - users see only User service as complete example
- Framework services hidden - implementation details in core, not copied to user projects
- Better separation - framework code in `src/core/`, user examples in `app/`
- Easier maintenance - framework services updated in one place
- Focused learning - users see one complete example instead of multiple services

---

## Bug Fixes

- **No breaking changes** - All API endpoints remain functional
- Framework services continue to work exactly as before
- API wrappers maintain backward compatibility

---

## Security

- **No security vulnerabilities** reported in this release
- All existing security features maintained
- Framework services maintain same security standards

---

## Configuration

No configuration changes required. All improvements are automatic and backward compatible.

**For New Projects:**
- Run `gemvc init` to get the new cleaner structure
- User service example remains unchanged
- Framework services work automatically via API wrappers

**For Existing Projects:**
- No changes needed - existing projects continue to work
- Framework services can be manually moved to core if desired
- API endpoints remain unchanged

---

## Migration Guide

### From 5.4.3 to 5.4.4

**No migration required!** This is a backward-compatible change. Existing projects continue to work without modification.

**Optional Cleanup (for existing projects):**
If you want to clean up your existing project structure:

1. **Framework services are now in core** - You can delete these from your `app/` directory:
   - `app/controller/ApmController.php`
   - `app/controller/GemvcAssistantController.php`
   - `app/controller/GemvcMonitoringController.php`
   - `app/controller/DeveloperController.php`
   - `app/model/ApmModel.php`
   - `app/model/GemvcAssistantModel.php`
   - `app/model/GemvcMonitoringModel.php`
   - `app/model/DeveloperModel.php`
   - `app/table/DeveloperTable.php`

2. **API wrappers remain** - Keep these files (they delegate to core):
   - `app/api/Apm.php`
   - `app/api/GemvcAssistant.php`
   - `app/api/GemvcMonitoring.php`

3. **Update imports** - API files automatically use core controllers, no changes needed.

---

## Version 5.4.3 - APM Batch Sending Implementation

**Release Date**: 2026-01-14  
**Type**: Patch Release (Backward Compatible)

---

## Overview

This patch release implements a reliable batch sending mechanism for APM traces, replacing the previous asynchronous API call approach with a time-based batch system. The new implementation uses synchronous `ApiCall()` with automatic batch sending every 5 seconds, significantly improving APM trace delivery reliability. All changes are backward compatible and require no code modifications.

---

## Added

### APM Batch Sending Mechanism

- **Time-based batch sending** - APM traces are now collected and sent in batches every 5 seconds
  - Replaces `AsyncApiCall` with synchronous `ApiCall()` for better reliability
  - Automatic batch queue management
  - Shutdown handler ensures all traces are sent on application termination
  - Significantly improved trace delivery reliability
  - Location: `gemvc/apm-tracekit` package (v2.0+)

**Benefits:**
- More reliable trace delivery compared to async approach
- Automatic batching reduces API call overhead
- Shutdown handler ensures no traces are lost
- Better error handling and retry mechanisms

---

## Changes

### Bootstrap.php

- **APM flush before response** - Added `apm->flush()` call before `die()` statement
  - Ensures traces are added to batch queue before response is sent
  - Captures HTTP response code for APM tracing
  - Stores response code in `Request::$_http_response_code` property
  - Location: `src/core/Bootstrap.php`

- **Error handling APM flush** - Added APM flush in error handling path
  - Ensures traces are sent even when errors occur
  - Maintains trace visibility for debugging

### OpenSwooleServer.php

- **APM flush after response** - Added `apm->flush()` call after response is sent
  - Captures HTTP response code before sending response (Swoole limitation)
  - Stores response code in `Request::$_http_response_code` property
  - Ensures traces are added to batch queue after response
  - Location: `src/core/OpenSwooleServer.php`

**Technical Note:**
In Swoole environment, `http_response_code()` cannot be reliably called after headers are sent. The solution captures the response code before sending and stores it in `Request::$_http_response_code` for APM access.

### Request.php

- **HTTP response code property** - Added `$_http_response_code` property
  - Used to pass response code to APM `flush()` method
  - Required for Swoole environment where `http_response_code()` is unreliable
  - Location: `src/http/Request.php`

---

## Bug Fixes

### PHPStan Level 9 Compliance

- **Fixed PHPStan errors** - Resolved all static analysis errors
  - Removed unnecessary `@phpstan-ignore-next-line` comments
  - Fixed `DatabaseManagerFactory` PHPDoc type annotation
  - Simplified null checks in `OpenSwooleServer.php`
  - All files now pass PHPStan Level 9 analysis

---

## Security

- **No security vulnerabilities** reported in this release
- All existing security features maintained (90% automatic security)
- APM batch sending uses same security mechanisms as before

---

## Configuration

No configuration changes required. All improvements are automatic and backward compatible.

**For APM Users:**
- Batch sending is automatic with `gemvc/apm-tracekit` v2.0+
- No code changes needed
- Traces are automatically batched and sent every 5 seconds
- Shutdown handler ensures all traces are sent on application termination

---

## Performance

- **Improved APM reliability** - Batch sending reduces failed trace deliveries
- **Reduced API overhead** - Batching multiple traces in single requests
- **No performance impact** - Batch sending happens asynchronously after HTTP response
- **Better error handling** - Improved retry mechanisms for failed batches

---

## Migration Guide

### From 5.4.2 to 5.4.3

This release is **fully backward compatible**. No action required.

**What Changed**:
- APM trace delivery switched from async to batch sending mechanism
- Improved trace delivery reliability
- Better error handling for APM operations
- PHPStan Level 9 compliance fixes

**Benefits**:
- More reliable APM trace delivery
- Better error handling and retry mechanisms
- Cleaner codebase (PHPStan Level 9 compliant)
- No traces lost on application shutdown

**Action Required**:
- **None** - automatic upgrade recommended
- Update `gemvc/apm-tracekit` to `^2.0` if not already updated:
  ```bash
  composer update gemvc/apm-tracekit
  ```

**Breaking Changes**:
- None

---

## Acknowledgments

Thank you to the community for feedback on APM reliability improvements.

---

## Full Changelog

For detailed changes, see [CHANGELOG.md](CHANGELOG.md).

---

## Links

- **Documentation**: https://gemvc.de
- **GitHub**: https://github.com/gemvc/gemvc
- **Issues**: https://github.com/gemvc/gemvc/issues

---

**Upgrade Command**:
```bash
composer update gemvc/library
```

**Breaking Changes**: None  
**Deprecations**: None  
**Minimum PHP Version**: 8.2+  
**Recommended PHP Version**: 8.4+

---

**Full Changelog**: https://github.com/gemvc/gemvc/compare/5.4.1...5.4.2
## Version 5.4.2 - Docker Build Fix

**Release Date**: 2026-06-05  
**Type**: Patch Release (Backward Compatible)

---

## Overview

This patch release fixes a critical Docker build issue that prevented `docker compose up -d --build` from working correctly. The `.dockerignore` file was incorrectly excluding `composer.json` and `composer.lock`, which are required for the Docker build process. All changes are backward compatible and require no code modifications.

---

## Bug Fixes

### OpenSwoole Dockerfile Build Failure

- **Fixed `.dockerignore` blocking composer files** - Removed `composer.json` and `composer.lock` from ignore list
  - Dockerfile requires these files to install dependencies during build
  - Fixes `docker compose up -d --build` command failures
  - Docker builds now complete successfully
  - Location: `src/startup/swoole/.dockerignore`

**Problem:**
The `.dockerignore` file was preventing `composer.json` and `composer.lock` from being included in the Docker build context, causing the build to fail when trying to copy these files in the Dockerfile.

**Solution:**
Removed `composer.json` and `composer.lock` from the `.dockerignore` file, allowing them to be properly copied during the Docker build process.

**Before:**
```
composer.phar
/vendor/
composer.lock          ← Blocked
app/config.php
Dockerfile
docker-compose.yml
LICENSE
README.md
.gitignore
composer.json          ← Blocked
```

**After:**
```
composer.phar
/vendor/
app/config.php
Dockerfile
docker-compose.yml
LICENSE
README.md
.gitignore
```

---

## Removed

### Unnecessary composer.json

- **Removed redundant `composer.json`** - Deleted `src/startup/swoole/composer.json`
  - File was not needed as the main project `composer.json` is used
  - Simplifies project structure
  - Prevents confusion about which composer.json to use
  - Location: `src/startup/swoole/composer.json`

---

## Security

- **No security vulnerabilities** reported in this release
- All existing security features maintained (90% automatic security)

---

## Configuration

No configuration changes required. All improvements are automatic and backward compatible.

---

## Performance

- No performance impact from these changes
- Docker builds now complete successfully without errors
- Faster build times due to proper file inclusion

---

## Migration Guide

### From 5.4.1 to 5.4.2

This release is **fully backward compatible**. No action required.

**What Changed**:
- Fixed `.dockerignore` to allow composer files in Docker builds
- Removed unnecessary `composer.json` from swoole startup directory

**Benefits**:
- `docker compose up -d --build` now works correctly
- Cleaner project structure
- No more Docker build failures

**Action Required**:
- **None** - automatic upgrade recommended
- Rebuild Docker containers to get the fix: `docker compose up -d --build`

**Breaking Changes**:
- None

---

## Acknowledgments

Thank you to the community for reporting the Docker build issue.

---

## Full Changelog

For detailed changes, see [CHANGELOG.md](CHANGELOG.md).

---

## Links

- **Documentation**: https://gemvc.de
- **GitHub**: https://github.com/gemvc/gemvc
- **Issues**: https://github.com/gemvc/gemvc/issues

---

**Upgrade Command**:
```bash
composer update gemvc/library
```

**Breaking Changes**: None  
**Deprecations**: None  
**Minimum PHP Version**: 8.2+  
**Recommended PHP Version**: 8.4+

---

**Full Changelog**: https://github.com/gemvc/gemvc/compare/5.4.0...5.4.1
## Version 5.4.1 - Docker Healthcheck Fix and TraceKit Default

**Release Date**: 2026-06-05  
**Type**: Patch Release (Backward Compatible)

---

## Overview

This patch release fixes the OpenSwoole Dockerfile healthcheck endpoint and officially includes TraceKit as a default dependency in the GEMVC package. All changes are backward compatible and require no code modifications.

---

## Bug Fixes

### OpenSwoole Dockerfile Healthcheck

- **Fixed healthcheck endpoint URL** - Changed from `/index/index` to `/api`
  - Healthcheck now correctly uses the standard GEMVC API healthcheck endpoint
  - Fixes Docker healthcheck failures in OpenSwoole containers
  - Aligns with GEMVC documentation and standard API endpoint structure
  - Location: `src/startup/swoole/Dockerfile`

**Before:**
```dockerfile
HEALTHCHECK --interval=30s --timeout=3s --start-period=5s --retries=3 \
    CMD curl -f http://localhost:9501/api || exit 1
```

**After:**
```dockerfile
HEALTHCHECK --interval=30s --timeout=3s --start-period=5s --retries=3 \
    CMD curl -f http://localhost:9501/index/index || exit 1
```

---

## Added

### TraceKit as Default Dependency

- **TraceKit APM Provider** - Now included as a default dependency in `composer.json`
  - `gemvc/apm-tracekit` is now a required dependency (not optional)
  - TraceKit is the default APM provider for GEMVC Framework
  - No additional `composer require` needed for TraceKit integration
  - Simplifies APM setup for new projects

**Benefits:**
- Zero-configuration APM setup with TraceKit
- Automatic APM tracing out of the box
- Consistent APM experience across all GEMVC projects
- Reduced setup steps for developers

**Note:** TraceKit was previously available but required manual installation. It is now included by default in the GEMVC package.

---

## Security

- **No security vulnerabilities** reported in this release
- All existing security features maintained (90% automatic security)

---

## Configuration

No configuration changes required. All improvements are automatic and backward compatible.

**For TraceKit Users:**
- TraceKit is now automatically installed with GEMVC
- Configure TraceKit in your `.env` file as before:
  ```env
  APM_NAME=TraceKit
  TRACEKIT_API_KEY=your-api-key
  TRACEKIT_ENDPOINT=https://app.tracekit.dev/v1/traces
  ```

---

## Performance

- No performance impact from these changes
- Healthcheck fix improves Docker container reliability
- TraceKit inclusion has no runtime overhead when not configured

---

## Migration Guide

### From 5.4.0 to 5.4.1

This release is **fully backward compatible**. No action required.

**What Changed**:
- OpenSwoole Dockerfile healthcheck endpoint fixed
- TraceKit now included as default dependency

**Benefits**:
- Docker healthchecks now work correctly
- Simplified APM setup with TraceKit included by default
- Better container monitoring and reliability

**Action Required**:
- **None** - automatic upgrade recommended
- If you manually installed TraceKit, you can remove it from your `composer.json` (it's now included by default)
- Rebuild Docker containers to get the healthcheck fix

**Breaking Changes**:
- None

---

## Acknowledgments

Thank you to the community for reporting the Docker healthcheck issue and providing feedback.

---

## Full Changelog

For detailed changes, see [CHANGELOG.md](CHANGELOG.md).

---

## Links

- **Documentation**: https://gemvc.de
- **GitHub**: https://github.com/gemvc/gemvc
- **Issues**: https://github.com/gemvc/gemvc/issues

---

**Upgrade Command**:
```bash
composer update gemvc/library
```

**Breaking Changes**: None  
**Deprecations**: None  
**Minimum PHP Version**: 8.2+  
**Recommended PHP Version**: 8.4+

---

**Full Changelog**: https://github.com/gemvc/gemvc/compare/5.3.0...5.4.0
## Version 5.4.0 - Native APM Integration

**Release Date**: 2026-01-04  
**Type**: Minor Release (Backward Compatible)

---

##  Overview

This release introduces **Native APM (Application Performance Monitoring) Integration** with automatic request tracing, controller method tracing, and database query tracing. The APM system provides complete visibility into your application's performance with zero configuration required. All tracing is environment-controlled, allowing you to enable or disable features without code changes.

---

##  New Features

### Native APM Integration

A complete Application Performance Monitoring solution built directly into the framework, providing automatic tracing of requests, controllers, and database queries with zero configuration required.

#### **Key Features**:

1. **Automatic Root Tracing**:
   - APM initialized early in `Bootstrap.php` and `SwooleBootstrap.php`
   - Root trace automatically created at request start
   - Captures full request lifecycle from start to finish
   - All spans share the same `traceId` for complete request visibility
   - Exception tracking automatically records all exceptions

2. **Controller Tracing** (Environment-Controlled):
   - Use `$this->callController()` in API services for automatic tracing
   - Controlled via `APM_TRACE_CONTROLLER=1` environment variable
   - Automatic spans for controller method calls
   - Captures method name, HTTP response code, execution time, and response data
   - Zero code changes needed - same code works with/without tracing

3. **Database Query Tracing** (Environment-Controlled):
   - Automatic APM spans for all database queries
   - Controlled via `APM_TRACE_DB_QUERY=1` environment variable
   - Captures query type (SELECT, INSERT, UPDATE, DELETE), execution time, rows affected, and SQL statement
   - Request propagation through all database layers
   - Use `$this->createModel()` in controllers for automatic Request propagation

4. **Trace Context Propagation**:
   - Request object carries APM instance (`$request->apm`)
   - Automatic propagation: Bootstrap → ApiService → Controller → Table → Database
   - All spans automatically linked to root trace
   - Fire-and-forget pattern for non-blocking trace sending

#### **Access**:
- Works automatically when APM provider is configured
- No special endpoints or URLs required
- Traces sent asynchronously after HTTP response

#### **Technical Implementation**:
- **Early Initialization**: APM created in Bootstrap/SwooleBootstrap constructors
- **Request Propagation**: `$request->apm` carries trace context through all layers
- **Environment Control**: Tracing enabled/disabled via environment variables
- **Provider Agnostic**: Works with any APM provider via `gemvc/apm-contracts`
- **Performance**: Non-blocking trace sending (fire-and-forget pattern)
- **Compatibility**: Works with all webserver types (Apache, Nginx, OpenSwoole)

### Developer Tools

#### **ApmTracingTrait**
- Unified APM tracing methods for reuse across all layers
- `startApmSpan()` - Start a new APM span with attributes
- `endApmSpan()` - End a span with status and attributes
- `recordApmException()` - Record exceptions in spans
- `traceApm()` - Convenience method for wrapping operations in spans

#### **Controller::createModel()**
- Helper method for automatic Request propagation to models
- Ensures trace context is available for database query tracing
- Simple one-line usage: `$model = $this->createModel(new UserModel());`

#### **ApiService::callController()**
- Recommended method for invoking controllers with automatic tracing
- Better naming than deprecated `callWithTracing()`
- Environment-controlled (respects `APM_TRACE_CONTROLLER` flag)

---

## Changes

### Bootstrap / SwooleBootstrap

- **APM Initialization** - Moved to constructor for early tracing
- **Root Trace Creation** - Automatic root trace at request start
- **Request APM Setting** - Explicit `$request->apm` assignment for trace context
- **Exception Handling** - Updated to set `$request->apm` for fallback APM instances

### ApiService

- **APM Initialization Removed** - Now handled by Bootstrap (earlier in lifecycle)
- **callController() Method** - New recommended method for controller invocation with tracing
- **callWithTracing() Deprecated** - Kept for backward compatibility, use `callController()` instead
- **ApmTracingTrait Integration** - Uses unified tracing methods

### Controller

- **APM Retrieval** - Gets APM instance from `$request->apm` (shared trace context)
- **createModel() Helper** - New method for automatic Request propagation to models
- **createList() Updated** - Now uses `createModel()` for Request propagation

### Database Layer

- **Table::setRequest()** - New method for trace context propagation
- **ConnectionManager::setRequest()** - Propagates Request to PdoQuery
- **PdoQuery::setRequest()** - Propagates Request to UniversalQueryExecuter
- **UniversalQueryExecuter** - Database query tracing implementation
- **Request Propagation Chain** - Complete trace context flow through all database layers

### JsonResponse

- **JsonSerializable Implementation** - Excludes internal APM properties from JSON output
- **Clean API Responses** - `_apm_span`, `_apm_model_name`, `_apm_method_name` no longer appear in responses

---

## Bug Fixes

- **ApiService::callController()** - Fixed static method calls to use `AbstractApm` instead of interface
  - Resolves "Cannot call abstract method" errors
  - Changed `ApmInterface::determineStatusFromHttpCode()` to inline status determination
  - Changed `ApmInterface::limitStringForTracing()` to `AbstractApm::limitStringForTracing()`

- **JsonResponse JSON Output** - Removed internal APM properties from API responses
  - `_apm_span`, `_apm_model_name`, `_apm_method_name` no longer appear in JSON
  - Clean API responses for all endpoints

---

## Documentation Updates

- **GEMVC_APM_INTEGRATION.md** - Comprehensive APM integration guide
  - Architecture overview and trace flow diagrams
  - Configuration instructions and environment variables
  - Usage examples and best practices
  - Performance considerations and troubleshooting
  - Advanced usage patterns

- **README.md** - Updated with prominent APM integration section
  - Key features highlighting native APM
  - Quick setup instructions
  - What gets traced automatically
  - Performance notes and documentation links

- **ARCHITECTURE.md** - Added APM Integration Architecture section
  - Request flow diagrams with APM tracing
  - APM architecture flow diagram
  - Component breakdown with APM features
  - Performance characteristics

---

## Security

- **No security vulnerabilities** reported in this release
- All existing security features maintained (90% automatic security)
- APM tracing is read-only (no data modification)
- Trace data sent asynchronously (fire-and-forget pattern)
- No sensitive data exposed in traces (configurable via APM provider)

---

## Configuration

### Required Configuration

1. **Install APM Provider Package**:
   ```bash
   composer require gemvc/apm-tracekit
   # or your preferred APM provider
   ```

2. **Set APM Provider in `.env`**:
   ```env
   APM_NAME=TraceKit
   TRACEKIT_API_KEY=your-api-key
   TRACEKIT_ENDPOINT=https://app.tracekit.dev/v1/traces
   ```

### Optional Configuration

1. **Enable Controller Tracing**:
   ```env
   APM_TRACE_CONTROLLER=1
   ```

2. **Enable Database Query Tracing**:
   ```env
   APM_TRACE_DB_QUERY=1
   ```

3. **Configure Sample Rate** (TraceKit):
   ```env
   TRACEKIT_SAMPLE_RATE=1.0  # 0.0 to 1.0 (1.0 = 100%)
   ```

### Usage in Code

1. **In API Services** - Use `callController()`:
   ```php
   return $this->callController(new UserController($this->request))->create();
   ```

2. **In Controllers** - Use `createModel()`:
   ```php
   $model = $this->createModel(new UserModel());
   ```

---

## Performance

- **Zero Overhead When Disabled** - Environment flags control tracing (no performance impact when off)
- **Minimal Overhead When Enabled** - ~0.25ms per request when tracing is active
- **Non-Blocking Trace Sending** - Traces sent after HTTP response (fire-and-forget pattern)
- **Sample Rate Support** - Control trace volume via `TRACEKIT_SAMPLE_RATE` (reduce overhead)
- **Efficient Span Management** - Spans created and closed efficiently with minimal memory footprint
- **Request Propagation** - Single APM instance shared across all layers (no duplication)

---

## Testing

- **ControllerCreateModelTest** - Tests Request propagation to models via `createModel()`
- **TableRequestPropagationTest** - Tests Request propagation through database layers
- **UniversalQueryExecuterApmTest** - Tests APM tracing in database queries
- All tests passing with PHPUnit
- Comprehensive coverage of APM tracing functionality

---

## Migration Guide

### From 5.3.0 to 5.4.0

This release is **fully backward compatible**. No action required.

**What's New**:
- Native APM integration with automatic request tracing
- Controller tracing via `callController()` method (environment-controlled)
- Database query tracing (environment-controlled)
- Request propagation through all layers for complete trace visibility
- `ApmTracingTrait` for unified APM tracing
- `Controller::createModel()` helper for automatic Request propagation

**Benefits**:
- Zero-configuration APM tracing (works out of the box)
- Complete request visibility from Bootstrap to Database
- Environment-controlled tracing (enable/disable via env vars)
- Non-blocking trace sending (no performance impact)
- Same code works with/without tracing (no code changes needed)

**Optional Configuration**:
1. Install APM provider: `composer require gemvc/apm-tracekit`
2. Set `APM_NAME=TraceKit` in `.env`
3. Enable controller tracing: `APM_TRACE_CONTROLLER=1`
4. Enable database tracing: `APM_TRACE_DB_QUERY=1`

**Optional Code Changes**:
- Replace `callWithTracing()` with `callController()` (better naming)
- Use `createModel()` in controllers for automatic Request propagation
- See `GEMVC_APM_INTEGRATION.md` for complete documentation

**Breaking Changes**:
- None - `callWithTracing()` still works but is deprecated

---

## Acknowledgments

Special thanks to the community for feedback and feature requests that led to this comprehensive monitoring solution.

---

## Full Changelog

For detailed changes, see [CHANGELOG.md](CHANGELOG.md).

---

## Links

- **Documentation**: https://gemvc.de
- **GitHub**: https://github.com/gemvc/gemvc
- **Issues**: https://github.com/gemvc/gemvc/issues

---

**Upgrade Command**:
```bash
composer update gemvc/library
```

**Breaking Changes**: None  
**Deprecations**: None  
**Minimum PHP Version**: 8.2+  
**Recommended PHP Version**: 8.4+

---

## [Gemvc PHP Framework built for Microservices](https://gemvc.de)
### Made with ❤️ by Ali Khorsandfard

