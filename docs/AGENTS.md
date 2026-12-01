# GEMVC — Instructions for AI Coding Agents

Universal entry brief for all AI coding tools (Cursor, Claude Code, Antigravity, Copilot).  
**GEMVC is NOT Laravel, Symfony, Slim, or Eloquent** — it is a 4-layer, server-agnostic PHP REST microservice framework (Apache / Nginx / FrankenPHP / OpenSwoole).

Root short rules (ships in Composer dist): [`.cursorrules`](../.cursorrules). Tool overrides: [`CLAUDE.md`](CLAUDE.md) · [`GEMINI.md`](GEMINI.md).

## Mandatory Read Order

1. [`ai/INDEX.md`](ai/INDEX.md) — task map + hard rules
2. [`ai/CANONICAL.md`](ai/CANONICAL.md) — 4-layer patterns, auth, rate limit, CRUD, lists, multi-DB, Do/Don't
3. [`ai/CORE_REFERENCE.md`](ai/CORE_REFERENCE.md) — class map pointing to inline PHPDoc in `src/`

Open **one** topical guide under [`guides/`](guides/) only when needed (`api.md`, `controller.md`, `model.md`, `database.md`, `openswoole.md`, `frankenphp.md`, `security.md`, `graphql.md`, …).

## Pre-Answer Verification Checklist

- [ ] No routes file proposed (`/api/{Service}/{method}` auto-maps)
- [ ] All 4 layers present for new HTTP endpoints (`API → Controller → Model → Table/ViewTable`)
- [ ] Schema validation (`define*Schema()` / `validateOrFail()`) in API layer
- [ ] `ProtectedApiService` / `ApiService` used (not deprecated `Swoole*` aliases)
- [ ] `callController()` + `createModel()` used so Request/APM propagate
- [ ] SQL views extend `ViewTable` (never plain `Table`); money uses `string` + `decimal` + `forUpdate()` (never `float` / raw PDO)
- [ ] Codegen / `db:list` attributed to `gemvc/cli-dev` (not assumed in `gemvc/library`)
- [ ] Signatures verified against `src/` PHPDoc via [`ai/CORE_REFERENCE.md`](ai/CORE_REFERENCE.md) — never invented from Laravel training data

**Rule:** If unsure, read the target `src/` file or topical guide. Do not improvise Laravel-shaped code.
