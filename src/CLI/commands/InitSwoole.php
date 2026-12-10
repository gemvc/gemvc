<?php

declare(strict_types=1);

namespace Gemvc\CLI\Commands;

use Gemvc\CLI\AbstractInit;

/**
 * Initialize a new GEMVC OpenSwoole project
 *
 * This command sets up a new project specifically configured for OpenSwoole,
 * including Dockerfile, and OpenSwoole-specific configurations.
 *
 * Extends AbstractInit to leverage shared initialization functionality while
 * providing OpenSwoole-specific implementations.
 *
 * @package Gemvc\CLI\Commands
 */
class InitSwoole extends AbstractInit
{
    /**
     * OpenSwoole-specific file mappings
     * Maps source files to destination paths
     * Note: appIndex.php is now handled centrally in AbstractInit::copyAppIndexFile()
     */
    private const SWOOLE_FILE_MAPPINGS = [];

    /**
     * Constructor — object state only (F-23). No Composer or filesystem side effects.
     */
    public function __construct(array $args = [], array $options = [])
    {
        parent::__construct($args, $options);
        $this->setPackageName('swoole');
    }

    /**
     * Get the webserver type identifier
     *
     * @return string
     */
    protected function getWebserverType(): string
    {
        return 'OpenSwoole';
    }

    /**
     * Get OpenSwoole-specific required directories
     * These directories are in addition to the base directories
     *
     * @return array<string>
     */
    protected function getWebserverSpecificDirectories(): array
    {
        return [];
    }

    /**
     * Copy OpenSwoole-specific files
     *
     * @return void
     */
    protected function copyWebserverSpecificFiles(): void
    {
        $this->info("Copying OpenSwoole-specific files...");

        $startupPath = $this->findStartupPath();

        $filesToCopy = [
            'index.php',
            'Dockerfile',
            '.gitignore',
            '.dockerignore',
        ];

        foreach ($filesToCopy as $file) {
            $sourceFile = $startupPath . DIRECTORY_SEPARATOR . $file;
            $destFile = $this->basePath . DIRECTORY_SEPARATOR . $file;
            $required = ($file === 'index.php');
            $this->copyScaffoldFile($sourceFile, $destFile, $file, $required);
        }

        $this->info("✓ OpenSwoole files copied");
    }

    /**
     * @return array<string, string>
     */
    protected function getWebserverSpecificFileMappings(): array
    {
        return self::SWOOLE_FILE_MAPPINGS;
    }

    protected function getDefaultPort(): int
    {
        return 9501;
    }

    protected function getStartCommand(): string
    {
        return 'php index.php';
    }

    /**
     * @return array<string>
     */
    protected function getAdditionalInstructions(): array
    {
        return [
            "Hot Reload (Development):",
            " $ php index.php --hot-reload",
            "   # Auto-restart server on file changes",
            "",
            "WebSocket Support:",
            " • WebSocket support available via OpenSwooleServer class",
            " • View logs: tail -f swoole.log"
        ];
    }

    /**
     * OpenSwoole DB pooling (Hyperf) is optional at the library level.
     * Install gemvc/connection-openswoole only for OpenSwoole init — Apache/Nginx/FrankenPHP use connection-pdo.
     *
     * @throws \RuntimeException
     */
    protected function assertRuntimePrerequisites(): void
    {
        parent::assertRuntimePrerequisites();
        $requiredPackage = 'gemvc/connection-openswoole';
        if ($this->isPackageInstalled($requiredPackage)) {
            return;
        }

        $this->info(
            "OpenSwoole requires {$requiredPackage} for Hyperf DB pooling "
            . '(not installed with Apache/Nginx/FrankenPHP). Installing...'
        );
        if (!$this->installPackage($requiredPackage . ':^2.0') || !$this->isPackageInstalled($requiredPackage)) {
            throw new \RuntimeException(
                "Required package {$requiredPackage} is not installed. "
                . 'Install it for OpenSwoole projects with: '
                . "composer require {$requiredPackage}"
            );
        }
    }
}
