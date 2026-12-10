#!/usr/bin/env bash
# Gate: isolated live Compose startup + service connectivity.
# Uses a valid DockerComposeInit selection key (redis/db). "webserver" is not a
# selectable service key — web is always emitted when any selection is non-empty.
set -euo pipefail
SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
# shellcheck source=rq-common.sh
source "${SCRIPT_DIR}/rq-common.sh"
rq_resolve_roots

project="gemvcrq${RUN_ID//[^a-zA-Z0-9]/}"
project="${project:0:20}"
work="${WORK_ROOT}/compose-live"
rm -rf "$work" && mkdir -p "$work" && cd "$work"
rq_path_composer_project "$work"
composer update --no-interaction --prefer-dist
php "${SCRIPT_DIR}/verify-clidev-origin.php" "$work" "$CLIDEV_ROOT"
# sqlite + redis: redis is an available selection without requiring MySQL/Postgres containers.
php vendor/bin/gemvc init --frankenphp --sqlite --non-interactive
php "${SCRIPT_DIR}/generate-compose.php" "$work" frankenphp sqlite "redis"
test -f docker-compose.generated.yml

cat > docker-compose.qualification.yml <<YAML
services:
  web:
    ports:
      - "127.0.0.1:18080:80"
    environment:
      SERVER_NAME: ":80"
  redis:
    ports: []
YAML

cleanup() { rq_cleanup_compose "$project"; }
trap cleanup EXIT

docker compose -p "$project" \
  -f docker-compose.generated.yml \
  -f docker-compose.qualification.yml \
  up -d --pull missing

docker compose -p "$project" -f docker-compose.generated.yml -f docker-compose.qualification.yml ps
rq_require_compose_service_running "$project" || {
  echo "COMPOSE_LIVE_VERDICT=FAIL"
  exit 1
}

if [[ ! -f .env ]]; then
  echo "MISSING_ENV_FOR_DENY_PROBE" >&2
  echo "COMPOSE_LIVE_VERDICT=FAIL"
  exit 1
fi
SECRET_NEEDLE="$(grep -E '^DB_PASSWORD=' .env | head -1 | cut -d= -f2- | tr -d '"' || true)"
if [[ -z "$SECRET_NEEDLE" ]]; then
  SECRET_NEEDLE="DB_PASSWORD"
fi

rq_poll_ready "http://127.0.0.1:18080/" "200" 60 2 || {
  echo "COMPOSE_LIVE_VERDICT=FAIL"
  exit 1
}
rq_assert_public_ok "http://127.0.0.1:18080/" || {
  echo "COMPOSE_LIVE_VERDICT=FAIL"
  exit 1
}
rq_assert_denied "http://127.0.0.1:18080/.env" "$SECRET_NEEDLE" || {
  echo "COMPOSE_LIVE_VERDICT=FAIL"
  exit 1
}
echo "COMPOSE_LIVE_VERDICT=PASS"
