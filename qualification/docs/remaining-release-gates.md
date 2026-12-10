# Remaining Release Gates — Stage 1

## Mandatory before publication approval

1. External approval of qualification infrastructure (branch push + default-branch workflow registration).
2. Remote Linux qualification dispatch against frozen production SHAs:
   - library + cli-dev PHP 8.2–8.5 (PHPUnit + PHPStan recorded independently)
   - DB MySQL/PostgreSQL smoke
   - APCu smoke
   - Compose validate + live
   - HTTP runtime jobs (BLOCKED/FAIL if runtime unavailable — never treat HTTP 000 as deny success)
3. Final **owner approval** to tag/publish:
   1. cli-dev **2.0.0**
   2. library **5.22.0**
   3. Post-publication Packagist consumer smoke

## Not mandatory for Stage 1 publication

| Gate | Classification |
|------|----------------|
| Windows Actions smoke | **NOT YET QUALIFIED** (Stage 2 backlog) |
| Speculative Windows production changes | Deferred |

## Frozen identities

- library `02653648f33208b3e1a63ff7a313e26a1cb70cf9` / tree `2f02da6c4d72c5dcd02fcc606fd045753dbbdff2`
- cli-dev `e897b51938e52ba16e17a67f232aad583c20d1ce` / tree `df6a1cca597b7f981508d4170c72671afe5c7484`

## Prohibited without owner approval

Tags, GitHub Releases, Packagist publication, force-push, amending frozen candidates.
