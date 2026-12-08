<?php

declare(strict_types=1);

namespace Gemvc\CLI;
use Gemvc\CLI\CliColor;

use Gemvc\CLI\Command;
use Gemvc\CLI\FileSystemManager;
use Gemvc\CLI\DockerComposeInit;
use Gemvc\CLI\DockerContainerBuilder;
use Gemvc\CLI\Commands\CliBoxShow;
use Gemvc\CLI\InitComponents\EnvAndDatabaseInitTrait;
use Gemvc\CLI\InitComponents\GlobalCommandInstallerTrait;
use Gemvc\CLI\InitComponents\InitSummaryDisplayTrait;

/**
 * Abstract Base Class for Webserver Initialization
 * 
 * This abstract class contains all shared functionality for initializing
 * GEMVC projects with different webservers (OpenSwoole, Apache, Nginx, FrankenPHP).
 * 
 * Uses Template Method Pattern to define the skeleton of initialization
 * while allowing subclasses to override specific steps.
 * 
 * @package Gemvc\CLI
 */
abstract class AbstractInit extends Command
{
    use EnvAndDatabaseInitTrait;
    use GlobalCommandInstallerTrait;
    use InitSummaryDisplayTrait;

    protected string $basePath;
    protected string $packagePath;
    protected string $packageName = 'swoole';
    protected bool $nonInteractive = false;
    protected FileSystemManager $fileSystem;
    protected string $databaseDriver = 'mysql';
    
    // Base PSR-4 autoload configuration (common for all webservers)
    protected const BASE_PSR4_AUTOLOAD = [
        'App\\Api\\' => 'app/api/',
        'App\\Controller\\' => 'app/controller/',
        'App\\Model\\' => 'app/model/',
        'App\\Table\\' => 'app/table/'
    ];
    
    // Base required directories (common for all webservers)
    protected const BASE_REQUIRED_DIRECTORIES = [
        'app',
        'app/api',
        'app/controller',
        'app/model',
        'app/table',
        'app/graphql',
        'app/mockResponse',
        'app/response_example',
        'bin'
    ];
    
    // App directory structure that init_example can mirror
    protected const APP_DIRECTORIES = [
        'api',
        'controller',
        'model',
        'table',
        'graphql',
        'mockResponse',
        'response_example',
    ];
    
    /**
     * Template Method - defines the skeleton of initialization process
     * This method is final and cannot be overridden by subclasses
     * 
     * @return bool
     */
    final public function execute(): bool
    {
        $this->initializeProject();
        $this->databaseDriver = $this->resolveDatabaseDriver();
        
        try {
            $this->setupProjectStructure();
            $this->copyCommonProjectFiles();
            $this->copyWebserverSpecificFiles();
            $this->setupPsr4Autoload();
            $this->createEnvFile();
            $this->createGlobalCommand();
            $this->finalizeAutoload();
            $this->offerDockerServices(); // Interactive Docker services selection
            $this->displayNextSteps();
            $this->offerOptionalTools();
            $this->offerContainerBuild(); // Offer to build Docker containers
            $this->displaySuccessGraphic();
            
            return true;
        } catch (\Exception $e) {
            $this->error("Project initialization failed: " . $e->getMessage());
            return false;
        }
    }
    
    // ========================================================================
    // ABSTRACT METHODS - Must be implemented by each webserver
    // ========================================================================
    
    /**
     * Get the webserver type identifier
     * @return string 'swoole', 'apache', or 'nginx'
     */
    abstract protected function getWebserverType(): string;
    
    /**
     * Get webserver-specific required directories
     * @return array<string> Additional directories beyond BASE_REQUIRED_DIRECTORIES
     */
    abstract protected function getWebserverSpecificDirectories(): array;
    
    /**
     * Copy webserver-specific files
     * (e.g., .htaccess for Apache, nginx.conf for Nginx, Dockerfile for OpenSwoole)
     * 
     * @return void
     */
    abstract protected function copyWebserverSpecificFiles(): void;
    
    /**
     * Get the startup template path for this webserver
     * Default implementation uses findStartupPath() to eliminate duplication
     * @return string Path to startup template directory
     */
    protected function getStartupTemplatePath(): string
    {
        return $this->findStartupPath();
    }
    
    /**
     * Get webserver-specific file mappings (if any)
     * @return array<string, string> Special file mappings
     */
    abstract protected function getWebserverSpecificFileMappings(): array;
    
    /**
     * Get the default port number for this webserver
     * @return int Default port (e.g., 9501 for Swoole, 80 for Apache/Nginx)
     */
    abstract protected function getDefaultPort(): int;
    
    /**
     * Get the command to start the webserver
     * @return string Command to start server (e.g., 'php index.php', 'apache2ctl start')
     */
    abstract protected function getStartCommand(): string;
    
    /**
     * Get additional webserver-specific instruction lines (optional)
     * @return array<string> Additional instruction lines to display
     */
    protected function getAdditionalInstructions(): array
    {
        return []; // Default: no additional instructions
    }
    
    // ========================================================================
    // SHARED METHODS - Common functionality for all webservers
    // ========================================================================
    
    /**
     * Initialize project settings and paths
     * 
     * @return void
     */
    protected function initializeProject(): void
    {
        $this->nonInteractive = in_array('--non-interactive', $this->args) 
            || in_array('-n', $this->args);
        
        if ($this->nonInteractive) {
            $this->info("Running in non-interactive mode - will automatically accept defaults and overwrite files");
        }
        
        $webserverType = ucfirst($this->getWebserverType());
        $this->info("Initializing GEMVC {$webserverType} project...");
        
        $this->basePath = (defined('PROJECT_ROOT') && constant('PROJECT_ROOT') !== null) ? constant('PROJECT_ROOT') : $this->determineProjectRoot();
        $this->packagePath = $this->determinePackagePath();
        
        // Initialize FileSystemManager with verbose mode disabled
        $this->fileSystem = new FileSystemManager($this->nonInteractive, false);
    }
    
    /**
     * Set package name (called by subclasses)
     * 
     * @param string $packageName
     * @return void
     */
    protected function setPackageName(string $packageName): void
    {
        $this->packageName = $packageName;
    }
    
    // resolveDatabaseDriver() and promptForDatabaseDriver() live in EnvAndDatabaseInitTrait.
    
    /**
     * Setup the basic project structure
     * 
     * @return void
     */
    protected function setupProjectStructure(): void
    {
        $this->info("Setting up project structure...");
        $this->createDirectories();
        $this->copyTemplatesFolder();
        $this->copyReadmeToRoot();
        $this->info("✓ Project structure created");
    }

    /**
     * Create all required directories
     * Combines base directories with webserver-specific ones
     * 
     * @return void
     */
    protected function createDirectories(): void
    {
        $baseDirectories = self::BASE_REQUIRED_DIRECTORIES;
        $webserverDirectories = $this->getWebserverSpecificDirectories();
        
        $allDirectories = array_unique(array_merge($baseDirectories, $webserverDirectories));
        
        $directories = array_map(function($dir) {
            return $this->basePath . '/' . $dir;
        }, $allDirectories);
        
        $this->fileSystem->createDirectories($directories);
    }
    
    /**
     * Copy common project files (shared across all webservers)
     * 
     * @return void
     */
    protected function copyCommonProjectFiles(): void
    {
        $this->info("Copying common project files...");
        $startupPath = $this->findStartupPath();
        
        // Copy init example files to app directory
        $this->copyUserFiles($startupPath);
        
        // Copy appIndex.php from common directory to app/api/Index.php
        // This file is identical across all webservers, so it's centralized here
        $this->copyAppIndexFile();
        
        $this->info("✓ Common files copied");
    }
    
    /**
     * Copy appIndex.php from common directory to app/api/Index.php
     * This file is identical across all webservers, so it's centralized here
     * 
     * @return void
     */
    protected function copyAppIndexFile(): void
    {
        // Get common directory path
        $commonPath = $this->packagePath . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'startup' . DIRECTORY_SEPARATOR . 'common';
        
        // Try Composer package path with package name from property
        if (!is_dir($commonPath)) {
            $commonPath = dirname(dirname(dirname(dirname(__DIR__)))) . DIRECTORY_SEPARATOR . 'vendor' . DIRECTORY_SEPARATOR . 'gemvc' . DIRECTORY_SEPARATOR . $this->packageName . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'startup' . DIRECTORY_SEPARATOR . 'common';
        }
        
        // Try both appIndex.php (lowercase) and AppIndex.php (capital A) for compatibility
        $sourceFile = $commonPath . DIRECTORY_SEPARATOR . 'appIndex.php';
        if (!file_exists($sourceFile)) {
            $sourceFile = $commonPath . DIRECTORY_SEPARATOR . 'AppIndex.php';
        }
        
        if (!file_exists($sourceFile)) {
            $this->warning("appIndex.php not found in common directory ({$commonPath}), skipping");
            return;
        }
        
        $destFile = $this->basePath . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'api' . DIRECTORY_SEPARATOR . 'Index.php';
        
        // Ensure target directory exists
        $destDir = dirname($destFile);
        $this->fileSystem->createDirectoryIfNotExists($destDir);
        
        // Copy the file
        $this->fileSystem->copyFileWithConfirmation($sourceFile, $destFile, 'appIndex.php');
    }
    
    /**
     * Find the startup template path
     * 
     * @return string
     * @throws \RuntimeException
     */
    protected function findStartupPath(): string
    {
        $webserverType = strtolower($this->getWebserverType());
        
        // Map webserver type to directory name (OpenSwoole -> swoole)
        $webserverTypeMap = [
            'openswoole' => 'swoole',
            'nginx' => 'nginx',
            'apache' => 'apache',
            'frankenphp' => 'frankenphp',
        ];
        $directoryName = $webserverTypeMap[$webserverType] ?? $webserverType;
        
        // Try webserver-specific startup path first
        $webserverSpecificPaths = [
            $this->packagePath . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'startup' . DIRECTORY_SEPARATOR . $directoryName,
            // Also try with package name from property
            dirname(dirname(dirname(dirname(__DIR__)))) . DIRECTORY_SEPARATOR . 'vendor' . DIRECTORY_SEPARATOR . 'gemvc' . DIRECTORY_SEPARATOR . $this->packageName . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'startup' . DIRECTORY_SEPARATOR . $directoryName
        ];
        
        foreach ($webserverSpecificPaths as $path) {
            if (is_dir($path)) {
                $this->info("Found {$directoryName} startup directory: {$path}");
                return $path;
            }
        }
        
        // Fallback to old structure
        $fallbackPaths = [
            $this->packagePath . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'startup',
            $this->packagePath . DIRECTORY_SEPARATOR . 'startup',
            dirname(dirname(dirname(__DIR__))) . DIRECTORY_SEPARATOR . 'startup',
            dirname(dirname(dirname(dirname(__DIR__)))) . DIRECTORY_SEPARATOR . 'vendor' . DIRECTORY_SEPARATOR . 'gemvc' . DIRECTORY_SEPARATOR . $this->packageName . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'startup'
        ];
        
        foreach ($fallbackPaths as $path) {
            if (is_dir($path)) {
                $this->info("Found fallback startup directory: {$path}");
                return $path;
            }
        }
        
        throw new \RuntimeException("Startup directory not found for {$directoryName}. Tried: " . implode(", ", array_merge($webserverSpecificPaths, $fallbackPaths)));
    }
    
    /**
     * Copy common files from common directory
     * 
     * @return void
     */
    protected function copyCommonFiles(): void
    {
        $commonPath = $this->packagePath . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'startup' . DIRECTORY_SEPARATOR . 'common';
        
        // Try Composer package path with package name from property
        if (!is_dir($commonPath)) {
            $commonPath = dirname(dirname(dirname(dirname(__DIR__)))) . DIRECTORY_SEPARATOR . 'vendor' . DIRECTORY_SEPARATOR . 'gemvc' . DIRECTORY_SEPARATOR . $this->packageName . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'startup' . DIRECTORY_SEPARATOR . 'common';
        }
        
        if (!is_dir($commonPath)) {
            $this->warning("Common directory not found: {$commonPath}");
            return;
        }
        
        $this->info("Copying common files from: {$commonPath}");
        
        // Copy .env.example
        $envSource = $commonPath . DIRECTORY_SEPARATOR . '.env.example';
        $envDest = $this->basePath . DIRECTORY_SEPARATOR . '.env.example';
        if (file_exists($envSource)) {
            copy($envSource, $envDest);
            $this->info("Copied .env.example");
        }
        
        // Copy phpstan.neon
        $phpstanSource = $commonPath . DIRECTORY_SEPARATOR . 'phpstan.neon';
        $phpstanDest = $this->basePath . DIRECTORY_SEPARATOR . 'phpstan.neon';
        if (file_exists($phpstanSource)) {
            copy($phpstanSource, $phpstanDest);
            $this->info("Copied phpstan.neon");
        }
        
    }
    
    /**
     * Copy init example files to appropriate directories
     * 
     * This method mirrors the folder structure from init_example to app directory.
     * Any folder in init_example that matches app structure (api, controller, model, table, graphql)
     * will be copied to the corresponding app directory.
     * 
     * @param string $startupPath
     * @return void
     */
    protected function copyUserFiles(string $startupPath): void
    {
        // Init example files are always in common directory (cross-platform)
        $commonPath = $this->packagePath . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'startup' . DIRECTORY_SEPARATOR . 'common';
        
        // Try Composer package path with package name from property
        if (!is_dir($commonPath)) {
            $commonPath = dirname(dirname(dirname(dirname(__DIR__)))) . DIRECTORY_SEPARATOR . 'vendor' . DIRECTORY_SEPARATOR . 'gemvc' . DIRECTORY_SEPARATOR . $this->packageName . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'startup' . DIRECTORY_SEPARATOR . 'common';
        }
        
        $initExampleDir = $commonPath . DIRECTORY_SEPARATOR . 'init_example';
        if (!is_dir($initExampleDir)) {
            $this->warning("Init example directory not found: {$initExampleDir}");
            return;
        }
        
        $this->info("Copying init example files from: {$initExampleDir}");
        
        // Scan init_example directory for folders that match app structure
        $folders = array_diff(scandir($initExampleDir), ['.', '..']);
        
        foreach ($folders as $folder) {
            $sourceFolderPath = $initExampleDir . DIRECTORY_SEPARATOR . $folder;
            
            // Skip if not a directory
            if (!is_dir($sourceFolderPath)) {
                continue;
            }
            
            // Check if folder matches app directory structure
            if (!in_array($folder, self::APP_DIRECTORIES, true)) {
                $this->warning("Skipping folder '{$folder}' - does not match app structure (expected: " . implode(', ', self::APP_DIRECTORIES) . ")");
                continue;
            }
            
            // Target directory in app folder
            $targetFolderPath = $this->basePath . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . $folder;
            
            // Ensure target directory exists
            $this->fileSystem->createDirectoryIfNotExists($targetFolderPath);
            
            // Copy all contents from source folder to target folder
            $this->fileSystem->copyDirectoryContents($sourceFolderPath, $targetFolderPath);
            
            $this->info("✓ Copied init example folder: {$folder}");
        }
    }
    
    /**
     * Copy README.md to project root
     * 
     * @return void
     */
    protected function copyReadmeToRoot(): void
    {
        $this->fileSystem->copyReadmeToRoot($this->packagePath, $this->basePath);
    }
    
    /**
     * Copy templates folder to project root
     * 
     * @return void
     */
    protected function copyTemplatesFolder(): void
    {
        $this->fileSystem->copyTemplatesFolder($this->packagePath, $this->basePath);
    }
    
    /**
     * Setup PSR-4 autoload configuration in composer.json
     * 
     * @return void
     * @throws \RuntimeException
     */
    protected function setupPsr4Autoload(): void
    {
        $composerJsonPath = $this->basePath . '/composer.json';
        $this->info("Configuring PSR-4 autoload...");
        
        // Read existing composer.json
        /** @var array<string, mixed> $composerJson */
        $composerJson = [];
        if (file_exists($composerJsonPath)) {
            $content = file_get_contents($composerJsonPath);
            if ($content !== false) {
                $decoded = json_decode($content, true);
                if (json_last_error() === JSON_ERROR_NONE && is_array($decoded)) {
                    $composerJson = $decoded;
                } else {
                    $this->warning("Failed to parse existing composer.json, will create new one");
                    $composerJson = [];
                }
            }
        }
        
        // Validate nested sections before accessing their offsets.
        if (!isset($composerJson['autoload']) || !is_array($composerJson['autoload'])) {
            $composerJson['autoload'] = [];
        }
        if (!isset($composerJson['autoload']['psr-4']) || !is_array($composerJson['autoload']['psr-4'])) {
            $composerJson['autoload']['psr-4'] = [];
        }

        // Add PSR-4 mappings if they don't exist
        foreach (self::BASE_PSR4_AUTOLOAD as $namespace => $path) {
            if (!isset($composerJson['autoload']['psr-4'][$namespace])) {
                $composerJson['autoload']['psr-4'][$namespace] = $path;
            }
        }
        
        // Write the updated composer.json
        $updatedJson = json_encode($composerJson, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        if (!file_put_contents($composerJsonPath, $updatedJson)) {
            throw new \RuntimeException("Failed to update composer.json with PSR-4 autoload");
        }
        
        $this->info("✓ PSR-4 autoload configured");
    }
    
    // createEnvFile(), applyDatabaseDriverToEnv(), createSqliteDirectory() live in EnvAndDatabaseInitTrait.
    // createGlobalCommand() and wrapper/symlink helpers live in GlobalCommandInstallerTrait.
    
    /**
     * Finalize autoload by running composer dump-autoload
     * 
     * @return void
     */
    protected function finalizeAutoload(): void
    {
        $this->info("Finalizing autoload...");
        
        $currentDir = getcwd();
        if ($currentDir === false) {
            $this->warning("Could not get current directory, skipping composer dump-autoload");
            return;
        }
        chdir($this->basePath);
        
        $output = [];
        $returnCode = 0;
        exec('composer dump-autoload 2>&1', $output, $returnCode);
        
        chdir($currentDir);
        
        if ($returnCode !== 0) {
            $this->warning("Failed to run composer dump-autoload. You may need to run it manually:");
            $this->write("  composer dump-autoload\n", CliColor::Yellow);
            foreach ($output as $line) {
                $this->write("  {$line}\n", CliColor::Red);
            }
        } else {
            $this->info("✓ Autoload finalized");
        }
    }
    
    /**
     * Offer Docker services installation
     * 
     * @return void
     */
    protected function offerDockerServices(): void
    {
        $webserverType = strtolower($this->getWebserverType());
        $port = $this->getDefaultPort();
        
        $dockerInit = new DockerComposeInit(
            $this->basePath, 
            $this->nonInteractive, 
            $webserverType, 
            $port,
            $this->databaseDriver
        );
        $dockerInit->offerDockerServices();
        
        // Set initial APP_ENV_SERVER_PORT after docker-compose.yml is created
        // Only if docker-compose.yml exists (user selected services)
        $dockerComposeFile = $this->basePath . '/docker-compose.yml';
        if (file_exists($dockerComposeFile)) {
            $containerBuilder = new DockerContainerBuilder($this->basePath, $this->nonInteractive, $port, $webserverType);
            $containerBuilder->setInitialServerPort();
        }
    }
    
    // displayNextSteps(), displayWebserverSpecificInstructions(), offerOptionalTools(), offerContainerBuild(),
    // displaySuccessGraphic(), readActualPortsFromDockerCompose(), and getServerPort() live in InitSummaryDisplayTrait.
    
    /**
     * Determine project root directory
     * 
     * @return string
     */
    protected function determineProjectRoot(): string
    {
        $vendorDir = dirname(dirname(dirname(dirname(__DIR__))));
        
        if (basename($vendorDir) === 'vendor') {
            return dirname($vendorDir);
        }
        
        return getcwd() ?: '.';
    }
    
    
    /**
     * Determine package path
     * 
     * @return string
     */
    protected function determinePackagePath(): string
    {
        // First, try to detect if we're running from a Composer package installation
        $composerPath = dirname(dirname(dirname(dirname(__DIR__)))) . DIRECTORY_SEPARATOR . 'vendor' . DIRECTORY_SEPARATOR . 'gemvc' . DIRECTORY_SEPARATOR . $this->packageName;
        
        if (is_dir($composerPath . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'startup')) {
            $this->info("Using Composer package path: {$composerPath}");
            return $composerPath;
        }
        
        // Fallback to development paths
        $devPaths = [
            dirname(dirname(dirname(__DIR__))),
            dirname(dirname(dirname(dirname(__DIR__)))) . DIRECTORY_SEPARATOR . 'gemvc' . DIRECTORY_SEPARATOR . 'library',
            dirname(dirname(dirname(dirname(__DIR__)))) . DIRECTORY_SEPARATOR . 'gemvc' . DIRECTORY_SEPARATOR . 'framework',
            dirname(dirname(dirname(dirname(__DIR__)))) . DIRECTORY_SEPARATOR . 'gemvc' . DIRECTORY_SEPARATOR . $this->packageName
        ];
        
        foreach ($devPaths as $path) {
            if (file_exists($path . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'startup')) {
                $this->info("Using development package path: {$path}");
                return $path;
            }
        }
        
        $currentDir = dirname(dirname(dirname(__FILE__)));
        $this->warning("Using fallback package path: {$currentDir}");
        return $currentDir;
    }
    
    /**
     * Get the destination path for a file, handling special mappings
     * 
     * @param string $fileName
     * @return string
     */
    protected function getDestinationPath(string $fileName): string
    {
        $specialMappings = $this->getWebserverSpecificFileMappings();
        
        if (isset($specialMappings[$fileName])) {
            $destPath = $this->basePath . '/' . $specialMappings[$fileName];
            
            // Ensure the target directory exists
            $targetDir = dirname($destPath);
            $this->fileSystem->ensureDirectoryExists($targetDir);
            
            return $destPath;
        }
        
        return $this->basePath . '/' . $fileName;
    }
    
    /**
     * Copy template files from startup directory
     * 
     * @param string $templateDir
     * @return void
     * @throws \RuntimeException
     */
    protected function copyTemplateFiles(string $templateDir): void
    {
        if (!is_dir($templateDir)) {
            throw new \RuntimeException("Template directory not found: {$templateDir}");
        }
        
        $webserverType = ucfirst($this->getWebserverType());
        $this->info("Using {$webserverType} startup template");
        
        $files = array_diff(scandir($templateDir), ['.', '..']);
        
        foreach ($files as $file) {
            $sourcePath = $templateDir . '/' . $file;
            
            // Skip directories
            if (is_dir($sourcePath)) {
                continue;
            }
            
            $destPath = $this->getDestinationPath($file);
            $this->fileSystem->copyFileWithConfirmation($sourcePath, $destPath, $file);
        }
    }
    
    /**
     * Copy a directory if it exists
     * Helper method to avoid code duplication when copying webserver-specific directories
     * 
     * @param string $sourcePath Source directory path
     * @param string $targetPath Target directory path
     * @param string $dirName Friendly name for logging (e.g., 'Public files', 'Templates')
     * @return void
     */
    protected function copyDirectoryIfExists(
        string $sourcePath,
        string $targetPath,
        string $dirName = 'Directory'
    ): void
    {
        if (!is_dir($sourcePath)) {
            $this->warning("{$dirName} directory not found: {$sourcePath}");
            return;
        }
        
        // Ensure target directory exists
        $this->fileSystem->createDirectoryIfNotExists($targetPath);
        
        // Copy all contents
        $this->fileSystem->copyDirectoryContents($sourcePath, $targetPath);
        
        $this->info("Copied {$dirName} to: {$targetPath}");
    }
    
    /**
     * Check if a package is installed
     * 
     * @param string $packageName
     * @return bool
     */
    protected function isPackageInstalled(string $packageName): bool
    {
        $composerLockFile = getcwd() . '/composer.lock';
        if (!file_exists($composerLockFile)) {
            return false;
        }
        
        $lockContent = file_get_contents($composerLockFile);
        if ($lockContent === false) {
            return false;
        }
        
        return strpos($lockContent, '"name": "' . $packageName . '"') !== false;
    }
    
    /**
     * Install a package via composer
     * 
     * @param string $packageName
     * @return bool True if installation succeeded, false otherwise
     */
    protected function installPackage(string $packageName): bool
    {
        $this->info("Installing {$packageName}...");
        
        $command = "composer require {$packageName}";
        $output = [];
        $returnCode = 0;
        
        exec($command . ' 2>&1', $output, $returnCode);
        
        if ($returnCode === 0) {
            $this->info("✓ {$packageName} installed successfully!");
            return true;
        } else {
            $this->error("Failed to install {$packageName}:");
            $this->error(implode("\n", $output));
            $this->info("Please install manually: composer require {$packageName}");
            return false;
        }
    }
}