# GEMVC release qualification infrastructure

This tree is **not** part of the immutable production candidate SHAs.

- Production library: `02653648f33208b3e1a63ff7a313e26a1cb70cf9`
- Production cli-dev: `e897b51938e52ba16e17a67f232aad583c20d1ce`

Workflows check out this infrastructure for smoke scripts, then check out the pinned production SHAs for package source.

## Stage 1 vs Stage 2

See [stage1-release-scope.md](stage1-release-scope.md).

- **Stage 1 (current):** Linux/macOS qualification for cli-dev 2.0.0 / library 5.22.0. Windows is **NOT YET QUALIFIED** and is not a mandatory blocker (`run_windows=false`).
- **Stage 2 (post-publication):** genuine Windows testing — [windows-compatibility-backlog.md](windows-compatibility-backlog.md).
