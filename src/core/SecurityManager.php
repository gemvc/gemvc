<?php

declare(strict_types=1);

namespace Gemvc\Core;

/**
 * Security Manager
 * 
 * Handles request security validation and security responses
 */
class SecurityManager
{
    /** @var array<string> */
    private array $blockedPaths;
    /** @var array<string> */
    private array $blockedExtensions;

    public function __construct()
    {
        $this->loadSecurityRules();
    }

    /**
     * Check if a request is allowed based on security rules
     */
    public function isRequestAllowed(string $requestUri): bool
    {
        // Remove query parameters and normalize path (security: prevent bypass via // or encoded segments)
        $path = strtok($requestUri, '?');
        $path = $path !== false ? $path : '';
        $path = $this->normalizePath($path);

        // Allow root path
        if ($path === '' || $path === '/') {
            return true;
        }

        // Check blocked paths
        if ($this->isBlockedPath($path)) {
            error_log("Security: Blocked direct access to: $path");
            return false;
        }

        // Check blocked file extensions
        if ($this->isBlockedFile($path)) {
            error_log("Security: Blocked file access: $path");
            return false;
        }

        // Allow all other requests (API endpoints, routes)
        return true;
    }

    /**
     * Normalize path to prevent security bypass via double slashes, encoded segments, or traversal.
     * e.g. //app -> /app, /%2e%2e/app -> /app, /api/../app -> /app
     */
    private function normalizePath(string $path): string
    {
        $path = trim($path);
        if ($path === '') {
            return '';
        }
        // Decode once so that %2f, %5c etc. are normalized before comparison
        $decoded = rawurldecode($path);
        // Collapse multiple slashes to one (prevents //app bypass)
        $normalized = (string) preg_replace('#/+#', '/', $decoded);
        // Resolve . and .. segments to prevent path traversal bypass (e.g. /api/../app)
        $segments = array_filter(explode('/', $normalized), fn (string $s): bool => $s !== '');
        $resolved = [];
        foreach ($segments as $segment) {
            if ($segment === '..') {
                array_pop($resolved);
                continue;
            }
            if ($segment !== '.') {
                $resolved[] = $segment;
            }
        }
        $joined = '/' . implode('/', $resolved);
        return rtrim($joined, '/') ?: '/';
    }

    /**
     * Send security response for blocked requests (OpenSwoole response object).
     */
    public function sendSecurityResponse(object $response): void
    {
        if (method_exists($response, 'status')) {
            $response->status(403);
        }
        if (method_exists($response, 'header')) {
            $response->header('Content-Type', 'application/json');
        }
        if (method_exists($response, 'end')) {
            $response->end(json_encode([
                'error' => 'Access Denied',
                'message' => 'Direct file access is not permitted'
            ]));
        }
    }

    /**
     * Emit 403 JSON via classic PHP headers (FrankenPHP worker / FPM — never die).
     */
    public function emitForbidden(): void
    {
        if (!headers_sent()) {
            http_response_code(403);
            header('Content-Type: application/json');
        }
        echo json_encode([
            'error' => 'Access Denied',
            'message' => 'Direct file access is not permitted',
        ]);
    }

    /**
     * Load security rules from configuration
     */
    private function loadSecurityRules(): void
    {
        // Private directories — matched as exact path or descendant only (not /application).
        $this->blockedPaths = [
            '/app',
            '/vendor',
            '/bin',
            '/templates',
            '/config',
            '/database',
            '/logs',
            '/storage',
            '/.git',
        ];

        $this->blockedExtensions = [
            '.php', '.phtml', '.phar', '.env', '.ini', '.conf', '.config',
            '.log', '.sql', '.db', '.sqlite', '.sqlite3', '.md',
            '.txt', '.json', '.xml', '.yml', '.yaml', '.lock',
            '.bak', '.dist', '.htaccess', '.neon',
        ];
    }

    /**
     * Reserved directories: exact path or a descendant (`/app`, `/app/…`).
     * Environment files: `/.env`, `/.env.local`, `/.env.production`, …
     * Installer artifacts: `.gemvc.bak` / `.gemvc.tmp*` path segments.
     */
    private function isBlockedPath(string $path): bool
    {
        foreach ($this->blockedPaths as $blockedPath) {
            if ($path === $blockedPath || str_starts_with($path, $blockedPath . '/')) {
                return true;
            }
        }

        $base = basename($path);
        // /.env and variants (.env.local, .env.production) — not unrelated routes
        if (preg_match('/^\.env(?:\..+)?$/i', $base) === 1) {
            return true;
        }

        // Private runtime config filenames at repository root
        $lowerBase = strtolower($base);
        if (in_array($lowerBase, [
            'nginx.conf',
            'caddyfile',
            'caddyfile.worker',
            'dockerfile',
            'composer.json',
            'composer.lock',
            'phpstan.neon',
        ], true)) {
            return true;
        }

        $lower = strtolower($path);
        if (str_contains($lower, '.gemvc.bak')
            || str_contains($lower, '.gemvc.tmp')) {
            return true;
        }

        return false;
    }

    /**
     * Check if file has blocked extension (case-insensitive).
     * Also treats `file.php/extra` PATH_INFO-style tails as PHP scripts.
     */
    private function isBlockedFile(string $path): bool
    {
        $lower = strtolower($path);
        foreach (['.php/', '.phtml/', '.phar/'] as $needle) {
            if (str_contains($lower, $needle)) {
                return true;
            }
        }
        foreach ($this->blockedExtensions as $ext) {
            if (str_ends_with($lower, $ext)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Add a blocked path
     */
    public function addBlockedPath(string $path): void
    {
        if (!in_array($path, $this->blockedPaths)) {
            $this->blockedPaths[] = $path;
        }
    }

    /**
     * Add a blocked file extension
     */
    public function addBlockedExtension(string $extension): void
    {
        if (!in_array($extension, $this->blockedExtensions)) {
            $this->blockedExtensions[] = $extension;
        }
    }

    /**
     * Get all blocked paths
     * @return array<string>
     */
    public function getBlockedPaths(): array
    {
        return $this->blockedPaths;
    }

    /**
     * Get all blocked extensions
     * @return array<string>
     */
    public function getBlockedExtensions(): array
    {
        return $this->blockedExtensions;
    }
}
