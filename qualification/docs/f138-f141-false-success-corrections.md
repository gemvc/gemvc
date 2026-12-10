# F-138–F-141 — Mandatory Linux qualification false-success corrections

Scope: infrastructure only. Production candidates unchanged. Windows deferred (Stage 2).

| ID | Defect | Correction |
|----|--------|------------|
| **F-138** | Suite steps always `exit 0` could leave empty `exit_code` outputs and still look green if propagate were skipped | Require non-empty recorded exits; `if: always()` on PHPStan + propagate; fail closed on missing outputs |
| **F-139** | Compose `up` success without proving a running service / real `.env` deny target | Assert running containers; require `.env` present with a real secret needle before deny probe |
| **F-140** | Public HTTP treated 301/302 as success without front-controller proof | Mandatory public probe requires HTTP **200** (connection failure / 000 still fail) |
| **F-141** | Runtime container start could race readiness; read-only mounts hid startup failures | Wait for `docker inspect` running state; use writable project mounts; non-zero on BLOCKED/FAIL only after attempted live checks |

No production `src/` changes.

## Follow-on infra corrections (post first Stage 1 dispatch)

| Issue | Classification | Fix |
|-------|----------------|-----|
| Library PHPUnit 2 failures (`Phase8a2` / `Phase1b`) with sibling `../cli-dev` | Infra layout vs accepted Docker matrix (those tests skipped without sibling) | Checkout path-wired CLI-dev as `path-clidev` |
| APCu injected failure expected false with `forceWriteFailures(1)` | Infra assertion mismatch (hit recovers once) | Use `forceWriteFailures(2)` |
| Compose live `COMPOSE_NOT_GENERATED` for sqlite+`webserver` | Infra: `webserver` is not a selectable key | Select `redis` (or synonym map) |
| FrankenPHP classic deny `/.env` → 200 | Infra used `php-server` without Caddyfile | `frankenphp run --config Caddyfile` + `SERVER_NAME=:80` |
| FrankenPHP worker ready 308 | Infra: Caddy HTTPS redirect on `localhost` | `SERVER_NAME=:80` |
| OpenSwoole ready 000 | Infra used `phpswoole/swoole` (no openswoole ext) | `gemvc/swoole` / `openswoole/swoole` + `/var/www/html` |


## F-140 body hardening (Stage 1 discovery)

HTTP 200 with PHP Fatal/TypeError HTML (Apache/Franken classic) or JSON `response_code:500`
(OpenSwoole/Franken worker) must not PASS. `rq_assert_public_ok` now rejects those bodies.

## Confirmed production defect (release blocker)

`Gemvc\Http\Request` constructor assigns `$_ENV['QUERY_LIMIT']` (string from Dotenv) to
`private int $_per_page` → `TypeError` on every request after `gemvc init` example `.env`.

- File: `src/http/Request.php:167`
- Frozen library: `02653648f33208b3e1a63ff7a313e26a1cb70cf9`
- Suggested fix (not applied — needs owner approval): `(int) ($_ENV['QUERY_LIMIT'] ?? 10)`

