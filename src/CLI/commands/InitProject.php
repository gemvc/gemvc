<?php

declare(strict_types=1);

namespace Gemvc\CLI\Commands;

use Gemvc\CLI\CliColor;
use Gemvc\CLI\Command;
use Gemvc\CLI\Commands\CliBoxShow;

/**
 * Initialize a new GEMVC project with webserver selection
 *
 * Orchestrates runtime selection then delegates to InitSwoole / InitApache /
 * InitNginx / InitFrankenPHP. Constructors of those classes are side-effect-free (F-23).
 *
 * @package Gemvc\CLI\Commands
 */
class InitProject extends Command
{
    /**
     * Available webserver options
     */
    private const WEBSERVER_OPTIONS = [
        '1' => [
            'name' => 'OpenSwoole',
            'class' => InitSwoole::class,
            'package' => null,
            'description' => 'High-performance async server with WebSocket support',
            'status' => 'available',
            'icon' => '🔵',
            'color' => 'blue',
            'selectors' => ['swoole', 'openswoole'],
        ],
        '2' => [
            'name' => 'Apache',
            'class' => InitApache::class,
            'package' => null,
            'description' => 'Traditional PHP hosting with mod_php or PHP-FPM',
            'status' => 'available',
            'icon' => '🔴',
            'color' => 'red',
            'selectors' => ['apache'],
        ],
        '3' => [
            'name' => 'Nginx',
            'class' => InitNginx::class,
            'package' => null,
            'description' => 'Modern web server with PHP-FPM',
            'status' => 'available',
            'icon' => '🟢',
            'color' => 'green',
            'selectors' => ['nginx'],
        ],
        '4' => [
            'name' => 'FrankenPHP',
            'class' => InitFrankenPHP::class,
            'package' => null,
            'description' => 'Caddy + FrankenPHP classic mode (Caddyfile path security)',
            'status' => 'available',
            'icon' => '🟠',
            'color' => 'yellow',
            'selectors' => ['frankenphp'],
        ],
    ];

    /**
     * @return bool
     */
    public function execute(): bool
    {
        $this->displayWelcomeBanner();

        try {
            $webserverChoice = $this->resolveRuntimeChoice();
        } catch (\RuntimeException $e) {
            // Do not use error() — cli-base Command::error() exits and bypasses execute(): bool.
            $this->write($e->getMessage() . "\n", CliColor::Red);
            return false;
        }

        if (!isset(self::WEBSERVER_OPTIONS[$webserverChoice])) {
            $this->write("Invalid webserver choice: {$webserverChoice}\n", CliColor::Red);
            return false;
        }

        $webserver = self::WEBSERVER_OPTIONS[$webserverChoice];

        // @phpstan-ignore-next-line identical.alwaysFalse - Defensive code for future webservers
        if ($webserver['status'] === 'coming_soon') {
            $this->warning("{$webserver['name']} support is coming soon!");
            $this->info("For now, please use OpenSwoole (option 1)");
            return false;
        }

        return $this->executeWebserverInit($webserver);
    }

    private function displayWelcomeBanner(): void
    {
        $boxShow = new CliBoxShow();
        $boxShow->displayBox('Welcome', [
            '💎 GEMVC Framework initialization',
            'PHP Framework built for Microservices',
        ]);
    }

    private function isNonInteractive(): bool
    {
        return in_array('--non-interactive', $this->args, true)
            || in_array('-n', $this->args, true);
    }

    /**
     * Validate every runtime selector, then return a WEBSERVER_OPTIONS key.
     *
     * @throws \RuntimeException
     */
    private function resolveRuntimeChoice(): string
    {
        $choices = [];
        $errors = [];

        $flagMap = [
            '--swoole' => '1',
            '--apache' => '2',
            '--nginx' => '3',
            '--frankenphp' => '4',
        ];
        foreach ($this->args as $arg) {
            if (!is_string($arg)) {
                continue;
            }
            foreach ($flagMap as $flag => $choice) {
                if ($arg === $flag) {
                    $choices[] = $choice;
                    continue 2;
                }
                if (str_starts_with($arg, $flag . '=')) {
                    $errors[] = "Malformed runtime selector: {$arg}. Use bare {$flag} or --server=<name>.";
                    continue 2;
                }
            }
        }

        foreach ($this->args as $arg) {
            if (!is_string($arg) || !str_starts_with($arg, '--server')) {
                continue;
            }
            if ($arg === '--server' || $arg === '--server=') {
                $errors[] = 'Empty --server value; use --server=swoole|apache|nginx|frankenphp';
                continue;
            }
            if (!str_starts_with($arg, '--server=')) {
                $errors[] = "Malformed runtime selector: {$arg}";
                continue;
            }
            $serverName = strtolower(substr($arg, 9));
            if ($serverName === '') {
                $errors[] = 'Empty --server value; use --server=swoole|apache|nginx|frankenphp';
                continue;
            }
            $mapped = $this->mapServerNameToChoice($serverName);
            if ($mapped === null) {
                $errors[] = "Unsupported --server value '{$serverName}'; use swoole, apache, nginx, or frankenphp";
                continue;
            }
            $choices[] = (string) $mapped;
        }

        if ($errors !== []) {
            throw new \RuntimeException(implode(' ', $errors));
        }

        $unique = array_values(array_unique($choices));
        if (count($unique) > 1) {
            $names = [];
            foreach ($unique as $key) {
                $names[] = self::WEBSERVER_OPTIONS[$key]['name'];
            }
            throw new \RuntimeException(
                'Conflicting runtime selectors: ' . implode(', ', $names)
                . '. Specify exactly one of --swoole, --apache, --nginx, --frankenphp, or --server=<name>.'
            );
        }

        if (count($unique) === 1) {
            $choice = $unique[0];
            $this->info('Using ' . self::WEBSERVER_OPTIONS[$choice]['name'] . ' (from runtime flag)');
            return $choice;
        }

        if ($this->isNonInteractive()) {
            throw new \RuntimeException(
                'Non-interactive init requires an explicit runtime. '
                . 'Pass one of --swoole, --apache, --nginx, --frankenphp, or --server=<name>.'
            );
        }

        return $this->displayWebserverMenu();
    }

    private function mapServerNameToChoice(string $serverName): ?string
    {
        foreach (self::WEBSERVER_OPTIONS as $key => $option) {
            $selectors = $option['selectors'];
            if (in_array($serverName, $selectors, true)) {
                return (string) $key;
            }
        }
        return null;
    }

    /**
     * @throws \RuntimeException on unavailable stdin / EOF
     */
    private function displayWebserverMenu(): string
    {
        $boxShow = new CliBoxShow();
        $boxShow->displayInfoBox('Select Your Webserver', []);
        $this->write("\n", CliColor::White);

        foreach (self::WEBSERVER_OPTIONS as $key => $option) {
            $this->write(
                "  {$option['icon']} [{$key}] {$option['name']}\n",
                CliColor::White
            );
            $this->write("      {$option['description']}\n\n", CliColor::White);
        }

        while (true) {
            $this->write('Enter your choice (1-4) [1]: ', CliColor::Blue);

            $handle = fopen('php://stdin', 'r');
            if ($handle === false) {
                throw new \RuntimeException(
                    'Failed to open stdin for interactive runtime selection. '
                    . 'Re-run with an explicit runtime flag (--swoole|--apache|--nginx|--frankenphp).'
                );
            }

            $line = fgets($handle);
            fclose($handle);

            if ($line === false) {
                throw new \RuntimeException(
                    'No input available for interactive runtime selection (EOF). '
                    . 'Re-run with an explicit runtime flag (--swoole|--apache|--nginx|--frankenphp).'
                );
            }

            $choice = trim($line);
            if ($choice === '') {
                $choice = '1';
            }

            if (isset(self::WEBSERVER_OPTIONS[$choice])) {
                $selected = self::WEBSERVER_OPTIONS[$choice];
                $this->info("Selected: {$selected['name']}");
                return $choice;
            }

            $this->warning('Invalid choice. Please enter 1, 2, 3, or 4.');
        }
    }

    /**
     * @param array<string, mixed> $webserver
     */
    private function executeWebserverInit(array $webserver): bool
    {
        $this->write("\n", CliColor::White);

        $webserverName = isset($webserver['name']) && is_string($webserver['name'])
            ? $webserver['name']
            : 'Unknown';
        $packageName = isset($webserver['package']) && is_string($webserver['package'])
            ? $webserver['package']
            : null;

        $this->info("Initializing {$webserverName} project...");

        if ($packageName !== null && !$this->isPackageInstalled($packageName)) {
            if (!$this->offerPackageInstallation($packageName, $webserverName)) {
                return false;
            }
        }

        $this->write("\n", CliColor::White);

        $className = $webserver['class'];
        if (!is_string($className)) {
            $this->write("Invalid class configuration\n", CliColor::Red);
            return false;
        }

        if (!class_exists($className)) {
            $this->write("Initialization class not found: {$className}\n", CliColor::Red);
            $this->info('This webserver option may not be fully implemented yet.');
            return false;
        }

        try {
            /** @var Command $initCommand */
            $initCommand = new $className($this->args, $this->options);
            return $initCommand->execute();
        } catch (\Exception $e) {
            $this->write('Failed to initialize project: ' . $e->getMessage() . "\n", CliColor::Red);
            return false;
        }
    }

    private function isPackageInstalled(string $packageName): bool
    {
        if (class_exists(\Composer\InstalledVersions::class)) {
            try {
                if (\Composer\InstalledVersions::isInstalled($packageName)) {
                    return true;
                }
            } catch (\Throwable) {
                // fall through
            }
        }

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

    private function offerPackageInstallation(string $packageName, string $webserverName): bool
    {
        $this->warning("Package {$packageName} is required for {$webserverName} but not installed.");

        if ($this->isNonInteractive()) {
            $this->info('Non-interactive mode: attempting automatic installation...');
            return $this->installPackage($packageName);
        }

        $this->info("Would you like to install {$packageName} now? [Y/n]: ");
        $response = fgets(STDIN);
        if ($response !== false) {
            $response = trim($response);
        } else {
            $response = '';
        }

        if ($response === '' || strtolower($response[0]) === 'y') {
            return $this->installPackage($packageName);
        }

        $this->error("Cannot proceed without {$packageName}. Please install it manually:");
        $this->info("composer require {$packageName}");
        return false;
    }

    private function installPackage(string $packageName): bool
    {
        $this->info("Installing {$packageName}...");

        $command = 'composer require ' . escapeshellarg($packageName) . ' --no-interaction';
        $output = [];
        $returnCode = 0;

        exec($command . ' 2>&1', $output, $returnCode);

        if ($returnCode === 0) {
            $this->info("✓ {$packageName} installed successfully!");
            return true;
        }

        $this->error("Failed to install {$packageName}");
        $this->info("Please install manually: composer require {$packageName}");
        return false;
    }
}
