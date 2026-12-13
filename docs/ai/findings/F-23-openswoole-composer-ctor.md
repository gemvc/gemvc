# F-23 — Composer mutation during OpenSwoole installer construction

**Status:** Superseded — do not treat this file as current.

`gemvc/connection-openswoole` is a Composer `suggest` since 5.22.1, not a library `require`. Constructor Composer side effects remain an open installer concern; see `.cursor/improvements/README.md`.

## Correction

`InitSwoole::__construct()` initializes object state only (`setPackageName('swoole')`).

- Removed `installSwooleDependencies()` and all constructor Composer / filesystem side effects.
- `gemvc/library` **suggests** `gemvc/connection-openswoole ^2.0`. It does not require it.
- Missing installed package is reported during `assertRuntimePrerequisites()` with remediation instructions (no auto-`composer require`).

## Residual related hardening (out of Phase 3 scope)

- Docker filesystem writes (`DockerComposeInit`, `DockerContainerBuilder`)
- Generated `bin/gemvc` / `.bat` writes (`GlobalCommandInstallerTrait`)
- Optional-tools filesystem operations (`OptionalToolsInstaller` in cli-dev)
- FrankenPHP classic vs worker CLI mode selection
