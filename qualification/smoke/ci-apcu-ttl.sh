#!/usr/bin/env bash
# F-137: genuine APCu activation, threshold, block/unblock, TTL, preserve;
# injected write-failure policy asserted separately (in-memory seam), then real-APCu recovery.
set -euo pipefail
php -r 'exit((extension_loaded("apcu")&&apcu_enabled()&&filter_var(ini_get("apc.enable_cli"),FILTER_VALIDATE_BOOLEAN))?0:2);'
php <<'PHP'
<?php
require "vendor/autoload.php";
use Gemvc\Core\RateLimiter;
use Gemvc\Core\RateLimit\ApcuRateLimitStore;

RateLimiter::useInMemoryStoreForTests(false);
RateLimiter::forceAvailabilityForTests(null);
RateLimiter::forceWriteFailuresForTests(0);

$store = new ApcuRateLimitStore();
if (!$store->isAvailable()) {
    fwrite(STDERR, "STORE_UNAVAILABLE\n");
    exit(3);
}
echo "backend=apcu\n";
echo "apcu_cli_enabled=1\n";

$key = 'ip:ttl-' . bin2hex(random_bytes(3));
$h1 = $store->hit($key, 2, 5);
$h2 = $store->hit($key, 2, 5);
$h3 = $store->hit($key, 2, 5);
if (!($h1 && $h2 && !$h3)) {
    fwrite(STDERR, 'THRESHOLD_FAIL hits=' . json_encode([$h1, $h2, $h3]) . "\n");
    exit(4);
}
if (!$store->isBlocked($key)) {
    fwrite(STDERR, "BLOCK_MISSING\n");
    exit(5);
}
$store->unblock($key);
if ($store->isBlocked($key)) {
    fwrite(STDERR, "UNBLOCK_FAIL\n");
    exit(6);
}
echo "threshold_block_unblock_ok=1\n";

$k2 = 'ip:pres-' . bin2hex(random_bytes(3));
RateLimiter::hit($k2, 5, 30);
RateLimiter::block($k2, 60);
RateLimiter::unblock($k2);
$c = 0;
for ($i = 0; $i < 4; $i++) {
    if (RateLimiter::hit($k2, 5, 30)) {
        $c++;
    }
}
$last = RateLimiter::hit($k2, 5, 30);
if ($c !== 4 || $last) {
    fwrite(STDERR, "PRESERVE_FAIL\n");
    exit(7);
}
echo "preserve_ok=1\n";

$k3 = 'ip:exp-' . bin2hex(random_bytes(3));
if (!$store->hit($k3, 1, 2)) {
    fwrite(STDERR, "EXP_HIT1_FAIL\n");
    exit(8);
}
if ($store->hit($k3, 1, 2)) {
    fwrite(STDERR, "EXP_HIT2_SHOULD_FAIL\n");
    exit(8);
}
sleep(3);
if (!$store->hit($k3, 1, 2)) {
    fwrite(STDERR, "EXPIRATION_FAIL\n");
    exit(9);
}
echo "expiration_ok=1\n";

// Injected write failures are a test seam on the in-memory store path (not genuine APCu exhaustion).
// hit() recovers once (first increment null → recover → second increment). Two forced failures
// are required so both attempts fail and hit() returns false.
RateLimiter::useInMemoryStoreForTests(true);
RateLimiter::forceWriteFailuresForTests(2);
$injectedKey = 'ip:inj-' . bin2hex(random_bytes(2));
$injected = RateLimiter::hit($injectedKey, 10, 30);
echo 'injected_write_failure_hit=' . ($injected ? '1' : '0') . "\n";
if ($injected !== false) {
    fwrite(STDERR, "INJECTED_FAILURE_EXPECTED_FALSE\n");
    exit(11);
}
echo "injected_failure_asserted=1\n";
echo "injected_failure_kind=in_memory_test_seam_not_cache_exhaustion\n";
echo "injected_failure_forced_writes=2\n";

RateLimiter::forceWriteFailuresForTests(0);
RateLimiter::useInMemoryStoreForTests(false);
$recoveryKey = 'ip:rec-' . bin2hex(random_bytes(2));
$recovered = RateLimiter::hit($recoveryKey, 10, 30);
if ($recovered !== true) {
    fwrite(STDERR, "RECOVERY_AFTER_INJECT_FAIL\n");
    exit(10);
}
echo "recovery_on_real_apcu_ok=1\n";
echo "APCU_TTL_COMPLETE_OK\n";
PHP
