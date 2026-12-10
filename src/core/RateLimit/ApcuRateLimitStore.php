<?php

declare(strict_types=1);

namespace Gemvc\Core\RateLimit;

use Gemvc\Core\RateLimiter;

/**
 * APCu storage backend for {@see RateLimiter} (with full-cache purge recovery and in-memory test mode).
 */
final class ApcuRateLimitStore implements RateLimitStoreInterface
{
    private bool $warningLogged = false;
    private bool $fullCacheWarningLogged = false;
    private ?bool $available = null;
    private ?bool $forcedAvailability = null;

    /** @var array{counters: array<string, int>, blocks: array<string, int>}|null */
    private ?array $memoryStore = null;

    private int $forcedWriteFailures = 0;

    /** @internal Testing helper — APCu substitute that works without ext-apcu. */
    public function useInMemoryStoreForTests(bool $enable = true): void
    {
        if ($enable) {
            $this->memoryStore = ['counters' => [], 'blocks' => []];
            $this->available = true;
            $this->forcedAvailability = null;
            $this->warningLogged = true;
            $this->fullCacheWarningLogged = false;
            $this->forcedWriteFailures = 0;
            return;
        }
        $this->memoryStore = null;
        $this->available = null;
        $this->forcedAvailability = null;
        $this->warningLogged = false;
        $this->fullCacheWarningLogged = false;
        $this->forcedWriteFailures = 0;
    }

    /** @internal Force availability for unit tests; null clears the override. */
    public function forceAvailabilityForTests(?bool $available): void
    {
        $this->forcedAvailability = $available;
        if ($available === false) {
            $this->memoryStore = null;
            $this->available = false;
        } elseif ($available === true) {
            $this->available = true;
        } else {
            $this->available = null;
        }
        $this->warningLogged = false;
    }

    /** @internal Next N counter/block writes fail (full-cache recovery tests). */
    public function forceWriteFailuresForTests(int $count): void
    {
        $this->forcedWriteFailures = max(0, $count);
    }

    public function isAvailable(): bool
    {
        $forced = $this->forcedAvailability;
        if ($forced !== null) {
            if ($forced === false) {
                $this->logUnavailableOnce();
            }
            return $forced;
        }

        if ($this->memoryStore !== null) {
            return true;
        }

        if ($this->available !== null) {
            return $this->available;
        }

        $ok = \extension_loaded('apcu')
            && \function_exists('apcu_enabled')
            && \apcu_enabled()
            && \function_exists('apcu_inc')
            && \function_exists('apcu_store')
            && \function_exists('apcu_fetch');

        $this->available = $ok;
        if (!$ok) {
            $this->logUnavailableOnce();
        }

        return $ok;
    }

    public function hit(string $bucketKey, int $limitPerSec, int $blockSeconds): bool
    {
        $count = $this->incrementCounter($bucketKey);
        if ($count === null) {
            $this->recoverFromFullCache();
            $count = $this->incrementCounter($bucketKey);
            if ($count === null) {
                $this->logStorageFailure('counter');
                return false;
            }
        }

        if ($count > $limitPerSec) {
            $this->block($bucketKey, $blockSeconds);
            return false;
        }

        return true;
    }

    public function isBlocked(string $bucketKey): bool
    {
        if ($this->memoryStore !== null) {
            $until = $this->memoryStore['blocks'][$bucketKey] ?? 0;
            if ($until <= time()) {
                unset($this->memoryStore['blocks'][$bucketKey]);
                return false;
            }
            return true;
        }

        $ok = false;
        $val = \apcu_fetch(RateLimiter::KEY_PREFIX . 'b:' . $bucketKey, $ok);
        return $ok === true && $val !== false;
    }

    public function block(string $bucketKey, int $seconds): void
    {
        if ($seconds <= 0) {
            return;
        }

        $store = $this->memoryStore;
        if ($store !== null) {
            if ($this->consumeForcedWriteFailure()) {
                // recoverFromFullCache() clears counters/blocks but keeps the in-memory store allocated.
                $this->recoverFromFullCache();
                if ($this->forcedWriteFailures > 0) {
                    $this->forcedWriteFailures--;
                    $this->logStorageFailure('block');
                    return;
                }
                $store = $this->memoryStore;
                if ($store === null) {
                    $this->logStorageFailure('block');
                    return;
                }
            }
            $blocks = $store['blocks'];
            $blocks[$bucketKey] = time() + $seconds;
            $this->memoryStore = [
                'counters' => $store['counters'],
                'blocks' => $blocks,
            ];
            return;
        }

        $key = RateLimiter::KEY_PREFIX . 'b:' . $bucketKey;
        $stored = \apcu_store($key, time() + $seconds, $seconds);
        if (!$stored) {
            $this->recoverFromFullCache();
            $stored = \apcu_store($key, time() + $seconds, $seconds);
            if (!$stored) {
                $this->logStorageFailure('block');
            }
        }
    }

    public function unblock(string $bucketKey): void
    {
        if ($this->memoryStore !== null) {
            unset($this->memoryStore['blocks'][$bucketKey]);
            return;
        }
        \apcu_delete(RateLimiter::KEY_PREFIX . 'b:' . $bucketKey);
    }

    /**
     * Drop GEMVC rate-limit keys to free APCu / memory-store space.
     *
     * @return int Number of keys removed (best-effort)
     */
    public function recoverFromFullCache(): int
    {
        if ($this->memoryStore !== null) {
            $n = count($this->memoryStore['counters']) + count($this->memoryStore['blocks']);
            $this->memoryStore['counters'] = [];
            $this->memoryStore['blocks'] = [];
            return $n;
        }

        return $this->purgeApcuRateLimitKeys();
    }

    private function incrementCounter(string $bucketKey): ?int
    {
        $windowKey = RateLimiter::KEY_PREFIX . 'c:' . $bucketKey . ':' . (string) time();

        if ($this->memoryStore !== null) {
            if ($this->consumeForcedWriteFailure()) {
                return null;
            }
            $prev = $this->memoryStore['counters'][$windowKey] ?? 0;
            $count = $prev + 1;
            $this->memoryStore['counters'][$windowKey] = $count;
            return $count;
        }

        $success = false;
        /** @var int|false $count */
        $count = \apcu_inc($windowKey, 1, $success, 2);
        if ($count === false || $success === false) {
            return null;
        }
        return $count;
    }

    private function consumeForcedWriteFailure(): bool
    {
        if ($this->forcedWriteFailures <= 0) {
            return false;
        }
        $this->forcedWriteFailures--;
        return true;
    }

    private function purgeApcuRateLimitKeys(): int
    {
        $deleted = 0;

        if (!\function_exists('apcu_cache_info') || !\function_exists('apcu_delete')) {
            return 0;
        }

        try {
            $info = \apcu_cache_info(false);
        } catch (\Throwable) {
            return 0;
        }

        if (!is_array($info) || !isset($info['cache_list']) || !is_array($info['cache_list'])) {
            return 0;
        }

        foreach ($info['cache_list'] as $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $key = $entry['info'] ?? $entry['key'] ?? null;
            if (!is_string($key) || !str_starts_with($key, RateLimiter::KEY_PREFIX)) {
                continue;
            }
            if (\apcu_delete($key)) {
                $deleted++;
            }
        }

        return $deleted;
    }

    private function logUnavailableOnce(): void
    {
        if ($this->warningLogged) {
            return;
        }
        $this->warningLogged = true;
        error_log(
            'GEMVC RateLimiter: APCu cache is not activated on this server. '
            . 'Enable the APCu PHP extension (apc.enable_cli=1 for CLI tests). '
            . 'When rate limits are configured for APCu/both, requests are rejected (fail-closed) '
            . 'unless REQUEST_RATE_LIMIT_FAIL_MODE=open. No automatic fallback to Redis.'
        );
    }

    private function logStorageFailure(string $op): void
    {
        if ($this->fullCacheWarningLogged) {
            return;
        }
        $this->fullCacheWarningLogged = true;
        error_log(
            'GEMVC RateLimiter: APCu write failed for ' . $op . ' after purging gemvc:rl:* keys. '
            . 'Failing closed (deny). Increase apc.shm_size or free APCu usage.'
        );
    }
}
