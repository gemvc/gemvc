# GEMVC Phase 8 — Final CLI Audit Investigation & Design

**Mode:** Living Phase 8 design tracker.  
**Date:** 2026-12-10 (updated after Phase 8c.1 / F-02 final acceptance)  
**Status:** Phase 0–7 **CLOSED**. F-60 **CLOSED**. F-97 / F-104–F-113 **CLOSED**. F-13 **CLOSED**. F-12 / F-114–F-116 **CLOSED**. F-11 / F-117 **CLOSED** (pushed `3fced38`). Phase 8c.1 (F-02) **local commits; awaiting push approval**.

---

## 1. Executive summary

Phase 0–7 baselines are intact. Reinspection of the seven deferred CLI audit findings against current source shows a **small set of confirmed defects**, several **intentional policies**, one **architectural/BC constraint** that must not touch `cli-base` production, and items that are **already mitigated** or suitable for **documentation-only closure**.

| Finding | Disposition | Implement in Phase 8? |
|---------|-------------|------------------------|
| **F-60** MySQL identifier safety | **CLOSED** — cli-dev on GitHub | Done (8a.1) |
| **F-97** Project root / autoload | **CLOSED** — library on GitHub | Done (8a.2) |
| **F-11** Legacy setup / `init:*` bypass | **CLOSED** — InitProject routing + F-117; library `3fced38` on GitHub | Done (8b.3) |
| **F-12** Package path resolution | **CLOSED** — library on GitHub | Done (8b.2) |
| **F-13** Duplicate `CommandCategories` | **CLOSED** — cli-dev `fa5f304` + library tests on GitHub | Done (8b.1) |
| **F-02** Hard-exit / nested CLI safety | **CLOSED locally (8c.1)** — soft-fail nestable paths + genuine SetAdmin/DbInit cross-package; await push | **8c.1** |
| **F-06** Installation rollback | **Intentional policy** (preserve + guide; no transactional FS) | Docs / recovery messaging only — **8c.2** |

**Do not reopen** accepted policies: F-05 (non-interactive skips Docker automation), F-07 (explicit DB provisioning), customized file preservation, optional failures ≠ mandatory failure, independent package ownership, stable public/protected signatures.

---

## 2. Exact approved baselines

### Library (`gemvc/library`)

| Item | Value |
|------|-------|
| Directory | `/Users/ali/projects/gemvc` |
| **Approved / GitHub HEAD** | `3fced38f311858731af349c7a2d7241ad2124e61` |
| Message | `fix(cli): route legacy initialization commands through runtime validation` |
| PHPUnit (Phase 8c.1 final, independent) | **2190 tests, 6295 assertions, 3 skipped** |
| PHPUnit (WT cli-dev bootstrap) | **2190 tests, 6297 assertions, 3 skipped** |
| Explicit `bin/gemvc` + affected CLI PHPStan | **OK — zero diagnostics** |
| `src` PHPStan level 9 | **2 pre-existing diagnostics** (separate release items) |

### CLI-dev (`gemvc/cli-dev`)

| Item | Value |
|------|-------|
| Directory | `/Users/ali/projects/cli-dev` |
| **Approved / GitHub HEAD** | `fa5f304c6e370baa285faec69f57687cd5869b5c` |
| Message | `fix(cli): eliminate duplicate command categories class ownership` |
| PHPUnit (Phase 8c.1 validation) | **441 tests, 1165 assertions, 7 skipped** |
| PHPStan | **OK — zero diagnostics** |
| Semver for F-13 | **Deferred** until release review (no version bump) |

### GitHub synchronization (2026-12-10, post–F-11/F-117 push)

| Repo | Remote `origin/main` |
|------|----------------------|
| `gemvc/cli-dev` | `fa5f304c6e370baa285faec69f57687cd5869b5c` |
| `gemvc/gemvc` (library) | `3fced38f311858731af349c7a2d7241ad2124e61` |

Authorized push completed: F-11/F-117 `3fced38`. No force, tags, or Packagist publish. **No F-02 push.**

### Cross-package

| Item | Value |
|------|-------|
| WT cli-dev prepend | `GEMVC_CLI_DEV_SRC` / `phase5_library_phpunit_bootstrap.php` |
| `DbInit` origin under WT | `/Users/ali/projects/cli-dev/src/Commands/DbInit.php` |
| `DbMigrate` / `DbConnect` origin under WT | library `src/CLI/commands/` |
| `CommandCategories` origin | library-owned `Gemvc\CLI\CommandCategories` |
| Cli-dev categories | `Gemvc\CLI\DevCommandCategories` |
| Package path (F-12) | Verified `gemvc/library` root via AbstractInit source + InstalledVersions |
| Init dispatch (F-11 / F-117) | Case-insensitive `init:*` + framework Init* class guard → `InitProject` |
| Nested CLI (F-02) | Soft-fail nestable DbConnect/DbMigrate/DbInit; cli-base unchanged |

### Working-tree status (Phase 8c.1 / F-118)

**Library:** F-02 `c366af1` + F-118 follow-up commit ahead of `origin/main` (`3fced38`); **no push**.  
**CLI-dev:** F-02 `e79f47c` ahead of `origin/main` (`fa5f304`); **no push**.  
**Remaining Phase 8:** F-06 recovery documentation (8c.2); deferred cli-dev semver; known PHPStan pair.  
**Release planning:** F-13 prefers cli-dev-first (CommandCategories collision); F-02 prefers library-first (nest-killing DbConnect/DbMigrate). **Ecosystem-wide order deferred** to final compatibility review.

---

## 3. Finding-by-finding disposition matrix

| ID | Disposition | Severity | Owning repo | Phase slice |
|----|-------------|----------|-------------|-------------|
| F-60 | **CLOSED** (quoting + validation + PDO false; pushed) | Was High | cli-dev | 8a.1 done |
| F-97 | **CLOSED** (project identity / autoload; pushed `24e116d`) | Was High | library | 8a.2 done |
| F-11 | **CLOSED** (pushed `3fced38`) | Was Medium/High | library | 8b.3 done |
| F-12 | **CLOSED** (pushed) | Was Medium | library | 8b.2 done |
| F-13 | **CLOSED** (pushed `fa5f304` / library tests) | Was Medium→High | both | 8b.1 done |
| F-02 | **CLOSED locally (8c.1)** — nestable soft-fail + cross-package SetAdmin/DbInit; await push | Medium (nested) | library + cli-dev; **not** cli-base | **8c.1** |
| F-06 | Intentional product policy | Info | library (docs/messaging) | 8c |

---

## 4. Source evidence & detailed findings

### F-60 — MySQL identifier safety

**Locations**

- `cli-dev/src/Commands/DbInit.php`  
  - `buildCreateDatabaseSql()` — lines **85–96**  
  - `initializeDatabase()` — lines **101–115**  
- `cli-dev/src/Commands/ResolvesDatabaseEnvironment.php` — `resolveDatabaseName()` lines **14–23** (no identifier validation)  
- Library `DbConnect` (used as root PDO): `PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION` (`gemvc/src/CLI/commands/DbConnect.php` ~49, 110)

**Historical finding**

Provisional note already in source: MySQL backticks do not escape embedded backticks in `$dbName`.

**Actual current behavior**

1. **Backtick boundary escape — CONFIRMED.**  
   Current MySQL SQL: `CREATE DATABASE IF NOT EXISTS \`{$dbName}\``.  
   Reproduction (SQL generation only, no live DB):

   | `$dbName` | Generated SQL |
   |-----------|---------------|
   | `my_app` | `CREATE DATABASE IF NOT EXISTS \`my_app\`` |
   | `db\`x` | `CREATE DATABASE IF NOT EXISTS \`db\`x\`` (broken quoting) |
   | `x\`; DROP TABLE users; --` | `CREATE DATABASE IF NOT EXISTS \`x\`; DROP TABLE users; --\`` — **boundary escape = YES** |

2. **MySQL quoting — incorrect** for embedded `` ` `` (must double backticks per MySQL rules, or reject).  
3. **PostgreSQL quoting — correct** (`"` doubled via `str_replace('"', '""', $dbName)`).  
4. **Unsupported names — not rejected** for MySQL/PostgreSQL (only empty/`DB_NAME` missing). SQLite has a separate strict validator.  
5. **`PDO::exec()` false-as-success — largely mitigated** by `ERRMODE_EXCEPTION` on root connections (failures throw into `execute()` catch). Residual: return value of `exec()` is still ignored; if ERRMODE were ever silent, success could be assumed. Low practical risk today.  
6. **Protected contracts** `buildCreateDatabaseSql(string): string` and `initializeDatabase(PDO, string): void` **must be preserved** (tests subclass/invoke them).

**Severity / impact**

High for hostile or accidental `DB_NAME` containing `` ` `` when `db:init` / nested SetAdmin init runs against MySQL. Default installer names are safe alphanumeric; risk is configuration-controlled.

**Recommended disposition**

Implement in **cli-dev** (8a).

**Minimal proposed correction**

1. Add a private/strict identifier validator for MySQL/PostgreSQL names (e.g. `^[A-Za-z_][A-Za-z0-9_]*$` with length cap) — **prefer reject** over inventing a SQL builder.  
2. Optionally also apply MySQL backtick doubling `` ` → `` `` `` as defense-in-depth **after** allowlist — mirror existing correct pattern in `cli-dev` `DbUnique::quoteIdentifier()` and library `MysqlDialect::quoteIdentifier()` (do not invent a general SQL builder).  
3. In `initializeDatabase()`, if `exec()` returns `false`, throw/`warning` + fail (do not treat as success).  
4. Preserve method signatures; no general SQL builder.

**Adjacent (not F-60 scope unless approved):** `ResolvesDatabaseRelations` still interpolates `` `$dbName` `` in some `SHOW … FROM` paths without doubling; keep out of Phase 8a unless grouped as the same cli-dev identifier pass.

**Regression tests (cli-dev)**

- Known good names → expected SQL unchanged.  
- Names with `` ` ``, `;`, whitespace, quotes → rejected before exec (SQL generation / execute false).  
- Postgres embedded `"` still escaped; invalid still rejected by allowlist.  
- PDO double: `exec` returning `false` → not success.  
- No live malicious SQL against real servers.

**Release implications**

cli-dev patch/minor; document that exotic DB names must match the allowlist. Library unchanged.

**BC**

Protected signatures stable. Behavior change: previously “accepted” weird names may now fail closed (safe).

---

### F-97 — Project root and autoload resolution

**Locations**

- `gemvc/bin/gemvc` lines **12–28** — autoload candidate order (**`getcwd()` first**)  
- `gemvc/bin/gemvc` lines **71–79** — **command discovery paths also `getcwd()`-only** (`vendor/gemvc/library/...`, `app/CLI/commands`)  
- Composer `@generated` proxy sets `$GLOBALS['_composer_autoload_path']` but **does not require it**; includes library `bin/gemvc` next (`vendor/bin/gemvc`)  
- `GlobalCommandInstallerTrait::unixWrapperContents()` lines **322–338** — `__DIR__`-relative forward to `vendor/bin/gemvc` (CWD-independent **entry**, but then hits getcwd-first dispatcher)  
- `AbstractInit::determineProjectRoot()` lines **1393–1401** — Composer layout uses vendor walk; else **`getcwd()`**  
- `gemvc/helper` `ProjectHelper::rootDir()` — walks from helper `__DIR__` for `composer.lock` (downstream of whichever autoload won)  
- cli-dev `DbInit` relative SQLite: intentional fail-closed when CWD ≠ `ProjectHelper::rootDir()` (not the root cause)

**Historical finding**

Documented in Phase 7d as provisional getcwd-first footgun; not redesigned. Opt-in `GEMVC_PHASE7D_PROJECT_ROOT=1` test soft-documents hazard; child origin probe can be written in parent before `passthru` (test hygiene gap).

**Actual current behavior (reproduced)**

Isolated consumer with path `gemvc/library` + Composer `@generated` `vendor/bin/gemvc`:

| Invocation | Result |
|------------|--------|
| CWD = consumer root | Correct consumer autoload / full help |
| CWD = unrelated dir **with** its own `vendor/autoload.php` | **Wrong autoload loaded first** (`STRICT_OTHER`); `CommandCategories` missing → degraded hardcoded help; commands would bind to wrong tree |
| CWD = unrelated dir **without** `vendor/autoload.php` | May fall through to `__DIR__`-relative; **path-symlink + nested library `vendor/`** can still load **library checkout** autoload → wrong `composer.lock` / `app directory not found` on `db:init` |
| Local `bin/gemvc` wrapper from foreign CWD with foreign vendor | Same failure (wrapper → `vendor/bin/gemvc` → getcwd-first) |
| `$GLOBALS['_composer_autoload_path']` | Set by proxy, **ignored** by `bin/gemvc` |
| Packagist-style `vendor/gemvc/library/bin` | List lacks explicit `__DIR__/../../../autoload.php` (three hops to consumer `vendor/`); relies on other candidates / CWD |

**Not redesigned here:** no silent `chdir`; no broad dispatcher rewrite beyond a minimal autoload + command-root preference contract.

**Severity / impact**

High for global symlink / IDE “run from other folder” / path-symlink monorepo / sibling `vendor/` layouts. Supported contract (run from project root) still works.

**Recommended disposition**

Implement in **library** `bin/gemvc` (8a). Keep wrappers as-is once dispatcher prefers Composer/project autoload. Helper/cli-dev unchanged except tests.

**Minimal proposed project-root / autoload contract**

1. If `isset($GLOBALS['_composer_autoload_path'])` and file exists → require it first (or resolve from invoking `vendor/bin/gemvc` → `dirname($bin, 2).'/autoload.php'`).  
2. Else try `__DIR__`-relative candidates including **`../../../autoload.php`** for `vendor/gemvc/library/bin`.  
3. Only then consider `getcwd() . '/vendor/autoload.php'` **if** that directory looks like a GEMVC app root (e.g. `composer.lock` + (`app/` or `vendor/gemvc/library`)).  
4. Bind `$paths['framework']` / `$paths['project']` to the **same resolved project root**, not raw `getcwd()`.  
5. Do **not** `chdir`.  
6. Document: preferred invocation remains `php vendor/bin/gemvc` or project `bin/gemvc` with project CWD.

**Regression tests (library)**

Isolated temp projects (harden Phase 7d opt-in into hard fails):

- Consumer root → correct class origins.  
- Foreign CWD with decoy `vendor/autoload.php` → still loads consumer via proxy/`_composer_autoload_path`.  
- Wrapper + global-style absolute path; path-symlink true/false.  
- Mirror install without nested library `vendor/` (assert `../../../autoload.php`).  
- Child-only origin/SQLite marker (do not write probe before `passthru`).  
- Genuine project-dependent command (SQLite `db:init`) with WT cli-dev bootstrap.

**Release implications**

Library patch; no dependency constraint changes. cli-dev unchanged unless tests only.

**BC**

Preserves project-root CWD override when CWD is a real GEMVC project. Changes behavior only for the hazardous foreign-CWD / wrong-tree cases (fix).

---

### F-11 — Legacy setup commands

**Locations**

- `bin/gemvc` lines **104–116** — special-case `setup` env check + usage `gemvc setup [apache|swoole]`  
- **No** `Setup.php` / `SetupApache` / `SetupSwoole` under `src/CLI/commands/`  
- Command resolution for `setup` → class `Setup` → **not found** → “Command not found”  
- Current path: `init` → `InitProject` → `InitApache` / `InitSwoole` / `InitNginx` / `InitFrankenPHP`  
- Undocumented direct dispatch: `init:apache` → `InitApache` (PascalCase), **bypassing** `InitProject::resolveRuntimeChoice()` conflict checks

**Actual behavior**

Legacy `setup` is a **dead dispatcher remnant** (historical `bin/init.php` removed earlier). It does not scaffold and cannot bypass Phase 1–7 `AbstractInit` file/env safeguards.  
However, **`gemvc init:apache` (and siblings) are reachable** and run `AbstractInit` without `InitProject` runtime-selector validation (conflicting flags only enforced on `InitProject`). Docs (`cli-reference.md`) document `init` + flags only.

**Disposition**

Docs + optional cleanup (8b). **Do not** remove working `Init*` classes without approval. Prefer deprecating/aliasing `setup` and documenting that `init --apache` is canonical (direct `init:*` either documented as advanced or routed through `InitProject`).

**Minimal correction**

- Docs: `setup` / `bin/init.php` retired; use `gemvc init --apache|--swoole|…`.  
- Optional: map `setup` → `InitProject` with deprecation notice, **or** delete dead `setup` branch.  
- Optional: alias `init:apache` etc. through `InitProject` or document BC for scripts already using direct dispatch.

**Tests**

Subprocess: `setup` unknown or delegated; conflict parity if `init:*` is hardened.

**Release**

Library docs/patch. No cli-dev.

---

### F-12 — Package path resolution

**Locations**

- `AbstractInit::determinePackagePath()` lines **1410–1437**  
- `setPackageName('apache'|'nginx'|'swoole'|'frankenphp')` in Init* classes  
- First candidate: `…/vendor/gemvc/{packageName}` where `{packageName}` is **runtime name**, not `library` — obsolete vs Composer package `gemvc/library`  
- First path often resolves to a non-existent `vendor/vendor/gemvc/…` double-vendor style from `dirname(__DIR__, 4)`  
- Working paths: `…/gemvc/library` candidate and final fallback `dirname(__FILE__, 3)` → actual library root (verified for checkout + path-symlink)

**Actual behavior**

Supported Composer layout and path-symlink installs **do resolve** via later candidates / fallback. Obsolete `framework` / per-runtime package names remain. Fallback warns but still returns a directory (soft). Unlikely to pick an unrelated tree unless an earlier candidate accidentally contains `src/startup`.

**Disposition**

Narrow hardening in **library** (8b): prefer `gemvc/library` (and/or `InstalledVersions::getInstallPath('gemvc/library')`), remove obsolete `framework`/runtime package guesses, **fail closed** if no candidate has `src/startup`.

**BC**

Preserve supported layouts; keep `protected function determinePackagePath(): string`.

**Tests**

Unit/reflection over temp layouts: vendor install, path symlink, missing startup → exception.

---

### F-13 — Duplicate `CommandCategories`

**Locations**

- Library: `src/CLI/CommandCategories.php` — `Gemvc\CLI\CommandCategories` + `getDevCommandHints()`  
- CLI-dev: `src/CommandCategories.php` — **same FQCN**, different `CATEGORIES`, **no** `getDevCommandHints()`  
- Both PSR-4 map `Gemvc\CLI\`  
- `bin/gemvc` help uses `CommandCategories::CATEGORIES` + `getDevCommandHints()`

**Reproduction**

Path-repo consumer: `ReflectionClass` → **library** file; `HAS_HINTS=yes`.  
Direct load of cli-dev file: `getDevCommandHints` **missing**.  
If cli-dev class won, `--help` would fatal on `getDevCommandHints()`.

**Disposition**

Confirmed architecture smell; normal Composer order makes library win (safe for help). If **cli-dev** wins, `--help` fatals on missing `getDevCommandHints()` — **order-dependent High**. cli-dev class is usually dead at runtime when library loads first. Fix requires **coordinated** package change — do not edit vendor.

**Minimal correction (coordinated 8b)**

Prefer one of:

1. **Rename** cli-dev class to e.g. `Gemvc\CLI\DevCommandCategories` (update cli-dev tests only), **or**  
2. **Remove** cli-dev `CommandCategories` and keep library hints as single help source (cli-dev README lists commands).

Preserve library public API (`CommandCategories`, `getDevCommandHints`).

**Release**

Same release train for library + cli-dev if rename/removal could affect any external reference (low likelihood).

**Tests**

Consumer autoload origin assertion; `--help` with both packages installed; WT prepend still safe.

---

### F-02 — Hard-exit command semantics

**Locations**

- `vendor/gemvc/cli-base/src/Command.php`  
  - `error()` lines **49–57** — always `exit(1)`  
  - `success($msg, $shouldExit = true)` lines **59–68** — `exit(0)` when `$shouldExit`  
- **Do not change cli-base production source** (investigation constraint).

**Already accepted mitigations**

- `DbInit::success(..., false)` for nested SetAdmin (F-20).  
- `AbstractInit::execute()` catches and `return false` instead of `error()`.  
- `InitProject` avoids `error()` for choice failures.  
- `CreateCrud` forces nested generators `success(..., false)`.  
- Dispatcher maps `execute(): bool` → exit code when process still alive.

**Remaining behavior**

| Context | Behavior |
|---------|----------|
| Standalone cli-dev commands | `error()` / default `success()` still hard-exit — **intentional** for CLI UX |
| Nested `DbInit` **failure** via `error()` | Still terminates parent SetAdmin before local handling |
| Nested `DbMigrate` / library **`DbConnect` static helpers** | Still call `error()` on failure — lethal in-process (`DbConnect.php` connect* paths; `DbMigrate` validation errors) |
| `SetAdmin` success | `success("Admin…")` default exit — OK as terminal standalone |
| Library init optional paths | Prefer warnings + outcome recording (Phase 7) |
| Phase 1b tests | Often `SuppressesCliExit` on **parent** only — can overstate nested safety vs real child `error()` |

**Disposition**

**Phase 8c.1 implemented (awaiting approval):** nestable soft-fail without cli-base change. Standalone `Command::error()` / default `success()` remain intentional for top-level CLI UX. Future cli-base `fail()` API remains a separate major-version proposal.

**Minimal Phase 8c.1 correction (applied locally, no commit yet)**

- Library `DbConnect` static helpers: `warning()` + `return null` (execute() still hard-fails via `error()`).
- Library `DbMigrate`: failure paths `warning()` + `return false` (dispatcher maps bool → exit code).
- CLI-dev `DbInit`: remaining MySQL/PG failure `error()` → `warning()` + `return false`.
- No cli-base change. SetAdmin parent `error()` retained as standalone terminal handling.

**Tests**

`Phase8c1NestedExecutionTest` (library + cli-dev) with parent continuation markers; existing Phase 1b / Phase 5 / Phase 6 / F-60 suites preserved.

---

### F-06 — Installation rollback

**Locations**

- `AbstractInit::execute()` lines **117–156** — ordered mutations; catch → message + `return false`  
- Sequence: reset outcomes → init paths → reconcile env → assert Composer → scaffold copies → PSR-4 merge → `createEnvFile` → `finalizeAutoload` → optional Docker/tools → success graphic  
- `InitFileOperations` / `requireInitFileSuccess` — preserve divergent existing files; required artifacts must remain usable  
- No recursive delete / no multi-file transaction

**Actual behavior**

- Files **can** exist after mid-run mandatory failure (partial scaffold).  
- Pre-existing customized files **preserved** (accepted policy).  
- Failure output: `Project initialization failed: …` (accurate cause; may not list every created path).  
- Rerun: generally safe due to preserve-existing + env reconcile rules.  
- Cleanup that deletes user files: **not present** (good).

**Disposition**

**Intentional product policy.** Do not implement automatic recursive deletion or a general rollback framework. Prefer preservation + clearer recovery guidance.

**Minimal 8c correction**

- Docs + optional failure epilogue listing “safe to rerun”; point to preserved `.env` / divergent files.  
- No FS deletion APIs.

**Tests**

Existing mandatory Composer failure / preserve tests; optional assert message contains recovery hint if messaging changes.

---

## 5. Previously accepted policies (reconfirmed)

| Policy | Status |
|--------|--------|
| F-05 non-interactive skips optional Docker automation | Reconfirmed (`docker_config`/`docker_build` skipped, reasons `non_interactive` / automation gates) |
| F-07 explicit database provisioning | Reconfirmed (init does not silently provision remote DBs; `db:init` is explicit cli-dev) |
| Customized project files protected | Reconfirmed (`InitFileOperations` skip/preserve) |
| Optional failures ≠ mandatory failure | Reconfirmed (Phase 7d outcomes + summary) |
| Independent package ownership | Reconfirmed |
| Public/protected signatures stable | Reconfirmed for proposed fixes |

---

## 6. Minimal proposed implementation (by owning repository)

### cli-dev (Phase 8a primary: F-60; 8c optional F-02 call sites)

1. **F-60:** Allowlist DB identifiers for MySQL/PostgreSQL; reject unsafe names before SQL; treat `exec === false` as failure; keep protected signatures.  
2. **F-02 (optional):** Nestable paths avoid `Command::error()`; use warning + `return false` / `success(..., false)` already used for success.

### library (Phase 8a primary: F-97; 8b F-11/F-12; 8c F-06 messaging)

1. **F-97:** Prefer `_composer_autoload_path` then `__DIR__` candidates; constrain getcwd autoload to verified GEMVC roots; no `chdir`.  
2. **F-11:** Docs + remove dead `setup` branch.  
3. **F-12:** Resolve `gemvc/library` first; fail closed without `src/startup`.  
4. **F-06:** Recovery guidance only.

### Coordinated both (Phase 8b.1: F-13) — implemented, awaiting approval

Retain library `Gemvc\CLI\CommandCategories`. Rename cli-dev metadata to `Gemvc\CLI\DevCommandCategories`; remove duplicate FQCN. See `phase8b1-design.md`.

### Explicitly out of scope

- cli-base production changes  
- gemvc/docker changes  
- Dependency/constraint bumps  
- General SQL builder / FS transaction framework  
- Phase 8 implementation until approval  
- Commit / push / tag / release

---

## 7. Suggested Phase 8 execution order

### Phase 8a — Correctness (implement first after approval)

1. **F-60** (cli-dev) — identifier allowlist + exec false handling + tests.  
2. **F-97** (library) — autoload preference contract + isolated consumer regressions.

Validate: cli-dev PHPUnit/PHPStan; library PHPUnit/PHPStan; WT cli-dev bootstrap; F-97 foreign-CWD decoy vendor scenario.

### Phase 8b — Package architecture

1. **F-13** coordinated CommandCategories ownership — **CLOSED** (pushed; cli-dev semver deferred).  
2. **F-12** package-path fail-closed — **8b.2 implemented; await approval**.  
3. **F-11** dead `setup` cleanup + docs — not started.

Validate (F-12): see `phase8b2-validation.md`.

### Phase 8c — Contracts & guidance

1. **F-02** local nestable hygiene (no cli-base).  
2. **F-06** recovery messaging / docs-only.

Validate: nested admin/db tests; init failure message tests if touched.

---

## 8. Backward compatibility considerations

- Prefer fail-closed validation (F-60, F-12) over silent acceptance of unsafe input.  
- F-97 changes only hazardous foreign-vendor CWD behavior; project-root CWD remains supported.  
- F-13 rename in cli-dev is low external BC risk (class unused when library loads first).  
- No cli-base major version required for Phase 8.  
- Preserve all protected/public method signatures cited in findings.

---

## 9. Findings recommended for documentation-only closure

| ID | Why docs-only is enough (unless optional cleanup approved) |
|----|--------------------------------------------------------------|
| F-11 | `setup` already non-functional; `init` is the supported path |
| F-06 | Policy is preserve + rerun; no safe automatic rollback |
| F-02 (cli-base redesign) | Separate major-version proposal; not Phase 8 |
| F-05 / F-07 / file preservation / optional≠mandatory | Already accepted — reconfirm in release notes only |

---

## 10. Remaining release-validation gates

### Remaining PHPStan release items (not F-13)

- `src/CLI/DockerInitSupport.php:357` — `notIdentical.alwaysTrue`
- `src/core/RateLimit/ApcuRateLimitStore.php:150` — `assign.propertyType`

### Remaining runtime / package-validation gates

- **Semantic-versioning decision for cli-dev F-13** (deferred; do not bump in-repo until release review).  
- Packagist publish of corrected cli-dev so consumers leave locked 1.3.0 collision residual.  
- Optional library release including F-13 tests + F-12 package-path fix (after approval).  
- Packagist (non-path) install checks after publish.  
- Windows wrapper / Composer launcher matrix.  
- Live MySQL/PostgreSQL `db:init` on disposable instances only.  
- Native Nginx / FrankenPHP / OpenSwoole smoke.  
- Isolated real Docker Compose smoke (no production mutations).

---

## 11. Reproduction appendix (investigation evidence)

### F-60

```text
evil DB_NAME => CREATE DATABASE IF NOT EXISTS `x`; DROP TABLE users; --`
boundary_escape=YES
Postgres "a""b" escaping retained.
```

No live DB execution of malicious SQL.

### F-97

```text
CWD=foreign with vendor/autoload.php stub
→ STRICT_OTHER printed; degraded help (CommandCategories missing)
Composer proxy sets _composer_autoload_path but bin/gemvc ignores it.
CWD=/tmp without vendor → correct consumer help via __DIR__ fallback.
```

### F-13

```text
ORIGIN=/Users/ali/projects/gemvc/src/CLI/CommandCategories.php
HAS_HINTS=yes
cli-dev class alone: hints=NO
```

### Baselines re-run

| Suite | Result |
|-------|--------|
| Library PHPUnit | 2081 / 5673 / 3 skipped |
| CLI-dev PHPUnit | 405 / 1047 / 7 skipped |
| Library PHPStan | OK |
| CLI-dev PHPStan | OK |
| WT origin probe | DbInit=cli-dev WT; CommandCategories=library |

---

## 12. Working-tree status

```
# gemvc/library (synced baseline)
3825bcf336975dac1d5810f1943a03099e32020c
## main...origin/main
 M bin/gemvc                          # Phase 8a.2 F-97 (uncommitted; review ZIP)
?? phase8-design.md
?? tests/Unit/CLI/Phase8a2ProjectRootTest.php

# gemvc/cli-dev (synced; F-60 complete — no 8a.2 changes)
7de4efa5795be61690af5ae020ebb5638e834ceb
## main...origin/main
```

**GitHub sync completed.** Phase 8a.2: no commit, push, tag, or release until external review.

---

## 13. Parallel review cross-check

Additional read-only passes ([F-60 DbInit](cb1bcb64-6c86-4379-8da9-1ffc2deb60a2), [F-97 autoload](7584cfd6-2f39-414b-8eee-6d6bb9a7f387), [F-11–F-13](aa8a9645-d979-4218-826f-3df1d418699a), [F-02/F-06](6e9b20ac-81e0-464c-b6d7-68c1358bbdea)) agree with the dispositions above. Material refinements folded into this document:

- Reuse `DbUnique` / `MysqlDialect` quoting patterns for F-60; note adjacent `ResolvesDatabaseRelations` interpolation.
- F-97: getcwd-only **command paths**, missing `../../../autoload.php`, path-symlink → library `vendor` / wrong `ProjectHelper` root, harden opt-in tests (child-only probe).
- F-11 includes undocumented `init:*` bypass of `InitProject` validation (not only dead `setup`).
- F-13 help is **order-dependent High** if cli-dev’s `CommandCategories` loads first.
- F-02 nest gaps explicitly include library `DbConnect` static `error()` and `DbMigrate`.

No production source was modified by those reviews.

---

## 14. Phase 8a.1 completion note (F-60)

Shipped in **cli-dev** `7de4efa5795be61690af5ae020ebb5638e834ceb`:

- Shared `quoteSqlIdentifier()` / `validateServerDatabaseName()` (engine rules, not ASCII allowlist).
- MySQL backtick doubling; PostgreSQL quote doubling; `SHOW FULL TABLES FROM` quoted.
- `PDO::exec === false` fails; `0` succeeds.
- Live MySQL/PostgreSQL remains a release gate.

## 15. Phase 8a.2 implementation note (F-97 + F-104–F-113)

Approved baselines after sync: library `3825bcf`, cli-dev `7de4efa`.

**Identity / autoload (F-97 / F-105 / F-106 / F-107 / F-110 / F-111):**

1. Authoritative Composer globals present (any type) → validate or **fail closed** (malformed ≠ absent).  
2. GEMVC recognition via non-executable package metadata — **not** bare `app/` + composer.json.  
3. Default `vendor/` only; custom `vendor-dir` rejected.  
4. Autoload must not symlink-escape into another project’s vendor tree.  
5. Established launcher identity with broken prerequisites fails closed (no getcwd fallback to another GEMVC project).  
6. Conflicting pre-defined `PROJECT_ROOT` fails before require.

**Execution context (F-104 / F-109):**

- Help may run from a foreign CWD after identity resolution.  
- Project-dependent CWD matching runs **before** `require_once` autoload (no `autoload.files` side effects on reject).  
- No silent `chdir`. Extension commands need callable `execute()` (F-112) — not necessarily `instanceof Command`.

**Tests (F-108 / F-113):** bounded subprocesses; genuine Composer A/B; production wrapper generator; same-process DbInit origin; load vs execute markers; symlink vs mirror layout asserts.

## 16. Stop condition (updated)

- Phase 8 design + 8a.1 (F-60): **closed and on GitHub**.  
- Phase 8a.2 (F-97 / F-104–F-113 + final F-110): library-only local commit after conditional approval; **no push until maintainers approve**.  
- Phase 8b/8c: still await separate approval.  
- Separate release gates: two pre-existing `src/` PHPStan diagnostics on PHP 8.5.6 / PHPStan 2.4.0.
