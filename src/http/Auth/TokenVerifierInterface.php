<?php

declare(strict_types=1);

namespace Gemvc\Http\Auth;

/**
 * Contract for verifying and decoding raw JWT strings into claims objects.
 *
 * Implementations (built-in {@see Hs256TokenVerifier}, {@see Rs256TokenVerifier},
 * or external JWKS/OIDC packages) MUST enforce their own expected algorithm and
 * never derive the verification algorithm from an unverified token header.
 */
interface TokenVerifierInterface
{
    /**
     * Verify the signature and decode a raw JWT string.
     *
     * @param string $rawToken Raw compact JWS token (without "Bearer " prefix)
     * @return \stdClass Decoded JWT payload claims
     * @throws \Throwable When key configuration, format, algorithm, or signature verification fails
     */
    public function decode(string $rawToken): \stdClass;
}
