#!/usr/bin/env bash
# Fresh Composer consumers on genuine PHP runtimes (path repos for candidates).
# mode: prod | with-clidev
set -euo pipefail
phpver="${1:?}"
mode="${2:?prod|with-clidev}"
ROOT_LIB="${ROOT_LIB:-/Users/ali/projects/gemvc}"
ROOT_DEV="${ROOT_DEV:-/Users/ali/projects/cli-dev}"
: "${RUN_ID:?}" "${BASE:?}"
source "$BASE/scripts/smoke-common.sh"
EV="$BASE/evidence/composer"
mkdir -p "$EV"
cname="${RUN_ID}-cons-${mode}-php${phpver}"
work="$BASE/work/cons-${mode}-php${phpver}"
rm -rf "$work" && mkdir -p "$work"

if [[ "$mode" == prod ]]; then
  cat > "$work/composer.json" <<JSON
{
  "name": "tmp/gemvc-prod-consumer",
  "require": {
    "php": "^8.2",
    "gemvc/library": "5.22.0-dev"
  },
  "minimum-stability": "dev",
  "prefer-stable": true,
  "repositories": [
    {"type":"path","url":"/ro/library","options":{"symlink":false,"versions":{"gemvc/library":"5.22.0-dev"}}}
  ]
}
JSON
else
  cat > "$work/composer.json" <<JSON
{
  "name": "tmp/gemvc-clidev-consumer",
  "require": {
    "php": "^8.2",
    "gemvc/library": "5.22.0-dev"
  },
  "require-dev": {
    "gemvc/cli-dev": "^2.0"
  },
  "minimum-stability": "dev",
  "prefer-stable": true,
  "repositories": [
    {"type":"path","url":"/ro/library","options":{"symlink":false,"versions":{"gemvc/library":"5.22.0-dev"}}},
    {"type":"path","url":"/ro/clidev","options":{"symlink":false,"versions":{"gemvc/cli-dev":"2.0.0-dev"}}}
  ]
}
JSON
fi

ledger "CREATE_CONSUMER mode=$mode php=$phpver name=$cname"
img="php:${phpver}-cli"
docker pull "$img" >/dev/null

set +e
docker run --rm --name "$cname" \
  -v "$work:/app:rw" \
  -v "$ROOT_LIB:/ro/library:ro" \
  -v "$ROOT_DEV:/ro/clidev:ro" \
  -w /app \
  "$img" bash -lc '
set -e
export DEBIAN_FRONTEND=noninteractive
apt-get update -qq
apt-get install -y -qq git unzip curl $PHPIZE_DEPS libsqlite3-dev libpq-dev default-libmysqlclient-dev >/dev/null
docker-php-ext-install pdo_sqlite pdo_mysql pdo_pgsql bcmath >/dev/null 2>&1 || true
curl -sS https://getcomposer.org/installer | php -- --install-dir=/usr/local/bin --filename=composer >/dev/null
echo "=== PHP ==="; php -v
echo "=== UPDATE (fresh resolve, no host lock) ==="
composer update --no-interaction --prefer-dist
echo "=== PLATFORM ==="
composer check-platform-reqs
echo "=== RESOLVED ==="
composer show -i 2>/dev/null | grep -E "symfony/clock|symfony/translation|nesbot/carbon|gemvc/" || true
php -r "
require \"vendor/autoload.php\";
echo \"library=\".Composer\\InstalledVersions::getPrettyVersion(\"gemvc/library\").\"\\n\";
try { echo \"clidev=\".Composer\\InstalledVersions::getPrettyVersion(\"gemvc/cli-dev\").\"\\n\"; }
catch (Throwable \$e) { echo \"clidev=ABSENT\\n\"; }
echo \"clock=\".(Composer\\InstalledVersions::isInstalled(\"symfony/clock\")?Composer\\InstalledVersions::getPrettyVersion(\"symfony/clock\"):\"ABSENT\").\"\\n\";
echo \"translation=\".(Composer\\InstalledVersions::isInstalled(\"symfony/translation\")?Composer\\InstalledVersions::getPrettyVersion(\"symfony/translation\"):\"ABSENT\").\"\\n\";
"
php vendor/bin/gemvc --help | head -30
echo CONSUMER_OK
' > "$EV/${mode}-php${phpver}.log" 2>&1
ec=$?
set -e
echo "exit=$ec" > "$EV/${mode}-php${phpver}.status"
rg -N 'library=|clidev=|clock=|translation=|PHP |success|does not satisfy|CONSUMER_OK|Problem' "$EV/${mode}-php${phpver}.log" > "$EV/${mode}-php${phpver}.summary.txt" || true
ledger "DESTROY_CONSUMER name=$cname exit=$ec"
exit "$ec"
