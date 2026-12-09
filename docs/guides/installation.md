# GEMVC Installation & Quick Start

**Related:** [cli.md](cli.md) · [cli-reference.md](cli-reference.md) · [openswoole.md](openswoole.md) · [frankenphp.md](frankenphp.md) · [database.md](database.md)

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
- `app/api/`, `app/controller/`, `app/model/`, `app/table/`, `app/graphql/`, `app/mockResponse/`, `app/response_example/` (legacy), `bin/` (plus `public/` for Apache/Nginx/FrankenPHP)
- Runtime entrypoint (`index.php`, `Dockerfile`, `Caddyfile` / `nginx.conf` / `.htaccess`, optional `docker-compose.yml`)
- `.env` configured for your chosen `DB_DRIVER` (`mysql`, `pgsql`, or `sqlite`)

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

- **`create:crud` / `db:init` not found:** run `composer require --dev gemvc/cli-dev`.
- **Database connection failed:** verify `DB_DRIVER`, `DB_HOST`, `DB_PORT`, `DB_NAME`, `DB_USER`, `DB_PASSWORD` in `.env` (in Docker, use the DB service hostname, not `localhost`).
- **Port 9501 in use (OpenSwoole):** change `SWOOLE_SERVER_PORT` in `.env` or stop the conflicting process.
- **Class not found:** run `composer dump-autoload` and verify the lowercase layer PSR-4 mappings in `composer.json` (`"App\\Api\\": "app/api/"`, `"App\\Controller\\": "app/controller/"`, `"App\\Model\\": "app/model/"`, `"App\\Table\\": "app/table/"`).
- **Rate limit errors (`429`):** ensure `ext-apcu` (`apc.enable_cli=1` for CLI/Swoole) or Redis (`REDIS_*`) is available for your chosen `REQUEST_RATE_LIMIT_DRIVER`. Unavailable backends fail closed with **429** unless `REQUEST_RATE_LIMIT_FAIL_MODE=open`.
