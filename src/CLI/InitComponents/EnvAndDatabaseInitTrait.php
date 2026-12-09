<?php

declare(strict_types=1);

namespace Gemvc\CLI\InitComponents;

use Gemvc\CLI\CliColor;
use Symfony\Component\Dotenv\Dotenv;
use Symfony\Component\Dotenv\Exception\FormatException;

/**
 * Database driver selection, `.env` generation, and SQLite directory setup
 * extracted from {@see \Gemvc\CLI\AbstractInit} to follow Single Responsibility Principle.
 */
trait EnvAndDatabaseInitTrait
{
    /** @var array<string, string|null> Cached DB_DRIVER lookups by absolute .env path */
    private array $envDriverCache = [];

    /**
     * Validate explicit database CLI selectors and resolve a provisional driver when none
     * were supplied. May read existing `.env` once (cached) to skip interactive prompts.
     *
     * @return string One of: 'mysql', 'postgres', 'sqlite'
     * @throws \RuntimeException on conflicting / invalid / malformed explicit selectors
     */
    protected function resolveDatabaseDriver(): string
    {
        $explicit = $this->collectExplicitDatabaseDrivers();
        $unique = array_values(array_unique($explicit));

        if (count($unique) > 1) {
            throw new \RuntimeException(
                'Conflicting database selectors: ' . implode(', ', $unique)
                . '. Specify exactly one of --mysql, --postgres, --sqlite, or --db=<driver>.'
            );
        }

        if (count($unique) === 1) {
            $this->databaseDriverExplicit = true;
            $this->info("Using {$unique[0]} (from explicit database flag)");
            return $unique[0];
        }

        $this->databaseDriverExplicit = false;

        // Prefer existing .env before prompting (avoids unnecessary interactive selection).
        if ($this->basePath === '') {
            if ($this->nonInteractive) {
                return 'mysql';
            }
            return $this->promptForDatabaseDriver();
        }
        $envPath = $this->basePath . DIRECTORY_SEPARATOR . '.env';
        if (is_file($envPath) && !is_link($envPath)) {
            $fromEnv = $this->readEnvDatabaseDriverFromFile($envPath);
            if ($fromEnv !== null) {
                $this->info('Using database driver from existing .env configuration');
                return $fromEnv;
            }
        }

        if ($this->nonInteractive) {
            return 'mysql';
        }

        return $this->promptForDatabaseDriver();
    }

    /**
     * @return list<string> Normalized drivers collected from CLI (may contain duplicates)
     * @throws \RuntimeException
     */
    protected function collectExplicitDatabaseDrivers(): array
    {
        $drivers = [];

        foreach ($this->args as $arg) {
            if (!is_string($arg)) {
                continue;
            }

            foreach (['mysql', 'postgres', 'sqlite'] as $driver) {
                $flag = "--{$driver}";
                if ($arg === $flag) {
                    $drivers[] = $driver;
                    continue 2;
                }
                if (str_starts_with($arg, $flag . '=')) {
                    throw new \RuntimeException(
                        "Malformed database selector: {$arg}. Use bare --{$driver} or --db={$driver}."
                    );
                }
            }

            if (!str_starts_with($arg, '--db')) {
                continue;
            }
            if ($arg === '--db' || $arg === '--db=') {
                throw new \RuntimeException(
                    'Empty --db value; use --db=mysql|postgres|pgsql|postgresql|sqlite'
                );
            }
            if (!str_starts_with($arg, '--db=')) {
                throw new \RuntimeException("Malformed database selector: {$arg}");
            }
            $raw = substr($arg, 5);
            if ($raw === '') {
                throw new \RuntimeException(
                    'Empty --db value; use --db=mysql|postgres|pgsql|postgresql|sqlite'
                );
            }
            $normalized = $this->normalizeDatabaseDriverName($raw);
            if (!in_array($normalized, ['mysql', 'postgres', 'sqlite'], true)) {
                throw new \RuntimeException(
                    "Unsupported --db value '{$raw}'; use mysql, postgres, pgsql, postgresql, or sqlite"
                );
            }
            $drivers[] = $normalized;
        }

        return $drivers;
    }

    /**
     * Read-only reconciliation of an existing `.env` before scaffold mutations.
     * Caches parsed driver to avoid repeated dotenv parsing.
     *
     * @throws \RuntimeException
     */
    protected function reconcileExistingEnvConfiguration(): void
    {
        $envPath = $this->basePath . DIRECTORY_SEPARATOR . '.env';
        if (is_link($envPath)) {
            throw new \RuntimeException(
                '.env is a symbolic link; refusing to continue. Existing credentials were not modified.'
            );
        }
        if (!file_exists($envPath)) {
            return;
        }
        if (!is_file($envPath)) {
            throw new \RuntimeException(
                '.env exists but is not a regular file; refusing to continue during preflight. '
                . 'Existing credentials were not modified.'
            );
        }
        $this->reconcilePreservedEnv($envPath);
        $this->info('✓ Existing .env configuration reconciled (credentials preserved)');
    }

    /**
     * Display an interactive database selection prompt
     *
     * @return string One of: 'mysql', 'postgres', 'sqlite'
     */
    protected function promptForDatabaseDriver(): string
    {
        $options = [
            '1' => 'mysql',
            '2' => 'postgres',
            '3' => 'sqlite',
        ];

        $this->write("\nSelect Your Database:\n", CliColor::Blue);
        $this->write("  [1] MySQL - Traditional relational database (default)\n", CliColor::White);
        $this->write("  [2] PostgreSQL - Advanced relational database with JSONB support\n", CliColor::White);
        $this->write("  [3] SQLite - Embedded file-based database, no server needed\n\n", CliColor::White);

        while (true) {
            $this->write('Enter your choice (1-3) [1]: ', CliColor::Blue);

            $handle = fopen('php://stdin', 'r');
            if ($handle === false) {
                throw new \RuntimeException(
                    'Failed to open stdin for interactive database selection. '
                    . 'Re-run with --mysql, --postgres, --sqlite, or --db=<driver>.'
                );
            }
            $line = fgets($handle);
            fclose($handle);

            if ($line === false) {
                throw new \RuntimeException(
                    'No input available for interactive database selection (EOF). '
                    . 'Re-run with --mysql, --postgres, --sqlite, or --db=<driver>.'
                );
            }

            $choice = trim($line);
            if ($choice === '') {
                $choice = '1';
            }

            if (isset($options[$choice])) {
                $this->info('Selected: ' . ucfirst($options[$choice]));
                return $options[$choice];
            }

            $this->warning('Invalid choice. Please enter 1, 2, or 3.');
        }
    }

    /**
     * Create `.env` only when missing. Existing files were reconciled earlier (Phase 3 order).
     *
     * @throws \RuntimeException
     */
    protected function createEnvFile(): void
    {
        $this->info('Creating environment file...');
        $envPath = $this->basePath . DIRECTORY_SEPARATOR . '.env';

        if (is_link($envPath)) {
            throw new \RuntimeException(
                '.env is a symbolic link; refusing to replace or rewrite it. '
                . 'Existing credentials were not modified.'
            );
        }

        if (is_file($envPath)) {
            $this->info('✓ Environment file preserved (existing values kept)');
            if ($this->databaseDriver === 'sqlite') {
                $this->createSqliteDirectory();
            }
            return;
        }

        if (file_exists($envPath)) {
            throw new \RuntimeException('.env exists but is not a regular file; refusing to modify it');
        }

        $startupPath = $this->findStartupPath();
        $exampleEnvPath = $startupPath . DIRECTORY_SEPARATOR . 'example.env';

        if (!file_exists($exampleEnvPath)) {
            $webserverType = strtolower($this->getWebserverType());
            $webserverTypeMap = [
                'openswoole' => 'swoole',
                'nginx' => 'nginx',
                'apache' => 'apache',
                'frankenphp' => 'frankenphp',
            ];
            $directoryName = $webserverTypeMap[$webserverType] ?? $webserverType;
            $exampleEnvPath = $this->packagePath . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'startup' . DIRECTORY_SEPARATOR . $directoryName . DIRECTORY_SEPARATOR . 'example.env';
        }

        if (!file_exists($exampleEnvPath)) {
            $exampleEnvPath = $this->packagePath . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'startup' . DIRECTORY_SEPARATOR . 'example.env';
        }

        if (!is_file($exampleEnvPath) || !is_readable($exampleEnvPath)) {
            throw new \RuntimeException("Example .env file not found: {$exampleEnvPath}");
        }

        $envContent = file_get_contents($exampleEnvPath);
        if ($envContent === false) {
            throw new \RuntimeException("Failed to read example .env file: {$exampleEnvPath}");
        }
        $envContent = $this->applyDatabaseDriverToEnv($envContent);

        $status = $this->initFiles->writeSensitiveFile($envPath, $envContent, '.env file');
        $this->requireInitFileSuccess($status, '.env', true);

        match ($status) {
            InitFileOperations::CREATED => $this->info('✓ Environment file created'),
            InitFileOperations::UNCHANGED => $this->info('✓ Environment file unchanged'),
            default => throw new \RuntimeException('Unexpected .env write status: ' . $status),
        };

        // F-89: mark installer-owned .env created in this run for optional Docker credential init.
        if ($status === InitFileOperations::CREATED) {
            $this->envCreatedThisRun = true;
        }

        if ($this->databaseDriver === 'sqlite') {
            $this->createSqliteDirectory();
        }
    }

    /**
     * @throws \RuntimeException
     */
    protected function reconcilePreservedEnv(string $envPath): void
    {
        $existingDriver = $this->readEnvDatabaseDriverFromFile($envPath);

        if ($this->databaseDriverExplicit) {
            if ($existingDriver === null) {
                throw new \RuntimeException(
                    'Explicit database driver was requested but preserved .env has no readable/known DB_DRIVER. '
                    . 'Resolve by setting a valid DB_DRIVER in .env, removing .env, or omitting the driver flag, then re-run init. '
                    . 'Existing credentials were not modified.'
                );
            }
            $requested = $this->normalizeDatabaseDriverName($this->databaseDriver);
            if ($existingDriver !== $requested) {
                throw new \RuntimeException(
                    "Explicit database driver '{$requested}' conflicts with preserved .env driver '{$existingDriver}'. "
                    . 'Resolve by updating DB_DRIVER in .env, removing .env, or omitting the driver flag, then re-run init. '
                    . 'Existing credentials were not modified.'
                );
            }
            return;
        }

        if ($existingDriver !== null) {
            $this->databaseDriver = $existingDriver;
        }
    }

    /**
     * @throws \RuntimeException
     */
    protected function assertPreservedEnvCompatibleWithExplicitDriver(string $envPath): void
    {
        $this->reconcilePreservedEnv($envPath);
    }

    /**
     * @return null|string Normalized driver: mysql|postgres|sqlite
     * @throws \RuntimeException when the file cannot be read
     */
    protected function readEnvDatabaseDriverFromFile(string $envPath): ?string
    {
        if (array_key_exists($envPath, $this->envDriverCache)) {
            return $this->envDriverCache[$envPath];
        }
        $existing = file_get_contents($envPath);
        if ($existing === false) {
            throw new \RuntimeException('Failed to read preserved .env for driver reconciliation');
        }
        $driver = $this->readEnvDatabaseDriver($existing);
        $this->envDriverCache[$envPath] = $driver;
        return $driver;
    }

    /**
     * @return null|string Normalized driver: mysql|postgres|sqlite
     */
    protected function readEnvDatabaseDriver(string $envContent): ?string
    {
        try {
            /** @var array<string, string> $vars */
            $vars = (new Dotenv())->parse($envContent, '.env');
        } catch (FormatException $e) {
            return null;
        }

        if (!array_key_exists('DB_DRIVER', $vars)) {
            return null;
        }
        $raw = trim($vars['DB_DRIVER']);
        if ($raw === '') {
            return null;
        }
        $normalized = $this->normalizeDatabaseDriverName($raw);
        if (!in_array($normalized, ['mysql', 'postgres', 'sqlite'], true)) {
            return null;
        }
        return $normalized;
    }

    protected function normalizeDatabaseDriverName(string $driver): string
    {
        $d = strtolower(trim($driver));
        return match ($d) {
            'pgsql', 'postgresql', 'postgres' => 'postgres',
            'mysqli', 'mysql' => 'mysql',
            'sqlite', 'sqlite3' => 'sqlite',
            default => $d,
        };
    }

    /**
     * @param string $envContent Raw .env template content
     * @return string Modified .env content with driver-appropriate DB_* values
     */
    protected function applyDatabaseDriverToEnv(string $envContent): string
    {
        // F-89: fresh MySQL defaults must be Docker-compatible (app user ≠ root; empty password
        // filled only when this .env is installer-owned during optional Docker setup).
        $replacements = match ($this->databaseDriver) {
            'postgres' => [
                'DB_DRIVER' => 'pgsql',
                'DB_PORT' => '5432',
                'DB_USER' => 'postgres',
                'DB_PASSWORD' => '',
                'DB_CHARSET' => 'UTF8',
            ],
            'sqlite' => [
                'DB_DRIVER' => 'sqlite',
                'DB_HOST' => '',
                'DB_PORT' => '',
                'DB_USER' => '',
                'DB_PASSWORD' => '',
                'DB_CHARSET' => '',
                'DB_NAME' => 'database/gemvc.sqlite',
            ],
            default => [
                'DB_DRIVER' => 'mysql',
                'DB_USER' => 'gemvc',
                'DB_PASSWORD' => '',
            ],
        };

        if (!preg_match('/^DB_DRIVER=/m', $envContent)) {
            $driverValue = $replacements['DB_DRIVER'];
            $withDriver = preg_replace(
                '/^(DB_HOST_CLI_DEV=)/m',
                'DB_DRIVER="' . $driverValue . '"' . "\n" . '$1',
                $envContent,
                1
            );
            if ($withDriver !== null) {
                $envContent = $withDriver;
            }
            unset($replacements['DB_DRIVER']);
        }

        foreach ($replacements as $key => $value) {
            $pattern = '/^' . preg_quote($key, '/') . '=.*/m';
            $replacement = $key . '=' . ($value === '' ? '' : '"' . $value . '"');
            $updated = preg_replace($pattern, $replacement, $envContent);
            if ($updated !== null) {
                $envContent = $updated;
            }
        }

        return $envContent;
    }

    protected function createSqliteDirectory(): void
    {
        $sqliteDir = $this->basePath . DIRECTORY_SEPARATOR . 'database';
        $this->ensureProjectDirectory($sqliteDir);

        $gitkeepPath = $sqliteDir . DIRECTORY_SEPARATOR . '.gitkeep';
        if (!file_exists($gitkeepPath) && !is_link($gitkeepPath)) {
            if (!$this->initFiles->atomicWrite($gitkeepPath, '')) {
                throw new \RuntimeException('Failed to create database/.gitkeep');
            }
        }

        $gitignorePath = $this->basePath . DIRECTORY_SEPARATOR . '.gitignore';
        $ignoreEntry = 'database/*.sqlite';
        if (is_file($gitignorePath) && !is_link($gitignorePath)) {
            $gitignoreContent = file_get_contents($gitignorePath);
            if ($gitignoreContent === false) {
                throw new \RuntimeException('Failed to read .gitignore while configuring SQLite ignore rules');
            }
            if (strpos($gitignoreContent, $ignoreEntry) === false) {
                $updated = rtrim($gitignoreContent) . "\n\n# SQLite database file\n{$ignoreEntry}\n";
                $status = $this->initFiles->writeFile($gitignorePath, $updated, '.gitignore');
                if ($status === InitFileOperations::FAILED) {
                    throw new \RuntimeException('Failed to update .gitignore for SQLite database files');
                }
            }
        }

        $this->info('✓ Created database/ directory for SQLite storage');
    }
}
