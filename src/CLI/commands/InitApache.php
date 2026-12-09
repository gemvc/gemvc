<?php

declare(strict_types=1);

namespace Gemvc\CLI\Commands;

use Gemvc\CLI\AbstractInit;

/**
 * Initialize a new GEMVC Apache project
 * 
 * This command sets up a new project specifically configured for Apache,
 * including .htaccess, public directory structure, and Apache-specific configurations.
 * 
 * Extends AbstractInit to leverage shared initialization functionality while
 * providing Apache-specific implementations.
 * 
 * @package Gemvc\CLI\Commands
 */
class InitApache extends AbstractInit
{
    /**
     * Apache-specific required directories
     */
    private const APACHE_DIRECTORIES = [
        'public'
    ];
    
    /**
     * Apache-specific file mappings
     * Maps source files to destination paths
     * Note: appIndex.php is now handled centrally in AbstractInit::copyAppIndexFile()
     */
    private const APACHE_FILE_MAPPINGS = [];
    
    /**
     * Constructor - set Apache package name
     */
    public function __construct(array $args = [], array $options = [])
    {
        parent::__construct($args, $options);
        $this->setPackageName('apache');
    }
    
    /**
     * Get the webserver type identifier
     * 
     * @return string
     */
    protected function getWebserverType(): string
    {
        return 'Apache';
    }
    
    /**
     * Get Apache-specific required directories
     * These directories are in addition to the base directories
     * 
     * @return array<string>
     */
    protected function getWebserverSpecificDirectories(): array
    {
        return self::APACHE_DIRECTORIES;
    }
    
    /**
     * Copy Apache-specific files
     * This includes:
     * - index.php (Apache bootstrap)
     * - .htaccess (URL rewriting rules)
     * - Dockerfile, .gitignore, .dockerignore
     * 
     * Note: composer.json is merged via setupPsr4Autoload() (never template-copied)
     * Note: appIndex.php is now copied centrally in AbstractInit::copyAppIndexFile()
     * Note: .env is created by createEnvFile() method in AbstractInit
     * 
     * @return void
     */
    protected function copyWebserverSpecificFiles(): void
    {
        $this->info("Copying Apache-specific files...");
        
        $startupPath = $this->findStartupPath();
        
        // Copy all Apache files to project root
        // composer.json is never copied (F-03): merge via setupPsr4Autoload() only.
        // required => incompatible SKIPPED fails install; optional => preserve customizations.
        // Mode files are created when missing; divergent existing files are preserved.
        // Known OpenSwoole↔classic incompatibility is enforced in assertRuntimeEntryCompatibility().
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
     * Get Apache-specific file mappings
     * 
     * Note: appIndex.php is now handled centrally in AbstractInit::copyAppIndexFile()
     * 
     * @return array<string, string>
     */
    protected function getWebserverSpecificFileMappings(): array
    {
        return self::APACHE_FILE_MAPPINGS;
    }
    
    /**
     * Get the default port number for Apache
     * 
     * @return int
     */
    protected function getDefaultPort(): int
    {
        return 80;
    }
    
    /**
     * Get the command to start Apache server
     * 
     * @return string
     */
    protected function getStartCommand(): string
    {
        return 'php -S localhost:80 -t public';
    }
    
    /**
     * Get Apache-specific additional instructions
     * 
     * @return array<string>
     */
    protected function getAdditionalInstructions(): array
    {
        return [
            "Document Root:",
            " • All files are served from public/ directory",
            " • Place your assets in public/assets/",
            "",
            "URL Rewriting:",
            " • .htaccess configured for clean URLs",
            " • All requests routed through public/index.php",
            "",
            "Apache Configuration:",
            " • Enable mod_rewrite: sudo a2enmod rewrite",
            " • Restart Apache: sudo service apache2 restart"
        ];
    }
}

