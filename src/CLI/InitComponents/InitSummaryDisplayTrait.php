<?php

declare(strict_types=1);

namespace Gemvc\CLI\InitComponents;

use Gemvc\CLI\CliColor;
use Gemvc\CLI\Commands\CliBoxShow;

/**
 * Post-initialization instructions, optional tools, port parsing, and success summary display
 * extracted from {@see \Gemvc\CLI\AbstractInit} to follow Single Responsibility Principle.
 */
trait InitSummaryDisplayTrait
{
    /**
     * Display next steps and webserver-specific instructions
     *
     * @return void
     */
    protected function displayNextSteps(): void
    {
        $boxShow = new CliBoxShow();

        $webserverType = ucfirst($this->getWebserverType());

        $lines = [
            "✓ {$webserverType} Project Ready!",
            " $ php bin/gemvc",
            "   # PSR-4 autoload configured and ready to use",
            "",
            "Optional - Development Environment:",
            " $ composer update",
            "   # Only if you want to install additional dev dependencies",
        ];

        $boxShow->displayBox("Next Steps", $lines);

        // Display webserver-specific instructions
        $this->displayWebserverSpecificInstructions();
    }

    /**
     * Display webserver-specific instructions (Template Method)
     *
     * @return void
     */
    protected function displayWebserverSpecificInstructions(): void
    {
        $boxShow = new CliBoxShow();
        $webserverType = $this->getWebserverType();
        $port = $this->getDefaultPort();
        $startCommand = $this->getStartCommand();

        $lines = [
            "{$webserverType} Specific Instructions:",
            "",
            "Start {$webserverType} Server:",
            " $ {$startCommand}",
            "   # Starts {$webserverType} server on http://localhost:{$port}",
            "",
            "With Docker:",
            " $ docker compose up -d --build",
            "   # Builds and runs {$webserverType} in container",
        ];

        // Add webserver-specific additional instructions
        $additionalInstructions = $this->getAdditionalInstructions();
        if (!empty($additionalInstructions)) {
            $lines[] = "";
            $lines = array_merge($lines, $additionalInstructions);
        }

        // Add common instructions
        $lines = array_merge($lines, [
            "",
            "Server Configuration:",
            " • Server runs on port {$port} by default",
            " • Configure in .env file",
            "",
            "Useful Commands:",
            " • Check server status: curl http://localhost:{$port}",
            " • Stop server: Ctrl+C",
        ]);

        $boxShow->displayBox("{$webserverType} Instructions", $lines);
    }

    /**
     * Offer optional tools installation (PHPStan, PHPUnit, Pest)
     *
     * @return void
     */
    protected function offerOptionalTools(): void
    {
        if (!class_exists(\Gemvc\CLI\Commands\OptionalToolsInstaller::class)) {
            $this->recordOptionalOperation('optional_tools', 'skipped', 'cli_dev_not_installed');

            return;
        }
        $toolsInstaller = new \Gemvc\CLI\Commands\OptionalToolsInstaller($this->basePath, $this->packagePath, $this->nonInteractive);
        $toolsInstaller->offerOptionalTools();
        $this->captureOptionalToolsOutcomes($toolsInstaller);
    }

    /**
     * Consume cli-dev F-96 getter when available; otherwise mark unconfirmed (released 1.3.0).
     * F-102: validate statuses/reasons; never fail mandatory init if the getter throws.
     */
    private function captureOptionalToolsOutcomes(object $toolsInstaller): void
    {
        if (!is_callable([$toolsInstaller, 'getOptionalToolsSessionOutcomes'])) {
            $this->recordOptionalOperation(
                'optional_tools',
                'unconfirmed',
                'outcome_api_unavailable_requires_cli_dev_with_f96'
            );

            return;
        }

        try {
            /** @var mixed $raw */
            $raw = $toolsInstaller->getOptionalToolsSessionOutcomes();
        } catch (\Throwable $e) {
            $this->warning('Optional tools outcome reporting failed; mandatory installation is unaffected.');
            $this->recordOptionalOperation('optional_tools', 'unconfirmed', 'outcome_api_threw');

            return;
        }

        if (!is_array($raw)) {
            $this->recordOptionalOperation('optional_tools', 'unconfirmed', 'outcome_api_invalid');

            return;
        }

        $perTool = [];
        foreach (['phpstan', 'phpunit', 'pest'] as $tool) {
            $entry = $raw[$tool] ?? null;
            if (!is_array($entry)) {
                $status = 'unconfirmed';
                $reason = 'missing_tool_outcome';
            } else {
                $status = $this->normalizeCapturedToolStatus($entry['status'] ?? null);
                $reason = $this->sanitizeCapturedToolReason(
                    isset($entry['reason']) && is_string($entry['reason']) ? $entry['reason'] : null
                );
                if (($entry['status'] ?? null) !== $status && $status === 'unconfirmed'
                    && !in_array($entry['status'] ?? null, [null, ''], true)
                ) {
                    $reason = 'unsupported_status';
                }
            }
            $this->recordOptionalOperation('optional_tools.' . $tool, $status, $reason);
            $perTool[$tool] = $status;
        }
        $this->recordOptionalOperation(
            'optional_tools',
            $this->aggregateOptionalToolStatuses($perTool),
            'aggregated_from_tools'
        );
    }

    /**
     * @return 'not_attempted'|'skipped'|'completed'|'partial'|'failed'|'unconfirmed'
     */
    private function normalizeCapturedToolStatus(mixed $status): string
    {
        if (!is_string($status)) {
            return 'unconfirmed';
        }

        return match ($status) {
            'not_attempted', 'skipped', 'completed', 'partial', 'failed', 'unconfirmed' => $status,
            default => 'unconfirmed',
        };
    }

    private function sanitizeCapturedToolReason(?string $reason): ?string
    {
        if ($reason === null || $reason === '') {
            return null;
        }
        if (preg_match('/^[a-z0-9_]{1,64}$/', $reason) !== 1) {
            return 'details_omitted';
        }

        return $reason;
    }

    /**
     * F-99: aggregate from requested/attempted tools; skipped/not_attempted are neutral declines/unselected.
     *
     * @param array<string, string> $perTool tool => status
     * @return 'not_attempted'|'skipped'|'completed'|'partial'|'failed'|'unconfirmed'
     */
    private function aggregateOptionalToolStatuses(array $perTool): string
    {
        $attempted = [];
        $declined = 0;
        $seen = 0;
        foreach ($perTool as $status) {
            $seen++;
            if ($status === 'not_attempted') {
                continue;
            }
            if ($status === 'skipped') {
                $declined++;
                continue;
            }
            $attempted[] = $status;
        }

        if ($attempted === []) {
            return $declined > 0 ? 'skipped' : 'not_attempted';
        }

        $hasUnconfirmed = in_array('unconfirmed', $attempted, true);
        $hasCompleted = in_array('completed', $attempted, true);
        $hasPartial = in_array('partial', $attempted, true);
        $hasFailed = in_array('failed', $attempted, true);

        if ($hasUnconfirmed) {
            // Unconfirmed never implies success.
            if ($hasCompleted || $hasPartial || $hasFailed) {
                return 'partial';
            }

            return 'unconfirmed';
        }

        if ($hasCompleted && !$hasPartial && !$hasFailed) {
            return 'completed';
        }
        if ($hasFailed && !$hasCompleted && !$hasPartial) {
            return 'failed';
        }

        return 'partial';
    }

    /**
     * Offer to build Docker containers with pre-flight checks (F-80 / F-93).
     * Reuses the validated DockerContainerBuilder from offerDockerServices().
     *
     * @return void
     */
    protected function offerContainerBuild(): void
    {
        if (!$this->dockerAutomationReady || $this->dockerContainerBuilder === null) {
            // Do not infer readiness from Compose file existence or a fresh builder.
            if (!isset($this->optionalOperationOutcomes['docker_build'])) {
                $this->recordOptionalOperation('docker_build', 'skipped', 'automation_not_ready');
            }

            return;
        }

        $this->dockerContainerBuilder->offerContainerBuild();
        $this->recordOptionalOperation(
            'docker_build',
            $this->dockerContainerBuilder->getDockerBuildSessionOutcome()
        );
    }

    /**
     * Display success graphic
     *
     * @return void
     */
    protected function displaySuccessGraphic(): void
    {
        $webserverType = strtoupper($this->getWebserverType());
        $serverPort = $this->getServerPort();
        $outcomes = $this->optionalOperationOutcomes;
        $dockerConfig = $outcomes['docker_config']['status'] ?? 'not_attempted';
        $dockerBuild = $outcomes['docker_build']['status'] ?? 'not_attempted';
        $composeConfigured = $dockerConfig === 'completed';

        $boxShow = new CliBoxShow();

        $lines = [
            "GEMVC {$webserverType} mandatory installation succeeded.",
            "",
            "Server: http://localhost:{$serverPort}",
            "",
            "Optional operations:",
        ];

        $lines[] = '  • Local CLI wrapper: ' . $this->formatOptionalOutcomeLine($outcomes['local_wrapper'] ?? null);
        $lines[] = '  • Global CLI command: ' . $this->formatOptionalOutcomeLine($outcomes['global_cli'] ?? null);
        $lines[] = '  • Docker configuration: ' . $this->formatOptionalOutcomeLine($outcomes['docker_config'] ?? null);
        $lines[] = '  • Docker build/start: ' . $this->formatOptionalOutcomeLine($outcomes['docker_build'] ?? null);
        $lines[] = '  • Optional developer tools: ' . $this->formatOptionalOutcomeLine($outcomes['optional_tools'] ?? null);

        foreach (['phpstan', 'phpunit', 'pest'] as $tool) {
            $key = 'optional_tools.' . $tool;
            if (isset($outcomes[$key])) {
                $lines[] = '      - ' . $tool . ': ' . $this->formatOptionalOutcomeLine($outcomes[$key]);
            }
        }

        $lines[] = '';

        if ($composeConfigured) {
            $actualPorts = $this->readActualPortsFromDockerCompose();
            if ($dockerBuild === 'completed') {
                $lines[] = 'Docker compose up completed (command exit 0; not a health claim).';
            } else {
                $lines[] = 'Docker Compose file was configured; containers were not verified running.';
                $lines[] = 'Manual: docker compose up -d --build';
            }
            $lines[] = '';
            $lines[] = 'Configured Server Ports:';
            $lines[] = "   • Application Server: {$serverPort}";

            if ($this->databaseDriver === 'postgres') {
                $dbPort = $actualPorts['db'] ?? 5432;
                $adminPort = $actualPorts['pgadmin'] ?? 8080;
                $lines[] = "   • PostgreSQL Database: {$dbPort}";
                $lines[] = "   • pgAdmin: {$adminPort}";
            } elseif ($this->databaseDriver === 'mysql') {
                $dbPort = $actualPorts['db'] ?? 3306;
                $adminPort = $actualPorts['phpmyadmin'] ?? 8080;
                $lines[] = "   • MySQL Database: {$dbPort}";
                $lines[] = "   • phpMyAdmin: {$adminPort}";
            }
        } elseif ($dockerConfig === 'partial') {
            $lines[] = "Configured Server Port:";
            $lines[] = "   • Application Server: {$serverPort}";
            $lines[] = '';
            $lines[] = 'Note: Docker configuration is incomplete (not fully ready for automation).';
            $lines[] = '   Do not assume containers are installed or running.';
        } else {
            $lines[] = "Configured Server Port:";
            $lines[] = "   • Application Server: {$serverPort}";
            $lines[] = '';
            $lines[] = 'Note: Docker services were not configured in this run.';
            $lines[] = '   Run gemvc init again to set up Docker services.';
        }

        $hasIncompleteOptional = $this->hasIncompleteOptionalOutcomes($outcomes);
        $title = $hasIncompleteOptional
            ? '✓ MANDATORY SUCCESS (optional incomplete)'
            : '✓ SUCCESS! ✓';
        $boxShow->displaySuccessBox($title, $lines);
        $this->write("\n", CliColor::White);
    }

    /**
     * @param array{status: string, reason: string|null}|null $entry
     */
    private function formatOptionalOutcomeLine(?array $entry): string
    {
        if ($entry === null) {
            return 'unconfirmed';
        }
        $status = $entry['status'];
        $reason = $entry['reason'];
        if ($reason !== null && $reason !== '') {
            return $status . ' (' . $reason . ')';
        }

        return $status;
    }

    /**
     * @param array<string, array{status: string, reason: string|null}> $outcomes
     */
    private function hasIncompleteOptionalOutcomes(array $outcomes): bool
    {
        foreach ($outcomes as $entry) {
            if (in_array($entry['status'], ['partial', 'failed', 'unconfirmed'], true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Read actual configured ports from docker-compose.yml
     *
     * @return array<string, int> Array with service names as keys and ports as values
     */
    private function readActualPortsFromDockerCompose(): array
    {
        $dockerComposeFile = $this->basePath . '/docker-compose.yml';

        if ($this->databaseDriver === 'sqlite') {
            return [];
        }

        $isPostgres = $this->databaseDriver === 'postgres';
        $dbContainerPort = $isPostgres ? 5432 : 3306;
        $adminServiceName = $isPostgres ? 'pgadmin' : 'phpmyadmin';

        $ports = [
            'db' => $dbContainerPort,
            $adminServiceName => 8080,
        ];

        if (!file_exists($dockerComposeFile)) {
            return $ports;
        }

        $content = file_get_contents($dockerComposeFile);
        if ($content === false) {
            return $ports;
        }

        if (preg_match('/\bdb:\s*\n(?:[^\n]+\n)*\s*ports:\s*\n(?:\s*-\s*"[^"]+"\s*\n?)+/s', $content, $dbSection)) {
            if (preg_match('/-\s*"(\d+):' . $dbContainerPort . '"/', $dbSection[0], $matches)) {
                $ports['db'] = (int) $matches[1];
            }
        }

        if (preg_match('/\b' . $adminServiceName . ':\s*\n(?:[^\n]+\n)*\s*ports:\s*\n(?:\s*-\s*"[^"]+"\s*\n?)+/s', $content, $adminSection)) {
            if (preg_match('/-\s*"(\d+):80"/', $adminSection[0], $matches)) {
                $ports[$adminServiceName] = (int) $matches[1];
            }
        }

        return $ports;
    }

    /**
     * Get server port from .env or use default
     *
     * @return int
     */
    private function getServerPort(): int
    {
        $envFile = $this->basePath . '/.env';

        if (file_exists($envFile)) {
            $content = file_get_contents($envFile);
            if ($content !== false) {
                if (preg_match('/^APP_ENV_SERVER_PORT\s*=\s*(\d+)/m', $content, $matches)) {
                    return (int) $matches[1];
                }
            }
        }

        return $this->getDefaultPort();
    }
}
