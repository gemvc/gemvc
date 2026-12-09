<?php

declare(strict_types=1);

namespace Gemvc\CLI\InitComponents;

use Gemvc\CLI\CliColor;
use Gemvc\CLI\Commands\CliBoxShow;
use Gemvc\CLI\DockerContainerBuilder;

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
            return;
        }
        $toolsInstaller = new \Gemvc\CLI\Commands\OptionalToolsInstaller($this->basePath, $this->packagePath, $this->nonInteractive);
        $toolsInstaller->offerOptionalTools();
    }

    /**
     * Offer to build Docker containers with pre-flight checks (F-80 readiness gate).
     *
     * @return void
     */
    protected function offerContainerBuild(): void
    {
        if (!$this->dockerAutomationReady) {
            // Do not infer readiness from Compose file existence.
            return;
        }

        $webserverType = strtolower($this->getWebserverType());
        $containerBuilder = new DockerContainerBuilder(
            $this->basePath,
            $this->nonInteractive,
            $this->getDefaultPort(),
            $webserverType
        );
        $containerBuilder->requireAutomationReady(true);
        $containerBuilder->offerContainerBuild();
    }

    /**
     * Display success graphic
     *
     * @return void
     */
    protected function displaySuccessGraphic(): void
    {
        $webserverType = strtoupper($this->getWebserverType());

        // Check if docker-compose.yml exists (Docker services were set up)
        $dockerComposeFile = $this->basePath . '/docker-compose.yml';
        $dockerSetup = file_exists($dockerComposeFile);

        // Read actual configured ports from docker-compose.yml (if it exists)
        $actualPorts = $dockerSetup ? $this->readActualPortsFromDockerCompose() : [];

        // Get server port (from .env or default)
        $serverPort = $this->getServerPort();

        $boxShow = new CliBoxShow();

        $lines = [
            "GEMVC {$webserverType} Project Ready!",
            "",
            "Server: http://localhost:{$serverPort}",
            "",
        ];

        if ($dockerSetup) {
            $lines[] = "Run: docker compose up -d --build";
            $lines[] = "";
            $lines[] = "Configured Server Ports:";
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
        } else {
            $lines[] = "Configured Server Port:";
            $lines[] = "   • Application Server: {$serverPort}";
            $lines[] = "";
            $lines[] = "Note: Docker services not configured.";
            $lines[] = "   Run gemvc init again to set up Docker services.";
        }

        $boxShow->displaySuccessBox("✓ SUCCESS! ✓", $lines);
        $this->write("\n", CliColor::White);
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
