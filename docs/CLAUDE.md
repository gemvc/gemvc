# CLAUDE.md — GEMVC for Claude Code

You are working in **`gemvc/library`** — a 4-layer, server-agnostic PHP REST microservice framework (Apache / Nginx / FrankenPHP / OpenSwoole). **Not** Laravel, Symfony, Slim, or Eloquent.

## Mandatory Read Order

1. [`ai/INDEX.md`](ai/INDEX.md) — task map + hard rules
2. [`ai/CANONICAL.md`](ai/CANONICAL.md) — 4-layer patterns, auth, rate limit, CRUD, Do/Don't
3. [`ai/CORE_REFERENCE.md`](ai/CORE_REFERENCE.md) — class map to inline PHPDoc in `src/`

Shared agent checklist: [`AGENTS.md`](AGENTS.md). Root short rules: [`.cursorrules`](../.cursorrules).

## Claude Code Rules

- Verify every method signature directly in `src/` PHPDoc (via [`ai/CORE_REFERENCE.md`](ai/CORE_REFERENCE.md)) before writing code.
- Never invent `routes.php`, Eloquent models/relations, or Laravel validators — use `gemvc/helper` and `gemvc/http-client`.
- Maintain PHPStan **Level 9** compliance — no casual `@phpstan-ignore`.
- Open one topical guide from [`ai/INDEX.md`](ai/INDEX.md) when deep detail is needed.
