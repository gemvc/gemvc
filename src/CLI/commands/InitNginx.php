<?php

declare(strict_types=1);

namespace Gemvc\CLI\Commands;

use Gemvc\CLI\AbstractInit;

/**
 * Initialize a new GEMVC Nginx project
 * 
 * This command sets up a new project specifically configured for Nginx,
 * including nginx.conf, public directory structure, and Nginx-specific configurations.
 * 
 * Extends AbstractInit to leverage shared initialization functionality while
 * providing Nginx-specific implementations.
 * 
 * @package Gemvc\CLI\Commands
 */
class InitNginx extends AbstractInit
{
    /**
     * Nginx-specific required directories
     */
    private const NGINX_DIRECTORIES = [
        'public'
    ];
    
    /**
     * Nginx-specific file mappings
     * Maps source files to destination paths
     * Note: appIndex.php is now handled centrally in AbstractInit::copyAppIndexFile()
     */
    private const NGINX_FILE_MAPPINGS = [];
    
    /**
     * Constructor - set Nginx package name
     */
    public function __construct(array $args = [], array $options = [])
    {
        parent::__construct($args, $options);
        $this->setPackageName('nginx');
    }
    
    /**
     * Get the webserver type identifier
     * 
     * @return string
     */
    protected function getWebserverType(): string
    {
        return 'Nginx';
    }
    
    /**
     * Get Nginx-specific required directories
     * These directories are in addition to the base directories
     * 
     * @return array<string>
     */
    protected function getWebserverSpecificDirectories(): array
    {
        return self::NGINX_DIRECTORIES;
    }
    
    /**
     * Copy Nginx-specific files
     * This includes:
     * - index.php (Nginx bootstrap)
     * - nginx.conf (URL rewriting rules)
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
        $this->info("Copying Nginx-specific files...");
        
        $startupPath = $this->findStartupPath();
        
        // Copy all Nginx files to project root
        // composer.json is never copied (F-03): merge via setupPsr4Autoload() only.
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
     * Get Nginx-specific file mappings
     * 
     * Note: appIndex.php is now handled centrally in AbstractInit::copyAppIndexFile()
     * 
     * @return array<string, string>
     */
    protected function getWebserverSpecificFileMappings(): array
    {
        return self::NGINX_FILE_MAPPINGS;
    }
    
    /**
     * Get the default port number for Nginx
     * 
     * @return int
     */
    protected function getDefaultPort(): int
    {
        return 80;
    }
    
    /**
     * Get the command to start Nginx server
     * 
     * @return string
     */
    protected function getStartCommand(): string
    {
        return 'php -S localhost:80 -t public';
    }
    
    /**
     * Get Nginx-specific additional instructions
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
            " • nginx.conf configured for clean URLs",
            " • All requests routed through index.php",
            "",
            "Nginx Configuration:",
            " • Configure nginx.conf for your server",
            " • For production: sudo nginx -t (test config)",
            " • For production: sudo nginx -s reload (reload config)"
        ];
    }
}

