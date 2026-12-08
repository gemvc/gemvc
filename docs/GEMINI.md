# GEMINI.md — GEMVC for Antigravity

**Audience:** Google Antigravity (Gemini) agents.  
**Precedence:** Overrides conflicting lines in [`AGENTS.md`](AGENTS.md).

You are in **`gemvc/library`** — a 4-layer, server-agnostic PHP REST microservice framework (Apache / Nginx / FrankenPHP / OpenSwoole). **Not** Laravel, Symfony, Slim, or Eloquent.

## Session Start (Mandatory)

1. [`ai/INDEX.md`](ai/INDEX.md) — task map + hard rules
2. [`ai/CANONICAL.md`](ai/CANONICAL.md) — 4-layer patterns, auth, rate limit, CRUD, Do/Don't
3. [`ai/CORE_REFERENCE.md`](ai/CORE_REFERENCE.md) — class map to inline PHPDoc in `src/`

Shared brief & checklist: [`AGENTS.md`](AGENTS.md). Root short rules: [`.cursorrules`](../.cursorrules). Map: [`../llms.txt`](../llms.txt).

## Antigravity Rules

- **Do not answer from general PHP-framework training data.** Verify contracts in `src/` PHPDoc or the topical guide in [`ai/INDEX.md`](ai/INDEX.md).
- **Global rate limit is automatic:** `Bootstrap` / `FrankenPhpBootstrap` / `SwooleBootstrap` delegate via `HttpKernel` → `ApiRequestDispatcher::dispatch()`, which calls `RateLimiter::enforceFromEnv($request)` whenever `REQUEST_RATE_LIMIT_PER_SEC > 0` (see `src/core/RateLimiter.php` PHPDoc).
- Prefer existing `gemvc/*` packages over new validators, curl wrappers, or PDO pools in `app/`.
- PHPStan level **9** — no casual ignores.
