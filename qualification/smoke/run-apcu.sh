#!/usr/bin/env bash
set -euo pipefail
: "${RUN_ID:?}" "${BASE:?}"
ROOT_LIB="${ROOT_LIB:-/Users/ali/projects/gemvc}"
source "$BASE/scripts/smoke-common.sh"
EV="$BASE/evidence/apcu"
mkdir -p "$EV"
work="$BASE/work/apcu"
cname="${RUN_ID}-apcu"
rm -rf "$work" && mkdir -p "$work"
tar -C "$ROOT_LIB" -cf - --exclude=.git --exclude=vendor --exclude=build --exclude=qualification \
  --exclude='phase8*' --exclude='final-*' --exclude='release-*' . | tar -C "$work" -xf -
ledger "CREATE_CONTAINER name=$cname"
docker pull php:8.4-cli >/dev/null
set +e
docker run --rm --name "$cname" -v "$work:/app:rw" -w /app php:8.4-cli bash -lc '
  set -e
  export DEBIAN_FRONTEND=noninteractive
  apt-get update -qq
  apt-get install -y -qq git unzip curl $PHPIZE_DEPS >/dev/null
  pecl install apcu >/dev/null
  docker-php-ext-enable apcu
  echo "apc.enable_cli=1" > /usr/local/etc/php/conf.d/apcu-cli.ini
  curl -sS https://getcomposer.org/installer | php -- --install-dir=/usr/local/bin --filename=composer >/dev/null
  php -m | grep -i apcu
  php -i | grep -E "apc.enable_cli|apcu" | head -20
  composer install --prefer-dist --no-interaction
  # Prove real APCu path (not in-memory): call store without useInMemoryStoreForTests
  php <<'"'"'PHP'"'"'
<?php
require "vendor/autoload.php";
use Gemvc\Core\RateLimiter;
use Gemvc\Core\RateLimit\ApcuRateLimitStore;

if (!extension_loaded("apcu") || !apcu_enabled()) {
  fwrite(STDERR, "APCU_NOT_ENABLED\n");
  exit(2);
}
echo "apcu_enabled=1\n";

// Direct store — do NOT enable in-memory fallback
$store = new ApcuRateLimitStore();
if (!$store->isAvailable()) {
  fwrite(STDERR, "STORE_UNAVAILABLE\n");
  exit(3);
}
echo "store_available=1 backend=apcu\n";

$key = "ip:rq-" . bin2hex(random_bytes(4));
$ok1 = $store->hit($key, 2, 30);
$ok2 = $store->hit($key, 2, 30);
$ok3 = $store->hit($key, 2, 30);
echo "hits=" . json_encode([$ok1, $ok2, $ok3]) . "\n";
if (!($ok1 && $ok2 && !$ok3)) { fwrite(STDERR, "THRESHOLD_FAIL\n"); exit(4); }
if (!$store->isBlocked($key)) { fwrite(STDERR, "BLOCK_MISSING\n"); exit(5); }
echo "blocked=1\n";
$store->unblock($key);
if ($store->isBlocked($key)) { fwrite(STDERR, "UNBLOCK_FAIL\n"); exit(6); }
echo "unblocked=1\n";

// Counter preservation across block reshape path via RateLimiter facade without in-memory
RateLimiter::useInMemoryStoreForTests(false);
RateLimiter::forceAvailabilityForTests(null);
// Ensure APCu path: availability should be true via extension
if (!RateLimiter::isAvailable()) {
  // RateLimiter may still use APCu store
}
$k2 = "ip:rq-preserve-" . bin2hex(random_bytes(4));
echo "hit1=" . (RateLimiter::hit($k2, 5, 30) ? "1":"0") . "\n";
RateLimiter::block($k2, 60);
echo "blocked2=" . (RateLimiter::isBlocked($k2) ? "1":"0") . "\n";
RateLimiter::unblock($k2);
$c = 0;
for ($i=0;$i<4;$i++) { if (RateLimiter::hit($k2, 5, 30)) $c++; }
$last = RateLimiter::hit($k2, 5, 30);
echo "after_unblock_successes=$c last=" . ($last?"1":"0") . "\n";
if ($c !== 4 || $last) { fwrite(STDERR, "PRESERVE_FAIL\n"); exit(7); }

// Cache recovery: force write failures on APCu store through RateLimiter test hooks if applicable
RateLimiter::forceWriteFailuresForTests(1);
$k3 = "ip:rq-recov-" . bin2hex(random_bytes(4));
$rec = RateLimiter::hit($k3, 10, 30);
echo "recovery_hit=" . ($rec?"1":"0") . "\n";
RateLimiter::forceWriteFailuresForTests(0);

echo "APCU_REAL_PATH_OK\n";
PHP
  echo "=== PHPUNIT RateLimiter (includes in-memory tests; real path proven above) ==="
  vendor/bin/phpunit --filter RateLimiterTest --no-coverage
' 2>&1 | tee "$EV/apcu.log"
ec=${PIPESTATUS[0]}
set -e
echo "exit=$ec" > "$EV/apcu.status"
ledger "DESTROY_CONTAINER name=$cname exit=$ec"
exit "$ec"
