# AI Assistants — Read First

**GEMVC is NOT Laravel or Symfony.** Do not invent routes files, Eloquent, or magic relations.

**Entry points:** root [`.cursorrules`](../../.cursorrules) · briefs [`../AGENTS.md`](../AGENTS.md) / [`../CLAUDE.md`](../CLAUDE.md) / [`../GEMINI.md`](../GEMINI.md) · map [`../../llms.txt`](../../llms.txt).

## Mandatory Reading Order

1. **[CANONICAL.md](CANONICAL.md)** — 4-layer architecture, auth, CRUD, lists, multi-DB, Do/Don't
2. **[CORE_REFERENCE.md](CORE_REFERENCE.md)** — class map pointing to inline PHPDoc in `src/` (single source of truth)

## Task-to-Guide Map

| Task | Open |
|------|------|
| **Ecosystem packages (`gemvc/*`)** | [../guides/ecosystem.md](../guides/ecosystem.md) |
| **`gemvc/helper`** (`TypeChecker`, `CryptHelper`, …) | [../guides/helper.md](../guides/helper.md) |
| **`gemvc/http-client`** & **`ServiceCall`** (family HMAC) | [../guides/http-client.md](../guides/http-client.md) |
| **GEMVC Mesh** (HTTP foundation complete; remaining phases) | [../mesh/ARCHITECTURE.md](../mesh/ARCHITECTURE.md) · [../mesh/DEVELOPMENT-HANDOVER.md](../mesh/DEVELOPMENT-HANDOVER.md) |
| **API layer** (schema, auth, list allowlists, rate limit) | [../guides/api.md](../guides/api.md) |
| **GraphQL** (`POST /api/Graphql/query`) | [../guides/graphql.md](../guides/graphql.md) |
| **Controller** (`createModel`, `createList`) | [../guides/controller.md](../guides/controller.md) |
| **Model** (business logic, composition, atomic money transfers) | [../guides/model.md](../guides/model.md) |
| **Database** (`Table`, `ViewTable`, `db:migrate`, `forUpdate`) | [../guides/database.md](../guides/database.md) · samples: [../examples/README.md](../examples/README.md) |
| **Security** (JWT, rate limit, family trust HMAC) | [../guides/security.md](../guides/security.md) |
| **OpenSwoole** (isolation, pooling, no-`die()`, FAQ) | [../guides/openswoole.md](../guides/openswoole.md) |
| **FrankenPHP** (classic + worker, Caddyfile) | [../guides/frankenphp.md](../guides/frankenphp.md) |
| **HTTP lifecycle / adapters** | [../guides/http-lifecycle.md](../guides/http-lifecycle.md) |
| **Install → first API call** | [../guides/installation.md](../guides/installation.md) |
| **Init failure / partial install recovery** | [../guides/installation-recovery.md](../guides/installation-recovery.md) |
| **CLI** (`init`, `db:migrate`, `gemvc/cli-dev`) | [../guides/cli.md](../guides/cli.md) · flags: [../guides/cli-reference.md](../guides/cli-reference.md) |
| **Codegen templates** (`cli-dev`) | [../guides/templates.md](../guides/templates.md) |
| **APM** (`gemvc/apm-contracts`, `callController`/`createModel`) | [../guides/apm.md](../guides/apm.md) |
| **Auto API docs** (`@http`, `app/mockResponse/{Service}/{method}.{ext}`) | [../guides/api-documentation.md](../guides/api-documentation.md) |
| **Internals / Philosophy** | [../guides/architecture.md](../guides/architecture.md) · [../ARCHITECTURE.md](../ARCHITECTURE.md) |
| **Releases / Changelog** | [../releases/README.md](../releases/README.md) (skip unless version/migration task) |

## Hard Rules (Never Violate)

- **Ecosystem first:** use `gemvc/helper`, `gemvc/http-client`, `gemvc/apm-contracts`, `gemvc/connection-*` — never reinvent validators, crypto, curl wrappers, or PDO pools.
- **4 layers:** `API → Controller → Model → Table/ViewTable`. Never create a routes file (`/api/{Service}/{method}`).
- **Service bases:** `ProtectedApiService` (authenticated) or `ApiService` (public) on **all** servers. Never use deprecated `SwooleApiService` / `ProtectedSwooleApiService`.
- **Validation:** always call `definePostSchema()` / `defineGetSchema()` (or `validateOrFail()`); never manually sanitize inputs.
- **SQL views:** extend `ViewTable` + `defineView()` + `gemvc db:migrate`; never `db:migrate` a plain `Table` over a view or invent Eloquent relations.
- **APM & lists:** use `callController()` + `createModel()`, and `findable`/`filterable`/`sortable` + `createList()`.
- **Rate limit:** global `.env` (`REQUEST_RATE_LIMIT_*`) enforced by Bootstrap; per-service `requireRateLimit*()`. Drivers: `apcu|redis|both|none` — **no auto-fallback**.
- **Family trust:** `requireInternalService()` (`GEMVC_INTERNAL_SECRET`) + `ServiceCall::to(...)->withInternalTrust()->run()`. That is not GEMVC Mesh (`gemvc/mesh-*`).
- **Money:** `public string` + `$_type_map` `decimal` — never `float`; concurrent transfers use `beginTransaction()` + `forUpdate()` + BCMath on `$this`.
- **CLI split:** only `init` and `db:migrate` ship in `gemvc/library`; `create:*`, `db:list|describe|drop`, `admin:*` require `composer require --dev gemvc/cli-dev`.
