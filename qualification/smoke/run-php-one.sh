#!/usr/bin/env bash
set -euo pipefail
phpver="${1:?}"; pkg="${2:?}"
ROOT_LIB="${ROOT_LIB:-/Users/ali/projects/gemvc}"
ROOT_DEV="${ROOT_DEV:-/Users/ali/projects/cli-dev}"
: "${RUN_ID:?}" "${BASE:?}"
source "$BASE/scripts/smoke-common.sh"
EV="$BASE/evidence/php-matrix"; mkdir -p "$EV"
cname="${RUN_ID}-php${phpver}-${pkg}"
src_host="$ROOT_LIB"; [[ "$pkg" == clidev ]] && src_host="$ROOT_DEV"
img="php:${phpver}-cli"
ledger "PULL_IMAGE image=$img"
docker pull "$img" >/dev/null
ledger "CREATE_CONTAINER name=$cname image=$img pkg=$pkg"

set +e
docker run --rm --name "$cname" \
  -v "$src_host:/ro/src:ro" \
  -v "$ROOT_DEV:/ro/clidev:ro" \
  -v "$BASE/scripts/inject-clidev-path.php:/opt/inject-clidev-path.php:ro" \
  "$img" bash -lc '
set -e
export DEBIAN_FRONTEND=noninteractive
apt-get update -qq
if [ "'"$pkg"'" = library ]; then
  apt-get install -y -qq git unzip curl $PHPIZE_DEPS libsqlite3-dev libpq-dev default-libmysqlclient-dev >/dev/null
  docker-php-ext-install pdo_sqlite pdo_mysql pdo_pgsql bcmath >/dev/null
else
  apt-get install -y -qq git unzip curl $PHPIZE_DEPS libsqlite3-dev >/dev/null
  docker-php-ext-install pdo_sqlite >/dev/null
fi
curl -sS https://getcomposer.org/installer | php -- --install-dir=/usr/local/bin --filename=composer >/dev/null
useradd -m -u 1000 -s /bin/bash gemvc
mkdir -p /work
tar -C /ro/src -cf - --exclude=.git --exclude=vendor --exclude=build --exclude=coverage \
  --exclude="phase8*" --exclude="final-*" --exclude="release-*" --exclude=qualification --exclude="*.zip" \
  . | tar -C /work -xf -

if [ "'"$pkg"'" = library ]; then
  rm -f /work/composer.lock
  php /opt/inject-clidev-path.php /work/composer.json /ro/clidev
  INSTALL_CMD="composer update --no-interaction --prefer-dist"
else
  INSTALL_CMD="composer install --prefer-dist --no-interaction"
fi
chown -R gemvc:gemvc /work
echo "=== ENV ==="
echo "uid=$(su -s /bin/bash gemvc -c "id -u")"
echo "fs=$(df -T /work | tail -1 | awk "{print \$2}")"
php -v
echo "=== INSTALL ==="
su -s /bin/bash gemvc -c "cd /work && $INSTALL_CMD"
su -s /bin/bash gemvc -c "cd /work && composer check-platform-reqs"
su -s /bin/bash gemvc -c "cd /work && php -r \"require \\\"vendor/autoload.php\\\"; if (Composer\\\\InstalledVersions::isInstalled(\\\"symfony/clock\\\")) echo \\\"clock=\\\".Composer\\\\InstalledVersions::getPrettyVersion(\\\"symfony/clock\\\").PHP_EOL;\""

echo "=== F126_TARGETED ==="
set +e
if [ "'"$pkg"'" = library ]; then
  su -s /bin/bash gemvc -c "cd /work && vendor/bin/phpunit --no-coverage --filter \"testRealControlledPathDiscoveryAbsentAndFound|testPermissionFailureOnExclusiveCreateDoesNotCorruptOriginal|testWriteFailureReturnsFailed|testFailedSourceReadDoesNotCreateEmptyDestination|testApplicationLocalSetupCommandStillDispatches\""
else
  su -s /bin/bash gemvc -c "cd /work && vendor/bin/phpunit --no-coverage --filter \"testOptionalToolsInstallerCreatePhpunitConfigWriteFailure|testDevGeneratorThrowsWhenTemplateUnreadable|testInaccessibleParentDirectoryFails\""
fi
echo "f126_targeted_exit=$?"
set -e

echo "=== PHPUNIT_FULL ==="
set +e
su -s /bin/bash gemvc -c "cd /work && vendor/bin/phpunit --no-coverage"
pu=$?
echo "phpunit_exit=$pu"
set -e
echo "=== PHPSTAN ==="
set +e
if [ "'"$pkg"'" = library ]; then
  su -s /bin/bash gemvc -c "cd /work && vendor/bin/phpstan analyse src bin/gemvc --level=9 --memory-limit=1G"
  ps=$?
  su -s /bin/bash gemvc -c "cd /work && php bin/gemvc --help" | head -30
else
  su -s /bin/bash gemvc -c "cd /work && vendor/bin/phpstan analyse src --level=9 --memory-limit=256M"
  ps=$?
fi
echo "phpstan_exit=$ps"
set -e
echo "OVERALL_PHPUNIT=$pu OVERALL_PHPSTAN=$ps"
if [ "$pu" -ne 0 ] || [ "$ps" -ne 0 ]; then exit 1; fi
exit 0
' > "$EV/${pkg}-php${phpver}.log" 2>&1
ec=$?
set -e
echo "exit=$ec" > "$EV/${pkg}-php${phpver}.status"
strings "$EV/${pkg}-php${phpver}.log" | rg -N "uid=|fs=|clock=|f126_targeted|phpunit_exit|phpstan_exit|Tests:|FAILURES|OK \(|No errors|Problem" > "$EV/${pkg}-php${phpver}.summary.txt" || true
ledger "DESTROY_CONTAINER name=$cname exit=$ec"
exit "$ec"
