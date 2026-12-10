#!/usr/bin/env bash
# Compatibility entrypoint — F-135 split gates into independent scripts.
# Do not treat this wrapper as a completed HTTP qualification by itself.
set -euo pipefail
SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
echo "NOTE: use ci-compose-validate.sh, ci-compose-live.sh, and ci-http-runtime.sh (RUNTIME=...)"
bash "${SCRIPT_DIR}/ci-compose-validate.sh"
bash "${SCRIPT_DIR}/ci-compose-live.sh"
echo "COMPOSE_GATES_DONE — HTTP runtimes are separate jobs (apache|nginx|frankenphp|frankenphp-worker|openswoole)"
