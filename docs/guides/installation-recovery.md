# GEMVC Installation Failure & Recovery

**Related:** [installation.md](installation.md) · [cli-reference.md](cli-reference.md) · [cli.md](cli.md) · [database.md](database.md)

Canonical guidance for recovering from a failed or partial `gemvc init`. This document describes **accepted product policy**, not transactional filesystem rollback.

---

## Product policy (F-06)

- Preserve user data and existing customized project files.
- Fail accurately when a **mandatory** installation step fails (non-zero exit; no success banner).
- Allow controlled recovery by inspecting the reported cause, fixing it, and rerunning init with consistent selectors.
- **Never** automatically delete project files, databases, containers, or volumes to simulate rollback.

Initialization is **not** an atomic filesystem transaction. After a mid-run mandatory failure, some directories or files may already exist. There is no recursive installer undo.

---

## Installation lifecycle (what `init` actually does)

Order matches `AbstractInit::execute()`:

| Stage | Kind | Examples |
|-------|------|----------|
| 1. Paths, helpers, template preflight | Read-only / fail-closed prerequisites | Resolve project root and verified `gemvc/library` package path; mandatory `index.php` source or usable destination |
| 2. Database selector + existing `.env` reconcile | Read-only conflict checks | Explicit `--db=` / `--mysql` vs preserved `DB_DRIVER`; reject symlink/non-regular `.env` |
| 3. Composer availability + runtime prerequisites | Read-only prerequisites | Usable `composer` / `composer.phar` / `COMPOSER_BINARY`; OpenSwoole package presence when required |
| 4. Scaffold mutations | Mandatory project mutations | Directories, templates, startup files, common samples, runtime-specific files, entry compatibility |
| 5. `composer.json` PSR-4 merge | Mandatory mutation (merge, not wholesale replace) | Add missing `App\*` mappings; refuse conflicting or malformed manifests |
| 6. Create `.env` when missing | Mandatory mutation | Existing `.env` kept; SQLite may create `database/` |
| 7. `composer dump-autoload` | Mandatory post-mutation | Non-zero Composer exit aborts init |
| 8. Local / global CLI wrappers | Optional | Recorded in the optional-outcome summary |
| 9. Docker Compose / build, optional tools | Optional | Non-interactive skips Docker automation (**F-05**); failures do not flip mandatory success |

On exception: stderr-style failure message `Project initialization failed: …` and `execute()` returns `false` (dispatcher non-zero). Optional Docker/tools outcomes never redefine mandatory success.

---

## Mandatory failures

If initialization fails during mandatory processing:

1. The command exits **non-zero**.
2. Some files or directories **may already have been created**.
3. **No** automatic recursive rollback runs.
4. Inspect the reported cause, correct it, then decide whether to rerun (see [Recovery workflow](#recovery-workflow)).

Typical mandatory abort points (non-exhaustive):

- Conflicting runtime or database selectors / invalid flags
- Existing `.env` conflicts with an explicit DB flag (before scaffold mutations)
- Composer unavailable or unusable `COMPOSER_BINARY`
- Missing or escaping mandatory startup templates / package identity failure
- Incompatible existing `index.php` for the selected runtime
- Filesystem `FAILED` statuses for required operations
- Malformed or conflicting `composer.json` / PSR-4 maps
- Mandatory `composer dump-autoload` non-zero exit

Do not treat a partial tree as a successful install. Do not delete the project recursively as a “fix.”

---

## Existing project files

Accepted preservation policy (`InitFileOperations` + `requireInitFileSuccess`):

- **Existing customized files are generally preserved.**
- **Identical** source and destination content → treated as unchanged (no-op).
- **Divergent** destinations under non-interactive mode → preserved (`skipped`); required artifacts must still be usable.
- Interactive mode may offer overwrite; approved replacements write a sibling `*.gemvc.bak` first (mode `0600`). Overwrite aborts if a backup path already exists.
- Sensitive files such as `.env` are **never** overwritten by the generic confirmation path.
- Init **does** create missing directories and missing files, and **may** merge PSR-4 into `composer.json`. Do not claim that initialization never modifies an existing project.

If a required artifact is missing, empty, unreadable, or an unsafe symlink, init fails closed until you restore a usable file or supply a valid package template.

---

## Environment recovery

- Existing regular `.env` files are **preserved** (credentials kept). Securely retain that configuration while recovering.
- Symlink or non-regular `.env` destinations fail during preflight; credentials are not rewritten.
- Explicit database flags that conflict with preserved `DB_DRIVER` fail **before** scaffold mutations. Do **not** delete `.env` as a routine recovery step. Instead:
  1. Inspect the preserved `DB_DRIVER` (and related `DB_*` settings) locally.
  2. Manually reconcile conflicting values in `.env`, **or** re-run init with CLI database flags that match the preserved driver.
  3. Only when you **explicitly intend** to generate a fresh configuration: move the existing `.env` to a secure backup location outside the project (or a private backup path), then re-run init so a new file can be created. Do not publish the backup.
- When creating a new `.env`, the installer applies the selected driver to the runtime example template.
- Prefer local inspection of `.env`. **Never** publish passwords, domain tokens, or complete `.env` contents in issue reports or chat logs.

Backup note: interactive scaffold overwrites may produce `filename.gemvc.bak`. Treat those as sensitive when the original was.

---

## Composer recovery

Verified against current `AbstractInit` Composer helpers:

| Situation | What to do |
|-----------|------------|
| Composer missing / unusable | Install Composer 2.x; ensure `composer` is on `PATH`, or set `COMPOSER_BINARY` to an **executable or PHAR path** (never a shell command string), or place a project-local `composer.phar`. Re-run init. |
| Invalid `COMPOSER_BINARY` | Fix the path; init does not silently fall back when the env override is unusable. |
| Malformed `composer.json` | Fix JSON manually. Init refuses to replace a broken manifest. |
| Conflicting `App\*` PSR-4 mapping | Edit `composer.json` so each required namespace maps to the expected path (`App\\Api\\` → `app/api/`, `App\\Controller\\` → `app/controller/`, `App\\Model\\` → `app/model/`, `App\\Table\\` → `app/table/`), or already includes that path in a compatible multi-directory list. Init merges only *missing* mappings and refuses incompatible existing ones; it will not silently rewrite them. |
| Mandatory `dump-autoload` failed | Fix Composer/project state in the project root, then re-run the same `gemvc init …` command. Diagnostics are intentionally not echoed by the installer. |
| Unverifiable vendor metadata (`installed.php` without readable `installed.json`, stale empty package dirs) | In the **project** root, run `composer install` so Composer rebuilds a consistent installed package state from the existing `composer.json` / `composer.lock`. Do not hand-edit `vendor/composer/installed.json`, do not run `composer update` merely to repair metadata, and do not delete `vendor/`, `composer.lock`, or `composer.json` blindly. |

Useful verification (run yourself in the project root):

```bash
composer --version
composer dump-autoload --no-interaction
php vendor/bin/gemvc --help
```

Do **not** recommend deleting `composer.lock`, `vendor/`, or an existing `composer.json` as a first recovery step.

---

## Optional operation failures

Local/global wrappers, Docker Compose generation/build, and optional developer tools (PHPStan / PHPUnit / Pest via `gemvc/cli-dev`) are **optional**.

- Mandatory init can still return success while optional lines show `skipped`, `failed`, `partial`, or `unconfirmed`.
- Read the success summary carefully. Titles such as `MANDATORY SUCCESS (optional incomplete)` mean mandatory steps passed; optional work still needs attention.
- Non-interactive init **skips optional Docker automation** (**F-05**). That is intentional, not a silent Docker health claim.
- Existing Compose candidates are preserved according to installer policy; Docker volume deletion is **not** an installer recovery action.
- Do **not** use `docker compose down -v` or system prune commands as routine recovery.

After mandatory success with incomplete Docker, configure Compose interactively (`gemvc init` without `-n`) or set up services manually when you need them.

---

## Database behavior (F-07)

- Initialization does **not** automatically provision remote MySQL/PostgreSQL databases.
- Database creation (`db:init`) and schema migration (`db:migrate`) are **explicit** follow-up commands.
- `db:init` / `db:list` / related introspection require **`gemvc/cli-dev`** (`composer require --dev gemvc/cli-dev`).
- SQLite follows its dedicated contract: init may create a local `database/` directory and configure `DB_DRIVER=sqlite` in a new `.env`; it still does not replace explicit migrate/admin workflows.
- Do **not** treat automatic database deletion or reset as a general recovery technique.

```bash
# After mandatory init succeeds and .env is correct:
composer require --dev gemvc/cli-dev   # if not already present
php vendor/bin/gemvc db:init           # create DB when using server engines
php vendor/bin/gemvc db:migrate --all
```

---

## Recovery workflow

1. **Identify** whether the failure was mandatory (non-zero, no success banner) or optional (summary line / warning after mandatory success).
2. **Preserve** important project data and configuration (especially `.env`, customized entrypoints, Compose files, and application code under `app/`).
3. **Inspect** the scaffold: required dirs, `index.php`, `composer.json`, `.env`, and `vendor/` metadata.
4. **Correct** the specific reported cause (Composer, conflicting flags, incompatible `index.php`, malformed JSON, missing package, etc.).
5. **Rerun** the supported canonical command with the **same** runtime and database selectors you intend to keep, for example:

   ```bash
   php vendor/bin/gemvc init --apache --db=mysql --non-interactive
   ```

6. **Verify** mandatory artifacts and Composer autoloading (`composer dump-autoload`, `php vendor/bin/gemvc --help`, presence of usable `index.php`).
7. **Perform** explicit database setup and optional Docker/tools steps only when needed.

Rerunning init is often safe because divergent existing files are preserved and `.env` is reconciled — but it is **not** a guarantee that every partial installation self-heals, and a complete failed-init-then-successful-rerun workflow is not promised. Divergent customizations, incompatible configuration, and external dependency failures can still require manual intervention. Unresolved conflicts (for example an explicit DB flag vs preserved `DB_DRIVER`) correctly **block** another run until you reconcile `.env` and the CLI database selectors.

---

## What not to do

- Do not recursively delete the project to “roll back” init.
- Do not delete databases, Docker volumes, or Compose stacks as a default recovery step.
- Do not paste secrets or full `.env` files into public reports.
- Do not assume optional Docker/tools are healthy solely because init returned success.
- Do not use obsolete `gemvc setup` as an installer (it is not).
