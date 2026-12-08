<?php

declare(strict_types=1);

namespace Gemvc\CLI\InitComponents;

use Gemvc\CLI\CliColor;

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
            if (in_array("--{$driver}", $this->args)) {
                $this->info("Using {$driver} (from --{$driver} flag)");
                return $driver;
            }
        }

        foreach ($this->args as $arg) {
            if (is_string($arg) && strpos($arg, '--db=') === 0) {
                $choice = strtolower(substr($arg, 5));
                if (in_array($choice, ['mysql', 'postgres', 'sqlite'], true)) {
                    $this->info("Using {$choice} (from --db flag)");
                    return $choice;
                }
            }
        }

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
     * @return void
     * @throws \RuntimeException
     */
    protected function createEnvFile(): void
    {
        $this->info("Creating environment file...");
        $envPath = $this->basePath . DIRECTORY_SEPARATOR . '.env';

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

        if (!file_exists($exampleEnvPath)) {
            throw new \RuntimeException("Example .env file not found: {$exampleEnvPath}");
        }

        $envContent = $this->fileSystem->getFileContent($exampleEnvPath);
        $envContent = $this->applyDatabaseDriverToEnv($envContent);
        $this->fileSystem->writeFile($envPath, $envContent, '.env file');

        if ($this->databaseDriver === 'sqlite') {
            $this->createSqliteDirectory();
        }

        $this->info("✓ Environment file created");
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
        $this->fileSystem->createDirectoryIfNotExists($sqliteDir);

        $gitkeepPath = $sqliteDir . DIRECTORY_SEPARATOR . '.gitkeep';
        if (!file_exists($gitkeepPath)) {
            file_put_contents($gitkeepPath, '');
        }

        $gitignorePath = $this->basePath . DIRECTORY_SEPARATOR . '.gitignore';
        $ignoreEntry = 'database/*.sqlite';
        if (file_exists($gitignorePath)) {
            $gitignoreContent = file_get_contents($gitignorePath);
            if ($gitignoreContent !== false && strpos($gitignoreContent, $ignoreEntry) === false) {
                file_put_contents($gitignorePath, rtrim($gitignoreContent) . "\n\n# SQLite database file\n{$ignoreEntry}\n");
            }
        }

        $this->info("✓ Created database/ directory for SQLite storage");
    }
}
