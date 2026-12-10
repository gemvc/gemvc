#!/usr/bin/env bash
set -euo pipefail
phpver="${1:?}"
ROOT_LIB="${ROOT_LIB:-/Users/ali/projects/gemvc}"
ROOT_DEV="${ROOT_DEV:-/Users/ali/projects/cli-dev}"
: "${RUN_ID:?}" "${BASE:?}"
source "$BASE/scripts/smoke-common.sh"
EV="$BASE/evidence/composer"
mkdir -p "$EV"
cname="${RUN_ID}-libdev-php${phpver}"
img="php:${phpver}-cli"
docker pull "$img" >/dev/null
ledger "CREATE_LIBDEV_RESOLVE php=$phpver"

set +e
docker run --rm --name "$cname" \
  -v "$ROOT_LIB:/ro/src:ro" \
  -v "$ROOT_DEV:/ro/clidev:ro" \
  -v "$BASE/scripts/inject-clidev-path.php:/opt/inject-clidev-path.php:ro" \
  "$img" bash -lc '
set -e
export DEBIAN_FRONTEND=noninteractive
apt-get update -qq
apt-get install -y -qq git unzip curl $PHPIZE_DEPS libsqlite3-dev libpq-dev default-libmysqlclient-dev >/dev/null
docker-php-ext-install pdo_sqlite pdo_mysql pdo_pgsql bcmath >/dev/null
curl -sS https://getcomposer.org/installer | php -- --install-dir=/usr/local/bin --filename=composer >/dev/null
useradd -m -u 1000 gemvc
mkdir -p /work
tar -C /ro/src -cf - --exclude=.git --exclude=vendor --exclude=build --exclude=coverage \
  --exclude="phase8*" --exclude="final-*" --exclude=qualification --exclude="*.zip" \
  . | tar -C /work -xf -
rm -f /work/composer.lock
php /opt/inject-clidev-path.php /work/composer.json /ro/clidev
chown -R gemvc:gemvc /work
echo "=== PHP ==="; php -v
su -s /bin/bash gemvc -c "cd /work && composer update --no-interaction --prefer-dist"
su -s /bin/bash gemvc -c "cd /work && composer check-platform-reqs"
su -s /bin/bash gemvc -c "cd /work && php -r \"
require \\\"vendor/autoload.php\\\";
echo \\\"clock=\\\".Composer\\\\InstalledVersions::getPrettyVersion(\\\"symfony/clock\\\").PHP_EOL;
echo \\\"translation=\\\".Composer\\\\InstalledVersions::getPrettyVersion(\\\"symfony/translation\\\").PHP_EOL;
echo \\\"carbon=\\\".Composer\\\\InstalledVersions::getPrettyVersion(\\\"nesbot/carbon\\\").PHP_EOL;
echo \\\"clidev=\\\".Composer\\\\InstalledVersions::getPrettyVersion(\\\"gemvc/cli-dev\\\").PHP_EOL;
\""
set +e
su -s /bin/bash gemvc -c "cd /work && vendor/bin/phpunit --no-coverage"
pu=$?
echo "phpunit_exit=$pu"
su -s /bin/bash gemvc -c "cd /work && vendor/bin/phpstan analyse src bin/gemvc --level=9 --memory-limit=1G"
ps=$?
echo "phpstan_exit=$ps"
set -e
if [ "$pu" -ne 0 ] || [ "$ps" -ne 0 ]; then exit 1; fi
exit 0
' > "$EV/libdev-resolve-php${phpver}.log" 2>&1
ec=$?
set -e
echo "exit=$ec" > "$EV/libdev-resolve-php${phpver}.status"
strings "$EV/libdev-resolve-php${phpver}.log" | rg -N "injected_|clock=|translation=|clidev=|phpunit_exit|phpstan_exit|Tests:|FAILURES|OK \(|No errors|Problem" > "$EV/libdev-resolve-php${phpver}.summary.txt" || true
ledger "DESTROY_LIBDEV php=$phpver exit=$ec"
exit "$ec"
