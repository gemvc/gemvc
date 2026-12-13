# GEMVC Security

**Audience:** auth, schema hardening, uploads, production checklist.

**Related:** [api.md](api.md) · [helper.md](helper.md) · [http-lifecycle.md](http-lifecycle.md) · [openswoole.md](openswoole.md) · [frankenphp.md](frankenphp.md) · [CANONICAL.md](../ai/CANONICAL.md)

GEMVC is architected with **security-by-design**: multi-layered defense from request arrival to database operations.

> **Key point:** Much security is automatic on inbound requests (header/input sanitization; SQL via prepared statements in the Table path). **You must still call** `define*Schema()` and `auth()` / `requireAuth()` (and `requireInternalService()` for family-only routes). Path blocking via `SecurityManager` runs on **OpenSwoole** (`OpenSwooleServer`) and **FrankenPHP worker** (`FrankenPhpWorker`) — not on Apache/Nginx/FrankenPHP classic `Bootstrap`. Apache uses `.htaccess`; Nginx uses `nginx.conf`; FrankenPHP uses the **`Caddyfile`** (never `.htaccess`; worker adds in-process `SecurityManager` too). File signature checks and encryption are **developer calls** (`ImageHelper` / `FileHelper`).

## Reading map (AI)

| Need | Jump to |
|------|---------|
| What is automatic vs you call | [Multi-Layer Security Architecture](#multi-layer-security-architecture) |
| Edge path deny matrix | [Path protection by runtime](#path-protection-by-runtime) |
| Schema / `define*Schema` | [Layer 4: Schema Validation](#layer-4-schema-validation-request-filtering) |
| JWT / `requireAuth` / 401 vs 403 | [Layer 5: Authentication](#layer-5-authentication-authorization) |
| **Family trust** (`requireInternalService`) | [Family trust (Phase 2a)](#family-trust-phase-2a) |
| **Global / service rate limit** | [Rate limiting](#rate-limiting-optional) — drivers `apcu`/`redis`/`both`/`none`; global = `.env`; overrides in API |
| Production checklist | [Production Security Checklist](#production-security-checklist) |
| API-layer how-to | [api.md](api.md) |

**AI rule:** Do not ingest this whole file for routine CRUD (~900+ lines). Use the map; prefer [api.md](api.md) + [CANONICAL](../ai/CANONICAL.md) for auth patterns. Open sections only for the task (e.g. JWT → Layer 5).

## Multi-Layer Security Architecture

```
Request Arrives
    ↓
1. Path Access Security — OpenSwoole: SecurityManager; FrankenPHP worker: Caddyfile + SecurityManager; Apache: .htaccess; Nginx: nginx.conf; FrankenPHP classic: Caddyfile
    ↓
2. Header Sanitization (StandardHttpRequest / SwooleRequest — strips CR/LF/NUL, no superglobal mutation) AUTOMATIC
    ↓
3. Input Normalization (trim + null-byte stripping, preserves raw REST JSON/strings) AUTOMATIC
    ↓
4. Schema Validation (define*Schema) Developer calls
    ↓
5. Authentication & Authorization (JWT auth / requireAuth) Developer calls
    ↓
6. File name/MIME — Swoole normalizes upload name/MIME; Apache leaves $_FILES raw — Signature/encryption Developer calls
    ↓
7. Mass-assignment filtering — only after define*Schema Developer calls
    ↓
8. Database — Table path uses prepared statements AUTOMATIC (do not concatenate user input into SQL strings)
```

**Legend**:
- **AUTOMATIC**: Enabled by default, no developer action needed
- **Developer Calls**: Available methods developers use in their code

### Path protection by runtime

| Runtime | Mechanism | Notes |
|---------|-----------|--------|
| Apache | `.htaccess` | Startup template denies `app/`, `vendor/`, secrets |
| Nginx | `nginx.conf` | Same denies at the reverse-proxy/FPM edge |
| FrankenPHP | **`Caddyfile`** (+ worker: `SecurityManager::emitForbidden`) | Same denies; **`.htaccess` is ignored** — see [frankenphp.md](frankenphp.md) |
| OpenSwoole | `SecurityManager` | PHP-level early deny in `OpenSwooleServer` |

Do not copy Apache `.htaccess` into a FrankenPHP project expecting path protection.

### How It Works

**Apache / Nginx / FrankenPHP classic** (`Bootstrap.php`):
```php
// Edge path deny: .htaccess / nginx.conf / Caddyfile (not SecurityManager)
// Header sanitization & input normalization happen BEFORE any API code runs
new Bootstrap($request); // Handled in StandardHttpRequest without mutating superglobals
```

**OpenSwoole Environment** (`SwooleBootstrap.php`):
```php
// Security checks in OpenSwooleServer.php BEFORE Bootstrap
if (!$this->security->isRequestAllowed($requestUri)) {
    $this->security->sendSecurityResponse($response); // Returns 403
    return;
}
// THEN header sanitization & input normalization happen in SwooleRequest constructor
new SwooleBootstrap($sr->request);
```

**Result**: Your `app/api/` code receives normalized inputs and CRLF-safe headers automatically across all runtimes!

---

## Layer 1: Path Access Security

### AUTOMATIC - SecurityManager.php

**Status**: **Automatically enabled** - No developer configuration needed!

**Implementation**: GEMVC core (`OpenSwooleServer.php` lines 166–169 and `FrankenPhpWorker.php` lines 107–110) automatically checks every request before processing.

**Purpose**: Blocks direct access to sensitive application files and directories.

**Blocked Paths**:
```php
/app          // Application code
/vendor       // Composer dependencies
/bin          // Executable files
/templates    // Template files
/config       // Configuration files
/logs         // Log files
/storage      // Storage files
/.env         // Environment variables
/.git         // Version control
```

**Blocked File Extensions**:
```php
.php, .env, .ini, .conf, .config,
.log, .sql, .db, .sqlite,
.md, .txt, .json, .xml, .yml, .yaml
```

**Automatic Implementation**:
```php
// OpenSwooleServer.php (lines 166-169) — and FrankenPhpWorker.php (lines 107-110) via emitForbidden()
// AUTOMATIC - Happens for EVERY request before processing
if (!$this->security->isRequestAllowed($requestUri)) {
    $this->security->sendSecurityResponse($response); // Returns 403
    return;
}

// No developer code needed — already protected
```

**Attack Prevented**:
```
Attack: GET /app/api/User.php
Result: 403 Forbidden - "Direct file access is not permitted"

Attack: GET /.env
Result: 403 Forbidden - "Direct file access is not permitted"
```

---

## Layer 2: Header Sanitization

### AUTOMATIC - StandardHttpRequest.php & SwooleRequest.php

**Status**: **Automatically enabled** - All headers sanitized in Request adapters without mutating `$_SERVER`!

**Purpose**: Strips CR (`\r`), LF (`\n`), and null bytes (`\0`) from all HTTP headers to prevent CRLF header injection while keeping valid header values intact.

**Implementation**:
```php
// StandardHttpRequest.php & SwooleRequest.php
private function sanitizeHeaderValue(string $input): string
{
    return trim(str_replace(["\r", "\n", "\0"], '', $input));
}
```

**Sanitized Headers**:
- `HTTP_AUTHORIZATION` / `REDIRECT_HTTP_AUTHORIZATION` → Sanitized before JWT extraction
- `HTTP_USER_AGENT` → Sanitized before logging
- `HTTP_X_FORWARDED_FOR` → Sanitized for security
- All custom headers (`HTTP_*`) → Normalized to lowercase keys on `$request->headers` (original `$_SERVER` superglobal is never mutated)

**Attack Prevented**:
```
Attack:
Authorization: Bearer token123\r\nX-Injected: evil

Sanitized:
Authorization: Bearer token123X-Injected: evil  // CR/LF/NUL stripped
```

### SwooleRequest.php - Cookie Security

**Dangerous Cookie Filtering** (`setCookies()` lines 219–242, `filterDangerousCookies()` lines 250–424):
```php
// Blocks dangerous cookie names:
- Session hijacking: PHPSESSID, JSESSIONID, ASP.NET_SessionId
- Auth bypass: auth, token, jwt, api_key, password
- CSRF tokens: csrf_token, xsrf_token
- Admin tokens: admin_token, admin_session

// Blocks dangerous cookie value patterns:
- Script injection: <script>, javascript:, vbscript:
- SQL injection: UNION SELECT, INSERT INTO, DROP TABLE
- Command injection: ;, |, `, $, system, exec
- Path traversal: ../, ..\\
- Null bytes and control characters
```

---

## Layer 3: Input Normalization (REST-Safe)

### AUTOMATIC - StandardHttpRequest.php & SwooleRequest.php

**Status**: **Automatically enabled** - All string inputs are normalized when the `Request` object is created, without mutating `$_POST` / `$_GET` superglobals.

**Core Normalization Method**:
```php
// StandardHttpRequest.php (normalizeString) & SwooleRequest.php (sanitizeInput)
private function normalizeString(string $input): string
{
    return trim(str_replace("\0", '', $input));
}
```

**Why REST inputs are NOT HTML-encoded**:
- GEMVC is a REST API framework. Running `FILTER_SANITIZE_FULL_SPECIAL_CHARS` on incoming payloads corrupts legitimate REST data such as passwords containing `<>&"'`, company names (`AT&T`), and query strings (`a=1&b=2`).
- JSON responses are emitted with `Content-Type: application/json` (compact in production, `JSON_PRETTY_PRINT` only in `dev`) and are not post-processed with `html_entity_decode()`.
- XSS prevention belongs at **HTML output encoding** in clients/views and **strict schema validation** (`define*Schema()`), not by mutating incoming JSON payloads.

**What Gets Normalized** (request adapters):
- All `POST` / `GET` / `PUT` / `PATCH` data (both `application/json` and `application/x-www-form-urlencoded` are supported for `POST`, `PUT`, and `PATCH` across all runtimes)
- All HTTP headers (CR/LF/NUL stripped)
- Query strings (`\0` stripped, `&` preserved) and request URIs (`FILTER_SANITIZE_URL`)
- **Upload name/MIME:** OpenSwoole `SwooleRequest` normalizes upload name/MIME; **Apache/Nginx/FrankenPHP `$_FILES` is passed through** and copies the upload field named **`file`** into `$request->files`.
- Dangerous cookies: filtered on **Swoole** only

**Result**: Null bytes are stripped and whitespace is trimmed consistently across all runtimes while preserving exact REST payload fidelity.

---

## Layer 4: Schema Validation (Request Filtering)

### Developer Calls - Request.php

**Status**: **Available methods** - Developers call these in their API services to validate requests.

**Purpose**: Validates and filters requests **before** business logic execution.

**Note**: Schema validation **and** auth (`auth` / `requireAuth`) require developer calls. `SecurityManager` path blocking runs in OpenSwoole and FrankenPHP worker mode (classic Apache/Nginx/FrankenPHP rely on `.htaccess` / `nginx.conf` / `Caddyfile`). File signature/encryption are helper calls.

#### 1. Unwanted Field Detection
```php
// Schema: ['email' => 'email', 'password' => 'string']
// Request: {email: "...", password: "...", is_admin: true}

REJECTED: "Unwanted post field: is_admin"
```
**Prevents**: Mass assignment attacks

#### 2. Required Field Validation
```php
// Schema: ['email' => 'email', 'password' => 'string']
// Request: {email: "user@example.com"}

REJECTED: "Missing required field: password"
```
**Prevents**: Incomplete/malformed requests

#### 3. Type Validation
```php
// Schema: ['email' => 'email', 'age' => 'int']
// Request: {email: "not-an-email", age: "twenty"}

REJECTED: 
"Invalid value for required field email, expected type: email"
"Invalid value for required field age, expected type: int"
```
**Prevents**: Type confusion attacks, SQL injection via type mismatch

#### 4. Optional Field Validation
```php
// Schema: ['email' => 'email', '?phone' => 'string']
// Request: {email: "user@example.com", phone: 12345}

REJECTED: "Invalid value for optional field phone, expected type: string"
```

**Complete Example**:
```php
// app/api/User.php
public function create(): JsonResponse {
    // Layer 1: Schema Validation
    if (!$this->request->definePostSchema([
        'name' => 'string',      // Required string
        'email' => 'email',      // Required valid email
        'password' => 'string',  // Required string
        '?phone' => 'string',   // Optional string
        '?age' => 'int'          // Optional integer
    ])) {
        return $this->request->returnResponse(); // 400 Bad Request
    }
    
    // Layer 2: String Length Validation
    if (!$this->request->validateStringPosts([
        'name' => '2|100',       // 2-100 characters
        'password' => '8|128',   // 8-128 characters
        // Optional lengths: omit key when absent — validateStringPosts has no `?` optional syntax
        // 'phone' => '10|15',
    ])) {
        return $this->request->returnResponse(); // 400 Bad Request
    }
    
    // Only valid requests reach here
    return (new UserController($this->request))->create();
}
```

**Supported Validation Types** (via `gemvc/helper` TypeChecker):
- **Basic**: `string`, `int`, `float`, `bool`, `array`
- **Advanced**: `email`, `url`, `date`, `datetime`, `json`, `jsonb`, `ip`, `ipv4`, `ipv6`, `decimal`, `uuid`, `slug`, `hex`, `positive_int`, `timestamp`, …
- **Optional in `define*Schema` only**: Prefix with `?` (e.g. `'?phone' => 'string'`). **`validateStringPosts` does not treat `?` as optional.**

**Attack Prevention Examples**:

```
Attack 1: Type Confusion
Request: {"id": "1' OR '1'='1", "email": "admin@test.com"}
Schema: ['id' => 'int', 'email' => 'email']
Result: REJECTED - "Invalid value for field id, expected type: int"

Attack 2: SQL Injection via Type Mismatch
Request: {"id": "1; DROP TABLE users; --", "name": "Hacker"}
Schema: ['id' => 'int', 'name' => 'string']
Result: REJECTED - "Invalid value for field id, expected type: int"

Attack 3: Mass Assignment
Request: {"email": "user@test.com", "password": "pass", "is_admin": true}
Schema: ['email' => 'email', 'password' => 'string']
Result: REJECTED - "Unwanted post field: is_admin"

Attack 4: Buffer Overflow
Request: {"name": "A" * 10000, "email": "user@test.com"}
Schema: ['name' => 'string', 'email' => 'email']
validateStringPosts: ['name' => '2|100']
Result: REJECTED - "String length for post 'name' is 10000, outside range (2-100)"
```

---

## Layer 5: Authentication & Authorization

### Developer Calls - JWT Token System

**Status**: **Available methods** — prefer **`ProtectedApiService`** (all servers; deprecated `ProtectedSwooleApiService` alias), or `$this->requireAuth()` on `ApiService`, or `$request->auth()` per method.

**Protected base (recommended for authenticated CRUD)**:
```php
class User extends ProtectedApiService  // all servers including OpenSwoole
{
    public function __construct(Request $request)
    {
        parent::__construct($request, ['admin']); // AuthException → 401 or 403; all methods protected
    }
}
```

**Or service-wide guard on a public base**:
```php
class User extends ApiService
{
    public function __construct(Request $request)
    {
        parent::__construct($request);
        $this->requireAuth(['admin']); // AuthException → 401 (no token) or 403 (invalid token / wrong role); all methods protected
    }
}
```

**Verification algorithms & custom verifiers (`src/http/Auth/`):**
- Default is **HS256** (`TOKEN_SECRET`).
- Optional **`TOKEN_AUDIENCE`**: when set, `JWTToken` mints `aud` and `verify()` requires that audience (string claim or array containing it). When unset, existing tokens without `aud` continue to verify. `TOKEN_ISSUER` is not an audience check.
- To verify **RS256** tokens (minted via `JWTToken::createAsymmetric*()`), set `TOKEN_VERIFY_ALG=RS256` and `TOKEN_PUBLIC_KEY` (or `TOKEN_PUBLIC_KEY_PATH`). Each verifier enforces its own algorithm strictly (no HS256↔RS256 fallback; prevents algorithm confusion).
- For **JWKS / OIDC / custom** providers, implement `Gemvc\Http\Auth\TokenVerifierInterface` and register it once at boot via `TokenVerifierFactory::setDefault($verifier)`.

### Family trust (Phase 2a)

Machine-to-machine gate for **internal** service calls. Orthogonal to end-user JWT (`requireAuth` / `ProtectedApiService`).

```php
public function oauthLogin(): JsonResponse
{
    $this->requireInternalService(); // throws InternalServiceException
    // …
}
```

```env
GEMVC_INTERNAL_SECRET=...long random...
# GEMVC_INTERNAL_SECRET_PREVIOUS=...      # optional rotation window
# GEMVC_INTERNAL_TRUST_SKEW_SECONDS=60    # default 60
# GEMVC_SERVICE_NAME=aggregator           # optional (logs / future)
```

| Header | Role |
|--------|------|
| `X-Gemvc-Internal-Timestamp` | Unix seconds |
| `X-Gemvc-Internal-Signature` | Hex HMAC-SHA256 |

Canonical string: `{METHOD}\n{path}\n{timestamp}\n{body_hash}` where `body_hash` = hex SHA-256 of **raw** body, `path` has **no** query string. Compare with `hash_equals()`. Skew default 60s.

| Failure | HTTP | `service_message` prefix |
|---------|------|--------------------------|
| Bad / missing / expired signature | **401** | `ERR_INTERNAL_TRUST_FAILED` |
| Secret missing when gate is used (fail-closed) | **500** | `ERR_INTERNAL_TRUST_MISCONFIGURED` |

Caller helper: `InternalTrust::callerHeaders($method, $path, $rawBody)` (uses `GEMVC_INTERNAL_SECRET`). Caught by `Bootstrap` / `SwooleBootstrap` / `FrankenPhpBootstrap`.

**Preferred caller (5.16+):** `ServiceCall::to('auth')->post(...)->withInternalTrust()->run()` — [http-client.md — ServiceCall](http-client.md#servicecall-phase-2b).

Outbound low-level example: [http-client.md — Family trust](http-client.md#family-trust-outbound-hmac).

**Does not** replace private networking / mTLS. User JWT alone never satisfies this gate. Caller DX: [http-client.md — ServiceCall](http-client.md#servicecall-phase-2b).

### Rate limiting (optional)

Drivers via `REQUEST_RATE_LIMIT_DRIVER`: `apcu` (default, per instance), `redis` (cluster via `RedisManager` / `REDIS_*`), `both` (simultaneous dual check — **not** failover; both backends must be available), `none` (disables Bootstrap + default `requireRateLimit()`; explicit `requireRateLimitApcu|Redis|Both()` still enforce).

**Why no auto-fallback:** silently switching Redis→APCu breaks cluster quotas and can wait on Redis timeouts before “recovering.” GEMVC uses **explicit driver + FAIL_MODE** only.

#### 1. Global — `.env` only (automatic)

```env
REQUEST_RATE_LIMIT_DRIVER=apcu
REQUEST_RATE_LIMIT_PER_SEC=20
REQUEST_RATE_LIMIT_BLOCK_SECONDS=60
REQUEST_RATE_LIMIT_SCOPE=both|ip|token
REQUEST_RATE_LIMIT_FAIL_MODE=closed
```

#### 2. Per-service / method (DX)

```php
$this->requireRateLimit();                  // global driver
$this->requireRateLimitApcu(30, 'ip');      // force APCu
$this->requireRateLimitRedis(5, 'ip', 120); // force Redis
$this->requireRateLimitBoth(10);            // force dual check
```

- Exceed → block + `error_log` + HTTP **429**. With `SCOPE=both`, all buckets for that request are blocked on exceed.
- Chosen backend(s) unavailable at start of enforce → **fail-closed** (429) unless `REQUEST_RATE_LIMIT_FAIL_MODE=open`. Mid-request write failures still deny (429); they do not switch to another driver.
- Explicit overrides still run when global `DRIVER=none`.

**How to use (developers)**

GEMVC `JWTToken::verify()` / `requireAuth()` / `Request::auth()` verify **HS256** by default (`TOKEN_SECRET`), and also support **RS256** (`TOKEN_VERIFY_ALG=RS256` with `TOKEN_PUBLIC_KEY` or `TOKEN_PUBLIC_KEY_PATH`) as well as custom JWKS/OIDC verifiers registered via `TokenVerifierFactory::setDefault(TokenVerifierInterface)`. There is no automatic HS256↔RS256 fallback.

1. **Own APIs (HS256 — default)** — set `TOKEN_SECRET` (long random string) and `TOKEN_ISSUER`. Mint as usual:

```php
use Gemvc\Http\JWTToken;

$jwt = new JWTToken();
$jwt->role = 'admin'; // comma-separated if several; required for requireAuth(['admin'])
$access  = $jwt->createAccessToken($userId);   // default 300s
$refresh = $jwt->createRefreshToken($userId);  // default 3600s
$login   = $jwt->createLoginToken($userId);    // default 7 days
```

Clients send `Authorization: Bearer {access}`. Guard services with `ProtectedApiService` or `$this->requireAuth(['admin'])`. GraphQL uses the same JWT when `app/api/Graphql.php` extends `ProtectedApiService` — [graphql.md](graphql.md).

2. **Asymmetric tokens (RS256 minting & verification)** — generate a keypair once (keep the private key on the minting host only):

```bash
openssl genpkey -algorithm RSA -pkeyopt rsa_keygen_bits:2048 -out jwt-rs256.pem
openssl rsa -in jwt-rs256.pem -pubout -out jwt-rs256.pub.pem
```

```env
# Minting service:
TOKEN_PRIVATE_KEY_PATH=/path/to/jwt-rs256.pem
# or inline PEM (literal \n is OK):
# TOKEN_PRIVATE_KEY="-----BEGIN PRIVATE KEY-----\n...\n-----END PRIVATE KEY-----"

# Verifying service (GEMVC or another app):
TOKEN_VERIFY_ALG=RS256
TOKEN_PUBLIC_KEY_PATH=/path/to/jwt-rs256.pub.pem
# or inline PEM:
# TOKEN_PUBLIC_KEY="-----BEGIN PUBLIC KEY-----\n...\n-----END PUBLIC KEY-----"
```

```php
$asymmetric = (new JWTToken())->createAsymmetricAccessToken($userId);
// also: createAsymmetricRefreshToken(), createAsymmetricLoginToken()
```

Distribute **only** `jwt-rs256.pub.pem` to verifying services (another GEMVC service with `TOKEN_VERIFY_ALG=RS256`, or any external app using `firebase/php-jwt` `new Key($publicPem, 'RS256')`). Missing private/public key fails closed (no HS256 fallback). `renew()` re-signs **HS256** with `TOKEN_SECRET`.

**Token Creation** (JWTToken.php):
```php
$token = (new JWTToken())->createAccessToken($userId);           // HS256
$rs256 = (new JWTToken())->createAsymmetricAccessToken($userId); // RS256
```

**Token Payload**:
```php
{
    "token_id": "unique-token-id",
    "user_id": 123,
    "role": "admin,user",
    "role_id": 1,
    "company_id": 5,
    "employee_id": 10,
    "branch_id": 2,
    "iat": 1234567590,
    "exp": 1234567890,
    "iss": "MyCompany",
    "type": "access"
}
```

**Token Verification** (Request.php) — per-method style:
```php
// In API Service
public function create(): JsonResponse {
    // 401 if no token; 403 if token present but invalid
    if (!$this->request->auth()) {
        return $this->request->returnResponse();
    }
    
    // 403 if authenticated but wrong role
    if (!$this->request->auth(['admin', 'moderator'])) {
        return $this->request->returnResponse();
    }
    
    // Authenticated and authorized
    return $this->callController(new UserController($this->request))->create();
}
```

| Failure | HTTP |
|---------|------|
| No token / cannot extract `Authorization` | **401** Unauthorized |
| Token present but invalid (bad signature, expired, …) | **403** Forbidden |
| Valid JWT, role not allowed | **403** Forbidden |

**Security Features**:
- **HS256 Signature** (default): `create*()` / `verify()` / `Request::auth()` use `TOKEN_SECRET` via `Hs256TokenVerifier`
- **RS256 minting & verification**: `createAsymmetric*()` signs with `TOKEN_PRIVATE_KEY*`; `TOKEN_VERIFY_ALG=RS256` verifies via `Rs256TokenVerifier` (`TOKEN_PUBLIC_KEY*`), or plug in a custom JWKS/OIDC verifier via `TokenVerifierFactory::setDefault()`
- **Expiration Validation**: Checks `exp > time()`
- **Issuer check**: when `TOKEN_ISSUER` is set (and not `undefined`), `iss` must match
- **User ID Validation**: Ensures `user_id > 0`
- **Role-Based Access Control**: Multi-role support (comma-separated, trimmed)
- **Token Renewal**: `renew()` re-signs HS256 with `TOKEN_SECRET`

**Attack Prevention**:
```
Attack 1: Forged Token
Token: "eyJhbGciOiJIUzI1NiIsInR5cCI6IkpXVCJ9.forged-payload.wrong-signature"
Result: REJECTED - "Invalid JWT token. Authentication failed"

Attack 2: Expired Token
Token: Valid signature but exp < current_time
Result: REJECTED - "Invalid JWT token. Authentication failed"

Attack 3: Role Escalation
Token: Valid token with role="user"
Request: Requires role="admin"
Result: REJECTED - "Role user not allowed to perform this action"
```

---

## Layer 6: File Security

### AUTOMATIC + Developer Calls

**Status**: 
- **File name/MIME normalization**: AUTOMATIC in `SwooleRequest` (`trim` + NUL-byte stripping)
- **File signature detection**: Use `ImageHelper` methods (magic bytes)
- **File encryption**: Use `FileHelper`/`ImageHelper` methods

### AUTOMATIC - File Name & MIME Normalization (OpenSwoole)

**SwooleRequest.php** (`normalizeFilesArray()`, lines 170–204):
```php
private function normalizeFilesArray(array $files): array
{
    foreach ($files as $key => $file) {
        // Normalize file name (strips NUL bytes and trims whitespace)
        if (is_string($file['name'])) {
            $normalized[$key]['name'] = $this->sanitizeInput($file['name']);
        }
        // Normalize MIME type (strips NUL bytes and trims whitespace)
        if (is_string($file['type'])) {
            $normalized[$key]['type'] = $this->sanitizeInput($file['type']);
        }
    }
}
```

> **Important:** `sanitizeInput()` strips null bytes (`\0`) and trims whitespace — it does **not** escape `../` or strip `\r`/`\n` from filenames or client-supplied MIME types. Always use `basename()` / generated storage filenames and verify actual file contents via magic bytes (`ImageHelper` / `finfo_file`) rather than trusting `$file['name']` or `$file['type']`.

### File Signature Detection (Magic Bytes)

**ImageHelper.php** - Validates actual file type:
```php
// ImageHelper.php - Line 202-206
public function convertToWebP(int $quality = 80): bool
{
    // Uses getimagesize() which reads FILE MAGIC BYTES!
    $info = getimagesize($this->sourceFile);
    
    if ($info === false) {
        $this->error = "Unable to get image info";
        return false; // Not a valid image!
    }
    
    // Validates actual file signature
    $image = $this->createImageFromFile($info[2]);
}
```

**File Signatures Detected**:
- **JPEG**: `FF D8 FF` (first 3 bytes)
- **PNG**: `89 50 4E 47` (first 4 bytes)
- **GIF**: `47 49 46 38` (first 4 bytes)

**Attack Prevention**:
```
Attack 1: Double Extension
File: malware.php.jpg
MIME: image/jpeg
Result: REJECTED - getimagesize() detects <?php signature (not JPEG)

Attack 2: MIME Spoofing
File: malware.php
MIME: image/jpeg (spoofed)
Result: REJECTED - Actual file signature doesn't match

Attack 3: PHP File Renamed
File: evil.php renamed to image.jpg
Result: REJECTED - Magic bytes show <?php, not image signature
```

### File Encryption

**FileHelper.php** - File encryption/decryption:
```php
// Encrypt file
$file = new FileHelper('document.pdf', 'document.pdf.enc');
$file->secret = 'my-secret-key';
$encryptedPath = $file->encrypt();

// Decrypt file
$file = new FileHelper('document.pdf.enc', 'document_decrypted.pdf');
$file->secret = 'my-secret-key';
$decryptedPath = $file->decrypt();
```

**Encryption Algorithm** (CryptHelper.php):
```php
// AES-256-CBC Encryption
- Algorithm: AES-256-CBC
- IV: Random IV per file (prevents pattern analysis)
- HMAC: SHA-256 HMAC for integrity verification
- Encoding: Base64 for safe storage
```

**Security Features**:
- **AES-256-CBC**: Industry-standard encryption
- **Random IV**: Each file encrypted uniquely
- **HMAC-SHA256**: Detects file tampering
- **Integrity Check**: `hash_equals()` prevents timing attacks

**Tampering Detection**:
```
Attack: Encrypted file modified
File: document.pdf.enc (modified bytes)
Result: DECRYPTION FAILED - "Cannot decrypt file - Secret is wrong"
         (Actually: HMAC mismatch detected!)
```

---

## Layer 7: Database Security (SQL Injection Prevention)

### AUTOMATIC - UniversalQueryExecuter.php

**Status**: **Automatically enforced** - ALL database queries use prepared statements!

**Query Preparation** (`query()`, lines 322–364):
```php
public function query(string $query): void
{
    // Validate query length (max 1MB)
    if (strlen($query) > 1000000) {
        $this->setError('Query exceeds maximum length');
        return;
    }
    
    // Prepare statement (SQL injection prevention)
    $this->statement = $this->db->prepare($query);
}
```

**Parameter Binding** (`bind()`, lines 366–388):
```php
public function bind(string $param, mixed $value): void
{
    // Automatic type detection
    $type = match (true) {
        is_int($value) => PDO::PARAM_INT,
        is_bool($value) => PDO::PARAM_BOOL,
        is_null($value) => PDO::PARAM_NULL,
        default => PDO::PARAM_STR,
    };
    
    // Bind with type safety (NOT string concatenation!)
    $this->statement->bindValue($param, $value, $type);
}
```

**Table ORM Usage**:
```php
// All queries use prepared statements automatically
$users = (new UserTable())
    ->select('id,name,email')
    ->where('email', "admin' OR '1'='1")  // Sanitized input
    ->run();

// Generated SQL:
// SELECT id,name,email FROM users WHERE email = :email
// Bound: [':email' => "admin' OR '1'='1"]
// Database treats as literal string, NOT SQL code!
```

**SQL Injection Prevention**:
```
Attack: SQL Injection
Input: "admin' OR '1'='1"
SQL: SELECT * FROM users WHERE email = :email
Bound: [':email' => "admin' OR '1'='1"]

Database Execution:
SELECT * FROM users WHERE email = 'admin\' OR \'1\'=\'1'
// Database treats entire string as literal value!

Result: SQL injection prevented
No matching user found (as expected)
```

**CRUD Operations** - All Protected:
```php
// INSERT - Uses prepared statements
$user->insertSingleQuery();

// SELECT - Uses prepared statements
$user->select()->where()->run();

// UPDATE - Uses prepared statements
$user->updateSingleQuery();

// DELETE - Uses prepared statements
$user->deleteSingleQuery();
```

---

## Complete Security Flow Example

### Attack Scenario: Malicious File Upload with SQL Injection

```
1. Attack Request:
   POST /api/Upload/upload
   File: malware.php (renamed to image.jpg)
   MIME: application/x-php
   POST: {"name": "<script>alert('XSS')</script>", "email": "admin' OR '1'='1"}
   
2. Path Access Check:
   Path allowed (/api/Upload/upload)
   
3. Header Sanitization:
   All headers have CR/LF/NUL stripped (superglobals untouched)
   
4. Input Normalization:
   Null bytes stripped and whitespace trimmed (raw REST JSON preserved)
   email: "admin' OR '1'='1" (validated in step 5)
   
5. Schema Validation:
   definePostSchema(['name' => 'string', 'email' => 'email'])
   ├─ Check email type: "admin' OR '1'='1" is NOT valid email
   └─ REJECTED: 400 Bad Request
       "Invalid value for required field email, expected type: email"
   
6. Request Stopped Here!
   No file processing
   No database queries
   Attack blocked at entry point
```

---

## Security Layers Summary

| Layer | Protection | Technique | Status |
|-------|-----------|-----------|--------|
| Path Access | File access blocking | SecurityManager / `.htaccess` / `nginx.conf` / `Caddyfile` | Blocked |
| Header Sanitization | CRLF header injection | `sanitizeHeaderValue()` (strips `\r`, `\n`, `\0`) | Protected |
| Input Normalization | Null-byte & whitespace hygiene | `normalizeString()` / `sanitizeInput()` (no HTML-encoding of REST JSON) | Normalized |
| Schema Validation | Request filtering | TypeChecker + `define*Schema()` | Validated |
| Type Validation | Type safety | `TypeChecker::check()` | Enforced |
| Authentication | Token security | JWT HS256 / RS256 verify + exp; pluggable `TokenVerifierInterface` | Verified |
| Authorization | Role-based access | Role checking | Enforced |
| File Name Normalization | Null-byte hygiene | `sanitizeInput()` (Swoole) | Normalized |
| File MIME Normalization | Null-byte hygiene | `sanitizeInput()` (Swoole) | Normalized |
| File Signature Detection | Type spoofing | `getimagesize()` magic bytes (`ImageHelper`) | Verified |
| File Encryption | Confidentiality | AES-256-CBC + HMAC (`FileHelper`) | Encrypted |
| Database | SQL injection | Prepared statements | Prevented |

---

## Additional Security Features

### Password Security (CryptHelper.php)

**Argon2i Hashing**:
```php
// Password hashing
$hashedPassword = CryptHelper::hashPassword($password);
// Uses: PASSWORD_ARGON2I (industry standard)

// Password verification
$isValid = CryptHelper::passwordVerify($password, $hashedPassword);
```

**Security Features**:
- **Argon2i**: Memory-hard hashing algorithm
- **Automatic Salt**: Unique salt per password
- **No Plain Text**: Passwords never stored in plain text

### Error Handling Security

**Secure Error Responses**:
- Unhandled exceptions on API routes are converted into canonical JSON error envelopes (`Response::internalError()`) and recorded in APM traces without leaking raw stack traces in production.
- Non-API web exceptions in `Bootstrap::handleWebRequest()` set HTTP `500` and record the exception in APM (`src/core/Bootstrap.php:145–150`).

**Prevents**: Raw stack trace exposure and sensitive data leakage

---

## Attack Prevention Matrix

| Attack Type | Attack Vector | GEMVC Protection | Result |
|------------|--------------|------------------|--------|
| **XSS (REST API)** | `<script>alert('XSS')</script>` | `Content-Type: application/json` + schema validation (HTML output encoding belongs in client/view) | Mitigated |
| **SQL Injection** | `admin' OR '1'='1` | Prepared statements | Prevented |
| **Path Traversal** | `../../../etc/passwd` | Path blocking (`SecurityManager` / edge config) | Prevented |
| **File Upload** | `malware.php.jpg` | Signature detection (`ImageHelper`) | Prevented |
| **MIME Spoofing** | PHP file with `image/jpeg` MIME | Magic byte verification | Prevented |
| **Mass Assignment** | `{is_admin: true}` | Schema validation (`define*Schema()`) | Prevented |
| **Type Confusion** | `id: "1' OR '1'='1"` | Type validation | Prevented |
| **Header Injection** | `\r\n` in headers | `sanitizeHeaderValue()` (strips `\r`, `\n`, `\0`) | Prevented |
| **JWT Forgery** | Modified token | Signature verification |  Prevented |
| **Token Replay** | Expired token | Expiration check |  Prevented |
| **Role Escalation** | User accessing admin endpoint | Authorization check |  Prevented |
| **Buffer Overflow** | 10,000 char string | Length validation |  Prevented |
| **File Tampering** | Modified encrypted file | HMAC verification |  Prevented |

---

## Security Configuration

### Environment Variables (.env)

```env
# JWT Security
TOKEN_SECRET='your-very-long-random-secret-key-here'
TOKEN_ISSUER='MyCompany'
ACCESS_TOKEN_VALIDATION_IN_SECONDS=300
REFRESH_TOKEN_VALIDATION_IN_SECONDS=3600
LOGIN_TOKEN_VALIDATION_IN_SECONDS=604800
# Optional RS256 minting & verification (set TOKEN_VERIFY_ALG=RS256 to verify RS256 in Request::auth)
# TOKEN_VERIFY_ALG=RS256
# TOKEN_PRIVATE_KEY_PATH=/path/to/jwt-rs256.pem
# TOKEN_PUBLIC_KEY_PATH=/path/to/jwt-rs256.pub.pem
# TOKEN_PRIVATE_KEY="-----BEGIN PRIVATE KEY-----\n...\n-----END PRIVATE KEY-----"
# TOKEN_PUBLIC_KEY="-----BEGIN PUBLIC KEY-----\n...\n-----END PUBLIC KEY-----"


# Database Security
DB_HOST_CLI_DEV=localhost    # For CLI commands
DB_HOST=db                   # For application (Docker)
DB_PASSWORD='strong-database-password'
DB_ENHANCED_CONNECTION=1     # Use persistent connections

# Application Security
APP_ENV=production
QUERY_LIMIT=10               # Default pagination limit
SWOOLE_DISPLAY_ERRORS=0      # Hide errors in production

# Redis Security (optional)
REDIS_HOST=127.0.0.1
REDIS_PORT=6379
REDIS_PASSWORD='redis-password'
REDIS_PREFIX=gemvc:
```

---

## Production Security Checklist

### Request Security
- [x] Path access blocking enabled
- [x] Header sanitization active
- [x] Input sanitization on all inputs
- [x] Schema validation implemented
- [x] Type validation enforced

### Authentication & Authorization
- [x] JWT tokens implemented
- [x] Strong TOKEN_SECRET configured
- [x] Token expiration enforced
- [x] Role-based access control active
- [x] Password hashing uses Argon2i
- [ ] Internal routes use `requireInternalService()` + shared `GEMVC_INTERNAL_SECRET` (family HMAC)
- [ ] Sibling callers use `ServiceCall` + `GEMVC_SERVICES_JSON` (or explicit `callerHeaders`); production uses `withInternalTrust()` / `withoutInternalTrust()`

### Rate limiting & storage
- [ ] `REQUEST_RATE_LIMIT_DRIVER` matches infra (`apcu` / `redis` / `both` / `none`) — no reliance on auto-fallback
- [ ] APCu and/or Redis (`ext-redis`, `REDIS_*`) available for the chosen driver
- [ ] Global and/or service rate limits configured; use `requireRateLimitApcu|Redis|Both` for special cases
- [ ] `REQUEST_RATE_LIMIT_FAIL_MODE` left at default `closed` in production (not `open`)
- [ ] Multi-node: prefer `redis` or `both` + edge/proxy limits

### File Security
- [x] File name sanitization active
- [x] MIME type sanitization active
- [x] File signature detection enabled
- [x] File encryption available (optional)
- [x] Dangerous cookies filtered

### Database Security
- [x] Prepared statements enforced
- [x] Parameter binding with types
- [x] No string concatenation in SQL
- [x] Connection pooling configured
- [x] Strong database passwords

### General Security
- [x] HTTPS enabled in production
- [x] Error display disabled
- [x] Security logging enabled
- [x] Environment variables secured
- [x] Regular security updates

---

---

## Reporting Security Issues

Do **not** open a public GitHub issue for security vulnerabilities. Report privately to **security@gemvc.de** with reproduction details.

