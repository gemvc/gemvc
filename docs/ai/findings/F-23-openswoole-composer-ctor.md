# F-23 — Composer mutation during OpenSwoole installer construction

**Status:** Deferred (not fixed in Phase 2)

## Source

`src/CLI/commands/InitSwoole.php`

- Constructor calls `$this->installSwooleDependencies()` before `execute()`.
- `installSwooleDependencies()` may run `composer require gemvc/connection-openswoole`, mutating the **current working directory** `composer.json` / lock / vendor.

## Side effect

Constructing `InitSwoole` (including `--non-interactive` / tests / `InitProject` dispatch) can modify Composer state even if later init steps fail or are aborted.

## Phase 2 limitation

Installation file-safety for F-03/F-04/F-16 does **not** cover this path. Complete installer filesystem safety still requires moving dependency installation into `execute()` after explicit consent / dry-run-safe planning.

## Related deferred hardening

- Docker filesystem writes (`DockerComposeInit`, `DockerContainerBuilder`)
- Generated `bin/gemvc` / `.bat` writes (`GlobalCommandInstallerTrait`)
- Optional-tools filesystem operations (`OptionalToolsInstaller` in cli-dev)
- Dead `AbstractInit::copyCommonFiles()` helper
- F-18 non-interactive runtime selection
- F-19 mandatory autoload failure handling
