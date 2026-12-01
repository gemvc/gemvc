<?php

declare(strict_types=1);

namespace Gemvc\Core\RateLimit;

/**
 * Storage backend contract for {@see \Gemvc\Core\RateLimiter}.
 *
 * Implementations (e.g. {@see ApcuRateLimitStore}, {@see RedisRateLimitStore})
 * encapsulate backend availability checks, per-second counter increments, and
 * temporary block storage without coupling the limiter to any specific cache engine.
 */
interface RateLimitStoreInterface
{
    /**
     * Whether this storage backend is currently reachable and ready for writes.
     */
    public function isAvailable(): bool;

    /**
     * Increment the per-second counter for `$bucketKey`.
     *
     * Returns `false` if the limit is exceeded (and applies a block for `$blockSeconds`)
     * or if a storage write failure occurs (fail-closed).
     */
    public function hit(string $bucketKey, int $limitPerSec, int $blockSeconds): bool;

    /**
     * Whether `$bucketKey` is currently under an active block.
     */
    public function isBlocked(string $bucketKey): bool;

    /**
     * Block `$bucketKey` for `$seconds` seconds.
     */
    public function block(string $bucketKey, int $seconds): void;

    /**
     * Remove any active block for `$bucketKey`.
     */
    public function unblock(string $bucketKey): void;
}
