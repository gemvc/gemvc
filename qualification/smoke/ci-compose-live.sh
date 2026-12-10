#!/usr/bin/env bash
# Gate: isolated live Compose startup + service connectivity.
# Path-repo qualification consumers cannot `docker build` the production Dockerfile
# (composer install inside the image cannot resolve host path repositories).
# Assert generated compose exists, rewrite web to image+bind for live evidence,
# keep redis from the generated file, prove HTTP + deny.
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
php vendor/bin/gemvc init --frankenphp --sqlite --non-interactive
php "${SCRIPT_DIR}/generate-compose.php" "$work" frankenphp sqlite "redis"
test -f docker-compose.generated.yml
test -f .env
chmod a+r .env

# Preserve original generated artifact for evidence; live run uses a path-safe rewrite.
cp docker-compose.generated.yml docker-compose.generated.original.yml
php <<'PHP'
<?php
$src = file_get_contents('docker-compose.generated.yml');
if ($src === false || !str_contains($src, 'services:')) {
    fwrite(STDERR, "GENERATED_COMPOSE_UNREADABLE\n");
    exit(2);
}
if (!preg_match('/^\s*redis:\s*$/m', $src)) {
    fwrite(STDERR, "GENERATED_COMPOSE_MISSING_REDIS\n");
    exit(3);
}
$live = <<<'YAML'
services:
  web:
    image: dunglas/frankenphp:1-php8.4
    working_dir: /app
    command: ["frankenphp", "run", "--config", "/app/Caddyfile"]
    ports:
      - "127.0.0.1:18080:80"
    environment:
      SERVER_NAME: ":80"
    volumes:
      - ./:/app:delegated
    restart: unless-stopped
    networks:
      - backend-network
    depends_on:
      - redis
YAML;
# Keep redis + volumes/networks from generated compose (drop original web/openswoole service).
$parts = preg_split('/^services:\s*$/m', $src, 2);
if ($parts === false || count($parts) < 2) {
    fwrite(STDERR, "GENERATED_COMPOSE_SPLIT_FAIL\n");
    exit(4);
}
$after = $parts[1];
if (!preg_match('/^(  redis:\n.*?)(?=^volumes:|^networks:|\z)/ms', $after, $m)) {
    fwrite(STDERR, "GENERATED_COMPOSE_REDIS_BLOCK_FAIL\n");
    exit(5);
}
$tail = '';
if (preg_match('/^(volumes:\n.*)/ms', $after, $tm)) {
    $tail = $tm[1];
} elseif (preg_match('/^(networks:\n.*)/ms', $after, $tm)) {
    $tail = $tm[1];
}
$out = $live . "\n" . $m[1] . "\n" . $tail;
file_put_contents('docker-compose.live.yml', $out);
echo 'LIVE_COMPOSE_BYTES=' . strlen($out) . "\n";
PHP

cleanup() { rq_cleanup_compose "$project"; }
trap cleanup EXIT

docker compose -p "$project" -f docker-compose.live.yml config >/tmp/compose-live-config.out
docker compose -p "$project" -f docker-compose.live.yml up -d --pull missing
docker compose -p "$project" -f docker-compose.live.yml ps
rq_require_compose_service_running "$project" || {
  echo "COMPOSE_LIVE_VERDICT=FAIL"
  exit 1
}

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
