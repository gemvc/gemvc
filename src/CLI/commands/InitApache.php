<?php

declare(strict_types=1);

namespace Gemvc\CLI\Commands;

use Gemvc\CLI\AbstractInit;

/**
 * Initialize a new GEMVC Apache project
 *
 * Root entrypoint architecture: project-root `index.php` + `.htaccess`.
 * Optional `public/` is for static assets only — it is not DocumentRoot and is
 * not created empty by init.
 *
 * @package Gemvc\CLI\Commands
 */
class InitApache extends AbstractInit
{
    /**
     * Apache-specific required directories (none — do not create empty public/).
     */
    private const APACHE_DIRECTORIES = [];

    /**
     * @var array<string, string>
     */
    private const APACHE_FILE_MAPPINGS = [];

    /**
     * @param array<int, mixed> $args
     * @param array<string, mixed> $options
     */
    public function __construct(array $args = [], array $options = [])
    {
        parent::__construct($args, $options);
        $this->setPackageName('apache');
    }

    protected function getWebserverType(): string
    {
        return 'Apache';
    }

    /**
     * @return array<string>
     */
    protected function getWebserverSpecificDirectories(): array
    {
        return self::APACHE_DIRECTORIES;
    }

    protected function copyWebserverSpecificFiles(): void
    {
        $this->info("Copying Apache-specific files...");

        $startupPath = $this->findStartupPath();

        // composer.json is never copied (F-03): merge via setupPsr4Autoload() only.
        $filesToCopy = [
            'index.php',
            '.htaccess',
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

        $this->info("✓ Apache files copied");
    }

    /**
     * @return array<string, string>
     */
    protected function getWebserverSpecificFileMappings(): array
    {
        return self::APACHE_FILE_MAPPINGS;
    }

    protected function getDefaultPort(): int
    {
        return 80;
    }

    /**
     * Primary host start guidance (not PHP built-in server).
     * DocumentRoot must be the project root (index.php beside app/).
     * Base image gemvc/apache uses DocumentRoot /var/www/html with AllowOverride All.
     */
    protected function getStartCommand(): string
    {
        return 'apachectl graceful  # DocumentRoot = project root; mod_rewrite + AllowOverride All required';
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
            " • Do not serve this tree with `php -S` (no .htaccess enforcement)",
            "",
            "Native Apache:",
            " • DocumentRoot / path → this project directory",
            " • AllowOverride All + Enable mod_rewrite (a2enmod rewrite)",
            " • Generated .htaccess denies app/, vendor/, database/, .git/, secrets",
            " • Reload: apachectl configtest && apachectl graceful",
            "",
            "Docker (generated Dockerfile extends gemvc/apache:latest):",
            " • WORKDIR/DocumentRoot: /var/www/html (= project root)",
            " • $ docker compose up -d --build",
            "",
            "Existing installs:",
            " • Init preserves customized .htaccess — review deny rules after upgrades",
            " • See docs/guides/installation.md migration notes for Phase 4 security",
        ];
    }
}
