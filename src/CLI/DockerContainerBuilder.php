<?php

declare(strict_types=1);

namespace Gemvc\CLI;
use Gemvc\CLI\CliColor;

use Gemvc\CLI\Command;
use Gemvc\CLI\Commands\CliBoxShow;
use Gemvc\CLI\InitComponents\InitFileOperations;

/**
 * Docker Container Builder
 *
 * Handles optional Docker container building with pre-flight checks.
 * Phase 7b: readiness-gated; never rewrites existing Compose; fail-closed env updates.
 *
 * Works for all webservers (OpenSwoole, Apache, Nginx, FrankenPHP)
 */
class DockerContainerBuilder extends Command
{
    private string $basePath;
    private bool $nonInteractive;
    private int $appPort;
    private string $webserverType;
    private ?string $customProjectName = null;
    private bool $forceNameSelection = false;
    /** F-80: must be explicitly armed by AbstractInit after ComposeInit readiness. */
    private bool $automationReady = false;
    /** Bound Compose path for this build attempt (F-85). */
    private ?string $boundComposeFile = null;
    private ?string $boundEnvFile = null;
    /** F-91: verified outcome of setInitialServerPort(); unset/failed must not arm automation. */
    private bool $serverPortConfigReady = false;
    /** @var array{compose_path: string, compose_sha256: string, env_sha256: string, expected: array<string, string>}|null */
    private ?array $validatedSnapshot = null;

    /**
     * Phase 7d: actual docker compose up attempt outcome (command completion, not health).
     *
     * @var array{status: string, reason: string|null}
     */
    private array $buildSessionOutcome = ['status' => 'not_attempted', 'reason' => null];

    // Default ports that need to be checked
    private const DEFAULT_PORTS = [
        'mysql' => 3306,
        'web' => 80,
        'phpmyadmin' => 8080
    ];

    public function __construct(string $basePath, bool $nonInteractive = false, int $appPort = 9501, string $webserverType = 'openswoole')
    {
        $this->basePath = $basePath;
        $this->nonInteractive = $nonInteractive;
        $this->appPort = $appPort;
        $this->webserverType = strtolower($webserverType);
    }

    /**
     * Arm (or disarm) Docker automation. Existence of Compose alone must never imply readiness.
     */
    public function requireAutomationReady(bool $ready): void
    {
        $this->automationReady = $ready;
        if (!$ready) {
            $this->boundComposeFile = null;
            $this->boundEnvFile = null;
            $this->serverPortConfigReady = false;
            $this->validatedSnapshot = null;
        }
    }

    /**
     * Installer may pass the ComposeInit readiness snapshot for F-90 revalidation.
     *
     * @param array{compose_path: string, compose_sha256: string, env_sha256: string, expected: array<string, string>}|null $snapshot
     */
    public function setValidatedSnapshot(?array $snapshot): void
    {
        $this->validatedSnapshot = $snapshot;
    }

    public function isServerPortConfigReady(): bool
    {
        return $this->serverPortConfigReady;
    }

    /**
     * Phase 7d: recorded build/start outcome for this offerContainerBuild() call.
     * A successful compose up exit means command completion only — not verified health.
     *
     * @return array{status: string, reason: string|null}
     */
    public function getDockerBuildSessionOutcome(): array
    {
        return $this->buildSessionOutcome;
    }

    /**
     * Required by Command abstract class
     */
    public function execute(): bool
    {
        $this->warning(
            'DockerContainerBuilder should not be executed directly. Use offerContainerBuild() instead.'
        );

        return false;
    }

    /**
     * Offer to build Docker containers with all checks (F-05 / F-40 / F-80 / F-85).
     *
     * @return void
     */
    public function offerContainerBuild(): void
    {
        $this->buildSessionOutcome = ['status' => 'not_attempted', 'reason' => null];

        if (!$this->automationReady) {
            // F-80: do not infer readiness from Compose file existence.
            $this->buildSessionOutcome = ['status' => 'skipped', 'reason' => 'automation_not_ready'];

            return;
        }

        if ($this->nonInteractive) {
            $this->info('Skipped Docker container build (non-interactive mode)');
            $this->buildSessionOutcome = ['status' => 'skipped', 'reason' => 'non_interactive'];

            return;
        }

        if (!$this->bindUniqueComposeContext()) {
            $this->warning('Docker build skipped: Compose selection is missing, ambiguous, or unsafe.');
            $this->automationReady = false;
            $this->buildSessionOutcome = ['status' => 'skipped', 'reason' => 'compose_context_unsafe'];

            return;
        }

        $this->displayBuildPrompt();

        $this->write("\nBuild Docker containers now? (y/N): ", CliColor::Blue);
        $choice = DockerInitSupport::readStdinLine();
        if ($choice === null) {
            $this->info('Docker container build skipped (no input)');
            $this->buildSessionOutcome = ['status' => 'skipped', 'reason' => 'eof'];

            return;
        }

        if (strtolower($choice) !== 'y') {
            $this->info('Docker container build skipped');
            $this->buildSessionOutcome = ['status' => 'skipped', 'reason' => 'user_decline'];

            return;
        }

        try {
            if (!DockerInitSupport::dockerAvailable()) {
                $this->warning('Docker is not available. Skipping container build.');
                $this->buildSessionOutcome = ['status' => 'failed', 'reason' => 'docker_unavailable'];

                return;
            }
            if (!DockerInitSupport::composeAvailable($this->basePath)) {
                $this->warning('Docker Compose is not available. Skipping container build.');
                $this->buildSessionOutcome = ['status' => 'failed', 'reason' => 'compose_unavailable'];

                return;
            }
            // Re-validate readiness immediately before Docker execution (F-80 / F-85 / F-90).
            if (!$this->revalidateBeforeDockerExecution()) {
                $this->warning('Docker readiness verification failed immediately before build; skipping.');
                $this->automationReady = false;
                $this->buildSessionOutcome = ['status' => 'failed', 'reason' => 'readiness_revalidation_failed'];

                return;
            }
            if (!$this->runPreFlightChecks()) {
                $this->warning('Docker pre-flight checks failed; skipping automatic build/start.');
                $this->info('Resolve conflicts manually, then run: docker compose -f <compose> --env-file .env up -d --build');
                $this->buildSessionOutcome = ['status' => 'failed', 'reason' => 'preflight_failed'];

                return;
            }
            $this->buildContainers();
        } catch (\Throwable $e) {
            $this->warning('Docker container build aborted: ' . $e->getMessage());
            $this->buildSessionOutcome = ['status' => 'failed', 'reason' => 'aborted'];
        }
    }

    /**
     * Bind the single Compose file + .env that will be used for all Docker invocations.
     */
    private function bindUniqueComposeContext(): bool
    {
        $envFile = $this->basePath . DIRECTORY_SEPARATOR . '.env';
        if (is_link($envFile) || !is_file($envFile)) {
            $this->boundComposeFile = null;
            $this->boundEnvFile = null;

            return false;
        }
        $envContent = file_get_contents($envFile);
        if ($envContent === false) {
            return false;
        }
        $resolved = DockerInitSupport::resolveUniqueComposeFile($this->basePath, $envContent);
        if (!$resolved['ok'] || !isset($resolved['path'])) {
            $this->boundComposeFile = null;
            $this->boundEnvFile = null;

            return false;
        }
        $this->boundComposeFile = $resolved['path'];
        $this->boundEnvFile = $envFile;

        return true;
    }

    /**
     * F-90: re-check Compose/env identity and compatibility before docker compose up.
     */
    private function revalidateBeforeDockerExecution(): bool
    {
        if (!$this->automationReady || !$this->serverPortConfigReady) {
            return false;
        }
        if (!$this->bindUniqueComposeContext() || $this->boundComposeFile === null || $this->boundEnvFile === null) {
            return false;
        }
        if ($this->validatedSnapshot === null) {
            return false;
        }
        if ($this->validatedSnapshot['compose_path'] !== $this->boundComposeFile) {
            return false;
        }
        if (!DockerInitSupport::verifyReadinessSnapshot($this->validatedSnapshot, $this->basePath)) {
            return false;
        }
        $env = DockerInitSupport::buildControlledComposeEnv($this->boundEnvFile);
        if (!$env['ok']) {
            return false;
        }

        return true;
    }

    /**
     * Display build prompt with information
     *
     * @return void
     */
    private function displayBuildPrompt(): void
    {
        $boxShow = new CliBoxShow();

        $portList = [3306, 8080, $this->appPort];
        if ($this->webserverType === 'apache' || $this->webserverType === 'nginx' || $this->webserverType === 'frankenphp') {
            $portList[] = 80;
        }
        $portListStr = implode(', ', $portList);
        $composeName = $this->boundComposeFile !== null ? basename($this->boundComposeFile) : 'compose file';

        $lines = [
            'Would you like to build and start your Docker containers now?',
            '',
            'This will:',
            '  • Check Docker Desktop status',
            "  • Verify port availability ({$portListStr})",
            "  • Use {$composeName} with project .env explicitly (-f / --env-file)",
            '  • Build and start containers with docker compose up -d --build',
            '',
            'Note: Existing Compose files are never rewritten. Port conflicts stop automation.',
        ];

        $boxShow->displayBox('Docker Container Build', $lines);
    }

    /**
     * Run pre-flight checks before building.
     *
     * @return bool true when it is safe to proceed with build/start
     */
    private function runPreFlightChecks(): bool
    {
        $this->info('Running pre-flight checks...');

        if (!$this->checkDockerDesktop()) {
            $this->warning('Docker Desktop is not running. Please start Docker Desktop and try again.');

            return false;
        }

        $portsToCheck = [
            self::DEFAULT_PORTS['mysql'],
            self::DEFAULT_PORTS['phpmyadmin'],
            $this->appPort,
        ];
        if (in_array($this->webserverType, ['apache', 'nginx', 'frankenphp'], true)
            && !in_array(80, $portsToCheck, true)) {
            $portsToCheck[] = 80;
        }

        $blockedPorts = $this->checkPorts($portsToCheck);
        if ($blockedPorts !== []) {
            // F-83: never rewrite Compose ports; never stop unrelated containers.
            $this->reportPortConflictsAndStop($blockedPorts);

            return false;
        }

        if (!$this->checkExistingContainers()) {
            return false;
        }

        $this->info('✓ All pre-flight checks passed');

        return true;
    }

    /**
     * @param array<array{port: int, container: string|null, suggested: int}> $blockedPorts
     */
    private function reportPortConflictsAndStop(array $blockedPorts): void
    {
        $boxShow = new CliBoxShow();
        $lines = [
            'Port conflicts detected. Automatic Docker build/start is skipped.',
            'Existing Compose files will not be rewritten. Unrelated containers will not be stopped.',
            '',
        ];
        foreach ($blockedPorts as $portInfo) {
            $port = $portInfo['port'];
            $container = $portInfo['container'];
            $suggested = $portInfo['suggested'];
            $portName = $this->getPortName($port);
            if ($container !== null) {
                $lines[] = "  • Port {$port} ({$portName}) is used by: {$container}";
            } else {
                $lines[] = "  • Port {$port} ({$portName}) is in use by a system process";
            }
            $lines[] = "    Manual alternative suggestion: {$suggested}";
            $lines[] = '';
        }
        $lines[] = 'Resolve conflicts manually, then run from the project root:';
        $lines[] = '  docker compose -f <compose> --env-file .env up -d --build';
        $boxShow->displayWarningBox('Port Conflicts', $lines);

        $containers = [];
        foreach ($blockedPorts as $portInfo) {
            if ($portInfo['container'] !== null) {
                $containers[] = $portInfo['container'];
            }
        }
        if ($containers !== []) {
            // Hard policy: refuse stop/remove (throws). Caller treats this as a soft skip.
            $this->stopContainers(array_values(array_unique($containers)));
        }
    }

    /**
     * Check if Docker Desktop is running
     *
     * @return bool
     */
    private function checkDockerDesktop(): bool
    {
        $this->info('Checking Docker Desktop status...');
        if (DockerInitSupport::dockerAvailable()) {
            $this->info('✓ Docker Desktop is running');

            return true;
        }
        $this->warning('✗ Docker Desktop is not running or not accessible');
        $this->info('Please start Docker Desktop and ensure it is fully loaded.');

        return false;
    }

    /**
     * Check if ports are available
     *
     * @param array<int> $ports
     * @return array<array{port: int, container: string|null, suggested: int}> List of blocked ports with container info
     */
    private function checkPorts(array $ports): array
    {
        $this->info('Checking port availability...');
        $blockedPorts = [];

        foreach ($ports as $port) {
            $portInfo = $this->checkPortWithContainer($port);
            if ($portInfo !== null) {
                $blockedPorts[] = $portInfo;
                $containerInfo = $portInfo['container'] ? " (used by: {$portInfo['container']})" : '';
                $this->warning("Port {$port} is already in use{$containerInfo}");
            } else {
                $this->info("✓ Port {$port} is available");
            }
        }

        return $blockedPorts;
    }

    /**
     * Check port and return container using it (argv-based docker ps; no shell interpolation of secrets).
     *
     * @return array{port: int, container: string|null, suggested: int}|null
     */
    private function checkPortWithContainer(int $port): ?array
    {
        $nullDevice = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['file', $nullDevice, 'w'],
        ];
        $proc = @proc_open(
            ['docker', 'ps', '--format', '{{.Names}}|{{.Ports}}'],
            $descriptors,
            $pipes,
            $this->basePath,
            null,
            ['bypass_shell' => true]
        );
        if (is_resource($proc)) {
            if (isset($pipes[0]) && is_resource($pipes[0])) {
                fclose($pipes[0]);
            }
            $output = '';
            if (isset($pipes[1]) && is_resource($pipes[1])) {
                $output = (string) stream_get_contents($pipes[1]);
                fclose($pipes[1]);
            }
            $code = proc_close($proc);
            if ($code === 0) {
                foreach (preg_split('/\r\n|\r|\n/', $output) ?: [] as $line) {
                    $line = trim($line);
                    if ($line === '') {
                        continue;
                    }
                    $parts = explode('|', $line, 2);
                    if (count($parts) !== 2) {
                        continue;
                    }
                    $containerName = trim($parts[0]);
                    $portsInfo = $parts[1];
                    if (preg_match('/:' . preg_quote((string) $port, '/') . '->|:' . preg_quote((string) $port, '/') . '\/|' . preg_quote((string) $port, '/') . '\/tcp/', $portsInfo) === 1) {
                        return [
                            'port' => $port,
                            'container' => $containerName,
                            'suggested' => $this->suggestAlternativePort($port),
                        ];
                    }
                }
            }
        }

        $systemPortInUse = false;
        if (DIRECTORY_SEPARATOR === '\\') {
            $descriptors = [
                0 => ['pipe', 'r'],
                1 => ['pipe', 'w'],
                2 => ['file', $nullDevice, 'w'],
            ];
            $proc = @proc_open(
                ['cmd', '/c', 'netstat', '-ano'],
                $descriptors,
                $pipes,
                $this->basePath,
                null,
                ['bypass_shell' => true]
            );
            if (is_resource($proc)) {
                if (isset($pipes[0]) && is_resource($pipes[0])) {
                    fclose($pipes[0]);
                }
                $out = '';
                if (isset($pipes[1]) && is_resource($pipes[1])) {
                    $out = (string) stream_get_contents($pipes[1]);
                    fclose($pipes[1]);
                }
                proc_close($proc);
                $systemPortInUse = str_contains($out, ':' . $port);
            }
        } else {
            $descriptors = [
                0 => ['pipe', 'r'],
                1 => ['pipe', 'w'],
                2 => ['file', $nullDevice, 'w'],
            ];
            $proc = @proc_open(
                ['lsof', '-i', ':' . $port],
                $descriptors,
                $pipes,
                $this->basePath,
                null,
                ['bypass_shell' => true]
            );
            if (is_resource($proc)) {
                if (isset($pipes[0]) && is_resource($pipes[0])) {
                    fclose($pipes[0]);
                }
                $out = '';
                if (isset($pipes[1]) && is_resource($pipes[1])) {
                    $out = (string) stream_get_contents($pipes[1]);
                    fclose($pipes[1]);
                }
                $code = proc_close($proc);
                $systemPortInUse = $code === 0 && trim($out) !== '';
            }
        }

        if ($systemPortInUse) {
            return [
                'port' => $port,
                'container' => null,
                'suggested' => $this->suggestAlternativePort($port),
            ];
        }

        return null;
    }

    /**
     * Refuse automatic container stop/remove during init (F-36 / F-83).
     *
     * @param array<string> $containerNames
     * @return void
     */
    private function stopContainers(array $containerNames): void
    {
        $this->warning('Conflicting containers detected; refusing automatic stop/remove during gemvc init:');
        foreach ($containerNames as $containerName) {
            $this->warning('  - ' . $containerName);
        }
        $this->info('Resolve port/container conflicts manually, then retry with an explicit compose file.');
        throw new \RuntimeException('Docker build blocked by existing container conflicts');
    }

    /**
     * Suggest an alternative port (advisory only; never applied automatically).
     */
    private function suggestAlternativePort(int $port): int
    {
        for ($i = 1; $i <= 10; $i++) {
            $suggested = $port + $i;
            if ($this->checkPortWithContainer($suggested) === null) {
                return $suggested;
            }
        }

        return $port + 100;
    }

    private function getPortName(int $port): string
    {
        $portNames = [
            3306 => 'MySQL',
            80 => 'Web Server',
            8080 => 'phpMyAdmin',
        ];

        if ($port === $this->appPort) {
            return match ($this->webserverType) {
                'openswoole' => 'OpenSwoole',
                'apache' => 'Apache',
                'nginx' => 'Nginx',
                'frankenphp' => 'FrankenPHP',
                default => 'Application Server',
            };
        }

        return $portNames[$port] ?? 'Application';
    }

    /**
     * Check for existing containers/images. Does not rewrite Compose.
     *
     * @return bool false when conflicts block automation
     */
    private function checkExistingContainers(): bool
    {
        $this->info('Checking for existing containers and images...');
        if ($this->boundComposeFile === null || !is_file($this->boundComposeFile)) {
            $this->warning('Compose file unavailable during conflict check.');

            return false;
        }
        $content = file_get_contents($this->boundComposeFile);
        if ($content === false) {
            $this->warning('Could not read Compose file');

            return false;
        }

        $defaultProjectName = strtolower(str_replace([' ', '_'], ['', '-'], basename($this->basePath)));
        $existingContainers = $this->listDockerNames(['docker', 'ps', '-a', '--format', '{{.Names}}'], $defaultProjectName . '-');
        $existingImages = [];
        $appServiceName = $this->getAppServiceName($content);
        if ($appServiceName !== null && preg_match('/^\s*' . preg_quote($appServiceName, '/') . ':\s*$/m', $content) === 1) {
            $existingImages = $this->listDockerNames(
                ['docker', 'images', '--format', '{{.Repository}}:{{.Tag}}'],
                $defaultProjectName
            );
        }

        if ($existingContainers !== [] || $existingImages !== [] || $this->forceNameSelection) {
            return $this->handleContainerAndImageConflicts($existingContainers, $existingImages, $defaultProjectName);
        }

        $this->info('✓ No conflicting containers or images found');

        return true;
    }

    /**
     * @param list<string> $command
     * @return list<string>
     */
    private function listDockerNames(array $command, string $needle): array
    {
        $nullDevice = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['file', $nullDevice, 'w'],
        ];
        $proc = @proc_open($command, $descriptors, $pipes, $this->basePath, null, ['bypass_shell' => true]);
        if (!is_resource($proc)) {
            return [];
        }
        if (isset($pipes[0]) && is_resource($pipes[0])) {
            fclose($pipes[0]);
        }
        $output = '';
        if (isset($pipes[1]) && is_resource($pipes[1])) {
            $output = (string) stream_get_contents($pipes[1]);
            fclose($pipes[1]);
        }
        $code = proc_close($proc);
        if ($code !== 0) {
            return [];
        }
        $found = [];
        foreach (preg_split('/\r\n|\r|\n/', $output) ?: [] as $line) {
            $name = trim($line);
            if ($name !== '' && $name !== '<none>:<none>' && str_contains($name, $needle)) {
                $found[] = $name;
            }
        }

        return $found;
    }

    private function getAppServiceName(string $content): ?string
    {
        $possibleNames = in_array($this->webserverType, ['apache', 'nginx', 'frankenphp'], true)
            ? ['web', 'nginx', 'apache', 'frankenphp', 'app']
            : ['openswoole', 'web', 'app'];

        foreach ($possibleNames as $name) {
            if (preg_match('/^\s*' . preg_quote($name, '/') . ':\s*$/m', $content) === 1) {
                return $name;
            }
        }

        return null;
    }

    /**
     * Ask for custom COMPOSE_PROJECT_NAME only. Never rewrite Compose image names (F-83).
     *
     * @param array<string> $containerNames
     * @param array<string> $imageNames
     */
    private function handleContainerAndImageConflicts(array $containerNames, array $imageNames, string $defaultProjectName): bool
    {
        $boxShow = new CliBoxShow();

        if ($this->forceNameSelection && $containerNames === [] && $imageNames === []) {
            $lines = [
                'Custom Container Name Selection',
                '',
                'You chose to use a different container/project name.',
                '',
                "Current Project Name: {$defaultProjectName}",
                '',
                'Please provide a custom project name:',
            ];
            $boxShow->displayBox('Container Name Selection', $lines);
        } else {
            $lines = ['Conflicts Detected:', ''];
            if ($containerNames !== []) {
                $lines[] = 'Running/Existing Containers:';
                foreach ($containerNames as $containerName) {
                    $lines[] = "  • {$containerName}";
                }
                $lines[] = '';
            }
            if ($imageNames !== []) {
                $lines[] = 'Existing Images:';
                foreach ($imageNames as $imageName) {
                    $lines[] = "  • {$imageName}";
                }
                $lines[] = '';
            }
            $lines[] = "Current Project Name: {$defaultProjectName}";
            $lines[] = '';
            $lines[] = 'Compose files will not be rewritten. You may set COMPOSE_PROJECT_NAME in .env,';
            $lines[] = 'or cancel and resolve conflicts manually.';
            $boxShow->displayWarningBox('Container & Image Conflicts', $lines);
        }

        $this->write("\nEnter custom project name for containers [{$defaultProjectName}] (or N to cancel): ", CliColor::Blue);
        $projectNameInput = DockerInitSupport::readStdinLine();
        if ($projectNameInput === null) {
            $this->info('Docker build skipped (no input)');

            return false;
        }
        if (strtolower($projectNameInput) === 'n') {
            $this->info('Docker build cancelled due to container/image conflicts.');

            return false;
        }

        if ($projectNameInput !== '') {
            $sanitized = preg_replace('/[^a-z0-9_-]/', '', strtolower($projectNameInput));
            $projectNameInput = is_string($sanitized) ? $sanitized : '';
            if ($projectNameInput === '') {
                $this->warning("Invalid project name, using default: {$defaultProjectName}");
                $this->customProjectName = $defaultProjectName;
            } else {
                $this->customProjectName = $projectNameInput;
                $this->info("Using custom project name: {$this->customProjectName}");
            }
        } else {
            $this->customProjectName = $defaultProjectName;
        }

        // F-84: required env update failure blocks build.
        if (!$this->updateEnvFile()) {
            $this->warning('COMPOSE_PROJECT_NAME reconciliation failed; Docker build blocked.');

            return false;
        }

        return true;
    }

    /**
     * Update .env with COMPOSE_PROJECT_NAME (append-only / preserve existing).
     *
     * @return bool false on skipped/failed write when a change was required
     */
    private function updateEnvFile(): bool
    {
        $envFile = $this->basePath . '/.env';
        if ($this->customProjectName === null || $this->customProjectName === '') {
            return true;
        }
        $result = DockerInitSupport::reconcileEnvAppendMissing(
            $envFile,
            ['COMPOSE_PROJECT_NAME' => $this->customProjectName],
            []
        );
        if (!$result['ok']) {
            $this->warning('Skipped COMPOSE_PROJECT_NAME update: ' . ($result['reason'] ?? 'unsafe .env'));

            return false;
        }
        if (!$result['changed']) {
            $effective = $result['effective']['COMPOSE_PROJECT_NAME'] ?? '';
            if (trim((string) $effective) === '') {
                return false;
            }

            return true;
        }
        $files = new InitFileOperations(
            $this->nonInteractive,
            fn (string $m) => $this->info($m),
            fn (string $m) => $this->warning($m),
            $this->basePath
        );
        $status = DockerInitSupport::writeEnvContent($files, $envFile, $result['content']);
        if ($status === InitFileOperations::FAILED || $status === InitFileOperations::SKIPPED) {
            $this->warning('Failed to update COMPOSE_PROJECT_NAME in .env');

            return false;
        }
        $parsed = DockerInitSupport::parseEnvFile($envFile);
        if ($parsed === null || trim((string) ($parsed['COMPOSE_PROJECT_NAME'] ?? '')) === '') {
            $this->warning('Post-write COMPOSE_PROJECT_NAME verification failed.');

            return false;
        }
        $this->info('Updated .env with COMPOSE_PROJECT_NAME (no secrets printed).');

        return true;
    }

    /**
     * Set initial APP_ENV_PUBLIC_SERVER_PORT and APP_ENV_API_DEFAULT_SUB_URL (F-91 / F-92).
     * Outcome is exposed via isServerPortConfigReady(); failed/unset must not arm automation.
     */
    public function setInitialServerPort(): void
    {
        $this->serverPortConfigReady = false;

        if (!$this->automationReady) {
            return;
        }

        $envFile = $this->basePath . '/.env';
        if (is_link($envFile) || !is_file($envFile)) {
            return;
        }

        if (!$this->bindUniqueComposeContext() || $this->boundComposeFile === null) {
            $this->warning('Cannot reconcile APP_ENV_* without a unique Compose file.');

            return;
        }

        $publicPort = $this->resolveApplicationPublicPort($this->boundComposeFile);
        if ($publicPort === null) {
            $this->warning('Could not determine application public port from the app Compose service; skipping Docker automation.');

            return;
        }

        $apiSubUrl = ($this->webserverType === 'swoole' || $this->webserverType === 'openswoole') ? '' : 'api';

        $result = DockerInitSupport::reconcileEnvAppendMissing(
            $envFile,
            [
                'APP_ENV_PUBLIC_SERVER_PORT' => (string) $publicPort,
                'APP_ENV_API_DEFAULT_SUB_URL' => $apiSubUrl,
            ],
            [],
            false,
            ['APP_ENV_PUBLIC_SERVER_PORT', 'APP_ENV_API_DEFAULT_SUB_URL']
        );
        if (!$result['ok']) {
            $this->warning('Skipped Docker port env reconciliation: ' . ($result['reason'] ?? 'unsafe .env'));

            return;
        }
        if ($result['changed']) {
            $files = new InitFileOperations(
                $this->nonInteractive,
                fn (string $m) => $this->info($m),
                fn (string $m) => $this->warning($m),
                $this->basePath
            );
            $status = DockerInitSupport::writeEnvContent($files, $envFile, $result['content']);
            if ($status === InitFileOperations::FAILED || $status === InitFileOperations::SKIPPED) {
                $this->warning('Failed to reconcile Docker-related APP_ENV_* keys in .env');

                return;
            }
        }

        if (!$this->verifyExactApplicationPortSettings($envFile, $publicPort, $apiSubUrl)) {
            $this->warning('APP_ENV_* values are incompatible with the generated Compose application service; preserving .env and skipping automation.');

            return;
        }

        if ($this->validatedSnapshot !== null && $this->boundComposeFile !== null) {
            $expected = $this->validatedSnapshot['expected'];
            $expected['APP_ENV_PUBLIC_SERVER_PORT'] = (string) $publicPort;
            $expected['APP_ENV_API_DEFAULT_SUB_URL'] = $apiSubUrl;
            $refreshed = DockerInitSupport::buildReadinessSnapshot(
                $this->boundComposeFile,
                $envFile,
                $expected
            );
            if ($refreshed === null) {
                return;
            }
            $this->validatedSnapshot = $refreshed;
        }

        $this->serverPortConfigReady = true;
    }

    /**
     * Resolve host port from the application service only (never unrelated service blocks).
     */
    private function resolveApplicationPublicPort(string $composePath): ?int
    {
        $composeContent = file_get_contents($composePath);
        if ($composeContent === false) {
            return null;
        }
        $appServiceName = $this->getAppServiceName($composeContent);
        if ($appServiceName === null) {
            return null;
        }
        $block = $this->extractTopLevelServiceBlock($composeContent, $appServiceName);
        if ($block === null) {
            return null;
        }
        if (preg_match('/^\s*ports:\s*$/m', $block) !== 1) {
            return null;
        }
        if (preg_match('/^\s*-\s*["\']?(?:\d+\.\d+\.\d+\.\d+:)?(\d+):(\d+)["\']?\s*$/m', $block, $portMatches) !== 1) {
            return null;
        }
        $port = (int) $portMatches[1];
        if ($port < 1 || $port > 65535) {
            return null;
        }

        return $port;
    }

    /**
     * Extract a Compose service body for a top-level `services:` child (2-space indent).
     */
    private function extractTopLevelServiceBlock(string $composeContent, string $serviceName): ?string
    {
        $lines = preg_split('/\r\n|\n|\r/', $composeContent);
        if ($lines === false) {
            return null;
        }
        $start = null;
        foreach ($lines as $idx => $line) {
            if (preg_match('/^  ' . preg_quote($serviceName, '/') . ':\s*$/', $line) === 1) {
                $start = $idx + 1;
                break;
            }
        }
        if ($start === null) {
            return null;
        }
        $body = [];
        for ($i = $start, $n = count($lines); $i < $n; $i++) {
            $line = $lines[$i];
            if ($line === '') {
                $body[] = $line;
                continue;
            }
            // Next top-level services child or top-level key (volumes/networks).
            if (preg_match('/^  [A-Za-z0-9_-]+:\s*$/', $line) === 1 || preg_match('/^[A-Za-z0-9_-]+:\s*$/', $line) === 1) {
                break;
            }
            if (preg_match('/^    /', $line) !== 1 && preg_match('/^\t/', $line) !== 1) {
                break;
            }
            $body[] = $line;
        }

        return $body === [] ? null : implode("\n", $body);
    }

    private function verifyExactApplicationPortSettings(string $envFile, int $publicPort, string $apiSubUrl): bool
    {
        $parsed = DockerInitSupport::parseEnvFile($envFile);
        if ($parsed === null) {
            return false;
        }
        if (!array_key_exists('APP_ENV_PUBLIC_SERVER_PORT', $parsed)) {
            return false;
        }
        $portRaw = trim((string) $parsed['APP_ENV_PUBLIC_SERVER_PORT']);
        if ($portRaw === '' || preg_match('/^\d+$/', $portRaw) !== 1) {
            return false;
        }
        $portVal = (int) $portRaw;
        if ($portVal < 1 || $portVal > 65535 || $portVal !== $publicPort) {
            return false;
        }
        if (!array_key_exists('APP_ENV_API_DEFAULT_SUB_URL', $parsed)) {
            return false;
        }
        if ((string) $parsed['APP_ENV_API_DEFAULT_SUB_URL'] !== $apiSubUrl) {
            return false;
        }

        return true;
    }

    /**
     * Build and start Docker containers using the bound Compose file (F-85).
     *
     * @return void
     */
    private function buildContainers(): void
    {
        if ($this->boundComposeFile === null || $this->boundEnvFile === null) {
            $this->warning('Docker build blocked: Compose context was not bound.');
            $this->buildSessionOutcome = ['status' => 'failed', 'reason' => 'compose_context_unbound'];

            return;
        }

        $this->info('Building Docker containers...');
        $controlled = DockerInitSupport::buildControlledComposeEnv($this->boundEnvFile);
        if (!$controlled['ok'] || !isset($controlled['env'])) {
            $this->warning('Docker build blocked: controlled Compose environment could not be established.');
            $this->buildSessionOutcome = ['status' => 'failed', 'reason' => 'controlled_env_failed'];

            return;
        }
        $argv = DockerInitSupport::composeArgv(
            $this->boundComposeFile,
            $this->boundEnvFile,
            ['up', '-d', '--build']
        );
        $returnCode = DockerInitSupport::runArgvProcess($argv, $this->basePath, $controlled['env']);

        if ($returnCode === 0) {
            // Exit 0 = compose up command completed; not a verified health claim.
            $this->info('Docker containers built and started successfully.');
            $this->info('Note: compose up exit 0 confirms command completion, not application health.');
            $this->displayContainerStatus();
            $this->buildSessionOutcome = ['status' => 'completed', 'reason' => 'compose_up_exit_0'];

            return;
        }

        $this->warning('Failed to build Docker containers (exit ' . $returnCode . ').');
        $this->info('Docker diagnostics were not echoed to avoid leaking sensitive configuration.');
        $this->info('Retry manually from the project root with the same Compose file and .env.');
        $this->buildSessionOutcome = ['status' => 'failed', 'reason' => 'compose_up_exit_' . $returnCode];
    }

    /**
     * Display container status after build (same Compose binding).
     *
     * @return void
     */
    private function displayContainerStatus(): void
    {
        if ($this->boundComposeFile === null || $this->boundEnvFile === null) {
            return;
        }
        $this->info('Checking container status...');
        $controlled = DockerInitSupport::buildControlledComposeEnv($this->boundEnvFile);
        if (!$controlled['ok'] || !isset($controlled['env'])) {
            $this->warning('Could not query container status (controlled env unavailable).');

            return;
        }
        $argv = DockerInitSupport::composeArgv(
            $this->boundComposeFile,
            $this->boundEnvFile,
            ['ps']
        );
        $returnCode = DockerInitSupport::runArgvProcess($argv, $this->basePath, $controlled['env']);
        if ($returnCode !== 0) {
            $this->warning('Could not query container status (exit ' . $returnCode . ').');
        }
    }
}
