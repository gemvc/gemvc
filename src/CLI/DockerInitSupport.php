<?php

declare(strict_types=1);

namespace Gemvc\CLI;

use Gemvc\CLI\InitComponents\InitFileOperations;
use Symfony\Component\Dotenv\Dotenv;
use Symfony\Component\Dotenv\Exception\FormatException;

/**
 * Shared Docker init safety helpers (Phase 7b / F-80–F-92).
 *
 * Scoped to gemvc init Docker paths — not a general dotenv or process framework.
 */
final class DockerInitSupport
{
    public const COMPOSE_CANDIDATES = [
        'compose.yaml',
        'compose.yml',
        'docker-compose.yaml',
        'docker-compose.yml',
    ];

    public const COMPOSE_OVERRIDE_CANDIDATES = [
        'compose.override.yaml',
        'compose.override.yml',
        'docker-compose.override.yaml',
        'docker-compose.override.yml',
    ];

    /** Process env keys preserved for legitimate Docker client operation (F-88). */
    private const DOCKER_PROCESS_ALLOWLIST = [
        'PATH',
        'HOME',
        'USER',
        'LOGNAME',
        'SHELL',
        'LANG',
        'LC_ALL',
        'LC_CTYPE',
        'TMPDIR',
        'TEMP',
        'TMP',
        'TERM',
        'DOCKER_HOST',
        'DOCKER_CONTEXT',
        'DOCKER_CERT_PATH',
        'DOCKER_TLS_VERIFY',
        'DOCKER_API_VERSION',
        'HTTP_PROXY',
        'HTTPS_PROXY',
        'NO_PROXY',
        'http_proxy',
        'https_proxy',
        'no_proxy',
        'SystemRoot',
        'SYSTEMROOT',
        'ComSpec',
        'COMSPEC',
        'PATHEXT',
        'OS',
        'NUMBER_OF_PROCESSORS',
    ];

    /** Compose interpolation keys that must come from the validated project .env (F-88). */
    private const COMPOSE_INTERPOLATION_KEYS = [
        'DB_DRIVER',
        'DB_HOST',
        'DB_PORT',
        'DB_NAME',
        'DB_USER',
        'DB_PASSWORD',
        'MYSQL_ROOT_PASSWORD',
        'REDIS_PASSWORD',
        'REDIS_HOST',
        'REDIS_PORT',
        'PGADMIN_DEFAULT_EMAIL',
        'PGADMIN_DEFAULT_PASSWORD',
        'COMPOSE_PROJECT_NAME',
    ];

    /**
     * Control variables that must not appear in project .env for Docker automation (F-94).
     * These would silently redirect Compose/Docker client behavior.
     */
    private const FORBIDDEN_DOTENV_CONTROL_KEYS = [
        'COMPOSE_FILE',
        'COMPOSE_PATH_SEPARATOR',
        'COMPOSE_ENV_FILES',
        'COMPOSE_PROFILES',
        'COMPOSE_IGNORE_ORPHANS',
        'DOCKER_HOST',
        'DOCKER_CONTEXT',
        'DOCKER_CERT_PATH',
        'DOCKER_TLS_VERIFY',
        'DOCKER_API_VERSION',
    ];

    /** Process Compose control vars that must be unset for deterministic automation (F-94). */
    private const FORBIDDEN_PROCESS_COMPOSE_CONTROL_KEYS = [
        'COMPOSE_FILE',
        'COMPOSE_PATH_SEPARATOR',
        'COMPOSE_ENV_FILES',
        'COMPOSE_PROFILES',
        'COMPOSE_IGNORE_ORPHANS',
    ];

    /**
     * @return list<string> absolute paths of existing compose candidates (any type: file/link/dir)
     */
    public static function existingComposePaths(string $basePath): array
    {
        $found = [];
        foreach (self::COMPOSE_CANDIDATES as $name) {
            $path = $basePath . DIRECTORY_SEPARATOR . $name;
            if (file_exists($path) || is_link($path)) {
                $found[] = $path;
            }
        }

        return $found;
    }

    /**
     * @return list<string>
     */
    public static function existingComposeOverridePaths(string $basePath): array
    {
        $found = [];
        foreach (self::COMPOSE_OVERRIDE_CANDIDATES as $name) {
            $path = $basePath . DIRECTORY_SEPARATOR . $name;
            if (file_exists($path) || is_link($path)) {
                $found[] = $path;
            }
        }

        return $found;
    }

    /**
     * Prefer writing docker-compose.yml only when no compose candidate/override exists.
     */
    public static function composeCreateTarget(string $basePath): ?string
    {
        if (self::existingComposePaths($basePath) !== [] || self::existingComposeOverridePaths($basePath) !== []) {
            return null;
        }

        return $basePath . DIRECTORY_SEPARATOR . 'docker-compose.yml';
    }

    /**
     * Deterministic single Compose file selection (F-85).
     *
     * @return array{ok: bool, path?: string, reason?: string}
     */
    public static function resolveUniqueComposeFile(string $basePath, ?string $envContent = null): array
    {
        $processComposeFile = getenv('COMPOSE_FILE');
        if (is_string($processComposeFile) && $processComposeFile !== '') {
            return ['ok' => false, 'reason' => 'COMPOSE_FILE is set in the process environment'];
        }

        if ($envContent !== null) {
            $parsed = self::parseEnvContent($envContent);
            if ($parsed === null) {
                return ['ok' => false, 'reason' => 'unable to parse .env while resolving Compose selection'];
            }
            if (isset($parsed['COMPOSE_FILE']) && trim($parsed['COMPOSE_FILE']) !== '') {
                return ['ok' => false, 'reason' => 'COMPOSE_FILE is set in project .env'];
            }
        }

        $overrides = self::existingComposeOverridePaths($basePath);
        if ($overrides !== []) {
            return ['ok' => false, 'reason' => 'Compose override files are present'];
        }

        $candidates = [];
        foreach (self::COMPOSE_CANDIDATES as $name) {
            $path = $basePath . DIRECTORY_SEPARATOR . $name;
            if (is_link($path)) {
                return ['ok' => false, 'reason' => 'Compose path is a symbolic link: ' . $name];
            }
            if (is_file($path) && is_readable($path)) {
                $candidates[] = $path;
            } elseif (file_exists($path)) {
                return ['ok' => false, 'reason' => 'Compose path exists and is not a readable regular file: ' . $name];
            }
        }

        if ($candidates === []) {
            return ['ok' => false, 'reason' => 'no readable Compose file'];
        }
        if (count($candidates) > 1) {
            return ['ok' => false, 'reason' => 'multiple Compose files present'];
        }

        return ['ok' => true, 'path' => $candidates[0]];
    }

    public static function generateSecret(int $bytes = 24): string
    {
        $length = max(1, $bytes);

        return bin2hex(random_bytes($length));
    }

    /** @var resource|false|null Persistent stdin for multi-prompt piped init (F-95). */
    private static $stdinHandle = null;

    /**
     * Read one stdin line without reopening php://stdin (preserves pipe position).
     */
    public static function readStdinLine(): ?string
    {
        if (self::$stdinHandle === null) {
            self::$stdinHandle = fopen('php://stdin', 'r');
        }
        if (self::$stdinHandle === false) {
            return null;
        }
        $line = fgets(self::$stdinHandle);
        if ($line === false) {
            return null;
        }

        return trim($line);
    }

    public static function loopbackPublish(int $hostPort, int $containerPort): string
    {
        return '127.0.0.1:' . $hostPort . ':' . $containerPort;
    }

    public static function quoteEnvValue(string $value): string
    {
        if ($value === '' || preg_match('/[\s#\'"\\\\$]/', $value) === 1) {
            return "'" . str_replace("'", "'\"'\"'", $value) . "'";
        }

        return $value;
    }

    /**
     * @return array<string, string>|null
     */
    public static function parseEnvContent(string $content): ?array
    {
        try {
            /** @var array<string, string> $vars */
            $vars = (new Dotenv())->parse($content, '.env');

            return $vars;
        } catch (FormatException) {
            return null;
        }
    }

    /**
     * @return array<string, string>|null
     */
    public static function parseEnvFile(string $envPath): ?array
    {
        if (is_link($envPath) || !is_file($envPath)) {
            return null;
        }
        $content = file_get_contents($envPath);
        if ($content === false) {
            return null;
        }

        return self::parseEnvContent($content);
    }

    /**
     * Effective value for KEY via Symfony Dotenv (null when absent / unparsable).
     */
    public static function readEnvAssignment(string $content, string $key): ?string
    {
        $parsed = self::parseEnvContent($content);
        if ($parsed === null || !array_key_exists($key, $parsed)) {
            return null;
        }

        return (string) $parsed[$key];
    }

    /**
     * Reconcile env assignments (F-81 / F-87 / F-89).
     *
     * - Missing keys: append-only.
     * - Exact-compat keys: existing non-empty must already equal desired or fail (never overwrite).
     * - Secrets: preserve existing non-empty operator values.
     * - Installer-owned fresh files may rewrite empty assignments and known template placeholders.
     *
     * @param array<string, string> $requiredAssignments
     * @param array<string, string> $optionalMissingOnly
     * @param list<string> $exactCompatKeys subset of required keys that must match desired exactly
     * @param array<string, list<string>> $installerPlaceholders key => placeholder values rewritable only when installer-owned
     * @return array{ok: bool, content: string, changed: bool, effective: array<string, string>, reason?: string}
     */
    public static function reconcileEnvAppendMissing(
        string $envPath,
        array $requiredAssignments,
        array $optionalMissingOnly = [],
        bool $installerOwned = false,
        array $exactCompatKeys = [],
        array $installerPlaceholders = []
    ): array {
        if (is_link($envPath)) {
            return ['ok' => false, 'content' => '', 'changed' => false, 'effective' => [], 'reason' => 'env is a symbolic link'];
        }
        if (!file_exists($envPath)) {
            return ['ok' => false, 'content' => '', 'changed' => false, 'effective' => [], 'reason' => 'env file is missing'];
        }
        if (!is_file($envPath)) {
            return ['ok' => false, 'content' => '', 'changed' => false, 'effective' => [], 'reason' => 'env is not a regular file'];
        }

        $content = file_get_contents($envPath);
        if ($content === false) {
            return ['ok' => false, 'content' => '', 'changed' => false, 'effective' => [], 'reason' => 'failed to read env'];
        }

        $before = self::parseEnvContent($content);
        if ($before === null) {
            return ['ok' => false, 'content' => $content, 'changed' => false, 'effective' => [], 'reason' => 'dotenv parse failed'];
        }

        foreach (array_merge($requiredAssignments, $optionalMissingOnly) as $key => $_value) {
            if (preg_match('/^[A-Z_][A-Z0-9_]*$/', $key) !== 1) {
                return ['ok' => false, 'content' => $content, 'changed' => false, 'effective' => $before, 'reason' => 'unsupported env key'];
            }
            $dup = self::countTopLevelAssignments($content, $key);
            if ($dup > 1) {
                return ['ok' => false, 'content' => $content, 'changed' => false, 'effective' => $before, 'reason' => 'duplicate assignment for ' . $key];
            }
            if (self::hasUnsupportedAssignmentForm($content, $key)) {
                return ['ok' => false, 'content' => $content, 'changed' => false, 'effective' => $before, 'reason' => 'unsupported assignment form for ' . $key];
            }
        }

        $eol = str_contains($content, "\r\n") ? "\r\n" : "\n";
        $newContent = $content;
        $changed = false;
        $exactSet = array_fill_keys($exactCompatKeys, true);

        foreach ($requiredAssignments as $key => $desired) {
            $exists = array_key_exists($key, $before);
            $rawCurrent = $exists ? (string) $before[$key] : null;
            $current = $rawCurrent !== null ? trim($rawCurrent) : null;
            $isExact = isset($exactSet[$key]);
            $placeholders = $installerPlaceholders[$key] ?? [];

            if ($exists && $current !== '' && $current !== null) {
                if ($isExact && $current !== trim($desired)) {
                    return [
                        'ok' => false,
                        'content' => $content,
                        'changed' => false,
                        'effective' => $before,
                        'reason' => 'incompatible existing value for ' . $key,
                    ];
                }
                if ($installerOwned && $placeholders !== [] && in_array($current, $placeholders, true)) {
                    $replaced = self::replaceTopLevelAssignmentLine($newContent, $key, $desired, $eol);
                    if ($replaced === null) {
                        return [
                            'ok' => false,
                            'content' => $content,
                            'changed' => false,
                            'effective' => $before,
                            'reason' => 'failed to rewrite installer placeholder for ' . $key,
                        ];
                    }
                    $newContent = $replaced;
                    $changed = true;
                    continue;
                }
                // Preserve operator-owned non-empty value.
                continue;
            }

            if ($exists) {
                // Empty existing assignment.
                if ($isExact && $desired === '') {
                    // Intentionally empty exact value already present (e.g. OpenSwoole API sub-URL).
                    continue;
                }
                if (!$installerOwned) {
                    return [
                        'ok' => false,
                        'content' => $content,
                        'changed' => false,
                        'effective' => $before,
                        'reason' => 'empty existing assignment for ' . $key . ' cannot be safely rewritten',
                    ];
                }
                $replaced = self::replaceTopLevelAssignmentLine($newContent, $key, $desired, $eol);
                if ($replaced === null) {
                    return [
                        'ok' => false,
                        'content' => $content,
                        'changed' => false,
                        'effective' => $before,
                        'reason' => 'failed to rewrite empty assignment for ' . $key,
                    ];
                }
                $newContent = $replaced;
                $changed = true;
                continue;
            }

            // Missing — append only.
            if ($newContent !== '' && !str_ends_with($newContent, "\n") && !str_ends_with($newContent, "\r\n")) {
                $newContent .= $eol;
            }
            $newContent .= $key . '=' . self::quoteEnvValue($desired) . $eol;
            $changed = true;
        }

        foreach ($optionalMissingOnly as $key => $desired) {
            if (array_key_exists($key, $before)) {
                continue;
            }
            if ($newContent !== '' && !str_ends_with($newContent, "\n") && !str_ends_with($newContent, "\r\n")) {
                $newContent .= $eol;
            }
            $newContent .= $key . '=' . self::quoteEnvValue($desired) . $eol;
            $changed = true;
        }

        $after = self::parseEnvContent($newContent);
        if ($after === null) {
            return ['ok' => false, 'content' => $content, 'changed' => false, 'effective' => $before, 'reason' => 'dotenv parse failed after proposed changes'];
        }

        foreach ($requiredAssignments as $key => $desired) {
            if (!array_key_exists($key, $after)) {
                return ['ok' => false, 'content' => $content, 'changed' => false, 'effective' => $before, 'reason' => 'required key missing after reconciliation: ' . $key];
            }
            $isExact = isset($exactSet[$key]);
            // Allow intentionally empty exact values (e.g. OpenSwoole APP_ENV_API_DEFAULT_SUB_URL).
            if (!$isExact && trim((string) $after[$key]) === '') {
                return ['ok' => false, 'content' => $content, 'changed' => false, 'effective' => $before, 'reason' => 'required key empty after reconciliation: ' . $key];
            }
            if ($isExact && trim($desired) !== '' && trim((string) $after[$key]) === '') {
                return ['ok' => false, 'content' => $content, 'changed' => false, 'effective' => $before, 'reason' => 'required key empty after reconciliation: ' . $key];
            }
            $originalNonEmpty = array_key_exists($key, $before) && trim((string) $before[$key]) !== '';
            $placeholders = $installerPlaceholders[$key] ?? [];
            $wasPlaceholder = $originalNonEmpty
                && $installerOwned
                && $placeholders !== []
                && in_array(trim((string) $before[$key]), $placeholders, true);

            if ($isExact) {
                if ((string) $after[$key] !== $desired) {
                    return ['ok' => false, 'content' => $content, 'changed' => false, 'effective' => $before, 'reason' => 'exact compatibility mismatch for ' . $key];
                }
                continue;
            }

            if ($originalNonEmpty && !$wasPlaceholder && (string) $after[$key] !== (string) $before[$key]) {
                return ['ok' => false, 'content' => $content, 'changed' => false, 'effective' => $before, 'reason' => 'existing credential changed unexpectedly: ' . $key];
            }
            if ((!$originalNonEmpty || $wasPlaceholder) && (string) $after[$key] !== $desired) {
                return ['ok' => false, 'content' => $content, 'changed' => false, 'effective' => $before, 'reason' => 'rewritten credential did not take effect: ' . $key];
            }
        }

        return ['ok' => true, 'content' => $newContent, 'changed' => $changed, 'effective' => $after];
    }

    /**
     * Replace a single top-level KEY=… line via byte splice (never uses the secret as a regex replacement).
     */
    public static function replaceTopLevelAssignmentLine(string $content, string $key, string $newValue, string $eol = "\n"): ?string
    {
        unset($eol); // line ending of the file is preserved by keeping the original newline byte
        $len = strlen($content);
        $i = 0;
        $lineStart = true;
        $inSingle = false;
        $inDouble = false;
        $matchAt = null;
        while ($i < $len) {
            $ch = $content[$i];
            if ($inSingle) {
                if ($ch === "'") {
                    $inSingle = false;
                }
                $i++;
                continue;
            }
            if ($inDouble) {
                if ($ch === '\\' && $i + 1 < $len) {
                    $i += 2;
                    continue;
                }
                if ($ch === '"') {
                    $inDouble = false;
                }
                $i++;
                continue;
            }
            if ($ch === "'") {
                $inSingle = true;
                $lineStart = false;
                $i++;
                continue;
            }
            if ($ch === '"') {
                $inDouble = true;
                $lineStart = false;
                $i++;
                continue;
            }
            if ($ch === "\n") {
                $lineStart = true;
                $i++;
                continue;
            }
            if ($lineStart && ($ch === ' ' || $ch === "\t")) {
                $i++;
                continue;
            }
            if ($lineStart && $ch === '#') {
                while ($i < $len && $content[$i] !== "\n") {
                    $i++;
                }
                continue;
            }
            if ($lineStart) {
                $slice = substr($content, $i);
                if (preg_match('/^' . preg_quote($key, '/') . '=/', $slice) === 1) {
                    if ($matchAt !== null) {
                        return null;
                    }
                    $matchAt = $i;
                }
                $lineStart = false;
            }
            $i++;
        }
        if ($matchAt === null) {
            return null;
        }
        $lineEnd = strpos($content, "\n", $matchAt);
        $assignment = $key . '=' . self::quoteEnvValue($newValue);
        if ($lineEnd === false) {
            return substr($content, 0, $matchAt) . $assignment;
        }

        return substr($content, 0, $matchAt) . $assignment . substr($content, $lineEnd);
    }

    /**
     * Persist reconciled .env with mode preservation. Caller must verify effective values after write.
     */
    public static function writeEnvContent(InitFileOperations $files, string $envPath, string $content): string
    {
        return $files->replaceFile($envPath, $content, '.env (Docker reconciliation)', null);
    }

    /**
     * Build a controlled child environment for Compose so --env-file values are not
     * overridden by conflicting parent interpolation variables (F-88).
     *
     * @return array{ok: bool, env?: array<string, string>, reason?: string}
     */
    public static function buildControlledComposeEnv(string $envFile): array
    {
        $parsed = self::parseEnvFile($envFile);
        if ($parsed === null) {
            return ['ok' => false, 'reason' => 'unable to parse project .env for Compose environment'];
        }

        foreach (self::FORBIDDEN_DOTENV_CONTROL_KEYS as $key) {
            if (isset($parsed[$key]) && trim((string) $parsed[$key]) !== '') {
                return ['ok' => false, 'reason' => $key . ' must not be set in project .env for Docker automation'];
            }
        }

        foreach (self::FORBIDDEN_PROCESS_COMPOSE_CONTROL_KEYS as $key) {
            $processValue = getenv($key);
            if (is_string($processValue) && $processValue !== '') {
                return ['ok' => false, 'reason' => $key . ' is set in the process environment'];
            }
        }

        // Parent COMPOSE_PROJECT_NAME must not silently override or conflict with the validated .env.
        $parentProject = getenv('COMPOSE_PROJECT_NAME');
        if (is_string($parentProject) && $parentProject !== '') {
            $fileProject = isset($parsed['COMPOSE_PROJECT_NAME']) ? trim((string) $parsed['COMPOSE_PROJECT_NAME']) : '';
            if ($fileProject === '') {
                return ['ok' => false, 'reason' => 'COMPOSE_PROJECT_NAME is set in the process environment without a matching project .env value'];
            }
            if ($fileProject !== $parentProject) {
                return ['ok' => false, 'reason' => 'COMPOSE_PROJECT_NAME process environment conflicts with project .env'];
            }
        }

        /** @var array<string, string> $child */
        $child = [];
        $allow = array_fill_keys(self::DOCKER_PROCESS_ALLOWLIST, true);
        foreach (self::DOCKER_PROCESS_ALLOWLIST as $key) {
            $value = getenv($key);
            if (is_string($value) && $value !== '') {
                $child[$key] = $value;
            }
        }

        // Project .env supplies Compose interpolation vars, but must not override Docker client
        // process essentials (PATH, DOCKER_HOST, proxies, …).
        foreach ($parsed as $key => $value) {
            if (isset($allow[$key])) {
                continue;
            }
            if (in_array($key, self::FORBIDDEN_DOTENV_CONTROL_KEYS, true)) {
                continue;
            }
            $child[$key] = (string) $value;
        }

        foreach (self::COMPOSE_INTERPOLATION_KEYS as $key) {
            if (array_key_exists($key, $parsed)) {
                $child[$key] = (string) $parsed[$key];
            } else {
                unset($child[$key]);
            }
        }

        // Never pass Compose/file control overrides into the child from the parent process.
        foreach (self::FORBIDDEN_PROCESS_COMPOSE_CONTROL_KEYS as $key) {
            unset($child[$key]);
        }
        unset($child['COMPOSE_PROJECT_NAME']);
        if (array_key_exists('COMPOSE_PROJECT_NAME', $parsed) && trim((string) $parsed['COMPOSE_PROJECT_NAME']) !== '') {
            $child['COMPOSE_PROJECT_NAME'] = (string) $parsed['COMPOSE_PROJECT_NAME'];
        }

        return ['ok' => true, 'env' => $child];
    }

    /**
     * @param list<string> $command
     * @param array<string, string>|null $env null = inherit parent (discovery probes only)
     */
    public static function runArgvProcess(array $command, string $cwd, ?array $env = null): int
    {
        if ($command === [] || $cwd === '' || !is_dir($cwd)) {
            return 127;
        }
        $nullDevice = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['file', $nullDevice, 'w'],
            2 => ['file', $nullDevice, 'w'],
        ];
        $parentCwd = getcwd();
        $procEnv = $env;
        if ($procEnv !== null) {
            // proc_open on Unix replaces the entire environment when an array is passed.
            $procEnv = self::normalizeEnvForProc($procEnv);
        }
        $proc = @proc_open($command, $descriptors, $pipes, $cwd, $procEnv, ['bypass_shell' => true]);
        if (!is_resource($proc)) {
            return 127;
        }
        if (isset($pipes[0]) && is_resource($pipes[0])) {
            fclose($pipes[0]);
        }
        $code = proc_close($proc);
        if ($parentCwd !== false) {
            $after = getcwd();
            if ($after !== false && $after !== $parentCwd) {
                @chdir($parentCwd);
            }
        }

        return $code;
    }

    /**
     * @param array<string, string> $env
     * @return array<string, string>
     */
    private static function normalizeEnvForProc(array $env): array
    {
        $out = [];
        foreach ($env as $key => $value) {
            if ($key === '') {
                continue;
            }
            $out[$key] = $value;
        }

        return $out;
    }

    /**
     * @param list<string> $extraArgs
     * @return list<string>
     */
    public static function composeArgv(string $composeFile, string $envFile, array $extraArgs): array
    {
        return array_merge(
            ['docker', 'compose', '-f', $composeFile, '--env-file', $envFile],
            $extraArgs
        );
    }

    /**
     * @param array<string, string> $expectedExact non-secret expected values (and hashed secrets)
     * @return array{compose_path: string, compose_sha256: string, env_sha256: string, expected: array<string, string>}
     */
    public static function buildReadinessSnapshot(
        string $composePath,
        string $envPath,
        array $expectedExact
    ): ?array {
        if (!is_file($composePath) || is_link($composePath) || !is_file($envPath) || is_link($envPath)) {
            return null;
        }
        $composeHash = hash_file('sha256', $composePath);
        $envHash = hash_file('sha256', $envPath);
        if ($composeHash === false || $envHash === false) {
            return null;
        }

        return [
            'compose_path' => $composePath,
            'compose_sha256' => $composeHash,
            'env_sha256' => $envHash,
            'expected' => $expectedExact,
        ];
    }

    /**
     * @param array{compose_path: string, compose_sha256: string, env_sha256: string, expected: array<string, string>} $snapshot
     */
    public static function verifyReadinessSnapshot(array $snapshot, string $basePath): bool
    {
        $composePath = $snapshot['compose_path'];
        $envPath = $basePath . DIRECTORY_SEPARATOR . '.env';
        if (!is_file($composePath) || is_link($composePath) || !is_file($envPath) || is_link($envPath)) {
            return false;
        }
        $composeHash = hash_file('sha256', $composePath);
        $envHash = hash_file('sha256', $envPath);
        if ($composeHash !== $snapshot['compose_sha256'] || $envHash !== $snapshot['env_sha256']) {
            return false;
        }
        $envContent = file_get_contents($envPath);
        if ($envContent === false) {
            return false;
        }
        $unique = self::resolveUniqueComposeFile($basePath, $envContent);
        if (!$unique['ok'] || ($unique['path'] ?? null) !== $composePath) {
            return false;
        }
        $parsed = self::parseEnvContent($envContent);
        if ($parsed === null) {
            return false;
        }
        foreach ($snapshot['expected'] as $key => $expected) {
            if (str_starts_with($key, 'hash:')) {
                $realKey = substr($key, 5);
                if (!array_key_exists($realKey, $parsed)) {
                    return false;
                }
                if (hash('sha256', (string) $parsed[$realKey]) !== $expected) {
                    return false;
                }
                continue;
            }
            if (!array_key_exists($key, $parsed) || (string) $parsed[$key] !== $expected) {
                return false;
            }
        }

        return true;
    }

    public static function dockerAvailable(): bool
    {
        $cwd = getcwd() ?: sys_get_temp_dir();

        return self::runArgvProcess(['docker', 'version', '--format', '{{.Server.Version}}'], $cwd) === 0
            || self::runArgvProcess(['docker', 'info'], $cwd) === 0;
    }

    public static function composeAvailable(string $cwd): bool
    {
        return self::runArgvProcess(['docker', 'compose', 'version'], $cwd) === 0;
    }

    /**
     * Count top-level KEY= / export KEY= occurrences with a quote-aware scan (not a full parser).
     */
    public static function countTopLevelAssignments(string $content, string $key): int
    {
        $count = 0;
        $len = strlen($content);
        $i = 0;
        $lineStart = true;
        $inSingle = false;
        $inDouble = false;
        while ($i < $len) {
            $ch = $content[$i];
            if ($inSingle) {
                if ($ch === "'") {
                    $inSingle = false;
                }
                $i++;
                continue;
            }
            if ($inDouble) {
                if ($ch === '\\' && $i + 1 < $len) {
                    $i += 2;
                    continue;
                }
                if ($ch === '"') {
                    $inDouble = false;
                }
                $i++;
                continue;
            }
            if ($ch === "'") {
                $inSingle = true;
                $lineStart = false;
                $i++;
                continue;
            }
            if ($ch === '"') {
                $inDouble = true;
                $lineStart = false;
                $i++;
                continue;
            }
            if ($ch === "\n") {
                $lineStart = true;
                $i++;
                continue;
            }
            if ($lineStart && ($ch === ' ' || $ch === "\t")) {
                $i++;
                continue;
            }
            if ($lineStart && $ch === '#') {
                while ($i < $len && $content[$i] !== "\n") {
                    $i++;
                }
                continue;
            }
            if ($lineStart) {
                $slice = substr($content, $i);
                if (preg_match('/^(?:export\s+)?' . preg_quote($key, '/') . '=/', $slice) === 1) {
                    $count++;
                }
                $lineStart = false;
            }
            $i++;
        }

        return $count;
    }

    private static function hasUnsupportedAssignmentForm(string $content, string $key): bool
    {
        if (preg_match('/(?:^|\n)[ \t]*export[ \t]+' . preg_quote($key, '/') . '=/', $content) === 1) {
            return true;
        }
        if (preg_match('/(?:^|\n)[ \t]*' . preg_quote($key, '/') . '[ \t]+=/', $content) === 1) {
            return true;
        }

        return false;
    }
}
