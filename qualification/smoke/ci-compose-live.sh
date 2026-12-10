#!/usr/bin/env bash
# Gate: isolated live Compose startup + service connectivity (qualification overrides only for execution safety).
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
php vendor/bin/gemvc init --frankenphp --sqlite --non-interactive

php <<'PHP'
<?php
require "vendor/autoload.php";
use Gemvc\CLI\DockerComposeInit;
@unlink("docker-compose.yml");
$init = new DockerComposeInit(getcwd(), false, "frankenphp", 8080, "sqlite", true);
$init->setSelectedServices(["webserver"]);
$m = (new ReflectionClass($init))->getMethod("createDockerComposeFile");
$m->setAccessible(true);
$m->invoke($init);
copy("docker-compose.yml", "docker-compose.generated.yml");
echo "SAVED_ORIGINAL_GENERATED=1\n";
PHP

# Qualification-only override: loopback host port + unique project (not evidence of generation).
cat > docker-compose.qualification.yml <<YAML
services:
  webserver:
    ports:
      - "127.0.0.1:18080:80"
YAML

cleanup() { rq_cleanup_compose "$project"; }
trap cleanup EXIT

docker compose -p "$project" \
  -f docker-compose.generated.yml \
  -f docker-compose.qualification.yml \
  up -d --pull missing

# F-139: prove services are actually running (up exit alone is insufficient).
docker compose -p "$project" -f docker-compose.generated.yml -f docker-compose.qualification.yml ps
rq_require_compose_service_running "$project" || {
  echo "COMPOSE_LIVE_VERDICT=FAIL"
  exit 1
}

# Deny probe requires a real secret file (missing .env must not yield a fake 404 PASS).
if [[ ! -f .env ]]; then
  echo "MISSING_ENV_FOR_DENY_PROBE" >&2
  echo "COMPOSE_LIVE_VERDICT=FAIL"
  exit 1
fi
SECRET_NEEDLE="$(grep -E '^DB_PASSWORD=' .env | head -1 | cut -d= -f2- | tr -d '"' || true)"
if [[ -z "$SECRET_NEEDLE" ]]; then
  SECRET_NEEDLE="DB_PASSWORD"
fi

rq_poll_ready "http://127.0.0.1:18080/" "200" 40 2 || {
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
