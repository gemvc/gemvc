<?php

declare(strict_types=1);

namespace Gemvc\CLI\Commands;

use Gemvc\CLI\AbstractInit;

/**
 * Initialize a new GEMVC Nginx project
 *
 * Root entrypoint architecture: project-root `index.php` + `nginx.conf`.
 * Optional `public/` is for static assets only — not DocumentRoot; not created empty.
 *
 * @package Gemvc\CLI\Commands
 */
class InitNginx extends AbstractInit
{
    /**
     * @var array<string>
     */
    private const NGINX_DIRECTORIES = [];

    /**
     * @var array<string, string>
     */
    private const NGINX_FILE_MAPPINGS = [];

    /**
     * @param array<int, mixed> $args
     * @param array<string, mixed> $options
     */
    public function __construct(array $args = [], array $options = [])
    {
        parent::__construct($args, $options);
        $this->setPackageName('nginx');
    }

    protected function getWebserverType(): string
    {
        return 'Nginx';
    }

    /**
     * @return array<string>
     */
    protected function getWebserverSpecificDirectories(): array
    {
        return self::NGINX_DIRECTORIES;
    }

    protected function copyWebserverSpecificFiles(): void
    {
        $this->info("Copying Nginx-specific files...");

        $startupPath = $this->findStartupPath();

        $filesToCopy = [
            'index.php',
            'nginx.conf',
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

        $this->info("✓ Nginx files copied");
    }

    /**
     * @return array<string, string>
     */
    protected function getWebserverSpecificFileMappings(): array
    {
        return self::NGINX_FILE_MAPPINGS;
    }

    protected function getDefaultPort(): int
    {
        return 80;
    }

    /**
     * Primary host start guidance (not PHP built-in server).
     * Generated nginx.conf sets root /var/www/html (project root in the gemvc/nginx image).
     */
    protected function getStartCommand(): string
    {
        return 'nginx -t && nginx -s reload  # use generated nginx.conf; root = project root';
    }

    /**
     * @return array<string>
     */
    protected function getAdditionalInstructions(): array
    {
        return [
            "Document root (required):",
            " • Project root — index.php beside app/ (NOT public/)",
            " • Optional public/ may hold static assets only; init does not create it",
            " • Do not serve this tree with `php -S` (no nginx.conf enforcement)",
            "",
            "Native Nginx + PHP-FPM:",
            " • Install/adapt generated nginx.conf (root /var/www/html in container layout)",
            " • Only /index.php is executable; other *.php are denied",
            " • Conf denies app/, vendor/, database/, .git/, secrets",
            " • Validate: nginx -t && nginx -s reload",
            "",
            "Docker (generated Dockerfile extends gemvc/nginx):",
            " • WORKDIR/root: /var/www/html (= project root)",
            " • $ docker compose up -d --build",
            "",
            "Existing installs:",
            " • Init preserves customized nginx.conf — review deny rules after upgrades",
            " • See docs/guides/installation.md migration notes for Phase 4 security",
        ];
    }
}
