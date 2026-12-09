<?php

declare(strict_types=1);

namespace Gemvc\CLI\Commands;

use Gemvc\CLI\AbstractInit;

/**
 * Initialize a new GEMVC FrankenPHP project (classic mode default).
 *
 * Root entrypoint: index.php + Caddyfile (classic). Worker companion:
 * worker.php + Caddyfile.worker. Optional public/ is static assets only.
 *
 * @package Gemvc\CLI\Commands
 */
class InitFrankenPHP extends AbstractInit
{
    /**
     * @var array<string>
     */
    private const FRANKENPHP_DIRECTORIES = [];

    /**
     * @var array<string, string>
     */
    private const FRANKENPHP_FILE_MAPPINGS = [];

    /**
     * @param array<int, mixed> $args
     * @param array<string, mixed> $options
     */
    public function __construct(array $args = [], array $options = [])
    {
        parent::__construct($args, $options);
        $this->setPackageName('frankenphp');
    }

    protected function getWebserverType(): string
    {
        return 'FrankenPHP';
    }

    /**
     * @return array<string>
     */
    protected function getWebserverSpecificDirectories(): array
    {
        return self::FRANKENPHP_DIRECTORIES;
    }

    protected function copyWebserverSpecificFiles(): void
    {
        $this->info("Copying FrankenPHP-specific files...");

        $startupPath = $this->findStartupPath();

        // Classic + worker scaffolds are both copied when missing; CLI does not
        // select classic-only vs worker-only mode (documented limitation).
        $filesToCopy = [
            'index.php',
            'worker.php',
            'Caddyfile',
            'Caddyfile.worker',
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

        $htaccess = $this->basePath . DIRECTORY_SEPARATOR . '.htaccess';
        if (file_exists($htaccess)) {
            $this->warning("Found .htaccess in project root — FrankenPHP/Caddy ignores it. Use Caddyfile denies.");
        }

        $this->info("✓ FrankenPHP files copied");
    }

    /**
     * @return array<string, string>
     */
    protected function getWebserverSpecificFileMappings(): array
    {
        return self::FRANKENPHP_FILE_MAPPINGS;
    }

    protected function getDefaultPort(): int
    {
        return 80;
    }

    /**
     * Classic mode is the default start command.
     */
    protected function getStartCommand(): string
    {
        return 'frankenphp run --config Caddyfile';
    }

    /**
     * @return array<string>
     */
    protected function getAdditionalInstructions(): array
    {
        return [
            "Document root (required):",
            " • Project root — Caddyfile sets `root * .` (index.php beside app/)",
            " • Optional public/ may hold static assets only; init does not create it",
            " • Do not use `php -S` (no Caddyfile enforcement)",
            "",
            "Classic mode (default):",
            " • Entry: index.php + Caddyfile",
            " • $ frankenphp run --config Caddyfile",
            " • Docker: generated Dockerfile COPYs Caddyfile → /etc/frankenphp/Caddyfile",
            "",
            "Worker mode (opt-in; both scaffolds are generated when missing):",
            " • Entry: worker.php + Caddyfile.worker",
            " • $ frankenphp run --config Caddyfile.worker",
            " • Docker: replace /etc/frankenphp/Caddyfile with Caddyfile.worker",
            "   or set FRANKENPHP_CONFIG / worker block (see Dockerfile comments)",
            " • Requires FrankenPHP runtime — not claimed verified without live evidence",
            "",
            "Security (Caddyfile — not .htaccess):",
            " • Denies app/, vendor/, database/, .git/, secrets, installer temps",
            " • Worker adds SecurityManager defense-in-depth in PHP",
            "",
            "Existing installs:",
            " • Init preserves customized Caddyfile / Caddyfile.worker — review denies after upgrades",
            " • See docs/guides/installation.md and docs/guides/frankenphp.md",
        ];
    }
}
