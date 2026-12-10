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

    protected string $basePath = '';
    protected string $packagePath = '';
    protected string $packageName = 'swoole';
    protected bool $nonInteractive = false;
    protected FileSystemManager $fileSystem;
    protected InitFileOperations $initFiles;
    protected string $databaseDriver = 'mysql';
    /** True when driver came from --mysql/--postgres/--sqlite/--db= (not prompt/default). */
    protected bool $databaseDriverExplicit = false;
    /**
     * Phase 7b F-80: optional Docker automation may build/start only when true.
     * Never inferred from Compose file existence alone.
     */
    protected bool $dockerAutomationReady = false;
    /**
     * F-93: the same validated builder must be reused from offerDockerServices()
     * through offerContainerBuild() so the readiness snapshot is not discarded.
     */
    protected ?DockerContainerBuilder $dockerContainerBuilder = null;
    /** True when createEnvFile() created .env during this init run (F-89). */
    protected bool $envCreatedThisRun = false;

    /**
     * Phase 7d optional-operation outcomes (mandatory init success is independent).
     *
     * Keys: local_wrapper, global_cli, docker_config, docker_build, optional_tools
     * plus optional_tools.phpstan|phpunit|pest when the additive cli-dev API is present.
     *
     * @var array<string, array{status: string, reason: string|null}>
     */
    protected array $optionalOperationOutcomes = [];
    
    // Base PSR-4 autoload configuration (common for all webservers)
    // App\CLI\Commands\ is explicit so lowercase app/CLI/commands/ resolves on case-sensitive FS (F-130).
    protected const BASE_PSR4_AUTOLOAD = [
        'App\\Api\\' => 'app/api/',
        'App\\Controller\\' => 'app/controller/',
        'App\\Model\\' => 'app/model/',
        'App\\Table\\' => 'app/table/',
        'App\\CLI\\Commands\\' => 'app/CLI/commands/',
    ];
    
    // Base required directories (common for all webservers)
    protected const BASE_REQUIRED_DIRECTORIES = [
        'app',
        'app/api',
        'app/controller',
        'app/model',
        'app/table',
        'app/CLI',
        // app/CLI/commands is created after PSR-4 merge from the effective mapping (F-130).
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
     * Resolved Composer argv prefix for mandatory operations (F-19 / F-30 / F-31).
     * Examples: ['/usr/bin/composer'] or [PHP_BINARY, '/path/composer.phar']
     *
     * @var list<string>|null
     */
    protected ?array $composerInvocation = null;

    /**
     * Template Method — initialization order (Phase 3):
     * validate inputs → reconcile env → prerequisites → mutations →
     * mandatory Composer autoload → optional ops → success.
     *
     * Failures after mutations begin may leave partial scaffolds; re-run preserves
     * divergent existing files (Phase 2). No transaction-wide rollback.
     *
     * @return bool
     */
    final public function execute(): bool
    {
        try {
            // F-98: every init run starts with a clean optional-outcome session.
            $this->resetOptionalOperationOutcomes();
            // 4. Paths and non-mutating helpers
            $this->initializeProject();
            // 5–6. Database args + existing .env (fail before scaffold mutations)
            $this->databaseDriver = $this->resolveDatabaseDriver();
            $this->reconcileExistingEnvConfiguration();
            // 7. Mandatory prerequisites (Composer availability, runtime packages)
            $this->assertComposerAvailable();
            $this->assertRuntimePrerequisites();
            // 8. Protected scaffold / configuration mutations
            $this->setupProjectStructure();
            $this->copyCommonProjectFiles();
            $this->copyWebserverSpecificFiles();
            $this->assertRuntimeEntryCompatibility();
            $this->setupPsr4Autoload();
            $this->ensureCliCommandsDirectory();
            $this->createEnvFile();
            // 9. Mandatory Composer autoload
            $this->finalizeAutoload();
            // Global command after mandatory Composer (deferred path; not redesigned)
            $this->createGlobalCommand();
            // 10. Optional operations
            $this->offerDockerServices();
            $this->displayNextSteps();
            $this->offerOptionalTools();
            $this->offerContainerBuild();
            // 11. Success only after mandatory steps
            $this->displaySuccessGraphic();

            return true;
        } catch (\Exception $e) {
            // Prefer return false over Command::error() (which exits) so the dispatcher
            // can report a non-zero status without bypassing execute(): bool.
            $this->write('Project initialization failed: ' . $e->getMessage() . "\n", CliColor::Red);
            return false;
        }
    }

    /**
     * Runtime-specific mandatory checks before mutations. Default: none.
     *
     * @throws \RuntimeException
     */
    protected function assertRuntimePrerequisites(): void
    {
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
        // F-116: mandatory template preflight after helpers exist, before scaffold mutations.
        $this->assertMandatoryScaffoldPreflight();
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
     * Package-owned sources (when {@see $packagePath} is set) must pass
     * {@see isUsableContainedPackageSourceFile()} so escaping parent-directory
     * symlinks cannot be treated as ordinary missing templates (F-115).
     *
     * @param bool $required When true, a usable destination must exist after the operation
     *                       (or the mandatory source must be present to create it).
     *
     * @throws \RuntimeException
     */
    protected function copyScaffoldFile(string $sourceFile, string $destFile, string $fileName, bool $required = false): void
    {
        $sourcePresent = is_link($sourceFile) || file_exists($sourceFile);
        // Production init always sets packagePath before scaffold copies.
        $sourceUsable = $this->packagePath !== ''
            ? $this->isUsableContainedPackageSourceFile($sourceFile, $this->packagePath)
            : (is_file($sourceFile) && !is_link($sourceFile) && is_readable($sourceFile));

        if (!$sourceUsable) {
            if ($sourcePresent && $this->packagePath !== '') {
                throw new \RuntimeException(
                    "Scaffold source for {$fileName} is unsafe, unreadable, or escapes the verified package root: {$sourceFile}"
                );
            }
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
        // Templates load only from the verified library package root (F-12).
        $commonPath = $this->packagePath . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'startup' . DIRECTORY_SEPARATOR . 'common';
        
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
     * Find the startup template path under the verified library package root (F-12).
     *
     * @return string
     * @throws \RuntimeException
     */
    protected function findStartupPath(): string
    {
        $directoryName = $this->resolveStartupDirectoryName();
        $path = $this->packagePath
            . DIRECTORY_SEPARATOR . 'src'
            . DIRECTORY_SEPARATOR . 'startup'
            . DIRECTORY_SEPARATOR . $directoryName;

        if (is_dir($path) && is_readable($path)) {
            $this->info("Found {$directoryName} startup directory: {$path}");

            return $path;
        }

        throw new \RuntimeException(
            "Startup directory not found for {$directoryName} under verified package path: {$path}"
        );
    }

    /**
     * Map runtime webserver type to src/startup/{directory} name.
     */
    protected function resolveStartupDirectoryName(): string
    {
        $webserverType = strtolower($this->getWebserverType());
        $webserverTypeMap = [
            'openswoole' => 'swoole',
            'swoole' => 'swoole',
            'nginx' => 'nginx',
            'apache' => 'apache',
            'frankenphp' => 'frankenphp',
        ];

        return $webserverTypeMap[$webserverType] ?? $webserverType;
    }
    
    /**
     * Legacy helper that copied common startup files via raw copy().
     *
     * Production reachability (F-115 inspection): not called from execute(),
     * copyCommonProjectFiles(), Init* subclasses, or any other in-tree caller.
     * Supported initialization uses copyCommonProjectFiles() → copyUserFiles() /
     * copyAppIndexFile() → copyScaffoldFile() / InitFileOperations instead.
     * Retained as a protected method for BC; not expanded or wired back in.
     *
     * @return void
     */
    protected function copyCommonFiles(): void
    {
        $commonPath = $this->packagePath . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'startup' . DIRECTORY_SEPARATOR . 'common';
        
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
     * Ensure the application CLI commands directory exists for the effective PSR-4 path (F-130).
     *
     * Creates only one directory — the mapped path when present, otherwise the canonical
     * lowercase convention — so case-sensitive filesystems never get both Commands/ and commands/.
     */
    protected function ensureCliCommandsDirectory(): void
    {
        $relative = $this->resolveEffectiveCliCommandsDirectory();
        $this->ensureProjectDirectory($this->basePath . '/' . $relative);
    }

    /**
     * Relative directory for App\CLI\Commands\ from composer.json, or the canonical default.
     */
    protected function resolveEffectiveCliCommandsDirectory(): string
    {
        $default = 'app/CLI/commands';
        $composerJsonPath = $this->basePath . '/composer.json';
        if (!is_file($composerJsonPath) || is_link($composerJsonPath)) {
            return $default;
        }
        $raw = file_get_contents($composerJsonPath);
        if ($raw === false) {
            return $default;
        }
        $decoded = json_decode($raw, false);
        if (!$decoded instanceof \stdClass
            || !isset($decoded->autoload)
            || !$decoded->autoload instanceof \stdClass
            || !isset($decoded->autoload->{'psr-4'})
            || !$decoded->autoload->{'psr-4'} instanceof \stdClass
        ) {
            return $default;
        }
        $psr4 = $decoded->autoload->{'psr-4'};
        $ns = 'App\\CLI\\Commands\\';
        if (!property_exists($psr4, $ns)) {
            return $default;
        }
        $mapped = $psr4->{$ns};
        if (is_string($mapped) && $mapped !== '') {
            return trim(str_replace('\\', '/', $mapped), '/');
        }
        if (is_array($mapped)) {
            foreach ($mapped as $entry) {
                if (!is_string($entry) || $entry === '') {
                    continue;
                }
                $norm = trim(str_replace('\\', '/', $entry), '/');
                if ($norm === $default) {
                    return $default;
                }
            }
            foreach ($mapped as $entry) {
                if (is_string($entry) && $entry !== '') {
                    return trim(str_replace('\\', '/', $entry), '/');
                }
            }
        }

        return $default;
    }

    /**
     * Whether an existing App\CLI\Commands\ path may be left unchanged vs the canonical mapping.
     *
     * Uses directory identity evidence only — never strcasecmp as filesystem proof (F-130).
     * Ambiguity between app/CLI/commands/ and app/CLI/Commands/ is enforced separately via
     * {@see assertCliCommandsDirectoriesNotAmbiguous()} (F-133) before mapping branches.
     */
    protected function isPreservableCliCommandsPsr4Path(string $existing, string $required): bool
    {
        $existingId = $this->directoryIdentity($this->absoluteProjectPath($existing));
        $requiredId = $this->directoryIdentity($this->absoluteProjectPath($required));

        if ($existingId !== null && $requiredId !== null) {
            // Same directory object — preserve user spelling (case-insensitive volumes).
            return $existingId === $requiredId;
        }
        if ($existingId !== null) {
            // Only the mapped directory exists — preserve (uppercase Commands projects).
            return true;
        }
        if ($requiredId !== null) {
            // Required (canonical) directory exists but mapped path does not — autoload would miss commands.
            return false;
        }

        // Neither exists yet — preserve explicit mapping; ensureCliCommandsDirectory
        // will create only the mapped path, not both spellings.
        return true;
    }

    /**
     * Reject when lowercase and uppercase CLI command directories both exist as distinct directories.
     *
     * Invoked unconditionally from {@see setupPsr4Autoload()} so exact canonical mappings,
     * multi-directory lists, and missing mappings cannot bypass the check (F-133).
     *
     * @throws \RuntimeException
     */
    protected function assertCliCommandsDirectoriesNotAmbiguous(): void
    {
        if (!$this->cliCommandsDirectoriesAreAmbiguous()) {
            return;
        }

        throw new \RuntimeException(
            'Ambiguous application CLI command directories: both app/CLI/commands/ and '
            . 'app/CLI/Commands/ exist as distinct paths. Keep one directory and align '
            . 'composer.json autoload.psr-4 App\\CLI\\Commands\\ before re-running init.'
        );
    }

    /**
     * True when lowercase and uppercase CLI command directories both exist as distinct directories.
     *
     * Uses device+inode identity. On case-insensitive volumes both spellings resolve to the
     * same directory object. When identity cannot be established for either path, do not claim
     * they are the same directory (treat as ambiguous).
     */
    protected function cliCommandsDirectoriesAreAmbiguous(): bool
    {
        $lower = $this->basePath . '/app/CLI/commands';
        $upper = $this->basePath . '/app/CLI/Commands';
        if (!is_dir($lower) || !is_dir($upper)) {
            return false;
        }
        $lowerId = $this->directoryIdentity($lower);
        $upperId = $this->directoryIdentity($upper);
        if ($lowerId === null || $upperId === null) {
            // Cannot prove sameness — fail closed for ambiguity policy.
            return true;
        }

        return $lowerId !== $upperId;
    }

    /**
     * Stable directory identity for ambiguity / preservation checks (F-130 / F-133).
     *
     * @return array{dev: int|string, ino: int|string}|null
     */
    private function directoryIdentity(string $absolutePath): ?array
    {
        clearstatcache(true, $absolutePath);
        if (!is_dir($absolutePath)) {
            return null;
        }
        $stat = @stat($absolutePath);
        if ($stat === false) {
            return null;
        }

        return ['dev' => $stat['dev'], 'ino' => $stat['ino']];
    }

    /**
     * @param string $relative composer.json PSR-4 path entry
     */
    private function absoluteProjectPath(string $relative): string
    {
        return $this->basePath . '/' . trim(str_replace('\\', '/', $relative), '/');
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
        // F-133: ambiguity is independent of mapping-selection branches (exact match,
        // multi-directory inclusion, missing key, or preservation helper).
        $this->assertCliCommandsDirectoriesNotAmbiguous();
        $changed = $createdNew;
        foreach (self::BASE_PSR4_AUTOLOAD as $namespace => $path) {
            if (!property_exists($psr4, $namespace)) {
                $psr4->{$namespace} = $path;
                $changed = true;
                continue;
            }
            $existing = $psr4->{$namespace};
            if (is_string($existing)) {
                if ($existing === $path) {
                    continue;
                }
                // F-130: never treat strcasecmp as filesystem equivalence. Leave only when
                // filesystem evidence shows the existing mapping is safe to preserve.
                if ($namespace === 'App\\CLI\\Commands\\'
                    && $this->isPreservableCliCommandsPsr4Path($existing, $path)
                ) {
                    continue;
                }
                throw new \RuntimeException(
                    "Conflicting PSR-4 mapping for {$namespace}: existing '{$existing}' is incompatible with "
                    . "required '{$path}'. Generated App classes would not autoload. Fix composer.json and re-run init."
                );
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
                    $preservable = false;
                    if ($namespace === 'App\\CLI\\Commands\\') {
                        foreach ($paths as $entry) {
                            if ($this->isPreservableCliCommandsPsr4Path($entry, $path)) {
                                $preservable = true;
                                break;
                            }
                        }
                    }
                    if (!$preservable) {
                        throw new \RuntimeException(
                            "Conflicting PSR-4 mapping for {$namespace}: existing multi-directory list does not include "
                            . "required '{$path}'. Refusing to silently modify the mapping."
                        );
                    }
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
     * Ensure a Composer executable is available before project mutations (F-19 / F-30 / F-31).
     *
     * @throws \RuntimeException
     */
    protected function assertComposerAvailable(): void
    {
        $invocation = $this->resolveComposerInvocation();
        if ($invocation === null) {
            throw new \RuntimeException(
                'Composer is not available. Install Composer and ensure a usable '
                . '`composer` executable (or project-local composer.phar) is available, then re-run init. '
                . 'COMPOSER_BINARY must be an executable or PHAR path (not a shell command).'
            );
        }
        $this->composerInvocation = $invocation;
        $this->info('✓ Composer available');
    }

    /**
     * Finalize autoload by running composer dump-autoload in the project root (mandatory).
     *
     * @throws \RuntimeException
     */
    protected function finalizeAutoload(): void
    {
        $this->info('Finalizing autoload...');
        $this->runComposerInProject(['dump-autoload']);
        $this->info('✓ Autoload finalized');
    }

    /**
     * Resolve Composer as an argv prefix (executable path, or PHP_BINARY + phar).
     * COMPOSER_BINARY is treated strictly as a path — never as a shell command string.
     *
     * @return list<string>|null
     */
    protected function resolveComposerInvocation(): ?array
    {
        $envBinary = getenv('COMPOSER_BINARY');
        if (is_string($envBinary) && $envBinary !== '') {
            // Explicit override: do not silently fall back to PATH when unusable.
            $fromEnv = $this->normalizeComposerPath($envBinary);
            if ($fromEnv === null) {
                return null;
            }
            return $this->isUsableComposerInvocation($fromEnv) ? $fromEnv : null;
        }

        $candidates = PHP_OS_FAMILY === 'Windows'
            ? ['composer.bat', 'composer.cmd', 'composer', 'composer.phar']
            : ['composer', 'composer.phar'];

        foreach ($candidates as $candidate) {
            $invocation = $this->normalizeComposerPath($candidate);
            if ($invocation !== null && $this->isUsableComposerInvocation($invocation)) {
                return $invocation;
            }
        }

        if ($this->basePath !== '') {
            $projectPhar = $this->basePath . DIRECTORY_SEPARATOR . 'composer.phar';
            $invocation = $this->normalizeComposerPath($projectPhar);
            if ($invocation !== null && $this->isUsableComposerInvocation($invocation)) {
                return $invocation;
            }
        }

        return null;
    }

    /**
     * Convert a user/env/PATH candidate into a safe argv prefix.
     * Rejects shell-like values; supports paths with spaces; resolves relative paths.
     *
     * @return list<string>|null
     */
    protected function normalizeComposerPath(string $candidate): ?array
    {
        $trimmed = trim($candidate);
        if ($trimmed === '') {
            return null;
        }
        // Reject shell metacharacters / multi-token shell commands.
        if (preg_match('/[;|&<>`$()\n\r]/', $trimmed) === 1) {
            return null;
        }
        // Disallow unquoted multi-argument shell forms like "composer --version".
        // Paths may contain spaces; they must still be a single path token from env.
        if (preg_match('/(^|\s)--/', $trimmed) === 1) {
            return null;
        }

        $path = $trimmed;
        $knownLaunchers = ['composer', 'composer.bat', 'composer.cmd'];
        if (!$this->isAbsolutePath($path)) {
            // Bare known launcher names stay unresolved for PATH lookup.
            if (in_array(strtolower($path), $knownLaunchers, true)) {
                return [$path];
            }
            $base = $this->basePath !== '' ? $this->basePath : (getcwd() ?: '');
            if ($base === '') {
                return null;
            }
            $path = $base . DIRECTORY_SEPARATOR . $path;
        }

        if (str_ends_with(strtolower($path), '.phar')) {
            if (!is_file($path) || !is_readable($path)) {
                return null;
            }
            return [PHP_BINARY, $path];
        }

        // Filesystem executables must exist as readable files (supports paths with spaces).
        if ((!is_file($path) && !is_link($path)) || !is_readable($path)) {
            // Allow unresolved PATH launchers only for known Composer names.
            if (in_array(strtolower(basename($path)), $knownLaunchers, true)
                && !str_contains($trimmed, '/')
                && !str_contains($trimmed, '\\')) {
                return [$trimmed];
            }
            return null;
        }

        return [$path];
    }

    private function isAbsolutePath(string $path): bool
    {
        if (str_starts_with($path, '/') || str_starts_with($path, '\\')) {
            return true;
        }
        return (bool) preg_match('#^[A-Za-z]:[\\\\/]#', $path);
    }

    /**
     * @param list<string> $invocation
     */
    private function isUsableComposerInvocation(array $invocation): bool
    {
        return $this->runComposerProcess(
            $invocation,
            ['--no-interaction', '--version'],
            $this->basePath !== '' ? $this->basePath : (getcwd() ?: sys_get_temp_dir())
        ) === 0;
    }

    /**
     * Run Composer in {@see $basePath} without changing the process CWD (proc_open cwd).
     *
     * @param list<string> $arguments e.g. ['dump-autoload']
     * @throws \RuntimeException
     */
    protected function runComposerInProject(array $arguments): void
    {
        if ($this->composerInvocation === null || $this->composerInvocation === []) {
            $this->assertComposerAvailable();
        }
        /** @var list<string> $invocation */
        $invocation = $this->composerInvocation;
        $cwd = $this->basePath;
        if ($cwd === '' || !is_dir($cwd)) {
            throw new \RuntimeException('Project root is not available for Composer execution');
        }

        $code = $this->runComposerProcess(
            $invocation,
            array_merge(['--no-interaction', '--no-ansi'], $arguments),
            $cwd
        );
        // Successful exit with empty output is OK (F-19).
        if ($code !== 0) {
            throw new \RuntimeException(
                'Mandatory Composer command failed (exit ' . $code . '). '
                . 'Fix Composer issues in the project root and re-run init. '
                . 'Composer diagnostics were not echoed to avoid leaking sensitive configuration.'
            );
        }
    }

    /**
     * Shell-free Composer execution via argument vector (no process-wide chdir).
     * stdin is closed immediately to prevent interactive prompts.
     * stdout/stderr are redirected to the platform null device so large Composer
     * output cannot fill pipe buffers and deadlock sequential draining (F-19).
     *
     * Windows note: `.bat` / `.cmd` PATH launchers under `bypass_shell` are best-effort
     * and not verified on this development platform. Prefer a PHP-invoked `composer.phar`
     * or a real executable path when targeting Windows.
     *
     * @param list<string> $invocation
     * @param list<string> $arguments
     */
    private function runComposerProcess(array $invocation, array $arguments, string $cwd): int
    {
        if ($invocation === []) {
            return 127;
        }
        $cmd = array_merge($invocation, $arguments);
        // Discard output without pipes — avoids stdout/stderr buffer deadlock and
        // keeps sensitive Composer diagnostics out of the installer process.
        $nullDevice = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
        $descriptors = [
            0 => ['pipe', 'r'], // closed immediately — never interactive
            1 => ['file', $nullDevice, 'w'],
            2 => ['file', $nullDevice, 'w'],
        ];
        $proc = @proc_open(
            $cmd,
            $descriptors,
            $pipes,
            $cwd,
            null,
            ['bypass_shell' => true]
        );
        if (!is_resource($proc)) {
            return 127;
        }
        if (isset($pipes[0]) && is_resource($pipes[0])) {
            fclose($pipes[0]);
        }
        return proc_close($proc);
    }
    
    /**
     * Offer Docker services installation
     * 
     * @return void
     */
    protected function offerDockerServices(): void
    {
        $this->dockerAutomationReady = false;
        $this->dockerContainerBuilder = null;
        $webserverType = strtolower($this->getWebserverType());
        $port = $this->getDefaultPort();
        
        $dockerInit = new DockerComposeInit(
            $this->basePath, 
            $this->nonInteractive, 
            $webserverType, 
            $port,
            $this->databaseDriver,
            $this->envCreatedThisRun
        );
        $dockerInit->offerDockerServices();
        $composeOutcome = $dockerInit->getDockerConfigSessionOutcome();

        if (!$dockerInit->isConfigurationReady()) {
            $this->recordOptionalOperation('docker_config', $composeOutcome);
            $this->recordOptionalOperation('docker_build', [
                'status' => 'skipped',
                'reason' => 'docker_config_not_ready',
            ]);

            return;
        }

        $containerBuilder = new DockerContainerBuilder(
            $this->basePath,
            $this->nonInteractive,
            $port,
            $webserverType
        );
        $containerBuilder->requireAutomationReady(true);
        $containerBuilder->setValidatedSnapshot($dockerInit->getReadinessSnapshot());
        $containerBuilder->setInitialServerPort();
        if (!$containerBuilder->isServerPortConfigReady()) {
            // F-100: Compose may exist, but configuration is incomplete until port reconciliation.
            $this->warning('Docker automation incomplete: APP_ENV_* reconciliation failed.');
            $this->dockerAutomationReady = false;
            $this->dockerContainerBuilder = null;
            $this->recordOptionalOperation('docker_config', [
                'status' => 'partial',
                'reason' => 'server_port_reconciliation_failed',
            ]);
            $this->recordOptionalOperation('docker_build', [
                'status' => 'skipped',
                'reason' => 'server_port_not_ready',
            ]);

            return;
        }
        // Preserve this validated instance for offerContainerBuild() (F-93).
        // F-100: configuration completed only after Compose readiness + port reconciliation.
        $this->dockerContainerBuilder = $containerBuilder;
        $this->dockerAutomationReady = true;
        $this->recordOptionalOperation('docker_config', [
            'status' => 'completed',
            'reason' => 'compose_and_port_ready',
        ]);
    }

    /**
     * F-98: clear optional outcomes for a new init run.
     */
    protected function resetOptionalOperationOutcomes(): void
    {
        $this->optionalOperationOutcomes = [];
        foreach (['local_wrapper', 'global_cli', 'docker_config', 'docker_build', 'optional_tools'] as $key) {
            $this->optionalOperationOutcomes[$key] = ['status' => 'not_attempted', 'reason' => null];
        }
    }

    /**
     * Phase 7d: record an optional-operation outcome (never affects execute(): bool).
     * Overrides the trait no-op hook (F-103).
     *
     * @param array{status: string, reason: string|null}|string $statusOrEntry
     */
    protected function recordOptionalOperation(
        string $key,
        array|string $statusOrEntry,
        ?string $reason = null
    ): void {
        if (is_array($statusOrEntry)) {
            $status = $this->normalizeOptionalStatus($statusOrEntry['status']);
            $reasonValue = $this->sanitizeOptionalReason($statusOrEntry['reason']);
            $this->optionalOperationOutcomes[$key] = [
                'status' => $status,
                'reason' => $reasonValue,
            ];

            return;
        }

        $this->optionalOperationOutcomes[$key] = [
            'status' => $this->normalizeOptionalStatus($statusOrEntry),
            'reason' => $this->sanitizeOptionalReason($reason),
        ];
    }

    /**
     * @return 'not_attempted'|'skipped'|'completed'|'partial'|'failed'|'unconfirmed'
     */
    private function normalizeOptionalStatus(mixed $status): string
    {
        if (!is_string($status)) {
            return 'unconfirmed';
        }

        return match ($status) {
            'not_attempted', 'skipped', 'completed', 'partial', 'failed', 'unconfirmed' => $status,
            default => 'unconfirmed',
        };
    }

    /**
     * F-102: allowlisted outcome reasons only (cli-dev F-96 + library-internal tokens).
     * Unknown alphanumeric tokens / hex secrets / control data → details_omitted.
     */
    protected function sanitizeOptionalReason(?string $reason): ?string
    {
        if ($reason === null || $reason === '') {
            return null;
        }

        static $allowed = null;
        if ($allowed === null) {
            $allowed = array_fill_keys([
                // Shared / reporting
                'details_omitted',
                'aggregated_from_tools',
                'missing_tool_outcome',
                'unsupported_status',
                'cli_dev_not_installed',
                'outcome_api_unavailable_requires_cli_dev_with_f96',
                'outcome_api_threw',
                'outcome_api_invalid',
                // cli-dev OptionalToolsInstaller (F-96)
                'non_interactive',
                'eof',
                'user_decline',
                'invalid_choice',
                'package_install_failed',
                'configuration_failed',
                'configuration_created',
                'configuration_preserved',
                'configuration_template_missing',
                'configuration_unconfirmed',
                'initialization_failed',
                'initialized',
                'initialization_skipped',
                'initialization_unconfirmed',
                // Local / global CLI wrapper
                'unix_wrapper_created',
                'unix_wrapper_unchanged',
                'unix_wrapper_preserved_verified',
                'unix_wrapper_verified',
                'unix_wrapper_unverified_executable',
                'windows_wrapper_created',
                'windows_wrapper_unchanged',
                'windows_wrapper_preserved_verified',
                'windows_wrapper_verified',
                'windows_wrapper_unverified',
                'preserved_noncanonical',
                'wrapper_unavailable',
                'wrapper_status_unconfirmed',
                'local_wrapper_unverified',
                'local_wrapper_is_symlink',
                'wrapper_path_unresolvable',
                'windows_manual_path',
                'alternative_usage',
                'path_discovery_failed',
                'already_installed',
                'path_conflict',
                'destination_conflict',
                'symlink_created',
                'symlink_create_failed',
                // Docker configuration / build
                'docker_config_not_ready',
                'server_port_reconciliation_failed',
                'server_port_not_ready',
                'compose_and_port_ready',
                'automation_not_ready',
                'no_services_selected',
                'compose_ready',
                'configuration_incomplete',
                'aborted',
                'existing_compose_preserved',
                'admin_without_db',
                'credential_reconciliation_failed',
                'compose_target_unavailable',
                'env_persist_failed',
                'forbidden_secrets_in_compose',
                'compose_write_failed',
                'readiness_verification_failed',
                'compose_context_unsafe',
                'docker_unavailable',
                'compose_unavailable',
                'readiness_revalidation_failed',
                'preflight_failed',
                'compose_context_unbound',
                'controlled_env_failed',
                'compose_up_exit_0',
                'compose_up_failed',
            ], true);
        }

        return isset($allowed[$reason]) ? $reason : 'details_omitted';
    }

    /**
     * @return array<string, array{status: string, reason: string|null}>
     */
    public function getOptionalOperationOutcomes(): array
    {
        return $this->optionalOperationOutcomes;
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
     * Determine the verified gemvc/library package root used for startup templates (F-12).
     *
     * Distinguishes package root from project root / CWD. Does not chdir.
     * Authoritative candidates: loaded AbstractInit source location and, when available,
     * Composer InstalledVersions::getInstallPath('gemvc/library'). Identity requires
     * composer.json name gemvc/library plus usable src/startup templates — not src/startup alone.
     *
     * @return string Canonical absolute package root
     * @throws \RuntimeException When no trustworthy path exists or authoritative sources conflict
     */
    protected function determinePackagePath(): string
    {
        $candidates = $this->collectLibraryPackagePathCandidates();
        if ($candidates === []) {
            throw new \RuntimeException(
                'Unable to resolve a trustworthy gemvc/library package path for startup templates. '
                . 'Install gemvc/library and ensure its src/startup templates are present.'
            );
        }

        // F-114: every present authoritative candidate must verify; do not silently drop invalids.
        $verifiedRoots = [];
        foreach ($candidates as $candidate) {
            $root = $this->verifyLibraryPackageRoot($candidate);
            if ($root === null) {
                throw new \RuntimeException(
                    'Authoritative gemvc/library package candidate is invalid or unusable: ' . $candidate
                );
            }
            $verifiedRoots[$root] = true;
        }

        if (count($verifiedRoots) > 1) {
            throw new \RuntimeException(
                'Conflicting gemvc/library package roots resolved from authoritative sources: '
                . implode(', ', array_keys($verifiedRoots))
            );
        }

        /** @var non-empty-string $root */
        $root = array_key_first($verifiedRoots);
        $this->assertStartupTemplatesUsable($root);
        $this->info("Using library package path: {$root}");

        return $root;
    }

    /**
     * Authoritative candidate roots for gemvc/library (may include path aliases).
     *
     * Absent optional Composer metadata is omitted. Present paths are returned for verification;
     * invalid present candidates must fail in {@see determinePackagePath()} (F-114).
     *
     * @return list<string>
     */
    protected function collectLibraryPackagePathCandidates(): array
    {
        $candidates = [];

        $loadedFile = (new \ReflectionClass(AbstractInit::class))->getFileName();
        if ($loadedFile !== false) {
            // src/CLI/AbstractInit.php → package root
            $candidates[] = dirname($loadedFile, 3);
        }

        if (class_exists(\Composer\InstalledVersions::class)) {
            try {
                $installed = \Composer\InstalledVersions::getInstallPath('gemvc/library');
                if (is_string($installed) && $installed !== '') {
                    $candidates[] = $installed;
                }
                // null install_path (replaced/provided/metapackage) = absent optional metadata.
            } catch (\OutOfBoundsException) {
                // Package not installed in this Composer context — optional metadata absent.
            }
        }

        return array_values(array_unique($candidates));
    }

    /**
     * Validate a candidate directory as gemvc/library (composer.json name + contained startup tree).
     *
     * @return non-empty-string|null Canonical real path, or null when not a verified library root
     */
    protected function verifyLibraryPackageRoot(string $path): ?string
    {
        if ($path === '') {
            return null;
        }

        $real = realpath($path);
        if ($real === false || !is_dir($real)) {
            return null;
        }

        $composerFile = $real . DIRECTORY_SEPARATOR . 'composer.json';
        if (!is_file($composerFile) || !is_readable($composerFile)) {
            return null;
        }

        $raw = file_get_contents($composerFile);
        if (!is_string($raw) || $raw === '') {
            return null;
        }

        $decoded = json_decode($raw, true);
        if (!is_array($decoded) || ($decoded['name'] ?? null) !== 'gemvc/library') {
            return null;
        }

        $startup = $real . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'startup';
        if (!$this->isContainedReadableDirectory($startup, $real)) {
            return null;
        }

        return $real;
    }

    /**
     * Ensure runtime-specific and common startup dirs are usable and contained (F-115).
     *
     * @throws \RuntimeException
     */
    protected function assertStartupTemplatesUsable(string $packageRoot): void
    {
        $directoryName = $this->resolveStartupDirectoryName();
        $startupRoot = $packageRoot
            . DIRECTORY_SEPARATOR . 'src'
            . DIRECTORY_SEPARATOR . 'startup';
        $specific = $startupRoot . DIRECTORY_SEPARATOR . $directoryName;
        $common = $startupRoot . DIRECTORY_SEPARATOR . 'common';

        if (!$this->isContainedReadableDirectory($startupRoot, $packageRoot)) {
            throw new \RuntimeException(
                "Required startup template directory missing, unreadable, or escapes package root: {$startupRoot}"
            );
        }
        if (!$this->isContainedReadableDirectory($specific, $packageRoot)) {
            throw new \RuntimeException(
                "Required startup template directory missing, unreadable, or escapes package root: {$specific}"
            );
        }
        if (!$this->isContainedReadableDirectory($common, $packageRoot)) {
            throw new \RuntimeException(
                "Required common startup template directory missing, unreadable, or escapes package root: {$common}"
            );
        }
    }

    /**
     * F-116: before mutations, mandatory index.php must have a usable contained source
     * or an already usable destination (Phase 2 preservation policy).
     *
     * @throws \RuntimeException
     */
    protected function assertMandatoryScaffoldPreflight(): void
    {
        if ($this->packagePath === '' || $this->basePath === '') {
            throw new \RuntimeException('Package path and project root must be resolved before scaffold preflight');
        }

        $source = $this->packagePath
            . DIRECTORY_SEPARATOR . 'src'
            . DIRECTORY_SEPARATOR . 'startup'
            . DIRECTORY_SEPARATOR . $this->resolveStartupDirectoryName()
            . DIRECTORY_SEPARATOR . 'index.php';
        $destination = $this->basePath . DIRECTORY_SEPARATOR . 'index.php';

        // Escaping / unsafe source path must fail even when a destination exists.
        if ((file_exists($source) || is_link($source)) && !$this->isUsableContainedPackageSourceFile($source, $this->packagePath)) {
            throw new \RuntimeException(
                'Mandatory scaffold source for index.php is unsafe, unreadable, or escapes the verified package root: '
                . $source
            );
        }

        if ($this->isUsableContainedPackageSourceFile($source, $this->packagePath)) {
            return;
        }

        // Mirror copyScaffoldFile(): missing mandatory source is allowed only with usable destination.
        if ($this->isUsableRequiredArtifact($destination)) {
            $this->warning('Required scaffold source missing for index.php; keeping existing destination');

            return;
        }

        throw new \RuntimeException(
            'Mandatory scaffold source missing for index.php and no usable destination exists at ' . $destination
        );
    }

    /**
     * True when $path resolves to a readable directory strictly inside $packageRoot (F-115).
     */
    protected function isContainedReadableDirectory(string $path, string $packageRoot): bool
    {
        if ($path === '' || $packageRoot === '') {
            return false;
        }
        if (str_contains($path, "\0") || str_contains($packageRoot, "\0")) {
            return false;
        }

        $root = realpath($packageRoot);
        if ($root === false || !is_dir($root)) {
            return false;
        }

        $resolved = realpath($path);
        if ($resolved === false || !is_dir($resolved) || !is_readable($resolved)) {
            return false;
        }

        return $this->isCanonicalPathInsideRoot($resolved, $root);
    }

    /**
     * Usable package template source: regular file, not a symlink, readable, non-empty,
     * and canonically contained in the verified library package root (F-115).
     *
     * Used by {@see copyScaffoldFile()} and {@see assertMandatoryScaffoldPreflight()}.
     */
    protected function isUsableContainedPackageSourceFile(string $path, string $packageRoot): bool
    {
        if ($path === '' || is_link($path) || !is_file($path) || !is_readable($path)) {
            return false;
        }

        $root = realpath($packageRoot);
        $resolved = realpath($path);
        if ($root === false || $resolved === false) {
            return false;
        }
        if (!$this->isCanonicalPathInsideRoot($resolved, $root)) {
            return false;
        }

        $content = file_get_contents($resolved);

        return $content !== false && $content !== '';
    }

    /**
     * Path-boundary check on already-canonical absolute paths.
     */
    protected function isCanonicalPathInsideRoot(string $resolvedPath, string $canonicalRoot): bool
    {
        return $resolvedPath === $canonicalRoot
            || str_starts_with($resolvedPath, $canonicalRoot . DIRECTORY_SEPARATOR);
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
     * Check whether {@see $packageName} is installed in the target project ({@see $basePath}).
     *
     * Uses only the target project's Composer metadata (installed.json) plus on-disk package
     * evidence. Never consults process-wide InstalledVersions, never executes installed.php,
     * and never treats composer.lock or an empty vendor directory as proof (F-32).
     *
     * @throws \RuntimeException when the vendor layout is present but unverifiable
     */
    protected function isPackageInstalled(string $packageName): bool
    {
        if ($this->basePath === '' || $packageName === '') {
            return false;
        }

        $vendorComposer = $this->basePath . DIRECTORY_SEPARATOR . 'vendor' . DIRECTORY_SEPARATOR . 'composer';
        $installedJsonPath = $vendorComposer . DIRECTORY_SEPARATOR . 'installed.json';
        $installedPhpPath = $vendorComposer . DIRECTORY_SEPARATOR . 'installed.php';

        if (!is_file($installedJsonPath) || !is_readable($installedJsonPath)) {
            if (is_file($installedPhpPath)) {
                throw new \RuntimeException(
                    'Composer vendor metadata is unverifiable: installed.php is present without a readable '
                    . 'installed.json under the target project. Refusing to execute installed.php for package checks. '
                    . 'Run `composer install` (or restore installed.json) in the project root and re-run init.'
                );
            }
            return false;
        }

        $raw = file_get_contents($installedJsonPath);
        if ($raw === false) {
            throw new \RuntimeException(
                'Composer vendor metadata is unverifiable: failed to read installed.json in the target project.'
            );
        }

        try {
            $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new \RuntimeException(
                'Composer vendor metadata is unverifiable: installed.json is not valid JSON in the target project.'
            );
        }

        $packages = $this->extractInstalledPackagesList($decoded);
        if ($packages === null) {
            throw new \RuntimeException(
                'Composer vendor metadata is unverifiable: unsupported installed.json layout in the target project.'
            );
        }

        $entry = null;
        foreach ($packages as $package) {
            if (!is_array($package)) {
                continue;
            }
            $name = $package['name'] ?? null;
            if (is_string($name) && $name === $packageName) {
                $entry = $package;
                break;
            }
        }
        if ($entry === null) {
            return false;
        }

        $installPath = $entry['install-path'] ?? null;
        if (!is_string($installPath) || $installPath === '') {
            // Fallback to conventional vendor/{name} when install-path is absent.
            $packageDir = $this->basePath
                . DIRECTORY_SEPARATOR . 'vendor'
                . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $packageName);
        } else {
            $packageDir = $vendorComposer . DIRECTORY_SEPARATOR . str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $installPath);
        }

        // Stale metadata / empty directories are not proof of installation.
        $composerJson = $packageDir . DIRECTORY_SEPARATOR . 'composer.json';
        if (!is_dir($packageDir) || !is_file($composerJson) || !is_readable($composerJson)) {
            return false;
        }

        $pkgRaw = file_get_contents($composerJson);
        if ($pkgRaw === false) {
            return false;
        }
        try {
            $pkgMeta = json_decode($pkgRaw, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return false;
        }
        $declared = is_array($pkgMeta) ? ($pkgMeta['name'] ?? null) : null;
        return is_string($declared) && $declared === $packageName;
    }

    /**
     * @return list<mixed>|null Null when the layout is unsupported
     */
    private function extractInstalledPackagesList(mixed $decoded): ?array
    {
        // Composer 2+: {"packages":[...], "dev": true, ...}
        if (is_array($decoded) && array_key_exists('packages', $decoded) && is_array($decoded['packages'])) {
            /** @var list<mixed> $packages */
            $packages = array_values($decoded['packages']);
            return $packages;
        }
        // Composer 1 / flat list: [ {...}, ... ]
        if (is_array($decoded) && array_is_list($decoded)) {
            /** @var list<mixed> $decoded */
            return $decoded;
        }
        return null;
    }

    /**
     * Install a package via composer in the target project (used by InitSwoole for connection-openswoole).
     *
     * @param string $packageName Package name, optionally with constraint (e.g. gemvc/connection-openswoole:^2.0)
     * @return bool True if installation succeeded, false otherwise
     */
    protected function installPackage(string $packageName): bool
    {
        $this->info("Installing {$packageName}...");
        try {
            $this->runComposerInProject(['require', $packageName]);
            $this->info("✓ {$packageName} installed successfully!");
            return true;
        } catch (\RuntimeException $e) {
            $this->error('Failed to install ' . $packageName);
            $this->info('Please install manually: composer require ' . $packageName);
            return false;
        }
    }
}