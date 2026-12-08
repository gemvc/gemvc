---
name: gemvc
description: >-
  Orients agents on GEMVC under a mandatory source-ingestion protocol: examine
  vendor/gemvc and src/ before any architecture advice or code; no Laravel/
  Symfony assumptions; PHPStan level 9. Covers server-agnostic PHP microservices
  (Apache/Nginx/FrankenPHP/OpenSwoole), 4 layers, automatic routing, JWT, Table/ViewTable ORM, CLI,
  @http API docs, Bootstrap/SwooleBootstrap, apm-contracts, apm-tracekit,
  http-client. Use when working in the gemvc repo, improving gemvc/library or
  vendor/gemvc packages, or when the user asks about GEMVC architecture or
  upstream improvements (trust mesh / Schema PK).
---

# GEMVC

GEMVC is a **server-agnostic** PHP framework and ecosystem for microservices (Apache / Nginx / FrankenPHP / OpenSwoole):

- **4 layers** — API → Controller → Model → Table / **ViewTable** (not Laravel/Symfony MVC)
- **Automatic routing** — no route file; URL → `app/api/{Service}.php`::{method}
- **Integrated JWT**, in-house ORM (`Table` + **`ViewTable`**), CLI (`bin/gemvc`)
- **Automatic API docs** via `@http` PHPDoc → `/api/index/document` (no Swagger)
- **HttpKernel + RouteResolver + ResponseEmitterInterface** — unified `die()`-free boot/dispatch shared by **Bootstrap** (Apache/Nginx/FrankenPHP classic), **FrankenPhpBootstrap** + worker (no `die`), and **SwooleBootstrap** (return responses; never kill worker)
- **Early security** — Apache `.htaccess`; Nginx `nginx.conf`; FrankenPHP **`Caddyfile`** (never `.htaccess`); OpenSwoole & FrankenPHP worker `SecurityManager`
- **apm-contracts** + **apm-tracekit**; **http-client** (sync + `fireAndForget`); **connection-contracts `^2.0`** (`connection-pdo ^2.0`, `connection-openswoole ^2.0`); optional `--dev` **`gemvc/cli-dev`** & **`gemvc/dev-ui`**
- More packages under github.com/gemvc; internal docs; **PHPStan level 9**

This repository is **`gemvc/library`** — engine lives in `src/`. Ecosystem packages are installed under `vendor/gemvc/` (there is no top-level `packages/` directory here). **No guessing / no Laravel-Symfony defaults** — follow [protocol.md](protocol.md).

**Protocol status:** Source under `src/` and all of `vendor/gemvc/{helper,http-client,apm-contracts,apm-tracekit,connection-*,cli-*,dev-ui}` examined. Skills [architecture.md](architecture.md) / [source-map.md](source-map.md) hold the grounded map.

## Mandatory learning order

Before answering architecture questions, writing code, or suggesting refactors:

0. **[protocol.md](protocol.md)** — Mandatory Source Code Ingestion & Deep Learning Protocol (zero-assumption, PHPStan 9, scan `vendor/gemvc` + `src/`)
1. Examine **`vendor/gemvc/`** packages (helper, http-client, apm-*, connection-*, cli-*, dev-ui) — actual implementations, not training data
2. Examine **`src/`** — `HttpKernel`/`RouteResolver`/`ApiRequestDispatcher`, `Bootstrap`/`SwooleBootstrap`/`FrankenPhp*`, `Emitter/*`, `ApiService`, `Request`/`JWTToken`/`Auth/*`, `RateLimiter`/`RateLimit/*`, `Table`/`ViewTable`, `GraphQL`, `CLI`, `startup/{apache,nginx,frankenphp,swoole}`
3. [docs/ai/INDEX.md](../../../docs/ai/INDEX.md) → [CANONICAL.md](../../../docs/ai/CANONICAL.md) → [CORE_REFERENCE.md](../../../docs/ai/CORE_REFERENCE.md)
4. This skill’s depth: [architecture.md](architecture.md) → [source-map.md](source-map.md)
5. Task guides from INDEX (ecosystem, api, graphql, controller, model, database, **openswoole**, **frankenphp**, security, apm, api-documentation, cli, helper, http-client)
6. Maintainer backlog (active only): [../../improvements/](../../improvements/) — not for app developers
7. Re-verify the specific files you will change in `src/` and/or `vendor/gemvc/<pkg>/` before proposing diffs

## Apache vs Swoole (never confuse)

Canonical deep guides: [openswoole.md](../../../docs/guides/openswoole.md) · [frankenphp.md](../../../docs/guides/frankenphp.md).

| | Apache/Nginx/FrankenPHP classic (`Bootstrap`) | FrankenPHP worker | OpenSwoole (`SwooleBootstrap`) |
|--|--|--|--|
| URL | `/api/{Service}/{method}` — `RouteResolver::MODE_API_PREFIX` (`api` hop) | same hop via `FrankenPhpBootstrap` | **No** automatic `api` hop (`RouteResolver::MODE_DIRECT`); `SERVICE_IN_URL_SECTION` / `METHOD_IN_URL_SECTION` (defaults 1/2) |
| API base | Prefer `ApiService` / `ProtectedApiService` | same | **same** (deprecated: `SwooleApiService` extends `ApiService`) |
| Controllers | `callController()` / magic `$this->XController` | same | same |
| Validation | `validatePosts` **throws**; prefer `validateOrFail()` / `definePostSchema` | same | same; legacy return style → `safeValidatePosts()` on deprecated `SwooleApiService` only |
| Lifecycle | `ClassicResponseEmitter` (`show()`) then `die` | no `die` — worker loop (`ClassicResponseEmitter`) | `processRequest()` → `SwooleResponseEmitter` (`showSwoole()`) — **never** `die`/`exit` |
| Root `/` | `Index`/`index` | same | Dev: `Developer`/`app` only when `gemvc/dev-ui` + `app/api/Developer.php` exist, else `Index`/`index` |
| Early path deny | `.htaccess` / `nginx.conf` / **Caddyfile** | **Caddyfile** + `SecurityManager` | `SecurityManager::isRequestAllowed` |
| Uploads | `$files` = `$_FILES['file']` only; raw | same as classic SAPI | Normalized (`trim` + NUL-strip on name/MIME) |

Usual schema path is the same: `definePostSchema` / `defineGetSchema` → `bool` + `return $this->request->returnResponse()` (does not throw). Cross-runtime throw helpers: `validateOrFail()` / `validateStringOrFail()`.

## Auth / rate limit / money / uploads

- `requireAuth(['admin'])` in constructor → throws `AuthException` (**401** no/unextractable token, **403** verify failed or wrong role); Bootstrap catches
- `requireRateLimit()` — global `REQUEST_RATE_LIMIT_DRIVER`; overrides `requireRateLimitApcu|Redis|Both()`; no auto-fallback; FAIL_MODE when backend down
- Money: `public string` + `$_type_map` `decimal` + `decimalValuePost()` — never `float`
- Concurrent transfers: `beginTransaction` + `forUpdate` + BCMath on one Table instance; update via `$this` — [model.md](../../../docs/guides/model.md#atomic-money-transfers-pessimistic-lock)
- Apache uploads: only `$_FILES['file']` → `$request->files`; Swoole sanitizes name/MIME

## Lists (flagship)

API: `findable` / `filterable` / `sortable` → Controller: `createList($model, 'id,name,…')` with `createModel()` for APM. Unlisted GET filters never become SQL.

## Improve GEMVC

1. Change the right package (`library` `src/` vs helper / http-client / connection-* / apm-* / cli-*)
2. Check [../../improvements/](../../improvements/) for remaining library work (Schema PK stretch; mesh Redis/nonce). **ViewTable / family trust / ServiceCall / GraphQL are shipped** — use guides.
3. Keep PHPStan level 9 ([phpstan.neon](../../../phpstan.neon)); no casual `@phpstan-ignore`
4. Preserve: 4 layers, no routes file, schema-before-input, multi-runtime (`ApiService` / `ProtectedApiService`)

## Hard Do / Don't

**DO:** Extend `ApiService`/`ProtectedApiService` (all servers), `Controller`, `Table`/`ViewTable`; schema before input; `callController`+`createModel`; prefer `gemvc/helper`, `http-client`, `apm-contracts` (`APM_NAME`, never hardcode TraceKit in app). Deprecated: `SwooleApiService`/`ProtectedSwooleApiService`.

**DON'T:** Invent routes/Eloquent; skip layers on normal HTTP services; string-concat SQL; float money; assume `create:*` without `cli-dev`; migrate a plain `Table` as a SQL view.

## Resources

- [protocol.md](protocol.md) — mandatory ingestion protocol (verbatim)
- [architecture.md](architecture.md) — request flows (code-grounded)
- [source-map.md](source-map.md) — must-know classes + footguns (`src/` + `vendor/gemvc`)
- [docs/ai/INDEX.md](../../../docs/ai/INDEX.md) · [../../../.cursorrules](../../../.cursorrules) · [docs/AGENTS.md](../../../docs/AGENTS.md) · [docs/CLAUDE.md](../../../docs/CLAUDE.md) · [docs/GEMINI.md](../../../docs/GEMINI.md) · [docs/guides/ecosystem.md](../../../docs/guides/ecosystem.md) · [../../improvements/](../../improvements/) (maintainers)
