# HTTP Request & Response Lifecycle

**Related:** [architecture.md](architecture.md) · [openswoole.md](openswoole.md) · [frankenphp.md](frankenphp.md) · [api.md](api.md) · `src/http/Request.php` · `src/http/Response.php`

GEMVC decouples your `app/` code from the web server by normalizing every incoming request into a single cross-server `Gemvc\Http\Request` object and emitting responses through `Gemvc\Http\ResponseInterface`.

---

## Runtime Pipeline

| Stage | Apache / Nginx / FrankenPHP classic | FrankenPHP worker | OpenSwoole |
|---|---|---|---|
| **Entrypoint** | `index.php` | `worker.php` (`FrankenPhpWorker`) | `index.php` (`OpenSwooleServer`) |
| **Edge security** | `.htaccess` / `nginx.conf` / `Caddyfile` | `Caddyfile` + `SecurityManager` | `SecurityManager` |
| **Adapter** | `StandardHttpRequest` *(deprecated: `ApacheRequest`)* | `StandardHttpRequest` | `SwooleRequest` |
| **Bootstrap wrapper** | `Bootstrap` (may `die()`) | `FrankenPhpBootstrap` (no `die()`) | `SwooleBootstrap` (no `die()`) |
| **Shared Kernel & Routing** | `HttpKernel` + `RouteResolver::MODE_API_PREFIX` (`/api/{Service}/{method}`) | `HttpKernel` + `RouteResolver::MODE_API_PREFIX` (`/api/{Service}/{method}`) | `HttpKernel` + `RouteResolver::MODE_DIRECT` (`SERVICE_IN_URL_SECTION` / `METHOD_IN_URL_SECTION`) |
| **Emitter (`ResponseEmitterInterface`)** | `ClassicResponseEmitter` (`show()`) | `ClassicResponseEmitter` (`show()`, loop continues) | `SwooleResponseEmitter` (`showSwoole($swooleRes)`) |

---

## Server Adapters

- **`StandardHttpRequest`** (`src/http/StandardHttpRequest.php`): reads `$_SERVER`, `$_GET`, `$_POST`, `php://input` (`application/json` and `application/x-www-form-urlencoded` for `POST`/`PUT`/`PATCH`), headers (normalized to lowercase, CR/LF/NUL stripped), and `$_FILES['file']` into `Request` without mutating PHP superglobals or HTML-encoding REST payloads.
- **`SwooleRequest`** (`src/http/SwooleRequest.php`): reads OpenSwoole request headers (CR/LF/NUL stripped), query, body (`application/json` and form-urlencoded for `POST`/`PUT`/`PATCH`), cookies, and uploaded files into the same `Request` class with identical REST-safe normalization.

Both adapters populate `$request->rawBody` before parsing so `InternalTrust` can verify HMAC body hashes identically across all runtimes.

---

## Request Lifecycle (Step by Step)

1. **Normalize & adapt:** Adapter creates a fresh `Request` per hit (never shared across worker requests), strips null bytes from string inputs and CR/LF/NUL from headers without mutating superglobals.
2. **Boot (`HttpKernel::boot`):** `RouteResolver::resolve()` resolves `App\Api\{Service}` and `{method}` from URL segments (no routes file) and returns `bool $isApi`, then `ApiRequestDispatcher::initializeApm()` attaches `$request->apm` when `APM_NAME` is configured.
3. **Dispatch (`HttpKernel::dispatch` → `ApiRequestDispatcher::dispatch`):**
   - Verifies the target API service file/class exists (returning 404 if missing).
   - Runs global rate limiting via `RateLimiter::enforceFromEnv($request)` automatically when `REQUEST_RATE_LIMIT_PER_SEC > 0` (uses custom `RateLimitStoreInterface` if registered via `RateLimiter::setCustomStore()`, else env driver).
   - Instantiates the API service (`new $service($request)`) and calls `$method()`.
   - Exceptions `AuthException` (401/403), `InternalServiceException` (401/500), `RateLimitException` (429), and `ValidationException` (400) are caught and converted to `JsonResponse`.
4. **Emit & flush (`ResponseEmitterInterface::emit`):** `ClassicResponseEmitter` or `SwooleResponseEmitter` delivers the response (`show()` / `showSwoole()`) and flushes APM traces via `ApiRequestDispatcher::flushApm()`.

---

## Unified `Request` & `Response`

Full method contracts and HTTP status codes live in inline PHPDoc:
- `src/http/Request.php` — `define*Schema()`, `validateStringPosts()`, `auth()`, `findable()` / `filterable()` / `sortable()`, `map*ToObject()`, `*ValuePost/Get()`
- `src/http/Response.php` — static factories (`200` success, `201` created, **`209`** updated, **`210`** deleted, `204`, `400`, `401`, `403`, `404`, `409`, `422`, `429`, `500`)
- `src/http/JsonResponse.php` / `src/http/HtmlResponse.php` — dual emission (`show()` vs `showSwoole()`); `JsonResponse` emits compact JSON in production and `JSON_PRETTY_PRINT` only in `dev`.

Because `app/` code only touches `Request` and `Response`, **zero application code changes** are needed when moving between Apache, Nginx, FrankenPHP, and OpenSwoole.
