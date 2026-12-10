# F-138–F-141 — Mandatory Linux qualification false-success corrections

Scope: infrastructure only. Production candidates unchanged. Windows deferred (Stage 2).

| ID | Defect | Correction |
|----|--------|------------|
| **F-138** | Suite steps always `exit 0` could leave empty `exit_code` outputs and still look green if propagate were skipped | Require non-empty recorded exits; `if: always()` on PHPStan + propagate; fail closed on missing outputs |
| **F-139** | Compose `up` success without proving a running service / real `.env` deny target | Assert running containers; require `.env` present with a real secret needle before deny probe |
| **F-140** | Public HTTP treated 301/302 as success without front-controller proof | Mandatory public probe requires HTTP **200** (connection failure / 000 still fail) |
| **F-141** | Runtime container start could race readiness; read-only mounts hid startup failures | Wait for `docker inspect` running state; use writable project mounts; non-zero on BLOCKED/FAIL only after attempted live checks |

No production `src/` changes.
