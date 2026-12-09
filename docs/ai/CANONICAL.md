# GEMVC Canonical Guide for AI Assistants

**GEMVC is an ecosystem** of Composer packages under `vendor/gemvc/` — not Laravel, not Symfony, not a single monolith. Class signatures and `@throws` live in inline PHPDoc in `src/` (see [CORE_REFERENCE.md](CORE_REFERENCE.md)).

---

## Ecosystem (short)

| Package | Job |
|---|---|
| `gemvc/library` | Framework hub: Bootstrap, ApiService, Controller, Table, ViewTable, Request, GraphQlRunner, `bin/gemvc` |
| **`gemvc/helper`** | `TypeChecker`, `CryptHelper`, `ProjectHelper`, `FileHelper` / `ImageHelper` — [helper.md](../guides/helper.md) |
| **`gemvc/http-client`** | Outbound sync/async HTTP (`HttpClient`, `AsyncHttpClient`, `SwooleHttpClient`) — [http-client.md](../guides/http-client.md) |
| `gemvc/connection-contracts` / `connection-pdo` / `connection-openswoole` | DB interfaces + PDO (FPM/FrankenPHP/CLI) + OpenSwoole Hyperf pool |
| `gemvc/apm-contracts` / `apm-tracekit` | `ApmInterface` / `ApmFactory` + TraceKit provider |
| `gemvc/cli-base` / `gemvc/cli-dev` | CLI base + **require-dev** codegen (`create:*`, `db:list|describe|drop|unique`, `admin:*`) |
| `gemvc/dev-ui` | **require-dev** Developer SPA, Assistant, and Monitoring UI surfaces (`^1.0`) |

Apps install `composer require gemvc/library` (pulls core packages automatically); add `--dev gemvc/cli-dev` for codegen and `--dev gemvc/dev-ui` for dev UI surfaces. Full map: [ecosystem.md](../guides/ecosystem.md).

---

## 4-Layer Architecture (strongly recommended)

```
API (app/api/)           → schema, auth, rate limit, @http docs — [api.md](../guides/api.md)
Controller (app/controller/) → map request → Model, createModel, createList — [controller.md](../guides/controller.md)
Model (app/model/)       → business rules (Table-backed OR composition; JsonResponse OR PHP types) — [model.md](../guides/model.md)
Table (app/table/)       → DB only: Table (physical) or ViewTable (SQL view) — [database.md](../guides/database.md)
```

- **Naming:** `User.php`, `UserController.php`, `UserModel.php`, `UserTable.php` (`UserAccessTable extends ViewTable`).
- **URL:** Apache/Nginx/FrankenPHP → `/api/{Service}/{method}` (no routes file). OpenSwoole → `SERVICE_IN_URL_SECTION` / `METHOD_IN_URL_SECTION` (defaults `1`/`2`, no automatic `api` hop).
- **Properties:** `_prefix` ignored on INSERT/UPDATE (aggregations); `protected` = DB column omitted from default API payloads (`Table::payloadFields()` / `createList()`); property names = column / view-alias names.

---

## Runtimes

| | Apache / Nginx / FrankenPHP classic | FrankenPHP worker | OpenSwoole |
|---|---|---|---|
| API base | `ApiService` / `ProtectedApiService` | same | same (deprecated: `Swoole*`) |
| Bootstrap | `Bootstrap` (may `die`) | `FrankenPhpBootstrap` (no `die`) | `SwooleBootstrap` (no `die`) |
| Request adapter | `StandardHttpRequest` | `StandardHttpRequest` | `SwooleRequest` |
| Edge path deny | `.htaccess` / `nginx.conf` / `Caddyfile` | `Caddyfile` + `SecurityManager` | `SecurityManager` |
| DB connection | `connection-pdo` | `connection-pdo` | `connection-openswoole` |

Deep guides: [openswoole.md](../guides/openswoole.md) · [frankenphp.md](../guides/frankenphp.md).

---

## Auth, Family Trust & Rate Limit

- **Authenticated CRUD:** extend `ProtectedApiService` and call `parent::__construct($request, ['admin'])` (or `null`/`[]` for any authenticated user). Public services extend `ApiService` (can still call `$this->requireAuth(['role'])` or `$this->request->auth()`).
- **Status codes:** **401** missing/unextractable token · **403** invalid token or wrong role.
- **JWT:** HS256 default (`TOKEN_SECRET`); RS256 mint (`createAsymmetric*()`) & verify (`TOKEN_VERIFY_ALG=RS256` + `TOKEN_PUBLIC_KEY` / `TOKEN_PUBLIC_KEY_PATH`); custom JWKS/OIDC verifiers plug in via `TokenVerifierFactory::setDefault(TokenVerifierInterface)`. No HS256↔RS256 auto-fallback.
- **Family trust (m2m):** `$this->requireInternalService()` (`GEMVC_INTERNAL_SECRET` HMAC). Caller: `ServiceCall::to('auth')->post(...)->withInternalTrust()->run()` (`GEMVC_SERVICES_JSON`).
- **Global rate limit (automatic):** set `REQUEST_RATE_LIMIT_PER_SEC > 0` + `REQUEST_RATE_LIMIT_DRIVER=apcu|redis|both|none` in `.env` (no Redis↔APCu auto-fallback; see `src/core/RateLimiter.php` PHPDoc). Per-service: `$this->requireRateLimit*()`.

---

## CRUD & Flagship Lists (`createList`)

```php
// API
public function create(): JsonResponse {
    if (!$this->request->definePostSchema(['name' => 'string', 'email' => 'email', 'password' => 'string'])) {
        return $this->request->returnResponse();
    }
    return $this->callController(new UserController($this->request))->create();
}

// Controller
public function create(): JsonResponse {
    $model = $this->createModel(new UserModel());
    $model = $this->request->mapPostToObject($model, ['email' => 'email', 'name' => 'name', 'password' => 'setPassword()']);
    return $model instanceof UserModel ? $model->createModel() : $this->request->returnResponse();
}

// Model → insertSingleQuery() / Response::created($this, 1, '...')
// Table → $this->select()->where('email', $email)->limit(1)->run()
```

```php
// Lists: API allowlists (GET find_like=, filter_by=, sort_by / sort_by_asc, page_number)
$this->request->findable(['name' => 'string', 'email' => 'email']);
$this->request->filterable(['role' => 'string']);
$this->request->sortable(['id', 'name', 'created_at']);
return $this->callController(new UserController($this->request))->list();

// Controller (prefer explicit columns)
return $this->createList($this->createModel(new UserModel()), 'id,name,email,created_at');
```

Full 4-layer samples: [examples/README.md](../examples/README.md). Responses: `Response::success` (200), `created` (201), `updated` (**209**), `deleted` (**210**), `badRequest` (400), `unauthorized` (401), `forbidden` (403), `notFound` (404), `unprocessableEntity` (422), `tooManyRequests` (429), `internalError` (500).

---

## Database (`Table` / `ViewTable`) & Money

- Physical tables extend `Table` (`getTable()`, `$_type_map`, `defineSchema()`). SQL views extend `ViewTable` (`defineView()`, optional `viewDependsOn()`; row writes blocked).
- **PK:** `public int $id` creates PK/AI via `db:migrate`; `$this->setPrimaryKey('uuid', 'uuid')` sets runtime ORM identity (`Schema::primary()` / `autoIncrement()` are not migrate DDL today).
- **Soft delete:** `safeDeleteQuery()` / `restoreQuery()`.
- **Multi-DB:** `DB_DRIVER=mysql|pgsql|sqlite` (same Table code; dialects auto-selected).
- **Money / concurrent transfers:** `public string $amount` + `$_type_map = ['amount' => 'decimal']` + `decimalValuePost()` (never `float`). Concurrent updates: `beginTransaction()` → `select()->whereIn(...)->orderBy('id')->forUpdate()->run()` → BCMath → `$this->updateSingleQuery()` → `commit()`. See [model.md](../guides/model.md#atomic-money-transfers-pessimistic-lock).

---

## GraphQL, CLI, APM & Auto API Docs

- **GraphQL (opt-in):** `composer require webonyx/graphql-php`; `POST /api/Graphql/query` via `GraphQlRunner::fromRequest($this->request)->execute()` and `JsonResponseBridge::dataOrThrow()`. See [graphql.md](../guides/graphql.md).
- **CLI (library):** `gemvc init --swoole|--apache|--nginx|--frankenphp [--db=mysql|postgres|sqlite]`, `gemvc db:migrate ClassName|--all`.
- **CLI (`gemvc/cli-dev`):** `create:crud|service|controller|model|table`, `db:init|list|describe|drop|unique`, `admin:setadmin|setpassword`.
- **APM:** `APM_NAME=TraceKit` + `APM_TRACE_CONTROLLER=1` + `APM_TRACE_DB_QUERY=1` (`gemvc/apm-contracts`; never hardcode TraceKit in `app/`).
- **Pluggable Responses (`gemvc/response-contracts`):** Core is pure REST (`JsonResponse` via `gemvc/response-json`); optional `HtmlResponse` + templating/data-injection (`response-html`), `ToonResponse` (`response-toon`), `FileResponse` (`response-file`), `CsvResponse` (`response-csv`), `XmlResponse` (`response-xml`), `AiStreamResponse` (`response-ai`), MCP (`response-mcp`), `GrpcResponse` (`response-grpc`).
- **Auto API docs:** Sanitization schemas (`define*Schema`, `validateOrFail`, `filterable`, `findable`, `sortable`) + return-type `DocumentableResponseInterface` + `app/mockResponse/{Service}/{method}.{ext}` (or automatic `Table::payloadFields()` inference) → `/api/index/document` and standalone `gemvc/documentation` (HTML + OpenAPI 3.1 + Postman 2.1). Legacy `mockResponse()` / `app/response_example/` are `@deprecated since 5.21.0` (removed in 6.0).

---

## DO / DON'T

- **DO:** Use all 4 layers; `ProtectedApiService` / `ApiService`; `define*Schema()`; `callController()` + `createModel()`; `ViewTable` for views; `gemvc/helper` & `gemvc/http-client`; PHPStan Level 9.
- **DON'T:** Create routes files or Eloquent relations; manually sanitize input or concatenate SQL; use `float` or raw PDO for money; `db:migrate` a plain `Table` over a view; assume `create:*` without `cli-dev`; use deprecated `Swoole*` bases.
