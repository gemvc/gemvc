# GEMVC source map (must-know)

Follow [protocol.md](protocol.md): examine `vendor/gemvc` **and** `src/` before proposing changes. Confirm in these files before inventing APIs. Paths relative to repo root.
Verified against `docs/` + source (2026-12, v5.21.1).

## Lifecycle / routing

| Class | Path | Must know |
|-------|------|-----------|
| `HttpKernel` | `src/core/HttpKernel.php` | Unified `die()`-free kernel (`boot()`, `dispatch()`, `handle()`) shared across all runtimes |
| `RouteResolver` | `src/core/RouteResolver.php` | `MODE_API_PREFIX` (`/api/` hop, ignores `METHOD_IN_URL_SECTION`) vs `MODE_DIRECT` (`SERVICE_IN_URL_SECTION` + `METHOD_IN_URL_SECTION`) |
| `ApiRequestDispatcher` | `src/core/ApiRequestDispatcher.php` | APM init/flush, 404 check, global `RateLimiter::enforceFromEnv()`, service dispatch, exception→JSON mapping |
| `Bootstrap` | `src/core/Bootstrap.php` | Thin Apache/Nginx/FrankenPHP classic wrapper over `HttpKernel` (`MODE_API_PREFIX`) + `ClassicResponseEmitter`; may `die` |
| `SwooleBootstrap` | `src/core/SwooleBootstrap.php` | Thin OpenSwoole wrapper over `HttpKernel` (`MODE_DIRECT`); `processRequest()` returns; never `die` |
| `OpenSwooleServer` | `src/core/OpenSwooleServer.php` | `SecurityManager` → `SwooleRequest` → `SwooleBootstrap` → `SwooleResponseEmitter` → APM flush |
| `ResponseEmitterInterface` | `src/http/Emitter/` | `ClassicResponseEmitter` (`show()` + `fastcgi_finish_request()` + APM flush) and `SwooleResponseEmitter` (`showSwoole()` + APM flush) |
| `WebserverDetector` | `src/core/WebserverDetector.php` | apache / nginx / swoole / frankenphp detection |
| Apache entry | `src/startup/apache/index.php` | Dotenv → StandardHttpRequest → Bootstrap |
| Nginx entry | `src/startup/nginx/index.php` | Same pattern as Apache |
| FrankenPHP entry | `src/startup/frankenphp/index.php` | Classic: Dotenv → StandardHttpRequest → Bootstrap |
| FrankenPHP worker | `src/startup/frankenphp/worker.php` | `FrankenPhpWorker` → `FrankenPhpBootstrap` (no die); `Caddyfile.worker` |
| `StandardHttpRequest` | `src/http/StandardHttpRequest.php` | Shared classic/worker SAPI adapter (Apache/Nginx/FrankenPHP); REST-safe normalize, JSON PUT/PATCH, no superglobal mutation |
| `ApacheRequest` | `src/http/ApacheRequest.php` | **Deprecated** thin subclass of `StandardHttpRequest` |
| `FrankenPhpBootstrap` | `src/core/FrankenPhpBootstrap.php` | Thin wrapper over `HttpKernel` (`MODE_API_PREFIX`); returns responses |
| `FrankenPhpWorker` | `src/core/FrankenPhpWorker.php` | `frankenphp_handle_request` loop + `SecurityManager` + `ClassicResponseEmitter` |
| Swoole entry | `src/startup/swoole/index.php` | `OpenSwooleServer::start()` |

## API / controller

| Class | Path | Must know |
|-------|------|-----------|
| `ApiService` | `src/core/ApiService.php` | **Recommended** public base for all servers; uses `ApiServiceSharedTrait` |
| `ApiServiceSharedTrait` | `src/core/ApiServiceSharedTrait.php` | Shared: `requireAuth`, `requireInternalService`, `requireRateLimit*`, `callController`, magic `__get` |
| `ServiceCall` / `ServiceMap` | `src/http/ServiceCall.php`, `src/core/ServiceMap.php` | Mesh DX; `GEMVC_SERVICES_JSON`; wraps ApiCall/AsyncApiCall |
| `InternalTrust` | `src/core/InternalTrust.php` | Family HMAC gate; `GEMVC_INTERNAL_SECRET` |
| `InternalServiceException` | `src/core/InternalServiceException.php` | 401 failed / 500 misconfigured |
| `ProtectedApiService` | `src/core/ProtectedApiService.php` | **Recommended** authenticated CRUD — ctor calls `requireAuth($roles)` |
| `GraphQlRunner` / `JsonResponseBridge` | `src/GraphQL/GraphQlRunner.php`, `src/GraphQL/JsonResponseBridge.php` | Opt-in GraphQL execute (`POST /api/Graphql/query`); `dataOrThrow()`; needs `webonyx/graphql-php` |
| `SwooleApiService` | `src/core/SwooleApiService.php` | **Deprecated** thin subclass of `ApiService`; `safeValidate*` for legacy return style |
| `ProtectedSwooleApiService` | `src/core/ProtectedSwooleApiService.php` | **Deprecated** thin subclass of `ProtectedApiService` |
| `Controller` | `src/core/Controller.php` | `createModel`, `createList`, `listJsonResponse` |
| `ControllerTracingProxy` | `src/core/ControllerTracingProxy.php` | PSR-4 controller tracing proxy for `callController()` |

## HTTP / auth / uploads

| Class | Path | Must know |
|-------|------|-----------|
| `Request` | `src/http/Request.php` | schemas, `auth`/`authenticate`/`authorize`, findable/filterable/sortable, map*ToObject |
| `RequestSchemaValidator` / `RequestObjectMapper` | `src/http/Components/` | Extracted schema validation and object-mapping components used by `Request` |
| `StandardHttpRequest` | `src/http/StandardHttpRequest.php` | REST-safe normalization (NUL-strip/trim, CRLF/NUL header strip, JSON PUT/PATCH, no superglobal mutation); **`$files` = `$_FILES['file']` only** |
| `SwooleRequest` | `src/http/SwooleRequest.php` | REST-safe normalization; normalizes files (`trim` + NUL-strip on name/MIME); filters dangerous cookies |
| `JWTToken` & `Auth/*` | `src/http/JWTToken.php`, `src/http/Auth/` | HS256 (`Hs256TokenVerifier`) & RS256 (`Rs256TokenVerifier`, `TOKEN_VERIFY_ALG=RS256`) + pluggable `TokenVerifierInterface` via `TokenVerifierFactory::setDefault()` |
| `Response` / `JsonResponse` | `src/http/` | Factories; `show` vs `showSwoole`; compact JSON in prod (`JSON_PRETTY_PRINT` in dev); `tooManyRequests` (429) |
| `AuthException` | `src/core/AuthException.php` | From `requireAuth` |
| `RateLimiter` / `RateLimit/*` | `src/core/RateLimiter.php`, `src/core/RateLimit/` | `RateLimitStoreInterface` (`ApcuRateLimitStore`, `RedisRateLimitStore`, custom via `setCustomStore()`); drivers apcu/redis/both/none; 429; no auto-fallback; FAIL_MODE |
| `Select::forUpdate` / `Table::forUpdate` | `src/database/` | `FOR UPDATE` + `beginTransaction` for money transfers; no raw PDO |
| `ValidationException` | `src/core/ValidationException.php` | `validateOrFail()` / `validatePosts` → 400 |

## Security / errors

| Class | Path | Must know |
|-------|------|-----------|
| `SecurityManager` | `src/core/SecurityManager.php` | Worker early path/extension deny + normalize (OpenSwoole & FrankenPHP worker) |
| Apache `.htaccess` | `src/startup/apache/.htaccess` | Rewrite + deny sensitive paths |
| `GemvcError` / `GEMVCErrorHandler` | `src/core/` | Structured JSON errors |

## ORM / DB

| Class | Path | Must know |
|-------|------|-----------|
| `Table` | `src/database/Table.php` | Fluent select/where/run; `_detectPrimaryKey`; `setPrimaryKey` after parent ctor; `payloadFields()` |
| `CrudOperationsTrait` | `src/database/TableComponents/` | insert/update/delete; skip `_` props |
| `PropertyCaster` | `src/database/TableComponents/` | `$_type_map` incl. decimal-as-string |
| `PayloadMetadata` | `src/database/TableComponents/` | Public non-`_` payload field metadata for docs & `createList()` |
| `ViewTable` / `ViewGenerator` | `src/database/` | SQL views; read-only writes (return `null` + `setError()`); migrate CREATE VIEW |
| `TableMigrateOrder` | `src/database/` | FK + `viewDependsOn` for `db:migrate --all` |
| `Schema` | `src/database/Schema.php` | Migrate constraints DSL |
| `SchemaGenerator` | `src/database/SchemaGenerator.php` | Applies unique/index/FK/check; **`applyPrimaryKeyConstraint` is no-op** |
| `TableGenerator` | `src/database/TableGenerator.php` | Create/sync columns; refuses `ViewTable`; **`id` → `idColumnDefinition()`** |
| `DialectResolver` + dialects | `src/database/Dialect/` | mysql / pgsql / sqlite; unknown → Mysql |
| `UniversalQueryExecuter` | `src/database/UniversalQueryExecuter.php` | PDO exec + `connection-contracts ^2.0` transactions & `$discard` eviction + DB APM from Request |
| `QueryBuilder` | `src/database/QueryBuilder.php` | Ad-hoc SQL builder (**not** Table fluent) |

Connections live in **`gemvc/connection-pdo`** / **`connection-openswoole`** (not under `src/`).

## Docs / CLI / APM

| Piece | Path | Must know |
|-------|------|-----------|
| `ApiDocGenerator` | `src/core/ApiDocGenerator.php` | Reflect API + `@http` + schema regex |
| `Documentation` | `src/core/Documentation.php` | HTML/JSON doc UI + Postman export |
| `ResponseExampleResolver` / `Loader` / `MockResponseFileLoader` | `src/core/Documentation/` | Resolves `app/mockResponse/{Service}/{method}.{ext}` > legacy `app/response_example` / `mockResponse()` > `payloadFields()` inference |
| CLI entry | `bin/gemvc` | Dispatch; library has `init`, `db:migrate`; cli-dev commands via class_exists |
| Init / migrate | `src/CLI/commands/` | InitProject, DbMigrate (`--default <value>`, `--force`, …) |
| APM trait / test | `src/core/Apm/` | Tracing helpers; providers are external packages |
| `ApmFactory` | `vendor/gemvc/apm-contracts/.../ApmFactory.php` | `APM_NAME` → `Providers\{Name}\{Name}Provider` |
| TraceKit | `vendor/gemvc/apm-tracekit/src/TraceKitProvider.php` | NS `Gemvc\Core\Apm\Providers\TraceKit\`; `TRACEKIT_ENDPOINT` |

## Ecosystem (`vendor/gemvc/` — critical scan)

Installed here (this repo has **no** top-level `packages/`). Library engine is `src/`, not under `vendor/gemvc/library`.

| Package path | Job / entry points |
|--------------|-------------------|
| `vendor/gemvc/helper/src/` | `TypeChecker`, `CryptHelper`, `ProjectHelper`, File/Image/Json helpers |
| `vendor/gemvc/http-client/src/` | `HttpClient`, `AsyncHttpClient` (`fireAndForget`), `SwooleHttpClient` |
| `vendor/gemvc/apm-contracts/src/` | `ApmInterface`, `ApmFactory`, abstract APM |
| `vendor/gemvc/apm-tracekit/src/` | `TraceKitProvider`, `TraceKitToolkit` |
| `vendor/gemvc/connection-contracts/src/` | `ConnectionInterface` (`release()`), `ConnectionManagerInterface` (`releaseConnection($conn, $discard)`) (`^2.0`) |
| `vendor/gemvc/connection-pdo/src/` | PDO adapter (Apache/Nginx/FrankenPHP/CLI, `^2.0`) |
| `vendor/gemvc/connection-openswoole/src/` | Pooled Swoole connections (`^2.0`) |
| `vendor/gemvc/cli-base/src/` | `Command`, generators base; `FileSystemManager::copyTemplatesFolder` → library `src/CLI/templates` |
| `vendor/gemvc/cli-dev/src/Commands/` | `CreateCrud`, `Create*`, `DbList`/`DbDrop`/…, `Admin*` (`--dev`) |
| `vendor/gemvc/cli-dev/templates/cli/` | Default `*.template` for codegen |
| `vendor/gemvc/dev-ui/src/` | `Developer*`, `GemvcAssistant*`, `GemvcMonitoring*` (`--dev`, `^1.0`) |

## Connections (vendor)

| Piece | Path | Must know |
|-------|------|-----------|
| `DatabaseManagerFactory` | `src/database/DatabaseManagerFactory.php` | `WebserverDetector` → `SwooleConnection` or `PdoConnection` |
| `WebserverDetector` | `src/core/WebserverDetector.php` | `APP_ENV_SERVER` / extension / `SERVER_SOFTWARE` → swoole\|apache\|nginx\|frankenphp |
| `PdoConnection` | `vendor/gemvc/connection-pdo/...` | Cached PDO (`^2.0`, not a pool); `DB_PERSISTENT_CONNECTIONS` default **1**; `$discard = true` evicts & closes |
| `SwooleConnection` | `vendor/gemvc/connection-openswoole/...` | Hyperf pool (`^2.0`); `MIN/MAX_DB_CONNECTION_POOL`; O(1) tracking; `releaseConnection($conn, $discard)` |
| Contracts | `vendor/gemvc/connection-contracts/...` | `ConnectionInterface` + `ConnectionManagerInterface` (`^2.0`) |

## Helper / HTTP client (vendor)

| Package | NS | Must know |
|---------|-----|-----------|
| `gemvc/helper` | `Gemvc\Helper\` | `TypeChecker` (decimal, uuid, slug, …); `CryptHelper` Argon2i; `ProjectHelper::loadEnv` |
| `gemvc/http-client` | `Gemvc\Http\Client\` | `HttpClient` sync; `AsyncHttpClient::fireAndForget` (FPM); `SwooleHttpClient::fireAndForget` (coroutines) |

## Footguns (agent checklist)

1. Apache/Nginx/FrankenPHP expect `/api/...` + `api` hop; Swoole does **not** auto-skip `api` — configure sections or drop prefix
2. `METHOD_IN_URL_SECTION` = **SwooleBootstrap only**
3. Never `die`/`exit` on Swoole or FrankenPHP worker request paths — details: [openswoole.md](../../../docs/guides/openswoole.md) · [frankenphp.md](../../../docs/guides/frankenphp.md)
4. Prefer `ApiService` / `ProtectedApiService` on all servers; `Swoole*` are deprecated aliases
5. `requireAuth` must **throw**; JsonResponse from constructor does not abort method
6. Auth: missing token **401**; bad verify / wrong role **403**
7. Rate limit: DRIVER apcu/redis/both/none; no auto-fallback; FAIL_MODE when backend down; APCu full → purge `gemvc:rl:*` → retry → else 429
8. Apache uploads: only field name **`file`**; raw (no MIME sanitize)
9. Table `_` props skipped on write; call `setPrimaryKey` after `parent::__construct()`
10. `Schema::primary` / `autoIncrement` ≠ migrate DDL today — prefer property `id`
11. Prefer `ViewTable` + `db:migrate` for SQL views (never migrate a plain Table as a view)
12. Money = string + decimal type_map
13. Doc generator defaults `@http` to POST; URL examples may lack `/api`
14. On deprecated `SwooleApiService`, `validatePosts` now throws — use `safeValidatePosts` for old return style
15. Prefer contracts (`APM_NAME`, connection packages) over hardcoding TraceKit / PDO pools
16. `create:*` needs **cli-dev**; templates: project `templates/cli/` then cli-dev vendor; init does **not** ship create stubs from library
17. CLI: `--default <value>` (space, not `=`); `db:drop --force`; `db:unique table/column`; `create:service X -cmt`
18. DB: never invent pools — use `DatabaseManagerFactory`; Swoole must `releaseConnection`; PDO persistent default on
19. Outbound HTTP: use `gemvc/http-client`, not raw curl; FAF = Async (Apache) or SwooleHttpClient (Swoole)
20. Schema types live in **helper** `TypeChecker` — money = string + `decimal`, never float

## Related

- [architecture.md](architecture.md)
- [../../improvements/](../../improvements/) — **maintainer backlog only** (not for app developers; not shipped history)
- [docs/ai/CORE_REFERENCE.md](../../../docs/ai/CORE_REFERENCE.md)
