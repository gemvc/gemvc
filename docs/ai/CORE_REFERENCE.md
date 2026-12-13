# GEMVC Core Reference (Class Map)

Source of truth for signatures, `@throws`, and env contracts is **inline PHPDoc in `src/`** (shipped in every Composer install, including `prefer-dist` where `docs/` is omitted). Open the target file below instead of guessing from training data.

**Ecosystem packages:** see [guides/ecosystem.md](../guides/ecosystem.md) and `vendor/gemvc/*/README.md` (`gemvc/helper`, `gemvc/http-client`, `gemvc/connection-*`, `gemvc/response-contracts`, `gemvc/response-json`, opt-in `gemvc/response-{html,toon,file,csv,xml,ai,mcp,grpc}`, `gemvc/documentation`, `gemvc/apm-*`, `gemvc/cli-base`, `gemvc/cli-dev`, `gemvc/dev-ui`).

---

## Framework Class Map (`src/`)

| Layer / Area | Class | Source Path | Core Contract |
|---|---|---|---|
| **API (Layer 1)** | `ApiService` | `src/core/ApiService.php` | Public service base (all servers); `validateOrFail()`; `mockResponse()` is `@deprecated since 5.21.0` (prefer `app/mockResponse/{Service}/{method}.{ext}`) |
| **API (Layer 1)** | `ProtectedApiService` | `src/core/ProtectedApiService.php` | Authenticated CRUD base (all servers); constructor calls `requireAuth($roles)` |
| **API (Layer 1)** | `ApiServiceSharedTrait` | `src/core/ApiServiceSharedTrait.php` | `requireAuth()`, `requireInternalService()`, `requireRateLimit*()`, `callController()`, magic `__get` |
| **Controller (Layer 2)** | `Controller` | `src/core/Controller.php` | `createModel()` (wires Request/APM), `createList()`, `listJsonResponse()` |
| **Table (Layer 4)** | `Table` | `src/database/Table.php` | Physical table ORM: `$_type_map`, `defineSchema()`, `select()`…`run()`, `forUpdate()`, `payloadFields()` |
| **SQL Views (Layer 4)** | `ViewTable` | `src/database/ViewTable.php` | Read-only SQL view model: `defineView()`, `viewDependsOn()`; row writes blocked |
| **Schema / Queries** | `Schema`, `QueryBuilder` | `src/database/Schema.php`, `src/database/QueryBuilder.php` | `Schema::unique|index|foreignKey|check|fullText`; fluent SQL builder |
| **HTTP Inbound** | `Request` | `src/http/Request.php` | `define*Schema()`, `validateStringPosts()`, `auth()` (401/403), `findable/filterable/sortable`, `map*ToObject()`, `*ValuePost/Get()` |
| **HTTP Kernel & Routing** | `HttpKernel`, `RouteResolver`, `ApiRequestDispatcher` | `src/core/HttpKernel.php`, `src/core/RouteResolver.php`, `src/core/ApiRequestDispatcher.php` | Unified `die()`-free boot/dispatch (`MODE_API_PREFIX` vs `MODE_DIRECT`) shared by `Bootstrap`, `FrankenPhpBootstrap`, `SwooleBootstrap` |
| **HTTP Adapters** | `StandardHttpRequest`, `SwooleRequest` | `src/http/StandardHttpRequest.php`, `src/http/SwooleRequest.php` | Populate & normalize `Request` (JSON/form for POST/PUT/PATCH, CRLF/NUL stripped, no superglobal mutation or HTML-encoding) |
| **HTTP Responses & Emitters** | `Response`, `JsonResponse`, `ResponseEmitterInterface` | `src/http/Response.php`, `src/http/JsonResponse.php`, `src/http/Emitter/` | Static factories (`200`, `201`, `209` updated, `210` deleted, `429`, …); `JsonResponse` extends `gemvc/response-json`; legacy `HtmlResponse` is `@deprecated since 5.21.1` in favor of opt-in `gemvc/response-html`; `ClassicResponseEmitter` / `SwooleResponseEmitter` |
| **Auth / JWT** | `JWTToken`, `TokenVerifierInterface`, `TokenVerifierFactory` | `src/http/JWTToken.php`, `src/http/Auth/` | HS256 (default) + RS256 mint/verify (`TOKEN_VERIFY_ALG=HS256\|RS256`), pluggable `TokenVerifierInterface` (JWKS/OIDC) |
| **Rate Limiting** | `RateLimiter`, `RateLimitStoreInterface` | `src/core/RateLimiter.php`, `src/core/RateLimit/` | `enforceFromEnv()` / `enforce()`, `setCustomStore(?RateLimitStoreInterface)`; drivers `apcu\|redis\|both\|none` (no auto-fallback); unavailable backends → **429** (or allow when `REQUEST_RATE_LIMIT_FAIL_MODE=open`) |
| **Family Trust** | `InternalTrust` | `src/core/InternalTrust.php` | HMAC-SHA256 machine-to-machine gate (`GEMVC_INTERNAL_SECRET`) |
| **Family service calls** | `ServiceCall`, `ServiceMap` | `src/http/ServiceCall.php`, `src/core/ServiceMap.php` | Sibling calls via `GEMVC_SERVICES_JSON` (`withInternalTrust()`, `async()`, `fireAndForget()`). Not GEMVC Mesh (`docs/mesh/ARCHITECTURE.md`). |
| **Outbound HTTP** | `ApiCall`, `AsyncApiCall` | `src/http/ApiCall.php`, `src/http/AsyncApiCall.php` | Wrappers over `gemvc/http-client` (sync + concurrent / fire-and-forget) |
| **GraphQL (opt-in)** | `GraphQlRunner`, `JsonResponseBridge` | `src/GraphQL/GraphQlRunner.php`, `src/GraphQL/JsonResponseBridge.php` | `POST /api/Graphql/query` (`webonyx/graphql-php`); `dataOrThrow()` |
| **Bootstraps** | `Bootstrap`, `FrankenPhpBootstrap`, `SwooleBootstrap` | `src/core/Bootstrap.php`, `src/core/FrankenPhpBootstrap.php`, `src/core/SwooleBootstrap.php` | Routing, APM root span, global rate limit, response emission (worker bootstraps never `die()`) |
| **Auto API Docs** | `Documentation`, `ApiDocGenerator`, `ResponseExampleResolver` | `src/core/Documentation.php`, `src/core/ApiDocGenerator.php`, `src/core/Documentation/ResponseExampleResolver.php` | In-tree `/api/index/document` (`@deprecated since 5.20.0` — prefer `gemvc/documentation`); primary examples: `app/mockResponse/{Service}/{method}.{ext}` → legacy `app/response_example` / `mockResponse()` → `payloadFields()` inference |
| **Security / Redis** | `SecurityManager`, `RedisManager` | `src/core/SecurityManager.php`, `src/core/RedisManager.php` | Worker path-deny & headers (OpenSwoole + FrankenPHP worker); shared Redis client (`REDIS_*`) |

**Deprecated aliases (do not use in new code):** `SwooleApiService`, `ProtectedSwooleApiService`, `ApacheRequest`.

---

## Schema Type Strings (`gemvc/helper` `TypeChecker`)

`string`, `int`, `integer`, `float`, `number`, `bool`, `boolean`, `email`, `array`, `json`, `jsonb`, `date`, `datetime`, `url`, `ip`, `ipv4`, `ipv6`, `decimal`, `decimal:10,2`, `hex`, `uuid`, `slug`, `positive_int`, `timestamp`.  
Prefix `?` marks an optional field: `'?phone' => 'string'`. Unlisted fields are rejected.

## Key Environment Variables

| Area | Variables |
|---|---|
| **Database** | `DB_DRIVER` (`mysql\|pgsql\|sqlite`), `DB_HOST`, `DB_PORT`, `DB_NAME`, `DB_USER`, `DB_PASSWORD`, `QUERY_LIMIT` |
| **JWT** | `TOKEN_SECRET`, `TOKEN_ISSUER`, optional `TOKEN_AUDIENCE`, `TOKEN_VERIFY_ALG` (`HS256\|RS256`), `TOKEN_PRIVATE_KEY*`, `TOKEN_PUBLIC_KEY*`, `ACCESS_TOKEN_VALIDATION_IN_SECONDS`, `REFRESH_TOKEN_VALIDATION_IN_SECONDS`, `LOGIN_TOKEN_VALIDATION_IN_SECONDS` |
| **Rate limit** | `REQUEST_RATE_LIMIT_DRIVER` (`apcu\|redis\|both\|none`), `REQUEST_RATE_LIMIT_PER_SEC`, `REQUEST_RATE_LIMIT_BLOCK_SECONDS`, `REQUEST_RATE_LIMIT_SCOPE` (`both\|ip\|token`), `REQUEST_RATE_LIMIT_FAIL_MODE` (`closed\|open`) |
| **Mesh / Trust** | `GEMVC_INTERNAL_SECRET`, `GEMVC_INTERNAL_SECRET_PREVIOUS`, `GEMVC_INTERNAL_TRUST_SKEW_SECONDS`, `GEMVC_SERVICES_JSON` |
| **APM** | `APM_NAME` (e.g. `TraceKit`), `APM_ENABLED`, `APM_SAMPLE_RATE`, `APM_TRACE_CONTROLLER`, `APM_TRACE_DB_QUERY`, `APM_TRACE_RESPONSE`, `APM_TRACE_REQUEST_BODY` |
| **Runtime** | `APP_ENV` (`dev\|prod`), `SERVICE_IN_URL_SECTION`, `METHOD_IN_URL_SECTION`, `SWOOLE_MAX_REQUEST`, `FRANKENPHP_MAX_REQUESTS` |
