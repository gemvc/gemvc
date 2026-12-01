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
| **Bootstrap** | `Bootstrap` (may `die()`) | `FrankenPhpBootstrap` (no `die()`) | `SwooleBootstrap` (no `die()`) |
| **Routing** | `/api/{Service}/{method}` (`api` hop) | `/api/{Service}/{method}` (`api` hop) | `SERVICE_IN_URL_SECTION` / `METHOD_IN_URL_SECTION` (no automatic `api` hop) |
| **Delivery** | `$response->show()` | `$response->show()` (worker loop continues) | `$response->showSwoole($swooleRes)` |

---

## Server Adapters

- **`StandardHttpRequest`** (`src/http/StandardHttpRequest.php`): reads `$_SERVER`, `$_GET`, `$_POST`, `php://input` (JSON/form for `POST`/`PUT`/`PATCH`), headers (normalized to lowercase), and `$_FILES['file']`; sanitizes inputs and builds `Request`.
- **`SwooleRequest`** (`src/http/SwooleRequest.php`): reads OpenSwoole request headers, query, body, cookies, and uploaded files (with filename/MIME sanitization) into the same `Request` class.

Both adapters populate `$request->rawBody` before parsing so `InternalTrust` can verify HMAC body hashes identically across all runtimes.

---

## Request Lifecycle (Step by Step)

1. **Sanitize & adapt:** Adapter creates a fresh `Request` per hit (never shared across worker requests).
2. **Route:** Bootstrap resolves `App\Api\{Service}` and `{method}` from URL segments (no routes file; returns 404 if missing).
3. **APM root span:** `ApmFactory::create($request)` attaches `$request->apm` when `APM_NAME` is configured.
4. **Global rate limit:** `RateLimiter::enforceFromEnv($request)` runs automatically when `REQUEST_RATE_LIMIT_PER_SEC > 0`.
5. **Dispatch:** Bootstrap instantiates the API service (`new $service($request)`) and calls `$method()`.
   - Exceptions `AuthException` (401/403), `InternalServiceException` (401/500), `RateLimitException` (429), and `ValidationException` (400) are caught and converted to `JsonResponse`.
6. **Emit & flush:** Response is sent via `show()` or `showSwoole()`, then APM traces are flushed.

---

## Unified `Request` & `Response`

Full method contracts and HTTP status codes live in inline PHPDoc:
- `src/http/Request.php` — `define*Schema()`, `validateStringPosts()`, `auth()`, `findable()` / `filterable()` / `sortable()`, `map*ToObject()`, `*ValuePost/Get()`
- `src/http/Response.php` — static factories (`200` success, `201` created, **`209`** updated, **`210`** deleted, `204`, `400`, `401`, `403`, `404`, `409`, `422`, `429`, `500`)
- `src/http/JsonResponse.php` / `src/http/HtmlResponse.php` — dual emission (`show()` vs `showSwoole()`)

Because `app/` code only touches `Request` and `Response`, **zero application code changes** are needed when moving between Apache, Nginx, FrankenPHP, and OpenSwoole.
