<?php

declare(strict_types=1);

namespace Gemvc\Http\Components;

use Gemvc\Http\JWTToken;
use Gemvc\Http\Response;

/**
 * JWT authentication and role-based authorization trait for {@see \Gemvc\Http\Request}.
 *
 * Extracted from Request to follow Single Responsibility Principle with zero overhead.
 */
trait RequestAuthTrait
{
    /**
     * Authenticate (JWT) and optionally authorize roles.
     *
     * Prefer `ApiService::requireAuth()` / `ProtectedApiService` to guard a whole service.
     *
     * @param array<string>|null $authRules null/empty = auth only; otherwise one role must match
     */
    public function auth(?array $authRules = null): bool
    {
        if (!$this->authenticate()) {
            return false;
        }
        if ($authRules && $this->token) {
            $this->authorize($this->token, $authRules);
            if (!$this->isAuthorized) {
                return false;
            }
        }
        return true;
    }

    /**
     * @return null|string|false
     * in case of Authenticated user with valid JWT Token return string role, otherwise return false and set $this->error and $this->response
     */
    public function userRole(): null|string|false
    {
        // Check if token exists
        if (!$this->token) {
            return $this->setErrorResponse(['JWT token not found. User is not authenticated.'], 401);
        }

        // Verify token validity
        if (!$this->token->isTokenValid) {
            return $this->setErrorResponse(['Invalid JWT token. Authentication failed.'], 403);
        }

        // Check if role is actually set
        if (empty($this->token->role)) {
            return $this->setErrorResponse(['User role not found in token.'], 403);
        }

        return $this->token->role;
    }

    private function authenticate(): bool
    {
        $JWT = new JWTToken();
        if ($JWT->extractToken($this)) {
            if (!$JWT->verify()) {
                // Present but invalid token → 403 (distinct from 401 = missing/unextractable)
                // Generic body: JWT library messages stay on JWTToken::$error for logs
                $this->error = 'Invalid JWT token. Authentication failed.';
                $this->response = Response::forbidden($this->error);
                return false;
            }
            // Token extracted and verified successfully
            $this->token = $JWT;
            $this->isAuthenticated = true;
            return true;
        } else {
            // Token extraction failed - no token found or invalid format
            $this->error = $JWT->error ?? 'Authentication token not found or invalid';
            $this->response = Response::unauthorized($this->error);
            return false;
        }
    }

    /**
     * Authorize the user against a list of roles
     *
     * @param array<string> $roles Allowed roles
     * @return bool Whether the user is authorized
     */
    private function authorize(JWTToken $token, array $roles): bool
    {
        if ($token->role !== null && strlen($token->role) > 0) {
            $user_roles = array_map('trim', explode(',', $token->role));
            foreach ($roles as $role) {
                if (in_array($role, $user_roles, true)) {
                    $this->isAuthorized = true;
                    return true;
                }
            }
        }
        $this->isAuthorized = false;
        $roleText = $token->role;
        $this->error = "Role $roleText not allowed to perform this action";
        // 403 Forbidden: the caller IS authenticated (valid token) but lacks the
        // required role - distinct from 401 Unauthorized (no/invalid credentials),
        // which is what authenticate() returns above.
        $this->response = Response::forbidden($this->error);
        return false;
    }

    public function getJwtToken(): JWTToken|null
    {
        return $this->token;
    }

    public function setJwtToken(JWTToken $jwtToken): bool
    {
        if (!$jwtToken->verify()) {
            return false;
        }
        $this->token = $jwtToken;
        $this->isAuthenticated = true;
        return true;
    }

    /**
     * @return int|null|false
     * in case of Authenticated user with valid JWT Token return int user_id, otherwise return false and set $this->error and $this->response
     */
    public function userId(): null|int|false
    {
        // Check if token exists
        if (!$this->token) {
            return $this->setErrorResponse(['JWT token not found. User is not authenticated.'], 401);
        }

        // Verify token validity
        if (!$this->token->isTokenValid) {
            return $this->setErrorResponse(['Invalid JWT token. Authentication failed.'], 403);
        }

        // Check if user_id is actually set and valid
        // @phpstan-ignore-next-line
        if (!isset($this->token->user_id) || !is_numeric($this->token->user_id)) {
            return $this->setErrorResponse(['User ID not found or invalid in token.'], 403);
        }

        return $this->token->user_id;
    }
}
