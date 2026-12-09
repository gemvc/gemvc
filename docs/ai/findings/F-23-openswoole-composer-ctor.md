# F-23 — Composer mutation during OpenSwoole installer construction

**Status:** Resolved in Phase 3

## Correction

`InitSwoole::__construct()` initializes object state only (`setPackageName('swoole')`).

- Removed `installSwooleDependencies()` and all constructor Composer / filesystem side effects.
- `gemvc/library` already requires `gemvc/connection-openswoole ^2.0`.
- Missing installed package is reported during `assertRuntimePrerequisites()` with remediation instructions (no auto-`composer require`).

## Residual related hardening (out of Phase 3 scope)

- Docker filesystem writes (`DockerComposeInit`, `DockerContainerBuilder`)
- Generated `bin/gemvc` / `.bat` writes (`GlobalCommandInstallerTrait`)
- Optional-tools filesystem operations (`OptionalToolsInstaller` in cli-dev)
- FrankenPHP classic vs worker CLI mode selection
