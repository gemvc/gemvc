# GEMVC Installation & Quick Start

**Related:** [cli.md](cli.md) · [cli-reference.md](cli-reference.md) · [installation-recovery.md](installation-recovery.md) · [openswoole.md](openswoole.md) · [frankenphp.md](frankenphp.md) · [database.md](database.md)

---

## Prerequisites

- **PHP >= 8.2** (`pdo` + driver extension for MySQL/PostgreSQL/SQLite; `ext-curl`, `ext-mbstring`, `ext-bcmath` for decimal money)
- **Composer 2.x**
- **Optional:** Docker & Docker Compose, OpenSwoole extension (for `--swoole`), `ext-apcu` / `ext-redis` (for `RateLimiter` drivers)

---

## 1. Create Project & Install

```bash
mkdir my-service && cd my-service
composer require gemvc/library
```

For codegen and dev DB commands (`create:crud`, `db:list`, `admin:*`), also install `cli-dev`:

```bash
composer require --dev gemvc/cli-dev
```

---

## 2. Initialize Runtime & Database

```bash
# Interactive (prompts for webserver, DB driver, Docker, PHPStan, PHPUnit)
php vendor/bin/gemvc init

# Non-interactive requires an explicit runtime flag
php vendor/bin/gemvc init --swoole --db=mysql --non-interactive
php vendor/bin/gemvc init --apache --db=postgres --non-interactive
php vendor/bin/gemvc init --nginx --db=mysql --non-interactive
php vendor/bin/gemvc init --frankenphp --db=sqlite --non-interactive
```


This creates:
- `app/api/`, `app/controller/`, `app/model/`, `app/table/`, `app/graphql/`, `app/mockResponse/`, `app/response_example/` (legacy), `bin/`
- Root entrypoint `index.php` beside `app/` (OpenSwoole / Apache / Nginx / FrankenPHP classic). FrankenPHP also scaffolds `worker.php` + `Caddyfile.worker` for worker mode
- Runtime config at project root (`.htaccess` / `nginx.conf` / `Caddyfile`, `Dockerfile`, optional `docker-compose.yml`)
- `.env` configured for your chosen `DB_DRIVER` (`mysql`, `pgsql`, or `sqlite`)
- Optional `public/` is **not** created empty; if you add it, use it for static assets only — DocumentRoot remains the project root

**Do not** use `php -S` against the project root for Apache/Nginx/FrankenPHP — the built-in server does not enforce `.htaccess` / `nginx.conf` / Caddyfile denies. Prefer Docker (`docker compose up -d --build`) or a properly configured host webserver.

Init is not an atomic filesystem transaction: mandatory failures exit non-zero and may leave a partial scaffold. Existing customized files and `.env` credentials are generally preserved; there is no automatic recursive rollback. Non-interactive runs skip optional Docker automation. Database creation remains an explicit `db:init` step (`cli-dev`). Full recovery guidance: [installation-recovery.md](installation-recovery.md).

### Phase 4 security migration (existing installs)

Fresh inits receive hardened templates. **Existing** customized `.htaccess`, `nginx.conf`, `Caddyfile`, and `Caddyfile.worker` are preserved by init and are **not** auto-updated.

Review and apply (as applicable):
- Deny private dirs and descendants: `app/`, `vendor/`, `bin/`, `config/`, `templates/`, `database/`, `logs/`, `storage/`
- Deny `/.git` / hidden paths and env variants (`.env`, `.env.local`, `.env.production`, …)
- Deny installer artifacts (`.gemvc.bak`, `.gemvc.tmp*`)
- Deny private runtime config files served as static (`nginx.conf`, `Caddyfile`, `Dockerfile`, `composer.json` / `.lock`, …)
- Restrict direct PHP/PHTML/PHAR execution to the intended entrypoint (`/index.php` classic; `/worker.php` only as FrankenPHP worker entry — classic must not execute other scripts)
- Nginx: pin `SCRIPT_FILENAME` to `$document_root/index.php` (`location = /index.php`); GEMVC routes via `REQUEST_URI`, not PATH_INFO
- Confirm DocumentRoot / `root` / Caddy `root * .` is the **project root**, not `public/`
- Apache prerequisites: `mod_rewrite` enabled and `AllowOverride All` (or equivalent) so `.htaccess` applies

---

## 3. Configure `.env` & Start

Edit `.env` (`DB_*`, `TOKEN_SECRET`, `APP_ENV=dev`, optional `REQUEST_RATE_LIMIT_*` / `APM_*`).

### With Docker
```bash
docker compose up -d
```

### Without Docker
- **OpenSwoole:** `php index.php` (default port `9501`)
- **FrankenPHP:** see [frankenphp.md](frankenphp.md) (`Caddyfile` / `Caddyfile.worker`)
- **Apache / Nginx PHP-FPM:** point web root to the project directory (`index.php`)

Verify the server responds:
```bash
curl http://localhost:9501/api/index/index   # or your Apache/Nginx/FrankenPHP host
```

---

## 4. Migrate & Generate Your First CRUD

```bash
# Initialize DB (requires gemvc/cli-dev)
php vendor/bin/gemvc db:init

# Generate 4-layer CRUD (requires gemvc/cli-dev)
php vendor/bin/gemvc create:crud Product

# Edit app/table/ProductTable.php (columns, $_type_map, defineSchema()), then migrate:
php vendor/bin/gemvc db:migrate --all
```

Live API docs + Postman export are immediately available at `/api/index/document` (in `dev`).

---

## Troubleshooting

- **Failed or partial `gemvc init`:** see [installation-recovery.md](installation-recovery.md) (mandatory vs optional failures, `.env` / Composer recovery, safe rerun). Do not recursively delete the project or Docker volumes to “roll back.”
- **`create:crud` / `db:init` not found:** run `composer require --dev gemvc/cli-dev`.
- **Database connection failed:** verify `DB_DRIVER`, `DB_HOST`, `DB_PORT`, `DB_NAME`, `DB_USER`, `DB_PASSWORD` in `.env` (in Docker, use the DB service hostname, not `localhost`). Never paste full `.env` contents into issue reports.
- **Port 9501 in use (OpenSwoole):** change `SWOOLE_SERVER_PORT` in `.env` or stop the conflicting process.
- **Class not found:** run `composer dump-autoload` and verify the lowercase layer PSR-4 mappings in `composer.json` (`"App\\Api\\": "app/api/"`, `"App\\Controller\\": "app/controller/"`, `"App\\Model\\": "app/model/"`, `"App\\Table\\": "app/table/"`).
- **Rate limit errors (`429`):** ensure `ext-apcu` (`apc.enable_cli=1` for CLI/Swoole) or Redis (`REDIS_*`) is available for your chosen `REQUEST_RATE_LIMIT_DRIVER`. Unavailable backends fail closed with **429** unless `REQUEST_RATE_LIMIT_FAIL_MODE=open`.
