<?php

declare(strict_types=1);

namespace Gemvc\Http\Auth;

use Firebase\JWT\JWT;
use Firebase\JWT\Key;

/**
 * RS256 (RSA-SHA256) JWT verifier using `TOKEN_PUBLIC_KEY` or `TOKEN_PUBLIC_KEY_PATH`.
 *
 * Strictly enforces RS256 (never accepts HS256 tokens — prevents algorithm confusion).
 */
final class Rs256TokenVerifier implements TokenVerifierInterface
{
    private ?string $publicKeyPem;

    public function __construct(?string $publicKeyPem = null)
    {
        $this->publicKeyPem = $publicKeyPem;
    }

    public function decode(string $rawToken): \stdClass
    {
        $pem = $this->resolvePublicKeyPem();
        return JWT::decode($rawToken, new Key($pem, 'RS256'));
    }

    private function resolvePublicKeyPem(): string
    {
        if ($this->publicKeyPem !== null && trim($this->publicKeyPem) !== '') {
            return str_replace(['\\n', "\r\n", "\r"], ["\n", "\n", "\n"], trim($this->publicKeyPem));
        }

        $inline = $_ENV['TOKEN_PUBLIC_KEY'] ?? null;
        if (is_string($inline) && trim($inline) !== '') {
            return str_replace(['\\n', "\r\n", "\r"], ["\n", "\n", "\n"], trim($inline));
        }

        $path = $_ENV['TOKEN_PUBLIC_KEY_PATH'] ?? null;
        if (!is_string($path) || $path === '') {
            throw new \RuntimeException('TOKEN_PUBLIC_KEY or TOKEN_PUBLIC_KEY_PATH must be set to verify RS256 tokens.');
        }
        if (!is_readable($path)) {
            throw new \RuntimeException('TOKEN_PUBLIC_KEY_PATH is not readable.');
        }

        $pem = file_get_contents($path);
        if (!is_string($pem) || trim($pem) === '') {
            throw new \RuntimeException('TOKEN_PUBLIC_KEY_PATH did not contain a PEM public key.');
        }

        return $pem;
    }
}
