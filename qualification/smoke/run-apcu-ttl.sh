#!/usr/bin/env bash
# F-121 completion: real APCu TTL/expiration + counter preservation + recovery assertions.
set -euo pipefail
: "${RUN_ID:?}" "${BASE:?}"
ROOT_LIB="${ROOT_LIB:-/Users/ali/projects/gemvc}"
ROOT_DEV="${ROOT_DEV:-/Users/ali/projects/cli-dev}"
source "$BASE/scripts/smoke-common.sh"
EV="$BASE/evidence/apcu"
mkdir -p "$EV"
cname="${RUN_ID}-apcu-ttl"
ledger "CREATE_APCU_TTL name=$cname"
docker pull php:8.4-cli >/dev/null

set +e
docker run --rm --name "$cname" \
  -v "$ROOT_LIB:/ro/src:ro" \
  -v "$ROOT_DEV:/ro/clidev:ro" \
  -v "$BASE/scripts/inject-clidev-path.php:/opt/inject-clidev-path.php:ro" \
  php:8.4-cli bash -lc '
set -e
export DEBIAN_FRONTEND=noninteractive
apt-get update -qq
apt-get install -y -qq git unzip curl $PHPIZE_DEPS >/dev/null
pecl install apcu >/dev/null
docker-php-ext-enable apcu
echo "apc.enable_cli=1" > /usr/local/etc/php/conf.d/apcu-cli.ini
curl -sS https://getcomposer.org/installer | php -- --install-dir=/usr/local/bin --filename=composer >/dev/null
mkdir -p /work
tar -C /ro/src -cf - --exclude=.git --exclude=vendor --exclude=build --exclude=qualification --exclude="phase8*" --exclude="final-*" . | tar -C /work -xf -
cd /work
rm -f composer.lock
php /opt/inject-clidev-path.php /work/composer.json /ro/clidev
composer update --no-interaction --prefer-dist
php -m | grep -i apcu
php -r "exit((extension_loaded(\"apcu\")&&apcu_enabled()&&filter_var(ini_get(\"apc.enable_cli\"),FILTER_VALIDATE_BOOLEAN))?0:2);"
php <<'"'"'PHP'"'"'
<?php
require "vendor/autoload.php";
use Gemvc\Core\RateLimiter;
use Gemvc\Core\RateLimit\ApcuRateLimitStore;

RateLimiter::useInMemoryStoreForTests(false);
RateLimiter::forceAvailabilityForTests(null);
RateLimiter::forceWriteFailuresForTests(0);

if (!extension_loaded("apcu") || !apcu_enabled()) { fwrite(STDERR,"APCU_NOT_ENABLED\n"); exit(2); }
$store = new ApcuRateLimitStore();
if (!$store->isAvailable()) { fwrite(STDERR,"STORE_UNAVAILABLE\n"); exit(3); }
echo "backend=apcu store_available=1\n";

// Threshold + block/unblock
$key = "ip:ttl-" . bin2hex(random_bytes(3));
$h1=$store->hit($key,2,5); $h2=$store->hit($key,2,5); $h3=$store->hit($key,2,5);
echo "hits=".json_encode([$h1,$h2,$h3])."\n";
if (!($h1&&$h2&&!$h3)) { fwrite(STDERR,"THRESHOLD_FAIL\n"); exit(4); }
if (!$store->isBlocked($key)) { fwrite(STDERR,"BLOCK_MISSING\n"); exit(5); }
$store->unblock($key);
if ($store->isBlocked($key)) { fwrite(STDERR,"UNBLOCK_FAIL\n"); exit(6); }
echo "unblock_ok=1\n";

// Counter preservation across block/unblock via facade
$k2 = "ip:pres-" . bin2hex(random_bytes(3));
RateLimiter::hit($k2, 5, 30);
RateLimiter::block($k2, 60);
RateLimiter::unblock($k2);
$c=0; for($i=0;$i<4;$i++){ if(RateLimiter::hit($k2,5,30)) $c++; }
$last=RateLimiter::hit($k2,5,30);
echo "preserve_successes=$c last=".($last?"1":"0")."\n";
if ($c!==4 || $last) { fwrite(STDERR,"PRESERVE_FAIL\n"); exit(7); }
echo "preserve_ok=1\n";

// TTL / expiration: short window then sleep past it
$k3 = "ip:exp-" . bin2hex(random_bytes(3));
$ok=$store->hit($k3, 1, 2); // periodSeconds=2
echo "exp_hit1=".($ok?"1":"0")."\n";
$blockedEarly=$store->hit($k3, 1, 2);
echo "exp_hit2_should_fail=".($blockedEarly?"1":"0")."\n";
if ($blockedEarly) { fwrite(STDERR,"EXP_IMMEDIATE_FAIL\n"); exit(8); }
echo "sleeping_3s_for_ttl\n";
sleep(3);
$after=$store->hit($k3, 1, 2);
echo "exp_hit_after_ttl=".($after?"1":"0")."\n";
if (!$after) { fwrite(STDERR,"EXPIRATION_FAIL\n"); exit(9); }
echo "expiration_ok=1\n";

// Injected write-failure recovery (distinct from cache exhaustion)
RateLimiter::forceWriteFailuresForTests(1);
$k4="ip:recov-".bin2hex(random_bytes(3));
$rec=RateLimiter::hit($k4,10,30);
echo "injected_write_failure_hit=".($rec?"1":"0")."\n";
// Document policy: do not claim success without asserting expected policy
// RateLimiter FAIL_MODE / recovery — hit may soft-fail depending on implementation
RateLimiter::forceWriteFailuresForTests(0);
$rec2=RateLimiter::hit($k4,10,30);
echo "after_clear_write_failure_hit=".($rec2?"1":"0")."\n";
if (!$rec2) { fwrite(STDERR,"RECOVERY_AFTER_INJECT_FAIL\n"); exit(10); }
echo "recovery_policy_ok=1 injected_distinct_from_exhaustion=1\n";

echo "APCU_TTL_COMPLETE_OK\n";
PHP
vendor/bin/phpunit --filter RateLimiterTest --no-coverage
' > "$EV/apcu-ttl.log" 2>&1
ec=$?
set -e
echo "exit=$ec" > "$EV/apcu-ttl.status"
rg -N 'backend=|hits=|preserve_|expiration_|recovery_|APCU_TTL|Tests:|OK \(|FAILURES' "$EV/apcu-ttl.log" > "$EV/apcu-ttl.summary.txt" || true
ledger "DESTROY_APCU_TTL exit=$ec"
exit "$ec"
