<?php

declare(strict_types=1);

namespace Gemvc\Core\RateLimit;

use Gemvc\Core\RateLimiter;
use Gemvc\Core\RedisManager;

/**
 * Redis storage backend for {@see RateLimiter} via {@see RedisManager} (with in-memory test mode).
 */
final class RedisRateLimitStore implements RateLimitStoreInterface
{
    private bool $warningLogged = false;
    private ?bool $available = null;
    private ?bool $forcedAvailability = null;

    /** @var array{counters: array<string, int>, blocks: array<string, int>}|null */
    private ?array $memoryStore = null;

    /** @internal Testing helper — Redis substitute without a live server / ext-redis. */
    public function useInMemoryStoreForTests(bool $enable = true): void
    {
        if ($enable) {
            $this->memoryStore = ['counters' => [], 'blocks' => []];
            $this->available = true;
            $this->forcedAvailability = null;
            $this->warningLogged = true;
            return;
        }
        $this->memoryStore = null;
        $this->available = null;
        $this->forcedAvailability = null;
        $this->warningLogged = false;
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

    public function isAvailable(): bool
    {
        if ($this->forcedAvailability !== null) {
            if ($this->forcedAvailability === false && !$this->warningLogged) {
                $this->warningLogged = true;
                error_log(
                    'GEMVC RateLimiter: Redis is not available. '
                    . 'Configure REDIS_* and enable ext-redis. '
                    . 'When rate limits use redis/both, requests are rejected (fail-closed) '
                    . 'unless REQUEST_RATE_LIMIT_FAIL_MODE=open. No automatic fallback to APCu.'
                );
            }
            return $this->forcedAvailability;
        }

        if ($this->memoryStore !== null) {
            return true;
        }

        if ($this->available !== null) {
            return $this->available;
        }

        if (!\extension_loaded('redis') || !\class_exists(\Redis::class)) {
            $this->available = false;
            if (!$this->warningLogged) {
                $this->warningLogged = true;
                error_log(
                    'GEMVC RateLimiter: Redis PHP extension is not loaded. '
                    . 'When rate limits use redis/both, requests are rejected (fail-closed) '
                    . 'unless REQUEST_RATE_LIMIT_FAIL_MODE=open. No automatic fallback to APCu.'
                );
            }
            return false;
        }

        try {
            $mgr = RedisManager::getInstance();
            $ok = $mgr->connect() && $mgr->getRedis() !== null;
            $this->available = $ok;
            if (!$ok && !$this->warningLogged) {
                $this->warningLogged = true;
                $err = $mgr->getError() ?? 'connection failed';
                error_log(
                    'GEMVC RateLimiter: Redis connection failed (' . $err . '). '
                    . 'No automatic fallback to APCu. FAIL_MODE applies.'
                );
            }
            return $ok;
        } catch (\Throwable $e) {
            $this->available = false;
            if (!$this->warningLogged) {
                $this->warningLogged = true;
                error_log('GEMVC RateLimiter: Redis error: ' . $e->getMessage());
            }
            return false;
        }
    }

    public function hit(string $bucketKey, int $limitPerSec, int $blockSeconds): bool
    {
        $count = $this->incrementCounter($bucketKey);
        if ($count === null) {
            $this->logStorageFailure('counter');
            return false;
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

        try {
            $redis = RedisManager::getInstance()->getRedis();
            if ($redis === null) {
                return false;
            }
            return (bool) $redis->exists(RateLimiter::REDIS_KEY_PREFIX . 'b:' . $bucketKey);
        } catch (\Throwable) {
            return false;
        }
    }

    public function block(string $bucketKey, int $seconds): void
    {
        if ($seconds <= 0) {
            return;
        }

        if ($this->memoryStore !== null) {
            $this->memoryStore['blocks'][$bucketKey] = time() + $seconds;
            return;
        }

        try {
            $redis = RedisManager::getInstance()->getRedis();
            if ($redis === null) {
                $this->logStorageFailure('block');
                return;
            }
            $redis->setex(RateLimiter::REDIS_KEY_PREFIX . 'b:' . $bucketKey, $seconds, (string) (time() + $seconds));
        } catch (\Throwable) {
            $this->logStorageFailure('block');
        }
    }

    public function unblock(string $bucketKey): void
    {
        if ($this->memoryStore !== null) {
            unset($this->memoryStore['blocks'][$bucketKey]);
            return;
        }

        try {
            RedisManager::getInstance()->getRedis()?->del(RateLimiter::REDIS_KEY_PREFIX . 'b:' . $bucketKey);
        } catch (\Throwable) {
            // ignore
        }
    }

    private function incrementCounter(string $bucketKey): ?int
    {
        $windowKey = RateLimiter::REDIS_KEY_PREFIX . 'c:' . $bucketKey . ':' . (string) time();

        if ($this->memoryStore !== null) {
            $prev = $this->memoryStore['counters'][$windowKey] ?? 0;
            $count = $prev + 1;
            $this->memoryStore['counters'][$windowKey] = $count;
            return $count;
        }

        try {
            $redis = RedisManager::getInstance()->getRedis();
            if ($redis === null) {
                return null;
            }
            $count = $redis->incr($windowKey);
            if ($count === false) {
                return null;
            }
            if ((int) $count === 1) {
                $redis->expire($windowKey, 2);
            }
            return (int) $count;
        } catch (\Throwable) {
            return null;
        }
    }

    private function logStorageFailure(string $op): void
    {
        error_log(
            'GEMVC RateLimiter: Redis write failed for ' . $op . '. '
            . 'Failing closed (deny). No automatic fallback to APCu.'
        );
    }
}
