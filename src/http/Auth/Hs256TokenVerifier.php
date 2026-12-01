<?php

declare(strict_types=1);

namespace Gemvc\Http\Auth;

use Firebase\JWT\JWT;
use Firebase\JWT\Key;

/**
 * HS256 (HMAC-SHA256) JWT verifier using `TOKEN_SECRET` (default GEMVC verifier).
 */
final class Hs256TokenVerifier implements TokenVerifierInterface
{
    private ?string $secret;

    public function __construct(?string $secret = null)
    {
        $this->secret = $secret;
    }

    public function decode(string $rawToken): \stdClass
    {
        $secret = $this->resolveSecret();
        return JWT::decode($rawToken, new Key($secret, 'HS256'));
    }

    private function resolveSecret(): string
    {
        $secret = $this->secret ?? ($_ENV['TOKEN_SECRET'] ?? null);
        if (!is_string($secret) || $secret === '') {
            throw new \RuntimeException('TOKEN_SECRET is not defined or is empty. Define a non-empty string secret for HS256 tokens.');
        }

        return $secret;
    }
}
