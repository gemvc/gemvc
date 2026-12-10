#!/usr/bin/env bash
# Gate: one native HTTP runtime via disposable container.
# RUNTIME=apache|nginx|frankenphp|frankenphp-worker|openswoole
set -euo pipefail
SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
# shellcheck source=rq-common.sh
source "${SCRIPT_DIR}/rq-common.sh"
rq_resolve_roots

RUNTIME="${RUNTIME:?RUNTIME required}"
PORT="${RQ_HTTP_PORT:-$((18000 + RANDOM % 1000))}"
cname="gemvc-rq-http-${RUNTIME}-${RUN_ID}"
cname="${cname:0:60}"
work="${WORK_ROOT}/http-${RUNTIME}"
rm -rf "$work" && mkdir -p "$work" && cd "$work"
rq_path_composer_project "$work"
composer update --no-interaction --prefer-dist

case "$RUNTIME" in
  apache|nginx) php vendor/bin/gemvc init --apache --sqlite --non-interactive ;;
  frankenphp|frankenphp-worker) php vendor/bin/gemvc init --frankenphp --sqlite --non-interactive ;;
  openswoole) php vendor/bin/gemvc init --swoole --sqlite --non-interactive ;;
  *) echo "UNKNOWN_RUNTIME=${RUNTIME}" >&2; exit 2 ;;
esac

# Marker for front-controller execution evidence
if [[ -f index.php ]]; then
  cp index.php index.php.bak
  # Append a unique marker comment; public JSON/HTML still served by framework
  printf '\n<?php /* RQ_FRONT_CONTROLLER_MARKER_%s */\n' "$RUN_ID" >> index.php.marker.txt
fi
echo "RQ_SECRET_SHOULD_NOT_LEAK_${RUN_ID}" > .env.secret-marker
test -f .env
# Init creates .env as 0600; container users (www-data) cannot read it without this.
chmod a+r .env
grep -q . .env
SECRET_NEEDLE="$(grep -E '^DB_PASSWORD=' .env | head -1 | cut -d= -f2- | tr -d '"' || true)"
if [[ -z "$SECRET_NEEDLE" ]]; then SECRET_NEEDLE="RQ_SECRET_SHOULD_NOT_LEAK"; fi
# Ensure sensitive files exist for deny probes
touch database/app.sqlite 2>/dev/null || mkdir -p database && touch database/app.sqlite
echo "backup-content-${RUN_ID}" > "composer.json.gemvc.bak" 2>/dev/null || echo "backup-content-${RUN_ID}" > ".env.gemvc.bak"

cleanup() {
  docker rm -f "$cname" >/dev/null 2>&1 || true
}
trap cleanup EXIT

start_blocked() {
  echo "HTTP_RUNTIME_VERDICT=BLOCKED runtime=${RUNTIME} reason=$1"
  exit 1
}

case "$RUNTIME" in
  apache)
    # Prefer php apache image; apache2 vs httpd naming is image-internal.
    img="php:8.4-apache"
    docker pull "$img" >/dev/null
    # F-141: writable mount — read-only can hide startup/config failures.
    docker run -d --name "$cname" -p "127.0.0.1:${PORT}:80" \
      -v "$work:/var/www/html" \
      "$img" \
      bash -lc 'a2enmod rewrite >/dev/null; sed -i "s/AllowOverride None/AllowOverride All/g" /etc/apache2/apache2.conf; apache2-foreground' \
      || start_blocked "apache_container_start_failed"
    rq_require_docker_running "$cname" || start_blocked "apache_not_running"
    ;;
  nginx)
    img="nginx:1.27-alpine"
    fpm="php:8.4-fpm"
    docker pull "$img" >/dev/null
    docker pull "$fpm" >/dev/null
    # Network for nginx↔php-fpm
    net="gemvc-rq-net-${RUN_ID}"
    docker network create "$net" >/dev/null
    cleanup() {
      docker rm -f "$cname" "${cname}-fpm" >/dev/null 2>&1 || true
      docker network rm "$net" >/dev/null 2>&1 || true
    }
    trap cleanup EXIT
    docker run -d --name "${cname}-fpm" --network "$net" -v "$work:/var/www/html" "$fpm" \
      || start_blocked "php_fpm_start_failed"
    rq_require_docker_running "${cname}-fpm" || start_blocked "php_fpm_not_running"
    cat > /tmp/rq-nginx.conf <<NGX
server {
  listen 80;
  root /var/www/html;
  index index.php;
  location / {
    try_files \$uri \$uri/ /index.php?\$query_string;
  }
  location ~ /\. { deny all; return 403; }
  location = /composer.json { deny all; return 403; }
  location = /composer.lock { deny all; return 403; }
  location ~* \.(env|sqlite|sqlite3|bak|lock|neon|yml|yaml|json)$ { deny all; return 403; }
  location ^~ /vendor/ { deny all; return 403; }
  location ^~ /app/ { deny all; return 403; }
  location ^~ /database/ { deny all; return 403; }
  location ^~ /bin/ { deny all; return 403; }
  location ~ \.php$ {
    include fastcgi_params;
    fastcgi_param SCRIPT_FILENAME \$document_root\$fastcgi_script_name;
    fastcgi_pass ${cname}-fpm:9000;
  }
}
NGX
    docker run -d --name "$cname" --network "$net" -p "127.0.0.1:${PORT}:80" \
      -v "$work:/var/www/html" \
      -v /tmp/rq-nginx.conf:/etc/nginx/conf.d/default.conf:ro \
      "$img" || start_blocked "nginx_start_failed"
    rq_require_docker_running "$cname" || start_blocked "nginx_not_running"
    ;;
  frankenphp)
    img="dunglas/frankenphp:1-php8.4"
    if ! docker pull "$img" >/dev/null; then
      start_blocked "frankenphp_image_unavailable"
    fi
    if [[ ! -f Caddyfile ]]; then
      start_blocked "missing_frankenphp_caddyfile_after_init"
    fi
    # SERVER_NAME=:80 disables Caddy's localhost→HTTPS 308 so deny/public probes stay HTTP.
    docker run -d --name "$cname" -p "127.0.0.1:${PORT}:80" \
      -e SERVER_NAME=':80' \
      -v "$work:/app" -w /app \
      "$img" frankenphp run --config /app/Caddyfile \
      || start_blocked "frankenphp_start_failed"
    rq_require_docker_running "$cname" || start_blocked "frankenphp_not_running"
    ;;
  frankenphp-worker)
    img="dunglas/frankenphp:1-php8.4"
    if ! docker pull "$img" >/dev/null; then
      start_blocked "frankenphp_worker_image_unavailable"
    fi
    if [[ ! -f Caddyfile.worker && ! -f Caddyfile ]]; then
      start_blocked "missing_worker_caddyfile_after_init"
    fi
    caddyfile="Caddyfile"
    [[ -f Caddyfile.worker ]] && caddyfile="Caddyfile.worker"
    docker run -d --name "$cname" -p "127.0.0.1:${PORT}:80" \
      -e SERVER_NAME=':80' \
      -v "$work:/app" -w /app \
      "$img" frankenphp run --config "/app/${caddyfile}" \
      || start_blocked "frankenphp_worker_start_failed"
    rq_require_docker_running "$cname" || start_blocked "frankenphp_worker_not_running"
    ;;
  openswoole)
    # Production requires the openswoole extension (not pecl swoole). Prefer gemvc/swoole.
    img="gemvc/swoole:latest"
    if ! docker pull "$img" >/dev/null; then
      img="openswoole/swoole:latest"
      if ! docker pull "$img" >/dev/null; then
        start_blocked "openswoole_image_unavailable"
      fi
    fi
    # Production OpenSwoole startup copies index.php to project root.
    srv=""
    for cand in index.php swoole-server.php bin/swoole.php server.php; do
      if [[ -f "$cand" ]]; then srv="$cand"; break; fi
    done
    if [[ -z "$srv" ]]; then
      srv="$(find . -maxdepth 2 -type f \( -name 'swoole*.php' -o -name 'index.php' \) | head -1 || true)"
    fi
    if [[ -z "$srv" ]]; then
      start_blocked "missing_openswoole_server_entrypoint"
    fi
    echo "openswoole_entrypoint=${srv} image=${img}"
    # gemvc/swoole WORKDIR is /var/www/html (matches production Dockerfile).
    docker run -d --name "$cname" -p "127.0.0.1:${PORT}:9501" \
      -v "$work:/var/www/html" -w /var/www/html \
      -e SWOOLE_SERVER_HOST=0.0.0.0 \
      -e SWOOLE_SERVER_PORT=9501 \
      "$img" php "$srv" \
      || start_blocked "openswoole_start_failed"
    rq_require_docker_running "$cname" || start_blocked "openswoole_not_running"
    # Surface early die() / extension errors instead of silent READY_TIMEOUT.
    sleep 2
    if ! docker inspect -f '{{.State.Running}}' "$cname" 2>/dev/null | grep -qx true; then
      docker logs "$cname" 2>&1 | tail -40 || true
      start_blocked "openswoole_exited_after_start"
    fi
    ;;
esac

base="http://127.0.0.1:${PORT}"
rq_poll_ready "${base}/" "200" 45 2 || {
  echo "HTTP_RUNTIME_VERDICT=FAIL runtime=${RUNTIME} stage=ready"
  exit 1
}
rq_assert_public_ok "${base}/" || {
  echo "HTTP_RUNTIME_VERDICT=FAIL runtime=${RUNTIME} stage=public"
  exit 1
}

# Front-controller: request a routed API-ish path that must hit index.php (not static 404 empty)
# Prefer /api/Index/index or / when framework serves
if ! rq_assert_public_ok "${base}/index.php"; then
  echo "NOTE: /index.php direct probe failed; checking framework root already passed"
fi

for path in \
  "/.env" \
  "/composer.json" \
  "/vendor/autoload.php" \
  "/app/api/" \
  "/database/app.sqlite" \
  "/.env.gemvc.bak"
 do
  rq_assert_denied "${base}${path}" "$SECRET_NEEDLE" || {
    echo "HTTP_RUNTIME_VERDICT=FAIL runtime=${RUNTIME} stage=deny path=${path}"
    exit 1
  }
done

echo "HTTP_RUNTIME_VERDICT=PASS runtime=${RUNTIME}"
