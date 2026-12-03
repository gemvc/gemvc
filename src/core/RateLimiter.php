<?php

declare(strict_types=1);

namespace Gemvc\Core;

use Gemvc\Core\RateLimit\ApcuRateLimitStore;
use Gemvc\Core\RateLimit\RateLimitStoreInterface;
use Gemvc\Core\RateLimit\RedisRateLimitStore;
use Gemvc\Http\Request;

/**
 * Optional rate limiter with explicit storage drivers (no automatic fallback).
 *
 * Storage backends implement {@see RateLimitStoreInterface} ({@see ApcuRateLimitStore},
 * {@see RedisRateLimitStore}, or a custom store registered via {@see setCustomStore()}).
 *
 * Drivers (`REQUEST_RATE_LIMIT_DRIVER`):
 *   apcu  — per PHP instance (default)
 *   redis — cluster-wide via RedisManager
 *   both  — simultaneous APCu + Redis; deny if either over/blocked (not failover)
 *   none  — disable global / default requireRateLimit()
 *
 * Never auto-switches Redis↔APCu. Unavailable chosen backend(s) → FAIL_MODE only.
 *
 * Env (Bootstrap global — only when PER_SEC set):
 *   REQUEST_RATE_LIMIT_DRIVER=apcu|redis|both|none
 *   REQUEST_RATE_LIMIT_PER_SEC=20
 *   REQUEST_RATE_LIMIT_BLOCK_SECONDS=60
 *   REQUEST_RATE_LIMIT_SCOPE=both|ip|token
 *   REQUEST_RATE_LIMIT_FAIL_MODE=closed|open
 *
 * DX (ApiService / ProtectedApiService):
 *   $this->requireRateLimit();              // uses custom store (if set) or global driver
 *   $this->requireRateLimitApcu(30, 'ip');  // force APCu
 *   $this->requireRateLimitRedis(5, 'ip');  // force Redis
 *   $this->requireRateLimitBoth(10);        // force dual check
 */
class RateLimiter
{
    public const DEFAULT_PER_SEC = 20;
    public const DEFAULT_BLOCK_SECONDS = 60;
    public const SCOPE_BOTH = 'both';
    public const SCOPE_IP = 'ip';
    public const SCOPE_TOKEN = 'token';
    public const FAIL_MODE_CLOSED = 'closed';
    public const FAIL_MODE_OPEN = 'open';
    public const DRIVER_APCU = 'apcu';
    public const DRIVER_REDIS = 'redis';
    public const DRIVER_BOTH = 'both';
    public const DRIVER_NONE = 'none';
    public const KEY_PREFIX = 'gemvc:rl:';
    /** Redis keys relative to RedisManager OPT_PREFIX (avoid doubling gemvc:). */
    public const REDIS_KEY_PREFIX = 'rl:';

    private static ?ApcuRateLimitStore $apcuStore = null;
    private static ?RedisRateLimitStore $redisStore = null;
    private static ?RateLimitStoreInterface $customStore = null;

    /**
     * Register a custom default {@see RateLimitStoreInterface} backend (e.g. Memcached, DynamoDB, or test double).
     *
     * Used whenever `$driver` is `null` (global `enforceFromEnv()` and per-service `requireRateLimit()`),
     * unless `REQUEST_RATE_LIMIT_DRIVER=none`. Pass `null` to restore env-driven APCu/Redis resolution.
     * Explicit driver calls (`requireRateLimitApcu()`, `requireRateLimitRedis()`, `requireRateLimitBoth()`)
     * continue to target their explicit driver.
     */
    public static function setCustomStore(?RateLimitStoreInterface $store): void
    {
        self::$customStore = $store;
    }

    /**
     * Return the currently registered custom store, or `null` if using built-in drivers.
     */
    public static function getCustomStore(): ?RateLimitStoreInterface
    {
        return self::$customStore;
    }

    /**
     * @internal Testing helper — APCu substitute that works without the extension.
     * @deprecated Prefer {@see setCustomStore()} with a RateLimitStoreInterface test double for new tests.
     */
    public static function useInMemoryStoreForTests(bool $enable = true): void
    {
        self::apcuStore()->useInMemoryStoreForTests($enable);
    }

    /**
     * @internal Testing helper — Redis substitute without a live server / ext-redis.
     * @deprecated Prefer {@see setCustomStore()} with a RateLimitStoreInterface test double for new tests.
     */
    public static function useRedisMemoryStoreForTests(bool $enable = true): void
    {
        self::redisStore()->useInMemoryStoreForTests($enable);
    }

    /**
     * @internal Force APCu availability; null clears. Alias kept for older tests.
     * @deprecated Prefer {@see setCustomStore()} for new tests.
     */
    public static function forceAvailabilityForTests(?bool $available): void
    {
        self::forceApcuAvailabilityForTests($available);
    }

    /**
     * @internal Force APCu isAvailable path; null clears the override.
     * @deprecated Prefer {@see setCustomStore()} for new tests.
     */
    public static function forceApcuAvailabilityForTests(?bool $available): void
    {
        self::apcuStore()->forceAvailabilityForTests($available);
    }

    /**
     * @internal Force Redis availability; null clears.
     * @deprecated Prefer {@see setCustomStore()} for new tests.
     */
    public static function forceRedisAvailabilityForTests(?bool $available): void
    {
        self::redisStore()->forceAvailabilityForTests($available);
    }

    /**
     * @internal Next N APCu/memory counter/block writes fail (full-cache recovery tests).
     * @deprecated Prefer {@see setCustomStore()} for new tests.
     */
    public static function forceWriteFailuresForTests(int $count): void
    {
        self::apcuStore()->forceWriteFailuresForTests($count);
    }

    /**
     * @return 'apcu'|'redis'|'both'|'none'
     */
    public static function resolveDriver(): string
    {
        $raw = $_ENV['REQUEST_RATE_LIMIT_DRIVER'] ?? getenv('REQUEST_RATE_LIMIT_DRIVER') ?: self::DRIVER_APCU;
        if (!is_string($raw)) {
            return self::DRIVER_APCU;
        }

        return self::normalizeDriver($raw);
    }

    /**
     * @return 'apcu'|'redis'|'both'|'none'
     */
    public static function normalizeDriver(string $driver): string
    {
        $driver = strtolower(trim($driver));

        return match ($driver) {
            self::DRIVER_REDIS => self::DRIVER_REDIS,
            self::DRIVER_BOTH => self::DRIVER_BOTH,
            self::DRIVER_NONE => self::DRIVER_NONE,
            default => self::DRIVER_APCU,
        };
    }

    /**
     * Whether the effective driver's storage is usable.
     *
     * @param 'apcu'|'redis'|'both'|'none'|string|null $driver null = resolveDriver()
     */
    public static function isAvailable(?string $driver = null): bool
    {
        $stores = self::storesForDriver($driver);
        if ($stores === []) {
            return false;
        }

        foreach ($stores as $store) {
            if (!$store->isAvailable()) {
                return false;
            }
        }

        return true;
    }

    /**
     * @return 'closed'|'open'
     */
    public static function resolveFailMode(): string
    {
        $raw = $_ENV['REQUEST_RATE_LIMIT_FAIL_MODE'] ?? getenv('REQUEST_RATE_LIMIT_FAIL_MODE') ?: self::FAIL_MODE_CLOSED;
        if (!is_string($raw)) {
            return self::FAIL_MODE_CLOSED;
        }
        $mode = strtolower(trim($raw));

        return $mode === self::FAIL_MODE_OPEN ? self::FAIL_MODE_OPEN : self::FAIL_MODE_CLOSED;
    }

    /**
     * Bootstrap / global guard from env. No-op if PER_SEC unset/empty/0 or DRIVER=none.
     *
     * @throws RateLimitException
     */
    public static function enforceFromEnv(Request $request): void
    {
        $raw = $_ENV['REQUEST_RATE_LIMIT_PER_SEC'] ?? getenv('REQUEST_RATE_LIMIT_PER_SEC') ?: null;
        if ($raw === null || !is_numeric($raw) || (int) $raw <= 0) {
            return;
        }

        $limit = (int) $raw;
        $block = self::envInt('REQUEST_RATE_LIMIT_BLOCK_SECONDS', self::DEFAULT_BLOCK_SECONDS);
        $rawScope = $_ENV['REQUEST_RATE_LIMIT_SCOPE'] ?? getenv('REQUEST_RATE_LIMIT_SCOPE') ?: self::SCOPE_BOTH;
        $scope = self::normalizeScope(is_string($rawScope) ? $rawScope : self::SCOPE_BOTH);

        self::enforce($request, $limit, $scope, $block, 'bootstrap', null);
    }

    /**
     * Enforce limit for this request. Throws RateLimitException on exceed/block.
     *
     * @param 'both'|'ip'|'token'|string $scope
     * @param 'apcu'|'redis'|'both'|'none'|string|null $driver null = custom store (if registered) or REQUEST_RATE_LIMIT_DRIVER
     * @throws RateLimitException
     */
    public static function enforce(
        Request $request,
        int $limitPerSec = self::DEFAULT_PER_SEC,
        string $scope = self::SCOPE_BOTH,
        int $blockSeconds = self::DEFAULT_BLOCK_SECONDS,
        string $context = 'api',
        ?string $driver = null
    ): void {
        if ($limitPerSec <= 0) {
            return;
        }

        $effectiveDriver = self::normalizeDriver($driver ?? self::resolveDriver());
        if ($effectiveDriver === self::DRIVER_NONE) {
            return;
        }

        if (!self::isAvailable($driver)) {
            if (self::resolveFailMode() === self::FAIL_MODE_OPEN) {
                return;
            }
            throw new RateLimitException(self::unavailableMessage($driver), 429);
        }

        $scope = self::normalizeScope($scope);
        $blockSeconds = $blockSeconds > 0 ? $blockSeconds : self::DEFAULT_BLOCK_SECONDS;
        $buckets = self::extractBuckets($request, $scope);

        foreach ($buckets as $bucket) {
            if (self::isBlocked($bucket['key'], $driver)) {
                self::logExceed($request, $bucket['type'], $bucket['id'], $limitPerSec, $context, true);
                throw new RateLimitException(
                    'Too many requests — temporarily blocked. Retry later.',
                    429
                );
            }
        }

        foreach ($buckets as $bucket) {
            if (!self::hit($bucket['key'], $limitPerSec, $blockSeconds, $driver)) {
                self::logExceed($request, $bucket['type'], $bucket['id'], $limitPerSec, $context, false);
                if ($scope === self::SCOPE_BOTH) {
                    foreach ($buckets as $b) {
                        self::block($b['key'], $blockSeconds, $driver);
                    }
                }
                throw new RateLimitException(
                    'Too many requests. Limit is ' . $limitPerSec . ' per second.',
                    429
                );
            }
        }
    }

    /**
     * Increment counter for this second. Returns false if over limit (and applies block).
     *
     * @param 'apcu'|'redis'|'both'|'none'|string|null $driver
     */
    public static function hit(
        string $bucketKey,
        int $limitPerSec,
        int $blockSeconds = self::DEFAULT_BLOCK_SECONDS,
        ?string $driver = null
    ): bool {
        $effectiveDriver = self::normalizeDriver($driver ?? self::resolveDriver());
        if ($effectiveDriver === self::DRIVER_NONE || !self::isAvailable($driver)) {
            return true;
        }
        if (self::isBlocked($bucketKey, $driver)) {
            return false;
        }

        $stores = self::storesForDriver($driver);
        $allAllowed = true;
        foreach ($stores as $store) {
            if (!$store->hit($bucketKey, $limitPerSec, $blockSeconds)) {
                $allAllowed = false;
            }
        }

        if (!$allAllowed && count($stores) > 1) {
            foreach ($stores as $store) {
                $store->block($bucketKey, $blockSeconds);
            }
        }

        return $allAllowed;
    }

    /**
     * @param 'apcu'|'redis'|'both'|'none'|string|null $driver
     */
    public static function isBlocked(string $bucketKey, ?string $driver = null): bool
    {
        $effectiveDriver = self::normalizeDriver($driver ?? self::resolveDriver());
        if ($effectiveDriver === self::DRIVER_NONE || !self::isAvailable($driver)) {
            return false;
        }

        foreach (self::storesForDriver($driver) as $store) {
            if ($store->isBlocked($bucketKey)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param 'apcu'|'redis'|'both'|'none'|string|null $driver
     */
    public static function block(
        string $bucketKey,
        int $seconds = self::DEFAULT_BLOCK_SECONDS,
        ?string $driver = null
    ): void {
        $effectiveDriver = self::normalizeDriver($driver ?? self::resolveDriver());
        if ($effectiveDriver === self::DRIVER_NONE || !self::isAvailable($driver) || $seconds <= 0) {
            return;
        }

        foreach (self::storesForDriver($driver) as $store) {
            $store->block($bucketKey, $seconds);
        }
    }

    /**
     * @param 'apcu'|'redis'|'both'|'none'|string|null $driver
     */
    public static function unblock(string $bucketKey, ?string $driver = null): void
    {
        $effectiveDriver = self::normalizeDriver($driver ?? self::resolveDriver());
        if ($effectiveDriver === self::DRIVER_NONE) {
            return;
        }

        foreach (self::storesForDriver($driver) as $store) {
            if ($store->isAvailable()) {
                $store->unblock($bucketKey);
            }
        }
    }

    /**
     * Drop GEMVC rate-limit keys to free APCu / memory-store space.
     *
     * @return int Number of keys removed (best-effort; APCu/memory only)
     */
    public static function recoverFromFullCache(): int
    {
        return self::apcuStore()->recoverFromFullCache();
    }

    private static function apcuStore(): ApcuRateLimitStore
    {
        return self::$apcuStore ??= new ApcuRateLimitStore();
    }

    private static function redisStore(): RedisRateLimitStore
    {
        return self::$redisStore ??= new RedisRateLimitStore();
    }

    /**
     * Resolve active storage backend(s) for a driver name.
     *
     * @return list<RateLimitStoreInterface>
     */
    private static function storesForDriver(?string $driver): array
    {
        $resolved = self::normalizeDriver($driver ?? self::resolveDriver());
        if ($resolved === self::DRIVER_NONE) {
            return [];
        }

        if ($driver === null && self::$customStore !== null) {
            return [self::$customStore];
        }

        return match ($resolved) {
            self::DRIVER_REDIS => [self::redisStore()],
            self::DRIVER_BOTH => [self::apcuStore(), self::redisStore()],
            default => [self::apcuStore()],
        };
    }

    /**
     * @return non-empty-list<array{type: string, id: string, key: string}>
     */
    private static function extractBuckets(Request $request, string $scope): array
    {
        $ip = self::clientIp($request);
        $tokenKey = self::tokenKey($request);

        $buckets = [];
        if ($scope === self::SCOPE_IP || $scope === self::SCOPE_BOTH) {
            $buckets[] = ['type' => 'ip', 'id' => $ip, 'key' => 'ip:' . $ip];
        }
        if (($scope === self::SCOPE_TOKEN || $scope === self::SCOPE_BOTH) && $tokenKey !== null) {
            $buckets[] = ['type' => 'token', 'id' => $tokenKey, 'key' => 'tok:' . $tokenKey];
        }

        if ($buckets === []) {
            $buckets[] = ['type' => 'ip', 'id' => $ip, 'key' => 'ip:' . $ip];
        }

        return $buckets;
    }

    private static function unavailableMessage(?string $driver): string
    {
        if ($driver === null && self::$customStore !== null) {
            return 'Rate limiting is configured with a custom RateLimitStoreInterface backend that is currently unavailable. '
                . 'Set REQUEST_RATE_LIMIT_FAIL_MODE=open for local development.';
        }

        $resolved = self::normalizeDriver($driver ?? self::resolveDriver());

        return match ($resolved) {
            self::DRIVER_REDIS => 'Rate limiting is configured for Redis but Redis is not available. '
                . 'Configure REDIS_* / ext-redis, or set REQUEST_RATE_LIMIT_FAIL_MODE=open for local development.',
            self::DRIVER_BOTH => 'Rate limiting driver=both requires APCu and Redis. '
                . 'One or both are unavailable. No automatic fallback. '
                . 'Set REQUEST_RATE_LIMIT_FAIL_MODE=open for local development.',
            default => 'Rate limiting is configured but APCu is not available. '
                . 'Enable the APCu PHP extension, or set REQUEST_RATE_LIMIT_FAIL_MODE=open for local development.',
        };
    }

    private static function clientIp(Request $request): string
    {
        $ip = $request->remoteAddress ?? '';
        if ($ip === '' || !filter_var($ip, FILTER_VALIDATE_IP)) {
            return 'unknown';
        }
        return $ip;
    }

    private static function tokenKey(Request $request): ?string
    {
        $jwt = $request->getJwtToken();
        if ($jwt !== null && isset($jwt->user_id)) {
            return 'uid:' . (string) $jwt->user_id;
        }
        $raw = $request->jwtTokenStringInHeader ?? null;
        if (!is_string($raw) || $raw === '') {
            $auth = $request->authorizationHeader ?? null;
            if (is_array($auth)) {
                $auth = $auth[0] ?? null;
            }
            if (is_string($auth) && str_starts_with(strtolower($auth), 'bearer ')) {
                $raw = trim(substr($auth, 7));
            }
        }
        if (!is_string($raw) || $raw === '') {
            return null;
        }
        return 'jwt:' . hash('sha256', $raw);
    }

    private static function normalizeScope(string $scope): string
    {
        $scope = strtolower(trim($scope));
        return match ($scope) {
            self::SCOPE_IP, 'ip-only' => self::SCOPE_IP,
            self::SCOPE_TOKEN, 'jwt', 'token-only' => self::SCOPE_TOKEN,
            default => self::SCOPE_BOTH,
        };
    }

    private static function envInt(string $name, int $default): int
    {
        $raw = $_ENV[$name] ?? getenv($name) ?: null;
        if ($raw === null || !is_numeric($raw)) {
            return $default;
        }
        $n = (int) $raw;
        return $n > 0 ? $n : $default;
    }

    private static function logExceed(
        Request $request,
        string $type,
        string $id,
        int $limitPerSec,
        string $context,
        bool $alreadyBlocked
    ): void {
        $path = $request->requestedUrl !== '' ? $request->requestedUrl : ($request->requestMethod ?? '');
        $service = $request->getServiceName();
        $method = $request->getMethodName();
        $state = $alreadyBlocked ? 'blocked' : 'exceeded';
        error_log(sprintf(
            'GEMVC RateLimit %s context=%s type=%s id=%s limit=%d/s path=%s service=%s method=%s',
            $state,
            $context,
            $type,
            $id,
            $limitPerSec,
            $path,
            $service,
            $method
        ));
    }
}
