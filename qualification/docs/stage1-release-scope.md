# Stage 1 Release Scope — cli-dev 2.0.0 / library 5.22.0

**Owner-approved two-stage strategy.** Publication still requires final owner approval.

## Frozen production candidates (immutable)

| Package | HEAD | Tree |
|---------|------|------|
| gemvc/cli-dev | `e897b51938e52ba16e17a67f232aad583c20d1ce` | `df6a1cca597b7f981508d4170c72671afe5c7484` |
| gemvc/library | `02653648f33208b3e1a63ff7a313e26a1cb70cf9` | `2f02da6c4d72c5dcd02fcc606fd045753dbbdff2` |

Do not amend these commits. Do not reopen closed engineering findings without concrete regression evidence.

## Stage 1 mandatory scope

- Linux PHP 8.2–8.5 matrix (library + cli-dev)
- macOS / host regression suites already accepted
- PHPStan level 9
- Path-wired unpublished cli-dev ^2.0 consumer install
- Compose original-config validation + live Compose (Linux runners)
- Native HTTP gates on Linux containers (Apache / Nginx / FrankenPHP / OpenSwoole) where provisioned
- MySQL 8.4 + PostgreSQL 16 live smoke
- APCu real-backend smoke
- Qualification infrastructure on `ci/release-qualification-5.22.0`

## Explicitly out of Stage 1 mandatory blockers

| Item | Status |
|------|--------|
| Windows installation / CLI / wrapper smoke | **NOT YET QUALIFIED** |
| Speculative Windows-specific production changes | **Deferred** (none in this release) |
| Packagist publication | **Blocked on final owner approval** |

Windows smoke remains available as an optional workflow input (`run_windows=true`) for Stage 2 only. Skipping it does not constitute Windows qualification.

## Stage 2 (after publication)

Genuine Windows environment testing. If defects appear: root-cause, prefer `PHP_OS_FAMILY` detection, minimal localized conditionals, preserve Linux/macOS, prevent recursive/unbounded subprocess behavior. Ask the developer only when automatic detection is insufficient.

## Non-goals for Stage 1

- Hypothetical cross-platform perfection
- Reopening F-124–F-137 closed production findings
- Dependency upgrades / PHP minimum changes
- Tags or Packagist publish without owner approval
