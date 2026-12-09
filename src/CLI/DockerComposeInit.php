<?php

declare(strict_types=1);

namespace Gemvc\CLI;

use Gemvc\CLI\CliColor;
use Gemvc\CLI\Command;
use Gemvc\CLI\InitComponents\InitFileOperations;

/**
 * Docker Compose Initialization Manager (Phase 7b).
 *
 * Creates optional docker-compose.yml with secure credentials, loopback publishes,
 * and preserve-first compose/env handling. Non-interactive mode skips entirely (F-05).
 */
class DockerComposeInit extends Command
{
    private string $basePath;
    private bool $nonInteractive = false;
    /** @var array<string> */
    private array $selectedServices = [];
    private bool $developmentMode = true;
    private string $webserverType = 'openswoole';
    private int $webserverPort = 9501;
    private int $cpuLimit = 2;
    private string $memoryLimit = '2g';
    private string $databaseDriver = 'mysql';

    /** @var array<string, string> Planned effective values (exact expected after reconcile). */
    private array $runtimeSecrets = [];

    /** @var list<string> Keys that must match planned values exactly (service compatibility). */
    private array $exactCompatKeys = [];

    /**
     * True when project .env was created by the current gemvc init run (F-89).
     * Enables safe rewrite of empty / template placeholder assignments only.
     */
    private bool $installerOwnedEnv = false;

    private bool $configurationReady = false;

    /** @var array{compose_path: string, compose_sha256: string, env_sha256: string, expected: array<string, string>}|null */
    private ?array $readinessSnapshot = null;

    /**
     * Phase 7d: actual Docker configuration optional-operation outcome (not inferred from file presence).
     *
     * @var array{status: string, reason: string|null}
     */
    private array $configSessionOutcome = ['status' => 'not_attempted', 'reason' => null];

    public function __construct(
        string $basePath,
        bool $nonInteractive = false,
        string $webserverType = 'openswoole',
        int $webserverPort = 9501,
        string $databaseDriver = 'mysql',
        bool $installerOwnedEnv = false
    ) {
        $this->basePath = $basePath;
        $this->nonInteractive = $nonInteractive;
        $this->webserverType = $webserverType;
        $this->webserverPort = $webserverPort;
        $this->databaseDriver = $databaseDriver;
        $this->installerOwnedEnv = $installerOwnedEnv;
    }

    public function setInstallerOwnedEnv(bool $installerOwnedEnv): void
    {
        $this->installerOwnedEnv = $installerOwnedEnv;
    }

    /**
     * @return array<string, array{name: string, description: string, default: bool, image: string, ports?: array<string>, volumes?: array<string>, environment?: array<string, string>, depends_on?: array<string>}>
     */
    private function getAvailableServices(): array
    {
        $services = [
            'redis' => [
                'name' => 'Redis',
                'description' => 'Redis cache and session storage',
                'default' => true,
                'image' => 'redis:latest',
                'ports' => [DockerInitSupport::loopbackPublish(6379, 6379)],
                'volumes' => ['redis-data:/data'],
            ],
        ];

        if ($this->databaseDriver === 'postgres') {
            $services['pgadmin'] = [
                'name' => 'pgAdmin',
                'description' => 'Web-based PostgreSQL administration tool',
                'default' => true,
                'image' => 'dpage/pgadmin4',
                'ports' => [DockerInitSupport::loopbackPublish(8080, 80)],
                'environment' => [
                    'PGADMIN_DEFAULT_EMAIL' => '${PGADMIN_DEFAULT_EMAIL}',
                    'PGADMIN_DEFAULT_PASSWORD' => '${PGADMIN_DEFAULT_PASSWORD}',
                ],
                'depends_on' => ['db'],
            ];
            $services['db'] = [
                'name' => 'PostgreSQL Database',
                'description' => 'PostgreSQL 16 database server',
                'default' => true,
                'image' => 'postgres:16-alpine',
                'ports' => [DockerInitSupport::loopbackPublish(5432, 5432)],
                'volumes' => ['postgres-data:/var/lib/postgresql/data'],
                'environment' => [
                    'POSTGRES_DB' => '${DB_NAME}',
                    'POSTGRES_USER' => '${DB_USER}',
                    'POSTGRES_PASSWORD' => '${DB_PASSWORD}',
                ],
            ];
        } elseif ($this->databaseDriver === 'mysql') {
            $services['phpmyadmin'] = [
                'name' => 'phpMyAdmin',
                'description' => 'Web-based MySQL administration tool',
                'default' => true,
                'image' => 'phpmyadmin/phpmyadmin',
                'ports' => [DockerInitSupport::loopbackPublish(8080, 80)],
                'environment' => [
                    'PMA_HOST' => 'db',
                    'PMA_PORT' => '3306',
                    'MYSQL_ROOT_PASSWORD' => '${MYSQL_ROOT_PASSWORD}',
                ],
                'depends_on' => ['db'],
            ];
            $services['db'] = [
                'name' => 'MySQL Database',
                'description' => 'MySQL 8.0 database server',
                'default' => true,
                'image' => 'mysql:8.0',
                'ports' => [DockerInitSupport::loopbackPublish(3306, 3306)],
                'volumes' => ['mysql-data:/var/lib/mysql'],
                'environment' => [
                    'MYSQL_ROOT_PASSWORD' => '${MYSQL_ROOT_PASSWORD}',
                    'MYSQL_DATABASE' => '${DB_NAME}',
                    'MYSQL_USER' => '${DB_USER}',
                    'MYSQL_PASSWORD' => '${DB_PASSWORD}',
                ],
            ];
        }

        return $services;
    }

    public function execute(): bool
    {
        $this->warning(
            'DockerComposeInit should not be executed directly. Use offerDockerServices() instead.'
        );

        return false;
    }

    /**
     * Offer Docker services installation (F-05: skipped under non-interactive).
     */
    public function offerDockerServices(): void
    {
        $this->configSessionOutcome = ['status' => 'not_attempted', 'reason' => null];

        if ($this->nonInteractive) {
            $this->info('Skipped Docker services installation (non-interactive mode)');
            $this->configSessionOutcome = ['status' => 'skipped', 'reason' => 'non_interactive'];

            return;
        }

        try {
            $this->displayDockerServicesPrompt();
            $this->getUserServiceSelection();
            if ($this->selectedServices === []) {
                if ($this->configSessionOutcome['status'] === 'not_attempted') {
                    $this->configSessionOutcome = ['status' => 'skipped', 'reason' => 'no_services_selected'];
                }

                return;
            }
            $this->askForResourceLimits();
            $this->createDockerComposeFile();
            if ($this->configurationReady) {
                $this->configSessionOutcome = ['status' => 'completed', 'reason' => 'compose_ready'];
            } elseif ($this->configSessionOutcome['status'] === 'not_attempted') {
                $this->configSessionOutcome = ['status' => 'failed', 'reason' => 'configuration_incomplete'];
            }
        } catch (\Throwable $e) {
            $this->warning('Docker services setup aborted: ' . $e->getMessage());
            $this->configurationReady = false;
            $this->configSessionOutcome = ['status' => 'failed', 'reason' => 'aborted'];
        }
    }

    public function isConfigurationReady(): bool
    {
        return $this->configurationReady;
    }

    /**
     * Phase 7d: recorded Docker configuration outcome for this offerDockerServices() call.
     *
     * @return array{status: string, reason: string|null}
     */
    public function getDockerConfigSessionOutcome(): array
    {
        return $this->configSessionOutcome;
    }

    /**
     * @return array{compose_path: string, compose_sha256: string, env_sha256: string, expected: array<string, string>}|null
     */
    public function getReadinessSnapshot(): ?array
    {
        return $this->readinessSnapshot;
    }

    private function displayDockerServicesPrompt(): void
    {
        $boxShow = new \Gemvc\CLI\Commands\CliBoxShow();

        $lines = [
            'Would you like to set up Docker services for development?',
            'This may create docker-compose.yml with optional services:',
            '',
            'Available Services:',
        ];

        foreach ($this->getAvailableServices() as $service) {
            $default = $service['default'] ? ' (default)' : '';
            $lines[] = "  {$service['name']} - {$service['description']}{$default}";
        }

        $lines[] = '';
        $lines[] = 'Safety notes:';
        $lines[] = '  • Existing Compose files are preserved (never overwritten)';
        $lines[] = '  • Database/Redis/admin ports bind to 127.0.0.1 by default';
        $lines[] = '  • Credentials use .env variables (not embedded in Compose YAML)';
        $lines[] = '  • Development only — not production-grade container security';

        $boxShow->displayBox('Docker Services Setup', $lines);
    }

    private function getUserServiceSelection(): void
    {
        $this->selectServices();
        $this->askForDevelopmentMode();
    }

    private function selectServices(): void
    {
        $this->info('Select services to include (press Enter for defaults):');

        $availableServices = $this->getAvailableServices();
        foreach ($availableServices as $key => $service) {
            $default = $service['default'] ? ' [Y/n]' : ' [y/N]';
            $this->write("  {$service['name']} - {$service['description']}{$default}: ", CliColor::White);

            $choice = $this->readStdinTrimmed();
            if ($choice === null) {
                $this->info('Docker services setup skipped (no input)');
                $this->selectedServices = [];
                $this->configSessionOutcome = ['status' => 'skipped', 'reason' => 'eof'];

                return;
            }

            $include = $service['default']
                ? ($choice === '' || strtolower($choice) === 'y')
                : (strtolower($choice) === 'y');

            if ($include) {
                $this->selectedServices[] = $key;
            }
        }

        if ($this->selectedServices === []) {
            $this->info('No services selected. Docker services setup skipped.');

            return;
        }

        $this->info('Selected services: ' . implode(', ', array_map(
            static fn (string $key) => $availableServices[$key]['name'],
            $this->selectedServices
        )));
    }

    private function askForDevelopmentMode(): void
    {
        if ($this->nonInteractive || $this->databaseDriver !== 'mysql' || $this->selectedServices === []) {
            return;
        }

        $this->write("\nDatabase Configuration Mode:\n", CliColor::Blue);
        $this->write("  [1] Development Mode - Clean logs, optimized for development\n", CliColor::White);
        $this->write("  [2] Production Mode - Verbose logs, full security warnings\n", CliColor::White);
        $this->write("\nEnter choice (1-2) [1]: ", CliColor::Blue);

        $choice = $this->readStdinTrimmed();
        if ($choice === null) {
            $this->info('Using development mode (no input)');
            $this->developmentMode = true;

            return;
        }

        if ($choice === '2') {
            $this->developmentMode = false;
            $this->info('Selected: Production Mode (verbose logs)');
        } else {
            $this->developmentMode = true;
            $this->info('Selected: Development Mode (clean logs)');
        }
    }

    private function askForResourceLimits(): void
    {
        if ($this->nonInteractive || $this->selectedServices === []) {
            return;
        }

        $this->write("\nResource Limits Configuration:\n", CliColor::Blue);
        $this->write("Configure CPU and RAM limits for the application service\n", CliColor::White);
        $this->write("\nHow many CPUs do you want to dedicate for this service?\n", CliColor::White);
        $this->write("Enter number of CPUs [{$this->cpuLimit}]: ", CliColor::Blue);

        $cpuInput = $this->readStdinTrimmed();
        if ($cpuInput !== null && $cpuInput !== '' && is_numeric($cpuInput) && (int) $cpuInput > 0) {
            $this->cpuLimit = (int) $cpuInput;
            $this->info("Selected: {$this->cpuLimit} CPUs");
        } else {
            $this->info("Using default CPU limit: {$this->cpuLimit}");
        }

        $this->write("\nHow much RAM do you want to allocate for this service?\n", CliColor::White);
        $this->write("Enter RAM amount (e.g., 2g, 512m, 4g) [{$this->memoryLimit}]: ", CliColor::Blue);

        $ramInput = $this->readStdinTrimmed();
        if ($ramInput !== null && $ramInput !== '' && preg_match('/^\d+[kmgKMG]?$/', $ramInput) === 1) {
            $this->memoryLimit = strtolower($ramInput);
            if (preg_match('/^\d+$/', $this->memoryLimit) === 1) {
                $this->memoryLimit .= 'g';
            }
            $this->info("Selected: {$this->memoryLimit} RAM");
        } else {
            $this->info("Using default RAM limit: {$this->memoryLimit}");
        }
    }

    /**
     * Create compose + reconcile env as one coordinated optional operation (F-36 / F-10 / F-37 / F-80).
     * Env is reconciled before Compose write. configurationReady stays false unless both succeed.
     */
    private function createDockerComposeFile(): void
    {
        $this->configurationReady = false;
        $this->readinessSnapshot = null;
        if ($this->selectedServices === []) {
            return;
        }

        $existing = DockerInitSupport::existingComposePaths($this->basePath);
        $overrides = DockerInitSupport::existingComposeOverridePaths($this->basePath);
        if ($existing !== [] || $overrides !== []) {
            $this->warning('Existing Compose configuration detected; preserving without modification:');
            foreach (array_merge($existing, $overrides) as $path) {
                $this->warning('  - ' . $path);
            }
            $this->info('Skipping automatic Docker Compose generation and build.');
            $this->emitManualGuidance();
            $this->configSessionOutcome = ['status' => 'skipped', 'reason' => 'existing_compose_preserved'];

            return;
        }

        if (in_array('phpmyadmin', $this->selectedServices, true) && !in_array('db', $this->selectedServices, true)) {
            $this->warning('phpMyAdmin requires the MySQL db service; Docker automation skipped.');
            $this->emitManualGuidance();
            $this->configSessionOutcome = ['status' => 'skipped', 'reason' => 'admin_without_db'];

            return;
        }
        if (in_array('pgadmin', $this->selectedServices, true) && !in_array('db', $this->selectedServices, true)) {
            $this->warning('pgAdmin requires the PostgreSQL db service; Docker automation skipped.');
            $this->emitManualGuidance();
            $this->configSessionOutcome = ['status' => 'skipped', 'reason' => 'admin_without_db'];

            return;
        }

        $envPath = $this->basePath . DIRECTORY_SEPARATOR . '.env';
        if (!$this->prepareCredentials($envPath)) {
            $this->warning('Docker automation skipped: safe credential reconciliation could not be established.');
            $this->emitManualGuidance();
            $this->configSessionOutcome = ['status' => 'failed', 'reason' => 'credential_reconciliation_failed'];

            return;
        }

        $composePath = DockerInitSupport::composeCreateTarget($this->basePath);
        if ($composePath === null) {
            $this->warning('Docker Compose generation skipped due to existing Compose candidates.');
            $this->emitManualGuidance();
            $this->configSessionOutcome = ['status' => 'skipped', 'reason' => 'compose_target_unavailable'];

            return;
        }

        $files = new InitFileOperations(
            $this->nonInteractive,
            fn (string $m) => $this->info($m),
            fn (string $m) => $this->warning($m),
            $this->basePath
        );

        // Reconcile .env first so a Compose file is never left as the only artifact of a failed sync.
        if (!$this->persistCredentialAssignments($files, $envPath)) {
            $this->warning('Docker automation skipped: .env credential reconciliation failed.');
            $this->emitManualGuidance();
            $this->configSessionOutcome = ['status' => 'failed', 'reason' => 'env_persist_failed'];

            return;
        }

        $composeContent = $this->generateDockerComposeContent();
        if ($this->composeContainsForbiddenSecrets($composeContent)) {
            $this->warning('Refusing to write Compose file: generated content unexpectedly contains plaintext secrets.');
            $this->emitManualGuidance();
            $this->configSessionOutcome = ['status' => 'failed', 'reason' => 'forbidden_secrets_in_compose'];

            return;
        }

        $status = $files->writePreserveExisting($composePath, $composeContent, 'docker-compose.yml');
        if ($status !== InitFileOperations::CREATED && $status !== InitFileOperations::UNCHANGED) {
            $this->warning('Failed to create docker-compose.yml safely; Docker automation incomplete.');
            $this->emitManualGuidance();
            $this->configSessionOutcome = ['status' => 'failed', 'reason' => 'compose_write_failed'];

            return;
        }

        // Independent readiness check (F-80): env + unique compose must still be consistent.
        if (!$this->assertDockerReadyState($envPath, $composePath)) {
            $this->warning('Docker readiness verification failed after file writes; automatic build will not run.');
            $this->emitManualGuidance();
            $this->configSessionOutcome = ['status' => 'partial', 'reason' => 'readiness_verification_failed'];

            return;
        }

        $this->configurationReady = true;
        $this->info('Created docker-compose.yml with selected services (loopback binds; secrets via .env)');
        $this->displayDockerInstructions();
    }

    private function prepareCredentials(string $envPath): bool
    {
        if (is_link($envPath) || !is_file($envPath)) {
            $this->warning('Project .env must be an existing regular file before Docker automation.');

            return false;
        }
        $content = file_get_contents($envPath);
        if ($content === false) {
            return false;
        }
        $parsed = DockerInitSupport::parseEnvContent($content);
        if ($parsed === null) {
            $this->warning('Project .env could not be parsed by Symfony Dotenv.');

            return false;
        }

        $needsDb = in_array('db', $this->selectedServices, true);
        $needsRedis = in_array('redis', $this->selectedServices, true);
        $needsPgAdmin = in_array('pgadmin', $this->selectedServices, true);
        $this->runtimeSecrets = [];
        $this->exactCompatKeys = [];

        if ($needsDb) {
            $expectedDriver = $this->databaseDriver === 'postgres' ? 'pgsql' : 'mysql';
            $expectedPort = $this->databaseDriver === 'postgres' ? '5432' : '3306';
            if (!$this->planExactOrPreserve($parsed, 'DB_DRIVER', $expectedDriver, true)) {
                return false;
            }
            if (!$this->planExactOrPreserve($parsed, 'DB_HOST', 'db', true)) {
                return false;
            }
            if (!$this->planExactOrPreserve($parsed, 'DB_PORT', $expectedPort, true)) {
                return false;
            }

            $dbName = $this->planNameOrDefault($parsed, 'DB_NAME', 'gemvc');
            if ($dbName === null) {
                return false;
            }
            $this->runtimeSecrets['DB_NAME'] = $dbName;

            $defaultUser = $this->databaseDriver === 'postgres' ? 'postgres' : 'gemvc';
            $dbUser = $this->planCredential(
                $parsed,
                'DB_USER',
                $defaultUser,
                $this->databaseDriver === 'mysql' ? ['root'] : []
            );
            if ($dbUser === null) {
                return false;
            }
            if ($this->databaseDriver === 'mysql' && strtolower($dbUser) === 'root') {
                $this->warning('Refusing Docker automation: DB_USER=root is incompatible with MYSQL_USER application contract.');

                return false;
            }
            $this->runtimeSecrets['DB_USER'] = $dbUser;

            $dbPassword = $this->planCredential($parsed, 'DB_PASSWORD', DockerInitSupport::generateSecret(), ['rootpassword']);
            if ($dbPassword === null) {
                return false;
            }
            $this->runtimeSecrets['DB_PASSWORD'] = $dbPassword;

            if ($this->databaseDriver === 'mysql') {
                $mysqlRoot = $this->planCredential($parsed, 'MYSQL_ROOT_PASSWORD', DockerInitSupport::generateSecret(), ['rootpassword']);
                if ($mysqlRoot === null) {
                    return false;
                }
                if ($mysqlRoot === $dbPassword) {
                    $this->warning('Refusing Docker automation: MYSQL_ROOT_PASSWORD must differ from application DB_PASSWORD.');

                    return false;
                }
                $this->runtimeSecrets['MYSQL_ROOT_PASSWORD'] = $mysqlRoot;
            }
        }

        if ($needsRedis) {
            if (!$this->planExactOrPreserve($parsed, 'REDIS_HOST', 'redis', true)) {
                return false;
            }
            if (!$this->planExactOrPreserve($parsed, 'REDIS_PORT', '6379', true)) {
                return false;
            }
            $redisPassword = $this->planCredential($parsed, 'REDIS_PASSWORD', DockerInitSupport::generateSecret(), []);
            if ($redisPassword === null) {
                return false;
            }
            $this->runtimeSecrets['REDIS_PASSWORD'] = $redisPassword;
        }

        if ($needsPgAdmin) {
            $email = $this->planNameOrDefault($parsed, 'PGADMIN_DEFAULT_EMAIL', 'admin@example.com');
            if ($email === null) {
                return false;
            }
            $this->runtimeSecrets['PGADMIN_DEFAULT_EMAIL'] = $email;
            $pgPass = $this->planCredential($parsed, 'PGADMIN_DEFAULT_PASSWORD', DockerInitSupport::generateSecret(), []);
            if ($pgPass === null) {
                return false;
            }
            $this->runtimeSecrets['PGADMIN_DEFAULT_PASSWORD'] = $pgPass;
        }

        return true;
    }

    /**
     * Plan an exact compatibility setting. Existing incompatible non-empty values refuse automation.
     *
     * @param array<string, string> $parsed
     */
    private function planExactOrPreserve(array $parsed, string $key, string $required, bool $exact): bool
    {
        if (array_key_exists($key, $parsed)) {
            $current = trim((string) $parsed[$key]);
            if ($current === '') {
                if (!$this->installerOwnedEnv) {
                    $this->warning('Refusing Docker automation: empty ' . $key . ' cannot be safely rewritten.');

                    return false;
                }
                $this->runtimeSecrets[$key] = $required;
                if ($exact) {
                    $this->exactCompatKeys[] = $key;
                }

                return true;
            }
            if ($exact && $current !== $required) {
                $this->warning('Refusing Docker automation: existing ' . $key . ' is incompatible with selected Docker services.');

                return false;
            }
            $this->runtimeSecrets[$key] = $exact ? $required : (string) $parsed[$key];
            if ($exact) {
                $this->exactCompatKeys[] = $key;
            }

            return true;
        }
        $this->runtimeSecrets[$key] = $required;
        if ($exact) {
            $this->exactCompatKeys[] = $key;
        }

        return true;
    }

    /**
     * @param array<string, string> $parsed
     */
    private function planNameOrDefault(array $parsed, string $key, string $default): ?string
    {
        if (array_key_exists($key, $parsed)) {
            $current = trim((string) $parsed[$key]);
            if ($current === '') {
                if (!$this->installerOwnedEnv) {
                    $this->warning('Refusing Docker automation: empty ' . $key . ' cannot be safely rewritten.');

                    return null;
                }

                return $default;
            }

            return (string) $parsed[$key];
        }

        return $default;
    }

    /**
     * @param array<string, string> $parsed
     * @param list<string> $installerPlaceholders
     */
    private function planCredential(array $parsed, string $key, string $generatedOrDefault, array $installerPlaceholders): ?string
    {
        if (!array_key_exists($key, $parsed)) {
            return $generatedOrDefault;
        }
        $current = trim((string) $parsed[$key]);
        if ($current === '') {
            if (!$this->installerOwnedEnv) {
                $this->warning('Refusing Docker automation: empty ' . $key . ' cannot be safely rewritten.');

                return null;
            }

            return $generatedOrDefault;
        }
        if ($this->installerOwnedEnv && $installerPlaceholders !== [] && in_array($current, $installerPlaceholders, true)) {
            return $generatedOrDefault;
        }

        return (string) $parsed[$key];
    }

    private function persistCredentialAssignments(InitFileOperations $files, string $envPath): bool
    {
        $required = $this->runtimeSecrets;
        $placeholders = [];
        if ($this->installerOwnedEnv) {
            $placeholders = [
                'DB_USER' => ['root'],
                'DB_PASSWORD' => ['rootpassword'],
                'MYSQL_ROOT_PASSWORD' => ['rootpassword'],
            ];
        }

        $beforeHash = hash_file('sha256', $envPath);
        $result = DockerInitSupport::reconcileEnvAppendMissing(
            $envPath,
            $required,
            [],
            $this->installerOwnedEnv,
            $this->exactCompatKeys,
            $placeholders
        );
        if (!$result['ok']) {
            $this->warning('Environment reconciliation failed: ' . ($result['reason'] ?? 'unknown'));

            return false;
        }
        if (!$result['changed']) {
            return $this->verifyPersistedSecrets($envPath);
        }

        $status = DockerInitSupport::writeEnvContent($files, $envPath, $result['content']);
        if ($status === InitFileOperations::FAILED || $status === InitFileOperations::SKIPPED) {
            $this->warning('Failed to persist Docker credential assignments to .env');

            return false;
        }
        clearstatcache(true, $envPath);
        $afterHash = hash_file('sha256', $envPath);
        if ($beforeHash === $afterHash) {
            $this->warning('Unexpected: .env content unchanged after reconciliation write.');

            return false;
        }
        if (!$this->verifyPersistedSecrets($envPath)) {
            return false;
        }
        $this->info('Updated .env with Docker credential references (existing non-empty secrets preserved).');

        return true;
    }

    private function verifyPersistedSecrets(string $envPath): bool
    {
        $parsed = DockerInitSupport::parseEnvFile($envPath);
        if ($parsed === null) {
            $this->warning('Post-write Dotenv parse failed.');

            return false;
        }
        foreach ($this->runtimeSecrets as $key => $expected) {
            if (!array_key_exists($key, $parsed) || trim((string) $parsed[$key]) === '') {
                $this->warning('Post-write verification failed for ' . $key);

                return false;
            }
            if ((string) $parsed[$key] !== $expected) {
                $this->warning('Post-write exact value mismatch for ' . $key);

                return false;
            }
        }

        return true;
    }

    private function assertDockerReadyState(string $envPath, string $composePath): bool
    {
        if (!is_file($composePath) || is_link($composePath)) {
            return false;
        }
        $envContent = file_get_contents($envPath);
        if ($envContent === false) {
            return false;
        }
        $unique = DockerInitSupport::resolveUniqueComposeFile($this->basePath, $envContent);
        if (!$unique['ok'] || ($unique['path'] ?? null) !== $composePath) {
            return false;
        }
        if (!$this->verifyPersistedSecrets($envPath)) {
            return false;
        }
        $compose = file_get_contents($composePath);
        if ($compose === false || $this->composeContainsForbiddenSecrets($compose)) {
            return false;
        }

        $expected = [];
        foreach ($this->exactCompatKeys as $key) {
            $expected[$key] = $this->runtimeSecrets[$key];
        }
        foreach (['DB_NAME', 'DB_USER', 'APP_ENV_PUBLIC_SERVER_PORT', 'APP_ENV_API_DEFAULT_SUB_URL'] as $key) {
            if (isset($this->runtimeSecrets[$key])) {
                $expected[$key] = $this->runtimeSecrets[$key];
            }
        }
        foreach (['DB_PASSWORD', 'MYSQL_ROOT_PASSWORD', 'REDIS_PASSWORD', 'PGADMIN_DEFAULT_PASSWORD'] as $secretKey) {
            if (isset($this->runtimeSecrets[$secretKey])) {
                $expected['hash:' . $secretKey] = hash('sha256', $this->runtimeSecrets[$secretKey]);
            }
        }
        $this->readinessSnapshot = DockerInitSupport::buildReadinessSnapshot($composePath, $envPath, $expected);

        return $this->readinessSnapshot !== null;
    }

    /**
     * @return list<string>
     */
    private function getMySQLCommand(): array
    {
        $baseCommand = [
            '--character-set-server=utf8mb4',
            '--collation-server=utf8mb4_unicode_ci',
            '--authentication-policy=caching_sha2_password',
            '--host-cache-size=128',
            '--pid-file=/var/lib/mysql/mysql.pid',
            '--disable-ssl',
        ];

        if ($this->developmentMode) {
            $baseCommand = array_merge($baseCommand, [
                '--log-error-verbosity=1',
                '--skip-log-bin',
                '--skip-name-resolve',
                '--skip-symbolic-links',
                '--innodb-flush-log-at-trx-commit=2',
                '--innodb-buffer-pool-size=1G',
                '--innodb-log-file-size=128M',
                '--innodb-flush-method=O_DIRECT',
                '--innodb-file-per-table=1',
                '--max-connections=200',
                '--thread-cache-size=50',
                '--table-open-cache=2000',
                '--table-definition-cache=1400',
                '--net-buffer-length=16384',
                '--max-allowed-packet=64M',
                '--bulk-insert-buffer-size=16M',
                '--read-buffer-size=512K',
                '--read-rnd-buffer-size=1M',
                '--sort-buffer-size=1M',
                '--join-buffer-size=1M',
                '--tmp-table-size=64M',
                '--max-heap-table-size=64M',
            ]);
        }

        return $baseCommand;
    }

    private function generateDockerComposeContent(): string
    {
        $content = "# ============================================================================\n";
        $content .= "# GEMVC Docker Compose Configuration - DEVELOPMENT ENVIRONMENT\n";
        $content .= "# ============================================================================\n";
        $content .= "#\n";
        $content .= "# WARNING: DEVELOPMENT ONLY. Not production-grade container security.\n";
        $content .= "# Database/Redis/admin ports bind to 127.0.0.1 by default.\n";
        $content .= "# Credentials are supplied via project .env variable interpolation.\n";
        $content .= "# Do not commit real secrets. Ensure .env is gitignored.\n";
        $content .= "#\n";
        $content .= "# ============================================================================\n\n";
        $content .= "services:\n";
        $content .= $this->generateWebserverService();
        foreach ($this->selectedServices as $serviceKey) {
            $content .= $this->generateServiceContent($serviceKey);
        }
        $content .= $this->generateVolumesContent();
        $content .= $this->generateNetworksContent();

        return $content;
    }

    private function generateWebserverService(): string
    {
        $serviceName = in_array($this->webserverType, ['apache', 'nginx', 'frankenphp'], true) ? 'web' : 'openswoole';
        $port = $this->webserverPort;
        $dependsOn = [];
        if (in_array('db', $this->selectedServices, true)) {
            $dependsOn[] = 'db';
        }
        if (in_array('redis', $this->selectedServices, true)) {
            $dependsOn[] = 'redis';
        }

        $dependsOnStr = $dependsOn === [] ? '' : "\n    depends_on:\n"
            . implode("\n", array_map(static fn (string $dep) => "      - {$dep}", $dependsOn));

        $environment = [];
        if (in_array('redis', $this->selectedServices, true)) {
            $environment = [
                'REDIS_HOST' => '"redis"',
                'REDIS_PORT' => '"6379"',
                'REDIS_PASSWORD' => '${REDIS_PASSWORD}',
                'REDIS_DATABASE' => '"0"',
                'REDIS_PREFIX' => '"gemvc:"',
                'REDIS_PERSISTENT' => '"true"',
                'REDIS_TIMEOUT' => '"0.0"',
                'REDIS_READ_TIMEOUT' => '"0.0"',
            ];
        }
        if ($this->webserverType === 'frankenphp') {
            $environment['SERVER_NAME'] = '":80"';
        }

        $envStr = $environment === [] ? '' : "\n    environment:\n"
            . implode("\n", array_map(
                static fn (string $key, string $value) => "      {$key}: {$value}",
                array_keys($environment),
                array_values($environment)
            ));

        // Application webserver remains host-accessible (existing contract).
        $portMapping = $this->webserverType === 'openswoole' ? "{$port}:{$port}" : "{$port}:80";
        $resourcesStr = "\n    cpus: {$this->cpuLimit}\n"
            . "    mem_limit: {$this->memoryLimit}\n"
            . "    mem_reservation: {$this->memoryLimit}";
        $volumeMount = $this->webserverType === 'frankenphp'
            ? '- ./:/app:delegated'
            : '- ./:/var/www/html:delegated';

        return <<<EOT
  {$serviceName}:
    build:
      context: .
      dockerfile: Dockerfile
    ports:
      - "{$portMapping}"
    volumes:
      {$volumeMount}
    restart: unless-stopped{$resourcesStr}
    networks:
      - backend-network{$dependsOnStr}{$envStr}

EOT;
    }

    private function generateServiceContent(string $serviceKey): string
    {
        $service = $this->getAvailableServices()[$serviceKey];
        $content = "\n  {$serviceKey}:\n";
        $content .= "    image: {$service['image']}\n";

        if ($serviceKey === 'db' && $this->databaseDriver === 'mysql') {
            $content .= "    mem_limit: 2g\n";
            $content .= "    mem_reservation: 1g\n";
            $content .= "    cpus: 2\n";
            $content .= "    command:\n";
            foreach ($this->getMySQLCommand() as $cmd) {
                $content .= "      - {$cmd}\n";
            }
        }

        if ($serviceKey === 'redis') {
            // Argv form avoids shell interpretation; Compose interpolates ${REDIS_PASSWORD} into the arg.
            $content .= "    command:\n";
            $content .= "      - redis-server\n";
            $content .= "      - --requirepass\n";
            $content .= "      - \${REDIS_PASSWORD}\n";
        }

        if (isset($service['ports'])) {
            $content .= "    ports:\n";
            foreach ($service['ports'] as $port) {
                $content .= "      - \"{$port}\"\n";
            }
        }

        if (isset($service['volumes'])) {
            $content .= "    volumes:\n";
            foreach ($service['volumes'] as $volume) {
                $content .= "      - {$volume}\n";
            }
        }

        if (isset($service['environment']) && $service['environment'] !== []) {
            $content .= "    environment:\n";
            foreach ($service['environment'] as $key => $value) {
                $content .= "      {$key}: \"{$value}\"\n";
            }
        }

        if (isset($service['depends_on'])) {
            $content .= "    depends_on:\n";
            foreach ($service['depends_on'] as $dep) {
                $content .= "      - {$dep}\n";
            }
        }

        $content .= "    networks:\n";
        $content .= "      - backend-network\n";

        return $content;
    }

    private function generateVolumesContent(): string
    {
        $volumes = [];
        if (in_array('db', $this->selectedServices, true)) {
            $volumes[] = $this->databaseDriver === 'postgres' ? 'postgres-data' : 'mysql-data';
        }
        if (in_array('redis', $this->selectedServices, true)) {
            $volumes[] = 'redis-data';
        }
        if ($volumes === []) {
            return '';
        }
        $content = "\nvolumes:\n";
        foreach ($volumes as $volume) {
            $content .= "  {$volume}:\n";
            $content .= "    driver: local\n";
        }

        return $content;
    }

    private function generateNetworksContent(): string
    {
        return <<<'EOT'

networks:
  backend-network:
    driver: bridge
EOT;
    }

    private function composeContainsForbiddenSecrets(string $content): bool
    {
        $passwordKeys = [
            'DB_PASSWORD',
            'MYSQL_ROOT_PASSWORD',
            'REDIS_PASSWORD',
            'PGADMIN_DEFAULT_PASSWORD',
        ];
        foreach ($passwordKeys as $key) {
            $secret = $this->runtimeSecrets[$key] ?? '';
            if ($secret !== '' && str_contains($content, $secret)) {
                return true;
            }
        }
        if (str_contains($content, 'rootpassword')) {
            return true;
        }

        return false;
    }

    private function displayDockerInstructions(): void
    {
        $boxShow = new \Gemvc\CLI\Commands\CliBoxShow();
        $lines = [
            'Docker Services Ready!',
            '',
            'Credentials are stored in .env (not printed here).',
            'Database/Redis/admin ports bind to 127.0.0.1.',
            '',
            'To start:',
            ' $ docker compose up -d --build',
            '',
            'To stop (volumes preserved):',
            ' $ docker compose down',
            '',
            'Service URLs:',
            ' • ' . ucfirst($this->webserverType) . ": http://localhost:{$this->webserverPort}",
        ];
        if (in_array('phpmyadmin', $this->selectedServices, true) || in_array('pgadmin', $this->selectedServices, true)) {
            $lines[] = ' • Admin UI: http://127.0.0.1:8080';
        }
        if (in_array('db', $this->selectedServices, true)) {
            $port = $this->databaseDriver === 'postgres' ? '5432' : '3306';
            $lines[] = ' • Database: 127.0.0.1:' . $port . ' (credentials from .env)';
        }
        if (in_array('redis', $this->selectedServices, true)) {
            $lines[] = ' • Redis: 127.0.0.1:6379 (REDIS_PASSWORD from .env)';
        }
        $boxShow->displayBox('Docker Services', $lines);
    }

    private function emitManualGuidance(): void
    {
        $this->info('Manual Docker setup: ensure .env credentials match Compose ${VAR} references, then run docker compose up -d --build from the project root.');
        $this->info('The installer will not remove volumes, containers, or networks.');
    }

    private function readStdinTrimmed(): ?string
    {
        return DockerInitSupport::readStdinLine();
    }

    /**
     * @return array<string>
     */
    public function getSelectedServices(): array
    {
        return $this->selectedServices;
    }

    /**
     * @param array<string> $services
     */
    public function setSelectedServices(array $services): void
    {
        $this->selectedServices = array_values(array_intersect(
            $services,
            array_keys($this->getAvailableServices())
        ));
    }
}
