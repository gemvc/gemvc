<?php

// Minimal Redis stand-in for isolated return-contract tests without ext-redis.
class Redis
{
    public function set(string $key, mixed $value): mixed { return false; }
    public function del(string $key): mixed { return false; }
    public function ttl(string $key): mixed { return false; }
    public function hGetAll(string $key): mixed { return false; }
    public function zRange(string $key, int $start, int $end, bool $withScores = false): mixed { return false; }
}
