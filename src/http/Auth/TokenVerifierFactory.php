<?php

declare(strict_types=1);

namespace Gemvc\Http\Auth;

/**
 * Resolves the active {@see TokenVerifierInterface} for {@see \Gemvc\Http\JWTToken::verify()}.
 *
 * Resolution order:
 * 1. Custom verifier registered via {@see setDefault()} (e.g. external JWKS / OIDC package).
 * 2. `TOKEN_VERIFY_ALG` env var (`HS256` default, or `RS256`). Unsupported values fail closed
 *    with {@see \RuntimeException} — never auto-falls back between algorithms.
 */
final class TokenVerifierFactory
{
    public const ALG_HS256 = 'HS256';
    public const ALG_RS256 = 'RS256';

    private static ?TokenVerifierInterface $defaultVerifier = null;

    /**
     * Register a custom default verifier (e.g. JWKS/OIDC), or pass `null` to restore env resolution.
     */
    public static function setDefault(?TokenVerifierInterface $verifier): void
    {
        self::$defaultVerifier = $verifier;
    }

    public static function resolve(): TokenVerifierInterface
    {
        if (self::$defaultVerifier !== null) {
            return self::$defaultVerifier;
        }

        $raw = $_ENV['TOKEN_VERIFY_ALG'] ?? self::ALG_HS256;
        $alg = is_string($raw) && trim($raw) !== ''
            ? strtoupper(trim($raw))
            : self::ALG_HS256;

        return match ($alg) {
            self::ALG_HS256 => new Hs256TokenVerifier(),
            self::ALG_RS256 => new Rs256TokenVerifier(),
            default => throw new \RuntimeException("Unsupported TOKEN_VERIFY_ALG '{$alg}'. Allowed: HS256, RS256."),
        };
    }
}
