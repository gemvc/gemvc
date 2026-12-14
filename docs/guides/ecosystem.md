# GEMVC Ecosystem — Packages & Modules

**Audience:** anyone choosing packages, wiring connections / helper / HTTP client / CLI · AI that must not invent Laravel-like replacements.

**Related:** [helper.md](helper.md) · [http-client.md](http-client.md) · [database.md](database.md) · [cli.md](cli.md) · [CANONICAL.md](../ai/CANONICAL.md)

## Reading map (AI)

| Need | Jump to |
|------|---------|
| Mental model / diagram | [Mental model](#mental-model) |
| Full package list | [Package catalog](#package-catalog) |
| **helper** / **http-client** | [helper.md](helper.md) · [http-client.md](http-client.md) (catalog sections under Package catalog) |
| Connections / `DB_DRIVER` | [Database connections](#database-connections) · [database.md](database.md) |
| CLI / cli-dev | [cli.md](cli.md) · [Package catalog](#package-catalog) |
| Hard rules | [Rules for AI assistants](#rules-for-ai-assistants) |

**GEMVC is not one Composer package.**  
`gemvc/library` is the **application framework** (4-layer API → Controller → Model → Table). Around it sits a set of **focused, tested, independently versioned** packages under the `gemvc/*` namespace. Apps install `gemvc/library`; Composer pulls most of the ecosystem automatically. AI assistants that only read `library/src` miss half the product.

> **Install path for apps:** `composer require gemvc/library`  
> Packages below live in `vendor/gemvc/<name>/` after install. Each has its own README (and often RELEASE_NOTES / AI docs). Prefer those over inventing Laravel-like equivalents.

---

## Mental model

```
                    ┌─────────────────────────┐
                    │     your app (app/)     │
                    │  api / controller / …   │
                    └───────────┬─────────────┘
                                │ uses
                    ┌───────────▼─────────────┐
                    │     gemvc/library       │  ← framework (this repo)
                    │  Bootstrap, ApiService, │
                    │  Table, Request, CLI…   │
                    └─┬───┬───┬───┬───┬───┬───┘
         requires     │   │   │   │   │   │
    ┌─────────────────┘   │   │   │   │   └─────────────────┐
    ▼                     ▼   ▼   ▼   ▼                     ▼
 helper              http-client  cli-base              apm-contracts
                      │            │                         │
                      │            │ suggest/dev             │
                      │            ▼                         ▼
                      │         cli-dev                 apm-tracekit
                      │
            ┌─────────┴─────────┐
            ▼                   ▼
   connection-contracts   (shared DB interfaces)
            │
    ┌───────┴────────┐
    ▼                ▼
 connection-pdo   connection-openswoole
 (Apache/Nginx)   (OpenSwoole pools)
```

**Pattern used everywhere:** *contracts* (interfaces) + *implementations* (swappable). Same idea for DB connections and APM providers.

---

## Package catalog

### Hub — `gemvc/library` (this repository)

| | |
|--|--|
| **Role** | REST microservice framework: HttpKernel / Bootstrap / FrankenPhpBootstrap / SwooleBootstrap, ApiService, Controller, Table/ViewTable ORM, Request/Response, JWT, dialects, `bin/gemvc` entry |
| **Pulls in** | helper, connection-contracts, connection-pdo, response-contracts, response-json, apm-*, http-client, cli-base (see `composer.json` `require`) |
| **Optional** | **`gemvc/connection-openswoole`** (`^2.0`, suggest — OpenSwoole/Hyperf only; `gemvc init --swoole` installs it), `gemvc/cli-dev` (`^2.0`), `gemvc/dev-ui` (`^1.0`), `gemvc/documentation` (`^1.0`), `gemvc/response-{html,toon,file,csv,xml,ai,mcp,grpc}` (`^1.0`), and `webonyx/graphql-php` via `suggest` ([graphql.md](graphql.md)) |
| **Docs** | [docs/README.md](../README.md), [ai/CANONICAL.md](../ai/CANONICAL.md) |

---

### Responses & Auto-Documentation — `gemvc/response-contracts` (`^1.0`)

Following the same *contracts + swappable implementations* pattern as `connection-contracts`:

| Package | Status | Role |
|---------|--------|------|
| **`gemvc/response-contracts`** | **Core (`require`)** | Zero-dependency `ResponseInterface`, `DocumentableResponseInterface`, and `ResponseDocSpec` |
| **`gemvc/response-json`** | **Core (`require`)** | Default structured JSON response (`Gemvc\Response\Json\JsonResponse`; `Gemvc\Http\JsonResponse` extends it for 100% BC) |
| **`gemvc/response-html`** | Optional (`suggest`) | HTML web page response with zero-dependency XSS-safe `TemplateEngine`, layouts (`@extends`/`@section`/`@yield`), partials, and fluent data injection (`with()`/`withData()`) |
| **`gemvc/response-toon`** | Optional (`suggest`) | **TOON** (Token-Oriented Object Notation) compact response format for LLM / AI agents (`text/toon`) |
| **`gemvc/response-file`** | Optional (`suggest`) | File downloads & inline streaming (8 KB chunked SAPI + OpenSwoole zero-copy `sendfile()`) |
| **`gemvc/response-csv`** | Optional (`suggest`) | RFC 4180 CSV export with optional Excel UTF-8 BOM |
| **`gemvc/response-xml`** | Optional (`suggest`) | DOM-safe XML HTTP response |
| **`gemvc/response-ai`** | Optional (`suggest`) | AI Streaming (`text/event-stream` SSE & `application/x-ndjson`) across Apache/Nginx/FrankenPHP/OpenSwoole |
| **`gemvc/response-grpc`** | Optional (`suggest`) | gRPC HTTP/2 5-byte length-prefixed Protobuf response with `grpc-status` / `grpc-message` trailers |
| **`gemvc/response-mcp`** | Optional (`suggest`) | Model Context Protocol (MCP) JSON-RPC 2.0 & Streamable HTTP (SSE) response for AI agents |
| **`gemvc/documentation`** | Optional (`suggest`) | Standalone sanitization-driven Auto-Documentation, **OpenAPI 3.1.0**, **Postman v2.1.0**, and interactive HTML renderer |

Any response package implementing `Gemvc\Response\Contracts\ResponseInterface` + `DocumentableResponseInterface` works across `Controller`, `ControllerTracingProxy`, `ApiService`, `ApiRequestDispatcher`, `ClassicResponseEmitter`/`SwooleResponseEmitter`, APM, and `ApiDocGenerator` with zero core changes.

---

### Utilities — `gemvc/helper` (^1.1) — **core package**

| | |
|--|--|
| **Role** | **Essential** shared helpers used by the framework and your app |
| **Key classes** | `ProjectHelper` (paths, `.env`, URLs), `CryptHelper` (Argon2i), **`TypeChecker`** (schema types including `decimal`, `uuid`, `slug`, `hex`, `positive_int`, `timestamp`, `jsonb`), `FileHelper` / `ImageHelper`, `TypeHelper`, monitoring helpers |
| **Installed with** | `gemvc/library` (do not treat as a standalone utility kit for non-GEMVC apps) |
| **Library docs** | **[helper.md](helper.md)** |
| **Docs in vendor** | `vendor/gemvc/helper/README.md`, `RELEASE_NOTES.md` |

When validating HTTP input, types come from **helper**, not from inventing Laravel validation rules.

---

### Database connections

Table ORM **requires** these packages (pulled in by `gemvc/library`). Without them, `DatabaseManagerFactory` cannot supply connections and the Table layer cannot run queries.

#### Call path

```
Table → PdoQuery → UniversalQueryExecuter → DatabaseManagerFactory
  → connection-pdo (Apache/Nginx/CLI)  OR  connection-openswoole (pools)
  ← both implement connection-contracts
```

See the full stack in [database.md — Under the hood](database.md#under-the-hood-connection-stack).

#### `gemvc/connection-contracts` (^2.0)

| | |
|--|--|
| **Role** | Framework-agnostic **interfaces** only: `ConnectionInterface` (transactions + `release()`), `ConnectionManagerInterface` (`getConnection()` + `releaseConnection($conn, $discard = false)`) |
| **Why it exists** | Library/query layer depends on contracts; PDO vs OpenSwoole implementations stay swappable |
| **Docs** | `vendor/gemvc/connection-contracts/README.md` |

#### `gemvc/connection-pdo` (^2.0)

| | |
|--|--|
| **Role** | **PDO** connection manager for Apache/Nginx/FrankenPHP classic (and CLI). Builds DSN from `DB_DRIVER` / `DB_*` — **MySQL, PostgreSQL, SQLite** |
| **Pooling** | Simple cache / optional persistent connections with broken-connection discard — **not** a Hyperf-style pool |
| **Key pieces** | `PdoConnection` (manager) + `PdoConnectionAdapter` |
| **Docs** | `vendor/gemvc/connection-pdo/README.md`, `CHANGELOG.md` |

#### `gemvc/connection-openswoole` (^2.0)

| | |
|--|--|
| **Role** | **True connection pooling** for OpenSwoole (Hyperf pool), `O(1)` tracking, broken-connection discard, coroutine-safe errors, idle pool flush, and live pool stats |
| **Drivers** | MySQL (primary), **PostgreSQL** supported; same contracts |
| **When used** | OpenSwoole only. **Not** a hard dependency of `gemvc/library` — install via `composer require gemvc/connection-openswoole` or `gemvc init --swoole`. `WebserverDetector` → `swoole` and class exists; else factory falls back to PDO |
| **Docs** | `vendor/gemvc/connection-openswoole/README.md`, `RELEASE_NOTES.md`; library runtime behavior: [openswoole.md](openswoole.md) |

**AI rules:**

- Do not hardcode “always PDO” or “always MySQL”. **Runtime** chooses PDO vs OpenSwoole; **`DB_DRIVER`** chooses SQL engine.
- Do not `new PDO` / invent pools in `app/` — use Table/Model only.
- Do not confuse `TableComponents\ConnectionManager` with `ConnectionManagerInterface`.
- Deep how-to: [database.md](database.md#under-the-hood-connection-stack).

---

### APM (Application Performance Monitoring)

#### `gemvc/apm-contracts` (^1.6)

| | |
|--|--|
| **Role** | **Foundation:** `ApmInterface`, `AbstractApm`, **`ApmFactory`**, toolkit contracts — pluggable providers without changing app code |
| **Unified env** | `APM_NAME`, `APM_ENABLED`, `APM_SAMPLE_RATE`, `APM_TRACE_*`, … |
| **Docs** | `vendor/gemvc/apm-contracts/README.md` · library [apm.md](apm.md) |

#### `gemvc/apm-tracekit` (^2.2)

| | |
|--|--|
| **Role** | **One** provider (OTLP-style traces, batching). Ships with library today — not the only possible backend |
| **Config** | `APM_NAME=TraceKit` + unified `APM_*`; optional `TRACEKIT_API_KEY` / `TRACEKIT_ENDPOINT` / … |
| **Setup** | `php vendor/bin/tracekit init` (when available) |
| **Docs** | `vendor/gemvc/apm-tracekit/README.md` |

**AI rule:** New APM vendors implement **`apm-contracts`**; they do **not** fork `library` or hardcode TraceKit. App code keeps using `callController()` / `createModel()` / `$request->apm`.

---

### HTTP outbound calls — `gemvc/http-client` (^1.2) — **core package**

| | |
|--|--|
| **Role** | Sync + async HTTP **client** (calling *other* APIs), environment-aware (native / Swoole coroutines) |
| **Key classes** | `HttpClient`, `AsyncHttpClient`, `SwooleHttpClient`, typed exceptions |
| **Also** | Usable outside GEMVC; library `ApiCall` / `AsyncApiCall` / **`ServiceCall`** use it internally |
| **Library docs** | **[http-client.md](http-client.md)** (includes family `ServiceCall`) |
| **Docs** | `vendor/gemvc/http-client/README.md`, `CHANGELOG.md` |

Do not confuse with inbound `Gemvc\Http\Request` (library). Client = outbound.

---

### CLI

#### `gemvc/cli-base` (^1.0.1)

| | |
|--|--|
| **Role** | Internal CLI **foundation**: `Command`, `CliColor`, `CliLine`, `FileSystemManager`, codegen abstracts, `InstallControl` |
| **Who uses it** | `library` init/migrate commands + `cli-dev` codegen |
| **AI docs** | **`vendor/gemvc/cli-base/AI-Assistant.md`** (mandatory before changing cli-base) |
| **Docs** | `vendor/gemvc/cli-base/README.md` |

#### `gemvc/cli-dev` (`^2.0`) — **require-dev**

| | |
|--|--|
| **Role** | Development commands: `create:crud|service|controller|model|table`, `db:init|list|describe|drop|unique`, `admin:*` |
| **Install** | `composer require --dev gemvc/cli-dev` |
| **Docs** | `vendor/gemvc/cli-dev/README.md`, `CLI_DEV.md`, [github.com/gemvc/cli-dev](https://github.com/gemvc/cli-dev) |

**Always-on library CLI** (no cli-dev): `gemvc init`, `gemvc db:migrate` only.

**AI rule:** If `create:crud` “does not exist”, install `cli-dev` — do not invent a routes file or artisan clone.

---

### Dev UI — `gemvc/dev-ui` (^1.0) — **require-dev**

| | |
|--|--|
| **Role** | Optional development SPA, project Assistant, and dev Monitoring surfaces (`Gemvc\Core\Developer\*`, `Gemvc\Core\Assistant\*`, `Gemvc\Core\Monitoring\*`) extracted from `gemvc/library` in v5.17.0 |
| **Install** | `composer require --dev gemvc/dev-ui` (never install in production) |
| **Docs** | `vendor/gemvc/dev-ui/README.md`, [github.com/gemvc/dev-ui](https://github.com/gemvc/dev-ui) |

---

## What lives where (decision table)

| Need | Package / place |
|------|------------------|
| 4-layer API, Table/ViewTable ORM, JWT Request, Bootstrap, GraphQL | `gemvc/library` |
| Default JSON API response (`JsonResponse`) | `gemvc/response-json` (+ `gemvc/response-contracts`) |
| HTML web pages, XSS-safe templates, layouts & data injection | `gemvc/response-html` (opt-in) |
| TOON, File streaming, CSV, XML, AI SSE/NDJSON, MCP, gRPC responses | `gemvc/response-{toon,file,csv,xml,ai,mcp,grpc}` (opt-in) |
| Standalone Auto-Docs, OpenAPI 3.1 & Postman 2.1 | `gemvc/documentation` (opt-in) |
| Schema type check (`decimal`, `uuid`, …) | `gemvc/helper` → `TypeChecker` |
| Password hash | `gemvc/helper` → `CryptHelper` |
| Apache/Nginx/FrankenPHP DB connection | `gemvc/connection-pdo` |
| OpenSwoole pooled DB | `gemvc/connection-openswoole` |
| DB interfaces only | `gemvc/connection-contracts` |
| Call external / sibling HTTP APIs | `gemvc/http-client` (+ library `ServiceCall` for family HMAC) |
| GEMVC Mesh (optional, not required by library) | HTTP foundation completed/published/validated (technical preview): contracts `0.4.1`, identity `0.1.3`, http `0.2.1`, registry `0.1.0`, sync `0.1.0`, JWT adapter `mesh-auth-gemvc` `0.1.0` (library `5.22.5`), Aggregator `mesh-aggregator` `0.1.0` — [mesh/ARCHITECTURE.md](../mesh/ARCHITECTURE.md) · [mesh/ROADMAP.md](../mesh/ROADMAP.md) |
| Distributed tracing | `gemvc/apm-contracts` + `gemvc/apm-tracekit` |
| Project init / migrate | `gemvc/library` CLI |
| Codegen / db:list / admin | `gemvc/cli-dev` (`--dev`) |
| Dev UI / Assistant / Monitoring | `gemvc/dev-ui` (`--dev`) — [github.com/gemvc/dev-ui](https://github.com/gemvc/dev-ui) |
| CLI colors / Command base | `gemvc/cli-base` |

---

## Rules for AI assistants

1. **Read first:** `docs/ai/INDEX.md` → `CANONICAL.md` → `CORE_REFERENCE.md` (points to inline PHPDoc in `src/`).
2. **GEMVC = ecosystem.** Never describe it as “a single PHP file framework” or “Laravel without routes.”
3. **Core packages:** always prefer **`gemvc/helper`** and **`gemvc/http-client`** over inventing validators, crypto, or HTTP clients — [helper.md](helper.md) · [http-client.md](http-client.md).
4. **Prefer Composer packages** already required by `library` over copying helper/DB/APM code into `app/`.
5. **Read package READMEs** under `vendor/gemvc/<pkg>/` when changing connection, APM, CLI, TypeChecker, or outbound HTTP.
6. **Contracts first:** new DB drivers or APM providers implement contracts packages; do not patch Table/Bootstrap with vendor-specific ifs when a package already exists.
7. **Versions matter:** `helper ^1.1` for new schema types; `connection-contracts ^2.0`, `connection-pdo ^2.0`, and `connection-openswoole ^2.0` (`2.0.1+`) for contract transactions, `$discard` eviction, and pooling fixes; `apm-contracts ^1.6` / `apm-tracekit ^2.2`; `gemvc/cli-dev` `^2.0` for view-aware `db:list` (2.0.0 removes the duplicate `CommandCategories` FQCN).
8. **cli-dev is optional** in production apps — codegen is a *dev* dependency by design.

---

## Related library docs

- [api.md](api.md) — API layer (schema, auth, call Controller)  
- [helper.md](helper.md) — **`gemvc/helper`** (TypeChecker, CryptHelper, …)  
- [http-client.md](http-client.md) — **`gemvc/http-client`** (outbound HTTP)  
- [cli.md](cli.md) — CLI entry (package split / workflows); [cli-reference.md](cli-reference.md) for full flags  
- [database.md](database.md) — Table ORM + dialects (uses connection packages under the hood)  
- [apm.md](apm.md) — tracing env flags; `callController` / `createModel` on all runtimes
- [mesh/ARCHITECTURE.md](../mesh/ARCHITECTURE.md) — GEMVC Mesh packages (not family `ServiceCall`)  
- [installation.md](installation.md) — first install pulls the ecosystem via Composer  
