# Backlog — Stage 2 Windows Compatibility

**Status:** NOT YET QUALIFIED  
**Trigger:** After Packagist publication of cli-dev 2.0.0 and library 5.22.0 (owner-approved).

## Intent

Perform installation and CLI testing on a genuine Windows environment.

- If everything works → no production changes.
- If defects are reproduced → fix with minimal, localized platform logic.

## Preferred fix policy (when needed)

1. Identify exact root cause with reproduction evidence.
2. Prefer automatic detection via `PHP_OS_FAMILY`.
3. Use minimal platform-specific conditionals only where necessary.
4. Keep platform-specific behavior localized (no broad refactors).
5. Ask the developer only when automatic detection is insufficient.
6. Preserve Linux and macOS compatibility.
7. Prevent recursive execution and unbounded subprocess behavior.

## Known Stage 1 contract notes (documentation only — not speculative fixes)

- Production Windows local wrapper generation is **`bin/gemvc.bat` only** (not `.cmd`).
- Composer PATH resolution already considers `.bat` / `.cmd` launchers in library init tooling.
- Optional smoke: `qualification/smoke/ci-windows.ps1` + workflow input `run_windows=true`.

## Explicitly deferred

- Speculative Windows-only production patches before genuine reproduction
- Claiming Windows qualification from skipped / optional CI jobs
- Reopening closed Linux/macOS engineering findings without regression evidence
