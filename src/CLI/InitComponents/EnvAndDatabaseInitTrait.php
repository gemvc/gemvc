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
    /**
     * Resolve the target database driver from CLI flags, then fall back to an interactive
     * prompt (or 'mysql' default in non-interactive mode).
     *
     * @return string One of: 'mysql', 'postgres', 'sqlite'
     */
    protected function resolveDatabaseDriver(): string
    {
        foreach (['mysql', 'postgres', 'sqlite'] as $driver) {
            if (in_array("--{$driver}", $this->args, true)) {
                $this->databaseDriverExplicit = true;
                $this->info("Using {$driver} (from --{$driver} flag)");
                return $driver;
            }
        }

        foreach ($this->args as $arg) {
            if (is_string($arg) && str_starts_with($arg, '--db=')) {
                $choice = strtolower(substr($arg, 5));
                if (in_array($choice, ['mysql', 'postgres', 'sqlite'], true)) {
                    $this->databaseDriverExplicit = true;
                    $this->info("Using {$choice} (from --db flag)");
                    return $choice;
                }
            }
        }

        $this->databaseDriverExplicit = false;
        if ($this->nonInteractive) {
            return 'mysql';
        }

        return $this->promptForDatabaseDriver();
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

            $handle = fopen("php://stdin", "r");
            if ($handle === false) {
                $this->info("Using MySQL (stdin error)");
                return 'mysql';
            }
            $line = fgets($handle);
            fclose($handle);

            $choice = $line !== false ? trim($line) : '';
            if ($choice === '') {
                $choice = '1';
            }

            if (isset($options[$choice])) {
                $this->info("Selected: " . ucfirst($options[$choice]));
                return $options[$choice];
            }

            $this->warning("Invalid choice. Please enter 1, 2, or 3.");
        }
    }

    /**
     * Create environment file from webserver-specific example.env
     *
     * Existing `.env` is always preserved (never overwritten via generic confirmation).
     * When preserved, the effective database driver is resolved from the existing file
     * unless an explicit CLI driver was requested.
     *
     * @return void
     * @throws \RuntimeException
     */
    protected function createEnvFile(): void
    {
        $this->info("Creating environment file...");
        $envPath = $this->basePath . DIRECTORY_SEPARATOR . '.env';

        if (is_link($envPath)) {
            throw new \RuntimeException(
                '.env is a symbolic link; refusing to replace or rewrite it. '
                . 'Existing credentials were not modified.'
            );
        }

        if (is_file($envPath)) {
            $this->reconcilePreservedEnv($envPath);
            $this->info('✓ Environment file preserved (existing values kept)');
            if ($this->databaseDriver === 'sqlite') {
                $this->createSqliteDirectory();
            }
            return;
        }

        if (file_exists($envPath)) {
            throw new \RuntimeException('.env exists but is not a regular file; refusing to modify it');
        }

        // Try webserver-specific example.env first
        $startupPath = $this->findStartupPath();
        $exampleEnvPath = $startupPath . DIRECTORY_SEPARATOR . 'example.env';

        // Fallback: try webserver-specific directory if startupPath is the base startup directory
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

        // Final fallback to main example.env (if it exists in base startup directory)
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

        if ($this->databaseDriver === 'sqlite') {
            $this->createSqliteDirectory();
        }
    }

    /**
     * Preserve existing .env and reconcile the effective database driver.
     *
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
            $this->info('Using database driver from preserved .env configuration');
        }
    }

    /**
     * When an explicit --db/--mysql/--postgres/--sqlite was requested and .env was preserved,
     * fail if the existing DB_DRIVER conflicts or cannot be verified. Does not print secret values.
     *
     * @throws \RuntimeException
     */
    protected function assertPreservedEnvCompatibleWithExplicitDriver(string $envPath): void
    {
        $this->reconcilePreservedEnv($envPath);
    }

    /**
     * Read and normalize DB_DRIVER from a preserved .env without mutating process environment.
     *
     * @return null|string Normalized driver: mysql|postgres|sqlite
     */
    protected function readEnvDatabaseDriverFromFile(string $envPath): ?string
    {
        $existing = file_get_contents($envPath);
        if ($existing === false) {
            throw new \RuntimeException('Failed to read preserved .env for driver reconciliation');
        }
        return $this->readEnvDatabaseDriver($existing);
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
            // Unreadable/invalid dotenv when explicit driver was requested is handled by caller as unresolved.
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
     * Rewrite the DB_* block of an example.env template to match the selected database driver
     *
     * @param string $envContent Raw .env template content
     * @return string Modified .env content with driver-appropriate DB_* values
     */
    protected function applyDatabaseDriverToEnv(string $envContent): string
    {
        $replacements = match ($this->databaseDriver) {
            'postgres' => [
                'DB_DRIVER' => 'pgsql',
                'DB_PORT' => '5432',
                'DB_USER' => 'postgres',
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
            default => ['DB_DRIVER' => 'mysql'],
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

    /**
     * Create the database/ directory for SQLite file storage and ensure it's gitignored
     *
     * @return void
     */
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

        $this->info("✓ Created database/ directory for SQLite storage");
    }
}
