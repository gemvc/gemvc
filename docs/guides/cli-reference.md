# GEMVC CLI Reference (`gemvc/library`)

Core CLI reference for commands shipped in **`gemvc/library`** (`bin/gemvc`).  
For workflow overview see [cli.md](cli.md).

> **Modular CLI split:**
> - **`gemvc/library`** (always installed): `gemvc init`, `gemvc db:migrate`, and custom `App\CLI\Commands\*` dispatch.
> - **`gemvc/cli-dev`** (`composer require --dev gemvc/cli-dev`): `create:crud|service|controller|model|table`, `db:init|list|describe|drop|unique`, `admin:setadmin|setpassword`. Full reference: [github.com/gemvc/cli-dev](https://github.com/gemvc/cli-dev) (`vendor/gemvc/cli-dev/README.md`, `CLI_DEV.md`) and [templates.md](templates.md).
> - **`gemvc/cli-base`** (required by library): `Command`, `CliColor`, `CliLine`, `FileSystemManager`, generator bases. Reference: [github.com/gemvc/cli-base](https://github.com/gemvc/cli-base) (`vendor/gemvc/cli-base/AI-Assistant.md`).

---

## Running Commands

```bash
php vendor/bin/gemvc <command> [arguments] [flags]
```

`bin/gemvc` maps `foo:bar` → `FooBar` and resolves in order: `Gemvc\CLI\Commands\{Class}` (library / `cli-dev`), then `App\CLI\Commands\{Class}` (your project).

---

## `init` — Initialize New Project

Scaffolds a GEMVC application (`app/api`, `app/controller`, `app/model`, `app/table`, `app/graphql`, `app/mockResponse`, `app/response_example` (legacy), `bin/`, plus `public/` for Apache/Nginx/FrankenPHP, webserver entrypoints, `.env`, optional Docker Compose / PHPStan / PHPUnit).

```bash
gemvc init                                          # interactive
gemvc init --swoole --non-interactive               # OpenSwoole + MySQL
gemvc init --apache --db=postgres --non-interactive # Apache + PostgreSQL
gemvc init --nginx --mysql --non-interactive        # Nginx + MySQL
gemvc init --frankenphp --sqlite --non-interactive  # FrankenPHP classic + SQLite
```

### Flags

| Flag | Description |
|---|---|
| `--swoole` / `--apache` / `--nginx` / `--frankenphp` | Target webserver runtime |
| `--server=<name>` | Equivalent webserver flag (`swoole`, `apache`, `nginx`, `frankenphp`) |
| `--db=<driver>` | Database driver: `mysql` (default), `postgres`, `sqlite` |
| `--mysql` / `--postgres` / `--sqlite` | Shorthand for `--db=<driver>` |
| `--non-interactive`, `-n` | Skip prompts and apply defaults |

**Notes:**
- `init` writes `.env` for the chosen `DB_DRIVER` (SQLite creates a local `database/` folder).
- FrankenPHP uses **`Caddyfile`** (not `.htaccess`) for edge path security — see [frankenphp.md](frankenphp.md).
- For codegen templates (`create:*`), install `gemvc/cli-dev` — see [templates.md](templates.md).

---

## `db:migrate` — Run Table & View Migrations

Creates or updates physical tables from `Table` classes, or SQL views from `ViewTable` classes. Generates engine-specific DDL for **MySQL**, **PostgreSQL**, and **SQLite** via `DialectResolver`.

```bash
gemvc db:migrate UserTable                  # physical Table
gemvc db:migrate UserAccessTable            # ViewTable → CREATE OR REPLACE VIEW
gemvc db:migrate --all                      # all Tables (FK order), then ViewTables (viewDependsOn order)
gemvc db:migrate UserTable --force          # remove DB columns not in class (tables only)
gemvc db:migrate UserTable --sync-schema    # sync Schema::* constraints (tables only)
gemvc db:migrate UserTable --default Active # default value for new columns (space, not =)
```

### Flags

| Flag | Description |
|---|---|
| `--all` | Migrate every `app/table/*Table.php` in topological FK order, then `ViewTable` classes |
| `--force` | Drop columns missing from the Table class (tables only) |
| `--enforce-not-null` | Enforce `NOT NULL` constraints (tables only) |
| `--sync-schema` | Sync `defineSchema()` constraints (tables only) |
| `--default <value>` | Default value for newly added columns (space-separated; **not** `--default=value`) |

**Limitations:** SQLite cannot `ALTER` column type/nullability in-place (skipped internally without CLI output; recreate the table if needed); `Schema::primary()` / `autoIncrement()` are not migrate DDL today (`public int $id` creates PK/AI). See [database.md](database.md).

---

## Development Commands (`gemvc/cli-dev`)

Install with `composer require --dev gemvc/cli-dev` (never in production):

| Command | Purpose |
|---|---|
| `create:crud <Name>` | Generate API, Controller, Model, Table |
| `create:service <Name> [-cmt]` | Generate API service (optional `-c`, `-m`, `-t`) |
| `create:controller\|model\|table <Name>` | Generate a single layer |
| `db:init` | Create database from `.env` |
| `db:list` | List tables and views (`cli-dev` ≥ 1.3) |
| `db:describe <name>` | Inspect table or view definition |
| `db:drop <name> [--force]` | Drop table or view |
| `db:unique <table>/<column>` | Add unique constraint |
| `admin:setadmin` / `admin:setpassword` | Create/update admin user |

Full flags and examples: [github.com/gemvc/cli-dev](https://github.com/gemvc/cli-dev).

---

## Custom Project Commands

Place classes under `app/CLI/commands/` in namespace `App\CLI\Commands` extending `Gemvc\CLI\Command` (from `gemvc/cli-base`), and register the PSR-4 mapping in your project's `composer.json` (`"App\\CLI\\Commands\\": "app/CLI/commands/"`) followed by `composer dump-autoload` (`bin/gemvc` resolves project commands via Composer autoloading):

```php
<?php
namespace App\CLI\Commands;

use Gemvc\CLI\Command;

class AppCacheClear extends Command
{
    public function execute(): bool
    {
        $this->info('Clearing cache...');
        return true;
    }
}
```

Invoke as `php vendor/bin/gemvc app:cache:clear`.

---

## Troubleshooting

- **`create:*` or `db:list` not found:** install `composer require --dev gemvc/cli-dev`.
- **Template not found:** copy templates from `vendor/gemvc/cli-dev/templates/cli/` to `templates/cli/` (see [templates.md](templates.md)).
- **Database connection error:** verify `.env` (`DB_DRIVER`, `DB_HOST`, `DB_PORT`, `DB_NAME`, `DB_USER`, `DB_PASSWORD`) and ensure the DB container/service is running.
- **`--default` flag ignored:** use a space (`--default Active`), not `=`.