#!/usr/bin/env bash
set -euo pipefail
ROOT_LIB="${ROOT_LIB:-/Users/ali/projects/gemvc}"
ROOT_DEV="${ROOT_DEV:-/Users/ali/projects/cli-dev}"
RUN_ID="${RUN_ID:?}"
BASE="${BASE:?}"
EV="$BASE/evidence/php-matrix"
mkdir -p "$EV"
source "$BASE/scripts/smoke-common.sh"

run_pkg() {
  local phpver="$1" pkg="$2" src="$3"
  local cname="${RUN_ID}-php${phpver}-${pkg}"
  local work="$BASE/work/php${phpver}-${pkg}"
  rm -rf "$work" && mkdir -p "$work"
  ledger "CREATE_CONTAINER_JOB name=$cname php=$phpver pkg=$pkg"
  # Copy source into writable work (bind mount RO is hard with composer write); use docker volume from tar
  tar -C "$src" -cf - \
    --exclude=.git --exclude=vendor --exclude=build --exclude=coverage \
    --exclude='phase8*' --exclude='final-*' --exclude='release-*' --exclude=qualification \
    . | tar -C "$work" -xf -

  local img="php:${phpver}-cli"
  docker pull -q "$img" >/dev/null
  local out="$EV/${pkg}-php${phpver}.log"
  set +e
  docker run --rm --name "$cname" \
    --network none \
    -v "$work:/app:rw" \
    -w /app \
    "$img" bash -lc '
      set -e
      apt-get update -qq
      DEBIAN_FRONTEND=noninteractive apt-get install -y -qq git unzip libzip-dev libsqlite3-dev $([ "'"$pkg"'" = library ] && echo "libpq-dev default-libmysqlclient-dev" || true) >/dev/null
      docker-php-ext-install -j$(nproc) pdo_sqlite >/dev/null
      if [ "'"$pkg"'" = library ]; then
        docker-php-ext-install -j$(nproc) pdo_mysql pdo_pgsql >/dev/null || true
        docker-php-ext-install -j$(nproc) bcmath >/dev/null || true
      fi
      curl -sS https://getcomposer.org/installer | php -- --install-dir=/usr/local/bin --filename=composer
      php -v
      composer --version
      composer install --prefer-dist --no-interaction 2>&1
      composer check-platform-reqs 2>&1
      vendor/bin/phpunit --no-coverage 2>&1
      if [ -f vendor/bin/phpstan ]; then
        if [ "'"$pkg"'" = library ]; then
          vendor/bin/phpstan analyse src bin/gemvc --level=9 --memory-limit=1G 2>&1
          php bin/gemvc --help 2>&1 | head -40
        else
          vendor/bin/phpstan analyse src --level=9 --memory-limit=256M 2>&1
        fi
      fi
    ' 2>&1 | tee "$out" | redact > "$EV/${pkg}-php${phpver}.redacted.log"
  local ec=${PIPESTATUS[0]}
  set -e
  echo "exit=$ec" | tee -a "$EV/${pkg}-php${phpver}.status"
  ledger "DESTROY_CONTAINER_JOB name=$cname exit=$ec"
  return $ec
}

fail=0
for v in 8.2 8.3 8.4 8.5; do
  run_pkg "$v" library "$ROOT_LIB" || fail=1
  run_pkg "$v" clidev "$ROOT_DEV" || fail=1
done
exit $fail
