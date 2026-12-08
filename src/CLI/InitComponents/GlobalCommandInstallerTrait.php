<?php

declare(strict_types=1);

namespace Gemvc\CLI\InitComponents;

use Gemvc\CLI\CliColor;

/**
 * Local wrapper script and global CLI command symlink installation
 * extracted from {@see \Gemvc\CLI\AbstractInit} to follow Single Responsibility Principle.
 */
trait GlobalCommandInstallerTrait
{
    /**
     * Create global command wrapper
     *
     * @return void
     */
    protected function createGlobalCommand(): void
    {
        $this->info("Setting up CLI commands...");

        $this->createLocalWrapper();
        $this->createWindowsBatch();
        $this->offerGlobalInstallation();
        $this->info("✓ CLI commands ready");
    }

    /**
     * Create local wrapper script for Unix/Linux/Mac
     *
     * @return void
     */
    protected function createLocalWrapper(): void
    {
        $wrapperPath = $this->basePath . '/bin/gemvc';
        $wrapperContent = <<<EOT
#!/usr/bin/env php
<?php
// Forward to the vendor binary
require __DIR__ . '/../vendor/bin/gemvc';
EOT;

        if (!file_put_contents($wrapperPath, $wrapperContent)) {
            $this->warning("Failed to create local wrapper script: {$wrapperPath}");
            return;
        }

        chmod($wrapperPath, 0755);
    }

    /**
     * Create Windows batch file
     *
     * @return void
     */
    protected function createWindowsBatch(): void
    {
        $batPath = $this->basePath . '/bin/gemvc.bat';
        $batContent = <<<EOT
@echo off
php "%~dp0..\vendor\bin\gemvc" %*
EOT;

        file_put_contents($batPath, $batContent);
    }

    /**
     * Offer global installation based on OS
     *
     * @return void
     */
    protected function offerGlobalInstallation(): void
    {
        if (strtoupper(substr(PHP_OS, 0, 3)) === 'WIN') {
            $this->displayWindowsInstructions();
            return;
        }

        if (!$this->nonInteractive) {
            $this->askForGlobalInstallation();
        } else {
            $this->info("Skipped global command setup (non-interactive mode)");
        }
    }

    /**
     * Display Windows PATH instructions
     *
     * @return void
     */
    protected function displayWindowsInstructions(): void
    {
        $this->write("\nFor global access on Windows:\n", CliColor::Blue);
        $this->write("  1. Add this directory to your PATH: " . realpath($this->basePath . '/bin') . "\n", CliColor::White);
        $this->write("  2. Then you can run 'gemvc' from any location\n\n", CliColor::White);
    }

    /**
     * Ask user for global installation
     *
     * @return void
     */
    protected function askForGlobalInstallation(): void
    {
        $this->write("Would you like to create a global 'gemvc' command? (y/N): ", CliColor::Blue);
        $handle = fopen("php://stdin", "r");
        if ($handle === false) {
            $this->info("Skipping global installation (stdin error)");
            return;
        }
        $line = fgets($handle);
        fclose($handle);

        if ($line === false || strtolower(trim($line)) !== 'y') {
            $this->displayAlternativeUsage();
            return;
        }

        $this->attemptGlobalInstallation();
    }

    /**
     * Display alternative usage instructions
     *
     * @return void
     */
    protected function displayAlternativeUsage(): void
    {
        $this->info("Skipped global command setup");
        $this->write("\nYou can still use the command with:\n", CliColor::Blue);
        $this->write("  php vendor/bin/gemvc [command]\n", CliColor::White);
        $this->write("  OR\n", CliColor::White);
        $this->write("  php bin/gemvc [command]\n\n", CliColor::White);
    }

    /**
     * Attempt to create global symlink
     *
     * @return void
     */
    protected function attemptGlobalInstallation(): void
    {
        $wrapperPath = $this->basePath . '/bin/gemvc';
        $globalPaths = ['/usr/local/bin', '/usr/bin', getenv('HOME') . '/.local/bin'];

        foreach ($globalPaths as $globalPath) {
            if (is_dir($globalPath) && is_writable($globalPath)) {
                $globalBinPath = $globalPath . '/gemvc';

                if (file_exists($globalBinPath)) {
                    if (!$this->fileSystem->confirmFileOverwrite($globalBinPath)) {
                        continue;
                    }
                    @unlink($globalBinPath);
                }

                try {
                    $realPath = realpath($wrapperPath);
                    if ($realPath === false) {
                        $this->warning("Could not resolve real path for: {$wrapperPath}");
                        continue;
                    }
                    if (symlink($realPath, $globalBinPath)) {
                        $this->success("Created global command: {$globalBinPath}", false);
                        return;
                    }
                } catch (\Exception $e) {
                    // Continue to next path
                }
            }
        }

        $this->displayManualInstallationInstructions($wrapperPath);
    }

    /**
     * Display manual installation instructions
     *
     * @param string $wrapperPath
     * @return void
     */
    protected function displayManualInstallationInstructions(string $wrapperPath): void
    {
        $this->warning("Could not create global command. You may need root privileges.");
        $this->write("\nManual setup: \n", CliColor::Blue);
        $this->write("  1. Run: sudo ln -s " . realpath($wrapperPath) . " /usr/local/bin/gemvc\n", CliColor::White);
        $this->write("  2. Make it executable: sudo chmod +x /usr/local/bin/gemvc\n\n", CliColor::White);
    }
}
