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
use Gemvc\CLI\InitComponents\InitFileOperations;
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
    protected InitFileOperations $initFiles;
    protected string $databaseDriver = 'mysql';
    /** True when driver came from --mysql/--postgres/--sqlite/--db= (not prompt/default). */
    protected bool $databaseDriverExplicit = false;
    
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
            $this->assertRuntimeEntryCompatibility();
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
            $this->info('Running in non-interactive mode — defaults are used; existing files are preserved');
        }
        
        $webserverType = ucfirst($this->getWebserverType());
        $this->info("Initializing GEMVC {$webserverType} project...");
        
        $this->basePath = (defined('PROJECT_ROOT') && constant('PROJECT_ROOT') !== null) ? constant('PROJECT_ROOT') : $this->determineProjectRoot();
        $this->packagePath = $this->determinePackagePath();
        
        // Directory helpers remain on FileSystemManager; file conflict policy is installer-scoped.
        $this->fileSystem = new FileSystemManager($this->nonInteractive, false);
        $this->initFiles = new InitFileOperations(
            $this->nonInteractive,
            function (string $message): void {
                $this->info($message);
            },
            function (string $message): void {
                $this->warning($message);
            },
            $this->basePath,
        );
    }

    /**
     * Enforce outcome policy for an installer file operation.
     *
     * - FAILED always aborts installation.
     * - SKIPPED is allowed for optional files (valid customizations preserved).
     * - For required files, SKIPPED is allowed only when the destination is already a usable artifact;
     *   missing/empty/unreadable required destinations still fail via {@see assertRequiredArtifactPresent()}.
     * - CREATED / UPDATED / UNCHANGED succeed.
     *
     * @throws \RuntimeException
     */
    protected function requireInitFileSuccess(string $status, string $context, bool $required = false): void
    {
        if ($status === InitFileOperations::FAILED) {
            throw new \RuntimeException("Filesystem operation failed: {$context}");
        }
        if ($required && $status === InitFileOperations::SKIPPED) {
            // Divergent existing content may be a valid customization; usability is checked separately.
            return;
        }
    }

    /**
     * Copy a scaffold file. Existing divergent content is preserved (non-interactive / decline).
     *
     * @param bool $required When true, a usable destination must exist after the operation
     *                       (or the mandatory source must be present to create it).
     *
     * @throws \RuntimeException
     */
    protected function copyScaffoldFile(string $sourceFile, string $destFile, string $fileName, bool $required = false): void
    {
        $sourceUsable = is_file($sourceFile) && !is_link($sourceFile) && is_readable($sourceFile);
        if (!$sourceUsable) {
            if ($required) {
                if ($this->isUsableRequiredArtifact($destFile)) {
                    $this->warning("Required scaffold source missing for {$fileName}; keeping existing destination");
                    return;
                }
                throw new \RuntimeException(
                    "Mandatory scaffold source missing for {$fileName} and no usable destination exists at {$destFile}"
                );
            }
            $this->warning("Optional scaffold source missing for {$fileName}; skipped");
            return;
        }

        $status = $this->initFiles->copyFile($sourceFile, $destFile, $fileName);
        $this->requireInitFileSuccess($status, $fileName, $required);
        if ($required) {
            $this->assertRequiredArtifactPresent($destFile, $fileName);
        }
    }

    /**
     * Require a usable runtime entry point, then fail only on known incompatible markers.
     *
     * Detectable: OpenSwoole entry vs classic Bootstrap entry.
     * Apache/Nginx/FrankenPHP classic share Bootstrap — customized classic index is allowed.
     * FrankenPHP classic vs worker file set is not separately selected by CLI today — limitation documented.
     *
     * @throws \RuntimeException
     */
    protected function assertRuntimeEntryCompatibility(): void
    {
        $indexPath = $this->basePath . DIRECTORY_SEPARATOR . 'index.php';
        $this->assertRequiredArtifactPresent($indexPath, 'index.php');

        $content = $this->readRequiredArtifactContent($indexPath, 'index.php');

        $type = strtolower($this->getWebserverType());
        $isSwooleEntry = str_contains($content, 'OpenSwooleServer');
        $isClassicEntry = str_contains($content, 'StandardHttpRequest')
            || (str_contains($content, 'Bootstrap') && !str_contains($content, 'OpenSwooleServer'));

        if ((str_contains($type, 'swoole') || $type === 'openswoole') && $isClassicEntry && !$isSwooleEntry) {
            throw new \RuntimeException(
                'Incompatible index.php for OpenSwoole: existing entry uses classic Bootstrap/StandardHttpRequest. '
                . 'Replace or remove index.php before initializing OpenSwoole, or keep the classic server.'
            );
        }
        if (in_array($type, ['apache', 'nginx', 'frankenphp'], true) && $isSwooleEntry) {
            throw new \RuntimeException(
                "Incompatible index.php for {$this->getWebserverType()}: existing entry uses OpenSwooleServer. "
                . 'Replace or remove index.php before initializing this runtime, or keep OpenSwoole.'
            );
        }
        // Undetectable custom entry without these markers: allowed conservatively (limitation).
        // FrankenPHP: CLI does not select classic-only vs worker-only mode; both scaffolds may be
        // copied when missing. Worker entry is worker.php + Caddyfile.worker (documented limitation).
    }

    /**
     * @throws \RuntimeException
     */
    protected function assertRequiredArtifactPresent(string $path, string $label): void
    {
        if (!$this->isUsableRequiredArtifact($path)) {
            throw new \RuntimeException(
                "Required artifact {$label} is missing, empty, unreadable, or not a usable regular file"
            );
        }
    }

    protected function isUsableRequiredArtifact(string $path): bool
    {
        if (is_link($path)) {
            $resolved = realpath($path);
            if ($resolved === false || !is_file($resolved) || !is_readable($resolved)) {
                return false;
            }
            if (!$this->initFiles->isInsideProject($resolved)) {
                return false;
            }
            $content = file_get_contents($resolved);
            return $content !== false && $content !== '';
        }

        if (!is_file($path) || !is_readable($path)) {
            return false;
        }
        $content = file_get_contents($path);
        return $content !== false && $content !== '';
    }

    /**
     * @throws \RuntimeException
     */
    protected function readRequiredArtifactContent(string $path, string $label): string
    {
        if (is_link($path)) {
            $resolved = realpath($path);
            if ($resolved === false || !$this->initFiles->isInsideProject($resolved)) {
                throw new \RuntimeException("Required artifact {$label} symlink is unsafe or unresolvable");
            }
            $path = $resolved;
        }
        $content = file_get_contents($path);
        if ($content === false || $content === '') {
            throw new \RuntimeException("Required artifact {$label} is empty or unreadable");
        }
        return $content;
    }

    /**
     * Create a project directory after InitFileOperations containment checks.
     *
     * @throws \RuntimeException
     */
    protected function ensureProjectDirectory(string $path): void
    {
        if (!$this->initFiles->ensureDirectory($path)) {
            throw new \RuntimeException("Failed to create or validate project directory: {$path}");
        }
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
        
        foreach ($allDirectories as $dir) {
            $this->ensureProjectDirectory($this->basePath . '/' . $dir);
        }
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
        $this->ensureProjectDirectory(dirname($destFile));
        
        // Optional: applications commonly customize Index.php.
        $this->copyScaffoldFile($sourceFile, $destFile, 'appIndex.php', false);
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
            $this->ensureProjectDirectory($targetFolderPath);
            
            // Optional sample code — SKIPPED conflicts are preserved, only FAILED aborts.
            $statuses = $this->initFiles->copyDirectoryContents($sourceFolderPath, $targetFolderPath);
            if ($this->initFiles->hasFailure($statuses)) {
                throw new \RuntimeException("Failed while copying init example folder: {$folder}");
            }
            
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
        $possibleLibraryPaths = [];
        if (class_exists(\Composer\InstalledVersions::class, false)) {
            $installed = \Composer\InstalledVersions::getInstallPath('gemvc/library');
            if (is_string($installed) && $installed !== '') {
                $possibleLibraryPaths[] = $installed;
            }
        }
        $possibleLibraryPaths[] = dirname($this->packagePath) . DIRECTORY_SEPARATOR . 'library';
        $possibleLibraryPaths[] = $this->packagePath;

        $sourceReadme = null;
        foreach ($possibleLibraryPaths as $libraryPath) {
            $testPath = $libraryPath . DIRECTORY_SEPARATOR . 'PROJECT_README.md';
            if (file_exists($testPath)) {
                $sourceReadme = $testPath;
                break;
            }
        }
        if ($sourceReadme === null) {
            $this->warning('Source PROJECT_README.md not found — skipping README copy');
            return;
        }

        $status = $this->initFiles->copyFile(
            $sourceReadme,
            $this->basePath . DIRECTORY_SEPARATOR . 'README.md',
            'README.md'
        );
        $this->requireInitFileSuccess($status, 'README.md', false);
    }
    
    /**
     * Copy templates folder to project root via InitFileOperations (F-04).
     *
     * @return void
     */
    protected function copyTemplatesFolder(): void
    {
        $sourceTemplatesPath = $this->packagePath . '/src/CLI/templates';
        $targetTemplatesPath = $this->basePath . '/templates';
        if (!is_dir($sourceTemplatesPath)) {
            $this->warning("Templates directory not found: {$sourceTemplatesPath}");
            return;
        }
        $this->ensureProjectDirectory($targetTemplatesPath);
        $statuses = $this->initFiles->copyDirectoryContents($sourceTemplatesPath, $targetTemplatesPath);
        if ($this->initFiles->hasFailure($statuses)) {
            throw new \RuntimeException('Failed while copying templates/');
        }
    }
    
    /**
     * Merge required App\* PSR-4 mappings into composer.json without replacing the file.
     *
     * Uses object-preserving JSON decode/encode so empty objects (`{}`) are not rewritten
     * as arrays (`[]`). Unknown fields and nested custom metadata are retained.
     * When no mappings need to be added, the file is left byte-identical.
     *
     * @return void
     * @throws \RuntimeException
     */
    protected function setupPsr4Autoload(): void
    {
        $composerJsonPath = $this->basePath . '/composer.json';
        $this->info('Configuring PSR-4 autoload...');

        $createdNew = false;
        /** @var \stdClass $composerJson */
        $composerJson = new \stdClass();

        if (is_link($composerJsonPath)) {
            throw new \RuntimeException('composer.json is a symbolic link; refusing to modify it automatically');
        }

        if (file_exists($composerJsonPath)) {
            if (!is_readable($composerJsonPath)) {
                throw new \RuntimeException("composer.json exists but is not readable: {$composerJsonPath}");
            }
            if (is_dir($composerJsonPath)) {
                throw new \RuntimeException('composer.json path is a directory; refusing to modify it');
            }
            $content = file_get_contents($composerJsonPath);
            if ($content === false) {
                throw new \RuntimeException("Failed to read composer.json: {$composerJsonPath}");
            }
            $decoded = json_decode($content, false);
            if (json_last_error() !== JSON_ERROR_NONE) {
                throw new \RuntimeException(
                    'composer.json is malformed (' . json_last_error_msg() . '); refusing to replace it. Fix the file and re-run init.'
                );
            }
            if (!$decoded instanceof \stdClass) {
                throw new \RuntimeException('composer.json root must be a JSON object; refusing to replace it.');
            }
            $this->assertComposerManifestStructure($decoded);
            $composerJson = $decoded;
        } else {
            $createdNew = true;
            $composerJson = (object) [
                'name' => 'app/gemvc-project',
                'description' => 'GEMVC application',
                'type' => 'project',
                'require' => (object) [
                    'php' => '^8.2',
                    'gemvc/library' => '^5.0',
                ],
                'autoload' => (object) [
                    'psr-4' => new \stdClass(),
                ],
            ];
        }

        if (!isset($composerJson->autoload)) {
            $composerJson->autoload = new \stdClass();
        } elseif (!$composerJson->autoload instanceof \stdClass) {
            throw new \RuntimeException('composer.json "autoload" must be a JSON object when present');
        }

        if (!isset($composerJson->autoload->{'psr-4'})) {
            $composerJson->autoload->{'psr-4'} = new \stdClass();
        } elseif (!$composerJson->autoload->{'psr-4'} instanceof \stdClass) {
            // Empty JSON array [] decodes to array — reject non-object map shapes.
            throw new \RuntimeException('composer.json "autoload.psr-4" must be a JSON object when present');
        }

        $psr4 = $composerJson->autoload->{'psr-4'};
        $changed = $createdNew;
        foreach (self::BASE_PSR4_AUTOLOAD as $namespace => $path) {
            if (!property_exists($psr4, $namespace)) {
                $psr4->{$namespace} = $path;
                $changed = true;
                continue;
            }
            $existing = $psr4->{$namespace};
            if (is_string($existing)) {
                if ($existing !== $path) {
                    throw new \RuntimeException(
                        "Conflicting PSR-4 mapping for {$namespace}: existing '{$existing}' is incompatible with "
                        . "required '{$path}'. Generated App classes would not autoload. Fix composer.json and re-run init."
                    );
                }
                continue;
            }
            if (is_array($existing)) {
                $paths = [];
                foreach ($existing as $entry) {
                    if (!is_string($entry)) {
                        throw new \RuntimeException(
                            "composer.json autoload.psr-4.{$namespace} has an unsupported multi-path shape; refusing to continue."
                        );
                    }
                    $paths[] = $entry;
                }
                if (!in_array($path, $paths, true)) {
                    throw new \RuntimeException(
                        "Conflicting PSR-4 mapping for {$namespace}: existing multi-directory list does not include "
                        . "required '{$path}'. Refusing to silently modify the mapping."
                    );
                }
                // Compatible multi-directory mapping — leave untouched.
                continue;
            }
            throw new \RuntimeException(
                "composer.json autoload.psr-4.{$namespace} has an unsupported shape; refusing to continue."
            );
        }
        $composerJson->autoload->{'psr-4'} = $psr4;

        if (!$createdNew && !$changed) {
            $this->info('✓ PSR-4 autoload unchanged');
            return;
        }

        $updatedJson = json_encode($composerJson, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        if ($updatedJson === false) {
            throw new \RuntimeException('Failed to encode composer.json');
        }
        $updatedJson .= "\n";

        if (!$createdNew) {
            $existingRaw = file_get_contents($composerJsonPath);
            if ($existingRaw === false) {
                throw new \RuntimeException("Failed to re-read composer.json before write: {$composerJsonPath}");
            }
            if (hash('sha256', $existingRaw) === hash('sha256', $updatedJson)) {
                $this->info('✓ PSR-4 autoload unchanged');
                return;
            }
        }

        if (!is_writable($this->basePath) || (file_exists($composerJsonPath) && !is_writable($composerJsonPath))) {
            throw new \RuntimeException("composer.json is not writable: {$composerJsonPath}");
        }

        $status = $this->initFiles->replaceFile($composerJsonPath, $updatedJson, 'composer.json');
        if ($status === InitFileOperations::FAILED) {
            throw new \RuntimeException('Failed to update composer.json atomically');
        }

        $this->info($createdNew ? '✓ Created composer.json with PSR-4 autoload' : '✓ PSR-4 autoload configured');
    }

    /**
     * Validate Composer object/map shapes beyond JSON syntax (object-preserving decode).
     *
     * @throws \RuntimeException
     */
    protected function assertComposerManifestStructure(\stdClass $composerJson): void
    {
        if (property_exists($composerJson, 'name') && !is_string($composerJson->name)) {
            throw new \RuntimeException('composer.json "name" must be a string when present');
        }
        foreach (['require', 'require-dev', 'conflict', 'replace', 'provide'] as $depKey) {
            if (!property_exists($composerJson, $depKey)) {
                continue;
            }
            $section = $composerJson->{$depKey};
            if (!$section instanceof \stdClass) {
                throw new \RuntimeException("composer.json \"{$depKey}\" must be a JSON object/map when present");
            }
            foreach (get_object_vars($section) as $package => $constraint) {
                if (!is_string($package) || !is_string($constraint)) {
                    throw new \RuntimeException("composer.json \"{$depKey}\" entries must be string => string");
                }
            }
        }
        if (property_exists($composerJson, 'autoload')) {
            if (!$composerJson->autoload instanceof \stdClass) {
                throw new \RuntimeException('composer.json "autoload" must be a JSON object when present');
            }
            if (property_exists($composerJson->autoload, 'psr-4')
                && !$composerJson->autoload->{'psr-4'} instanceof \stdClass) {
                throw new \RuntimeException('composer.json "autoload.psr-4" must be a JSON object when present');
            }
        }
        if (property_exists($composerJson, 'scripts') && !$composerJson->scripts instanceof \stdClass) {
            throw new \RuntimeException('composer.json "scripts" must be a JSON object when present');
        }
        if (property_exists($composerJson, 'config') && !$composerJson->config instanceof \stdClass) {
            throw new \RuntimeException('composer.json "config" must be a JSON object when present');
        }
        if (property_exists($composerJson, 'extra') && !$composerJson->extra instanceof \stdClass) {
            throw new \RuntimeException('composer.json "extra" must be a JSON object when present');
        }
        // repositories may be a list (array) or object map in Composer — allow both.
        if (property_exists($composerJson, 'repositories')
            && !($composerJson->repositories instanceof \stdClass || is_array($composerJson->repositories))) {
            throw new \RuntimeException('composer.json "repositories" must be an array or object when present');
        }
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
            $this->ensureProjectDirectory(dirname($destPath));
            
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
        
        $scanned = scandir($templateDir);
        if ($scanned === false) {
            throw new \RuntimeException("Failed to list template directory: {$templateDir}");
        }
        $files = array_diff($scanned, ['.', '..']);
        
        foreach ($files as $file) {
            $sourcePath = $templateDir . '/' . $file;
            
            // Skip directories
            if (is_dir($sourcePath)) {
                continue;
            }
            
            $destPath = $this->getDestinationPath($file);
            // Legacy helper path: treat as optional to avoid surprising required-file failures.
            $required = ($file === 'index.php');
            $this->copyScaffoldFile($sourcePath, $destPath, $file, $required);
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
        $this->ensureProjectDirectory($targetPath);
        
        $statuses = $this->initFiles->copyDirectoryContents($sourcePath, $targetPath);
        if ($this->initFiles->hasFailure($statuses)) {
            throw new \RuntimeException("Failed while copying {$dirName} to: {$targetPath}");
        }
        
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