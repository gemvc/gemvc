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

Scaffolds a GEMVC application (`app/api`, `app/controller`, `app/model`, `app/table`, `app/graphql`, `app/mockResponse`, `app/response_example` (legacy), `bin/`, root entrypoints (`index.php`, runtime configs), `.env`, optional Docker Compose / PHPStan / PHPUnit). Optional `public/` is for static assets only — it is **not** DocumentRoot and is not created empty by init.

```bash
gemvc init                                          # interactive runtime + DB menus
gemvc init --swoole --non-interactive               # OpenSwoole + MySQL (default DB)
gemvc init --apache --db=postgres --non-interactive # Apache + PostgreSQL
gemvc init --nginx --mysql --non-interactive        # Nginx + MySQL
gemvc init --frankenphp --sqlite --non-interactive  # FrankenPHP classic + SQLite
# Equivalent aliases (case-insensitive; routed through InitProject validation):
gemvc init:apache --non-interactive
gemvc init:nginx --non-interactive
gemvc init:swoole --non-interactive
gemvc init:frankenphp --non-interactive
```

Malformed spellings with empty command segments (for example `init::apache`) are rejected. Framework runtime-specific Init classes are never executed directly by the dispatcher; they remain available for InitProject delegation and direct PHP use.

`gemvc setup` is obsolete and is not an initializer. Use `gemvc init …` (or the `init:*` aliases above). A project-local `App\CLI\Commands\Setup` command, if present, still dispatches normally.

### Flags

| Flag | Description |
|---|---|
| `--swoole` / `--apache` / `--nginx` / `--frankenphp` | Target webserver runtime (required with `--non-interactive`) |
| `--server=<name>` | Equivalent runtime flag (`swoole`/`openswoole`, `apache`, `nginx`, `frankenphp`) |
| `--db=<driver>` | Database driver: `mysql`, `postgres`/`pgsql`/`postgresql`, `sqlite`/`sqlite3` |
| `--mysql` / `--postgres` / `--sqlite` | Shorthand for `--db=<driver>` |
| `--non-interactive`, `-n` | Skip prompts; **requires** an explicit runtime flag |

**Validation (strict):**
- Non-interactive without a runtime flag **fails** (no menu, no stdin).
- Conflicting runtime or database selectors **fail** (no silent precedence), including `init:apache --nginx` and similar alias + flag conflicts.
- Invalid / empty `--server=` or `--db=` values **fail** (no fallback to MySQL).
- Malformed shorthand selectors such as `--mysql=invalid` or `--nginx=invalid` **fail**.
- Repeated equivalent selectors (e.g. `--swoole --server=openswoole`) are accepted.
- Existing `.env` credentials are preserved; an explicit DB flag that conflicts with preserved `DB_DRIVER` fails before scaffold mutations.
- Non-regular `.env` destinations (symlink, directory, special file) fail during preflight.
- Composer is resolved as an executable/PHAR path (`COMPOSER_BINARY` is never a shell command string) and run via argument-vector subprocess in the project root.
- `composer dump-autoload` is mandatory; failure aborts init (no success banner).

**Notes:**
- `init` writes `.env` for the chosen `DB_DRIVER` when missing (SQLite creates a local `database/` folder).
- Mandatory failures may leave a partial scaffold; there is no automatic recursive rollback. Existing customized files are generally preserved. Recovery: [installation-recovery.md](installation-recovery.md).
- Non-interactive mode skips optional Docker automation (F-05). Init does not provision remote databases; use explicit `db:init` / `db:migrate` (F-07).
- FrankenPHP uses **`Caddyfile`** (not `.htaccess`) for edge path security — see [frankenphp.md](frankenphp.md).
- For codegen templates (`create:*`), install `gemvc/cli-dev` — see [templates.md](templates.md).
- **Release-validation items:** Windows `.bat`/`.cmd` Composer launchers under shell-free `proc_open` (prefer `COMPOSER_BINARY` → real executable or project-local `composer.phar` via PHP); custom Composer vendor layouts beyond standard `vendor/composer/installed.json`; remaining executable-resolution edge cases (non-PATH absolute launchers, unusual PHAR wrappers).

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