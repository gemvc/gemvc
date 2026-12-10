#!/usr/bin/env bash
set -euo pipefail
phpver="${1:-8.4}"
ROOT_LIB="${ROOT_LIB:-/Users/ali/projects/gemvc}"
ROOT_DEV="${ROOT_DEV:-/Users/ali/projects/cli-dev}"
: "${RUN_ID:?}" "${BASE:?}"
source "$BASE/scripts/smoke-common.sh"
EV="$BASE/evidence/f126"; mkdir -p "$EV"
cname="${RUN_ID}-f126dbg-php${phpver}"
docker pull "php:${phpver}-cli" >/dev/null
docker run --rm --name "$cname" \
  -v "$ROOT_LIB:/ro/src:ro" \
  -v "$ROOT_DEV:/ro/clidev:ro" \
  -v "$BASE/scripts/inject-clidev-path.php:/opt/inject-clidev-path.php:ro" \
  "php:${phpver}-cli" bash -lc '
set -e
export DEBIAN_FRONTEND=noninteractive
apt-get update -qq
apt-get install -y -qq git unzip curl $PHPIZE_DEPS libsqlite3-dev libpq-dev default-libmysqlclient-dev >/dev/null
docker-php-ext-install pdo_sqlite pdo_mysql pdo_pgsql bcmath >/dev/null
curl -sS https://getcomposer.org/installer | php -- --install-dir=/usr/local/bin --filename=composer >/dev/null
useradd -m -u 1000 gemvc
mkdir -p /work
tar -C /ro/src -cf - --exclude=.git --exclude=vendor --exclude=build --exclude=coverage --exclude=qualification --exclude="phase8*" --exclude="final-*" --exclude="*.zip" . | tar -C /work -xf -
rm -f /work/composer.lock
php /opt/inject-clidev-path.php /work/composer.json /ro/clidev
chown -R gemvc:gemvc /work
su -s /bin/bash gemvc -c "cd /work && composer update --no-interaction --prefer-dist"
echo "=== PATH DISCOVERY DEBUG ==="
su -s /bin/bash gemvc -c "cd /work && php -r \"
require \\\"vendor/autoload.php\\\";
// Mimic test installer
\\\$root = sys_get_temp_dir().\\\"/gemvc-f126-\\\".bin2hex(random_bytes(3));
mkdir(\\\$root);
\\\$empty = \\\$root.\\\"/empty-path\\\"; mkdir(\\\$empty);
putenv(\\\"PATH=\\\".\\\$empty);
echo \\\"PATH=\\\".getenv(\\\"PATH\\\").PHP_EOL;
\\\$shell = is_file(\\\"/bin/sh\\\")?\\\"/bin/sh\\\":\\\"sh\\\";
\\\$descriptors = [0=>[\\\"pipe\\\",\\\"r\\\"],1=>[\\\"pipe\\\",\\\"w\\\"],2=>[\\\"file\\\",\\\"/dev/null\\\",\\\"w\\\"]];
\\\$proc = proc_open([\\\$shell,\\\"-c\\\",\\\"command -v gemvc\\\"], \\\$descriptors, \\\$pipes, null, [\\\"PATH\\\"=>\\\$empty]);
if (is_resource(\\\$proc)) {
  fclose(\\\$pipes[0]);
  \\\$out = stream_get_contents(\\\$pipes[1]); fclose(\\\$pipes[1]);
  \\\$code = proc_close(\\\$proc);
  echo \\\"command_v_code=\\\".\\\$code.\\\" stdout=\\\".json_encode(\\\$out).PHP_EOL;
}
\""
echo "=== TARGETED TESTS ==="
su -s /bin/bash gemvc -c "cd /work && vendor/bin/phpunit --no-coverage --filter \"testRealControlledPathDiscoveryAbsentAndFound|testApplicationLocalSetupCommandStillDispatches|testPermissionFailureOnExclusiveCreateDoesNotCorruptOriginal|testWriteFailureReturnsFailed|testFailedSourceReadDoesNotCreateEmptyDestination\""
' > "$EV/library-f126-debug-php${phpver}.log" 2>&1
ec=$?
echo "exit=$ec" > "$EV/library-f126-debug-php${phpver}.status"
strings "$EV/library-f126-debug-php${phpver}.log" | rg -N "PATH=|command_v|Tests:|FAILURES|OK|Failed|Expected|Actual|APP_SETUP" > "$EV/library-f126-debug-php${phpver}.summary.txt" || true
exit "$ec"
