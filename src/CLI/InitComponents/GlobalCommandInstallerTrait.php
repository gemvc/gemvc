<?php

declare(strict_types=1);

namespace Gemvc\CLI\InitComponents;

use Gemvc\CLI\CliColor;

/**
 * Local wrapper script and global CLI command symlink installation
 * extracted from {@see \Gemvc\CLI\AbstractInit} to follow Single Responsibility Principle.
 *
 * Phase 7a (F-34 / F-35 / F-66–F-68):
 * - Local wrappers use {@see InitFileOperations::writePreserveExisting()} (no silent overwrite).
 * - Preservation is reported separately from verified canonical wrapper usability.
 * - Global install requires a verified regular canonical Unix wrapper (never a symlink).
 * - PATH discovery distinguishes confirmed absence from unverifiable lookup failure.
 * - Non-interactive mode never prompts and never mutates global paths.
 * - Global conflicts/failures are optional and must not abort mandatory init.
 */
trait GlobalCommandInstallerTrait
{
    /**
     * Optional Phase 7d reporting hook (F-103).
     * Default no-op preserves the prior trait contract for independent consumers.
     * {@see \Gemvc\CLI\AbstractInit} overrides with real outcome storage.
     *
     * @param array{status: string, reason: string|null}|string $statusOrEntry
     */
    protected function recordOptionalOperation(
        string $key,
        array|string $statusOrEntry,
        ?string $reason = null
    ): void {
    }

    /** @var 'created'|'unchanged'|'preserved'|'unavailable'|null */
    private ?string $unixWrapperOutcome = null;

    /** @var 'created'|'unchanged'|'preserved'|'unavailable'|null */
    private ?string $windowsWrapperOutcome = null;

    /**
     * Phase 7d global CLI optional-operation outcome.
     *
     * @var array{status: string, reason: string|null}
     */
    private array $globalCliSessionOutcome = ['status' => 'not_attempted', 'reason' => null];

    /**
     * Create local wrappers and optionally offer global installation.
     */
    protected function createGlobalCommand(): void
    {
        $this->info('Setting up CLI commands...');
        $this->globalCliSessionOutcome = ['status' => 'not_attempted', 'reason' => null];

        $this->createLocalWrapper();
        $this->createWindowsBatch();

        $unix = $this->unixWrapperOutcome ?? 'unavailable';
        $bat = $this->windowsWrapperOutcome ?? 'unavailable';
        $verifiedUnix = $this->isVerifiedCanonicalUnixWrapper($this->basePath . '/bin/gemvc');

        $this->reportLocalWrapperOutcomes($unix, $bat, $verifiedUnix);
        $this->recordLocalWrapperOptionalOutcome($unix, $bat, $verifiedUnix);

        if ($verifiedUnix) {
            $this->offerGlobalInstallation();
        } elseif (!$this->nonInteractive && PHP_OS_FAMILY !== 'Windows') {
            $this->info(
                'Skipped global command setup: local bin/gemvc is not a verified canonical GEMVC wrapper'
            );
            $this->displayAlternativeUsage();
            $this->globalCliSessionOutcome = ['status' => 'skipped', 'reason' => 'local_wrapper_unverified'];
        } elseif ($this->nonInteractive && PHP_OS_FAMILY !== 'Windows') {
            $this->info('Skipped global command setup (non-interactive mode)');
            $this->globalCliSessionOutcome = ['status' => 'skipped', 'reason' => 'non_interactive'];
        } elseif (PHP_OS_FAMILY === 'Windows') {
            $this->displayWindowsInstructions();
            $this->globalCliSessionOutcome = ['status' => 'skipped', 'reason' => 'windows_manual_path'];
        }

        $this->recordOptionalOperation('global_cli', $this->globalCliSessionOutcome);
    }

    private function recordLocalWrapperOptionalOutcome(string $unix, string $bat, bool $verifiedUnix): void
    {
        // F-101 / F-66: file creation alone is not proof of verified usable wrapper.
        if ($verifiedUnix) {
            $reason = match ($unix) {
                'created' => 'unix_wrapper_created',
                'unchanged' => 'unix_wrapper_unchanged',
                'preserved' => 'unix_wrapper_preserved_verified',
                default => 'unix_wrapper_verified',
            };
            $this->recordOptionalOperation('local_wrapper', 'completed', $reason);

            return;
        }

        if (PHP_OS_FAMILY === 'Windows') {
            $batPath = $this->basePath . '/bin/gemvc.bat';
            if ($this->isVerifiedCanonicalWindowsBatch($batPath)) {
                $reason = match ($bat) {
                    'created' => 'windows_wrapper_created',
                    'unchanged' => 'windows_wrapper_unchanged',
                    'preserved' => 'windows_wrapper_preserved_verified',
                    default => 'windows_wrapper_verified',
                };
                $this->recordOptionalOperation('local_wrapper', 'completed', $reason);

                return;
            }
            if ($bat === 'created' || $bat === 'unchanged') {
                $this->recordOptionalOperation('local_wrapper', 'partial', 'windows_wrapper_unverified');

                return;
            }
        }

        if ($unix === 'created' || $unix === 'unchanged') {
            $this->recordOptionalOperation(
                'local_wrapper',
                'partial',
                'unix_wrapper_unverified_executable'
            );

            return;
        }

        if ($unix === 'preserved' || $bat === 'preserved') {
            $this->recordOptionalOperation('local_wrapper', 'partial', 'preserved_noncanonical');

            return;
        }

        if ($unix === 'unavailable' && $bat === 'unavailable') {
            $this->recordOptionalOperation('local_wrapper', 'failed', 'wrapper_unavailable');

            return;
        }

        $this->recordOptionalOperation('local_wrapper', 'unconfirmed', 'wrapper_status_unconfirmed');
    }

    /**
     * Windows batch is verified when it is a regular file matching the canonical contents.
     */
    protected function isVerifiedCanonicalWindowsBatch(string $path): bool
    {
        if (is_link($path) || !is_file($path)) {
            return false;
        }
        $existing = file_get_contents($path);
        if ($existing === false) {
            return false;
        }

        return hash('sha256', $existing) === hash('sha256', $this->windowsBatchContents());
    }

    /**
     * Create local Unix/macOS wrapper at bin/gemvc.
     *
     * Extension contract: void (F-67). Outcome stored for createGlobalCommand messaging.
     */
    protected function createLocalWrapper(): void
    {
        $this->unixWrapperOutcome = $this->installLocalUnixWrapper();
    }

    /**
     * Create Windows batch wrapper at bin/gemvc.bat.
     *
     * Extension contract: void (F-67).
     */
    protected function createWindowsBatch(): void
    {
        $this->windowsWrapperOutcome = $this->installLocalWindowsBatch();
    }

    /**
     * @return 'created'|'unchanged'|'preserved'|'unavailable'
     */
    private function installLocalUnixWrapper(): string
    {
        $wrapperPath = $this->basePath . '/bin/gemvc';
        $status = $this->initFiles->writePreserveExisting(
            $wrapperPath,
            $this->unixWrapperContents(),
            'local CLI wrapper',
            0755
        );

        return $this->mapWriteStatusToOutcome($status, $wrapperPath, true);
    }

    /**
     * @return 'created'|'unchanged'|'preserved'|'unavailable'
     */
    private function installLocalWindowsBatch(): string
    {
        $batPath = $this->basePath . '/bin/gemvc.bat';
        $status = $this->initFiles->writePreserveExisting(
            $batPath,
            $this->windowsBatchContents(),
            'Windows CLI wrapper',
            0755
        );

        return $this->mapWriteStatusToOutcome($status, $batPath, false);
    }

    /**
     * @param InitFileOperations::CREATED|InitFileOperations::UPDATED|InitFileOperations::UNCHANGED|InitFileOperations::SKIPPED|InitFileOperations::FAILED $status
     * @return 'created'|'unchanged'|'preserved'|'unavailable'
     */
    private function mapWriteStatusToOutcome(string $status, string $path, bool $unixExecutableCheck): string
    {
        if ($status === InitFileOperations::FAILED) {
            $this->warning("Failed to create local wrapper: {$path}");

            return 'unavailable';
        }

        if ($status === InitFileOperations::SKIPPED) {
            $this->info("Preserved existing local wrapper (not modified): {$path}");

            return 'preserved';
        }

        if ($status === InitFileOperations::UNCHANGED) {
            if ($unixExecutableCheck && !$this->unixWrapperHasRequiredPermissions($path)) {
                $this->warning("Canonical local wrapper exists but is not executable: {$path}");

                return 'unavailable';
            }
            $this->info("Unchanged canonical local wrapper: {$path}");

            return 'unchanged';
        }

        // CREATED (UPDATED unexpected under preserve policy)
        if ($unixExecutableCheck && !$this->unixWrapperHasRequiredPermissions($path)) {
            $this->warning("Local wrapper was written but is not executable: {$path}");

            return 'unavailable';
        }
        $this->info("Created local wrapper: {$path}");

        return 'created';
    }

    private function unixWrapperHasRequiredPermissions(string $path): bool
    {
        if (PHP_OS_FAMILY === 'Windows') {
            return is_file($path) && !is_link($path);
        }
        clearstatcache(true, $path);

        return is_file($path) && !is_link($path) && is_executable($path);
    }

    /**
     * True only for a regular file whose bytes match the canonical Unix wrapper and is executable.
     */
    protected function isVerifiedCanonicalUnixWrapper(string $path): bool
    {
        if (is_link($path)) {
            return false;
        }
        if (!is_file($path)) {
            return false;
        }
        if (!$this->unixWrapperHasRequiredPermissions($path)) {
            return false;
        }
        $existing = file_get_contents($path);
        if ($existing === false) {
            return false;
        }

        return hash('sha256', $existing) === hash('sha256', $this->unixWrapperContents());
    }

    /**
     * @param 'created'|'unchanged'|'preserved'|'unavailable' $unix
     * @param 'created'|'unchanged'|'preserved'|'unavailable' $bat
     */
    private function reportLocalWrapperOutcomes(string $unix, string $bat, bool $verifiedUnix): void
    {
        if ($unix === 'unavailable' || $bat === 'unavailable') {
            $this->warning(
                'Local CLI wrapper setup incomplete. Use: php vendor/bin/gemvc [command]'
            );

            return;
        }

        if ($verifiedUnix && ($unix === 'created' || $unix === 'unchanged')) {
            $this->info('✓ CLI commands ready');

            return;
        }

        if ($unix === 'preserved' || $bat === 'preserved') {
            $this->info(
                'Existing local CLI wrappers were preserved (not a verified canonical GEMVC install)'
            );

            return;
        }

        $this->info('✓ CLI commands ready');
    }

    /**
     * Canonical Unix wrapper: __DIR__-relative require (CWD-independent, space-safe, no shell).
     * Refuses a vendor binary that resolves to this wrapper (direct self-recursion / symlink loop).
     */
    protected function unixWrapperContents(): string
    {
        return "#!/usr/bin/env php\n"
            . "<?php\n"
            . "// Forward to this project's Composer GEMVC binary (project-local; not PATH-resolved).\n"
            . "\$bin = __DIR__ . '/../vendor/bin/gemvc';\n"
            . "if (!is_file(\$bin)) {\n"
            . "    fwrite(STDERR, \"GEMVC vendor binary not found: {\$bin}\\n\");\n"
            . "    exit(1);\n"
            . "}\n"
            . "\$resolvedBin = realpath(\$bin);\n"
            . "\$resolvedSelf = realpath(__FILE__);\n"
            . "if (\$resolvedBin !== false && \$resolvedSelf !== false && \$resolvedBin === \$resolvedSelf) {\n"
            . "    fwrite(STDERR, \"GEMVC vendor binary resolves to the local wrapper (refusing self-recursion)\\n\");\n"
            . "    exit(1);\n"
            . "}\n"
            . "require \$bin;\n";
    }

    /**
     * Canonical Windows batch wrapper: %~dp0 handles spaces; %* preserves arguments.
     */
    protected function windowsBatchContents(): string
    {
        return "@echo off\r\n"
            . "php \"%~dp0..\\vendor\\bin\\gemvc\" %*\r\n";
    }

    /**
     * Offer global installation based on OS (caller must ensure verified wrapper when required).
     */
    protected function offerGlobalInstallation(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            $this->displayWindowsInstructions();
            $this->globalCliSessionOutcome = ['status' => 'skipped', 'reason' => 'windows_manual_path'];

            return;
        }

        if ($this->nonInteractive) {
            $this->info('Skipped global command setup (non-interactive mode)');
            $this->globalCliSessionOutcome = ['status' => 'skipped', 'reason' => 'non_interactive'];

            return;
        }

        $this->askForGlobalInstallation();
    }

    protected function displayWindowsInstructions(): void
    {
        $binDir = realpath($this->basePath . '/bin');
        $this->write("\nFor global access on Windows:\n", CliColor::Blue);
        if ($binDir !== false) {
            $this->write('  1. Add this directory to your PATH: ' . $binDir . "\n", CliColor::White);
        } else {
            $this->write("  1. Add this project's bin directory to your PATH\n", CliColor::White);
        }
        $this->write("  2. Then you can run 'gemvc' from any location\n\n", CliColor::White);
    }

    protected function askForGlobalInstallation(): void
    {
        if (!$this->promptGlobalInstallConsent()) {
            $this->displayAlternativeUsage();

            return;
        }

        $this->attemptGlobalInstallation();
    }

    /**
     * Interactive consent only (never called under non-interactive mode).
     *
     * @internal Test seam
     */
    protected function promptGlobalInstallConsent(): bool
    {
        $this->write("Would you like to create a global 'gemvc' command? (y/N): ", CliColor::Blue);
        $handle = fopen('php://stdin', 'r');
        if ($handle === false) {
            $this->info('Skipping global installation (stdin error)');
            $this->globalCliSessionOutcome = ['status' => 'skipped', 'reason' => 'eof'];

            return false;
        }
        $line = fgets($handle);
        fclose($handle);

        $accepted = $line !== false && strtolower(trim($line)) === 'y';
        if (!$accepted) {
            $this->globalCliSessionOutcome = [
                'status' => 'skipped',
                'reason' => $line === false ? 'eof' : 'user_decline',
            ];
        }

        return $accepted;
    }

    protected function displayAlternativeUsage(): void
    {
        $this->info('Skipped global command setup');
        $this->write("\nYou can still use the command with:\n", CliColor::Blue);
        $this->write("  php vendor/bin/gemvc [command]\n", CliColor::White);
        $this->write("  OR\n", CliColor::White);
        $this->write("  php bin/gemvc [command]\n\n", CliColor::White);
        if ($this->globalCliSessionOutcome['status'] === 'not_attempted') {
            $this->globalCliSessionOutcome = ['status' => 'skipped', 'reason' => 'alternative_usage'];
        }
    }

    /**
     * Attempt to create a global symlink under the Phase 7a strict policy.
     *
     * Independently re-validates the local source wrapper (F-66).
     *
     * @internal Test seam
     */
    protected function attemptGlobalInstallation(): void
    {
        $wrapperPath = $this->basePath . '/bin/gemvc';

        if (is_link($wrapperPath)) {
            $this->warning(
                'Cannot create global command: local bin/gemvc is a symbolic link; refusing to use it as the install source'
            );
            $this->globalCliSessionOutcome = ['status' => 'failed', 'reason' => 'local_wrapper_is_symlink'];
            $this->displayAlternativeUsage();

            return;
        }

        if (!$this->isVerifiedCanonicalUnixWrapper($wrapperPath)) {
            $this->warning(
                'Cannot create global command: local wrapper is missing, non-executable, or not the canonical GEMVC wrapper at '
                . $wrapperPath
            );
            $this->globalCliSessionOutcome = ['status' => 'failed', 'reason' => 'local_wrapper_unverified'];
            $this->displayAlternativeUsage();

            return;
        }

        // Verified path is a regular file (symlink sources rejected above).
        $intendedReal = realpath($wrapperPath);
        if ($intendedReal === false || !is_file($intendedReal)) {
            $this->warning('Cannot create global command: could not resolve a regular local wrapper path');
            $this->globalCliSessionOutcome = ['status' => 'failed', 'reason' => 'wrapper_path_unresolvable'];
            $this->displayAlternativeUsage();

            return;
        }

        $pathDiscovery = $this->discoverGemvcOnPath();
        if ($pathDiscovery['status'] === 'failed') {
            $this->warning(
                'Global installation skipped: could not verify PATH command discovery; refusing to install'
            );
            $this->globalCliSessionOutcome = ['status' => 'unconfirmed', 'reason' => 'path_discovery_failed'];
            $this->displayAlternativeUsage();

            return;
        }

        if ($pathDiscovery['status'] === 'found') {
            $pathHit = (string) $pathDiscovery['path'];
            $resolvedHit = realpath($pathHit);
            if ($resolvedHit !== false && $resolvedHit === $intendedReal) {
                $this->info("Global 'gemvc' already points at this project: {$pathHit}");
                $this->globalCliSessionOutcome = ['status' => 'completed', 'reason' => 'already_installed'];

                return;
            }
            $this->warning(
                "Global installation skipped: 'gemvc' already resolves to a different command ({$pathHit})."
            );
            $this->write(
                "Preserving the existing installation. Use this project via:\n",
                CliColor::Blue
            );
            $this->write('  php ' . escapeshellarg($wrapperPath) . " [command]\n\n", CliColor::White);
            $this->globalCliSessionOutcome = ['status' => 'skipped', 'reason' => 'path_conflict'];

            return;
        }

        // status === absent — scan ALL candidate directories for conflicts before creating anything.
        $candidateDirs = $this->globalInstallDirectories();
        $missingWritableTargets = [];

        foreach ($candidateDirs as $globalPath) {
            if ($globalPath === '' || !is_dir($globalPath)) {
                continue;
            }

            $globalBinPath = $globalPath . DIRECTORY_SEPARATOR . 'gemvc';
            $class = $this->classifyGlobalDestination($globalBinPath, $intendedReal);

            if ($class === 'same') {
                $this->info("Global 'gemvc' already installed for this project: {$globalBinPath}");
                $this->globalCliSessionOutcome = ['status' => 'completed', 'reason' => 'already_installed'];

                return;
            }

            if ($class !== 'missing') {
                // Conflict anywhere in the candidate list — do not install in another directory.
                $this->reportGlobalDestinationConflict($globalBinPath, $class);
                $this->globalCliSessionOutcome = ['status' => 'skipped', 'reason' => 'destination_conflict'];
                $this->displayAlternativeUsage();

                return;
            }

            if (is_writable($globalPath)) {
                $missingWritableTargets[] = $globalBinPath;
            }
        }

        foreach ($missingWritableTargets as $globalBinPath) {
            if (@symlink($intendedReal, $globalBinPath)) {
                $this->success('Created global command: ' . $globalBinPath, false);
                $this->globalCliSessionOutcome = ['status' => 'completed', 'reason' => 'symlink_created'];

                return;
            }
            $this->warning("Failed to create symlink at {$globalBinPath}");
        }

        $this->globalCliSessionOutcome = ['status' => 'failed', 'reason' => 'symlink_create_failed'];
        $this->displayManualInstallationInstructions($wrapperPath);
    }

    /**
     * Candidate directories for a new global symlink (tests override with temp dirs).
     *
     * @return list<string>
     *
     * @internal Test seam
     */
    protected function globalInstallDirectories(): array
    {
        $home = getenv('HOME');
        $dirs = ['/usr/local/bin', '/usr/bin'];
        if (is_string($home) && $home !== '') {
            $dirs[] = $home . '/.local/bin';
        }

        return $dirs;
    }

    /**
     * Discover `gemvc` on PATH.
     *
     * @return array{status: 'absent'|'found'|'failed', path: ?string}
     *
     * @internal Test seam — override for injected results; production uses {@see runPathCommandDiscovery()}
     */
    protected function discoverGemvcOnPath(): array
    {
        return $this->runPathCommandDiscovery();
    }

    /**
     * Production PATH lookup via `command -v gemvc`.
     *
     * Exit classification (F-70 / F-129):
     * - shell probe / proc_open failure → failed
     * - exit 0 + non-empty path → found
     * - exit 1 or 127 + empty stdout → verified absent after a successful shell probe
     *   (bash: 1; Debian dash `command -v` not-found: 127)
     * - any other exit / unexpected output → failed (do not install)
     *
     * Exit 127 is treated as absence only when the shell probe already succeeded, so a
     * missing interpreter or failed launch remains `failed` (probe never reaches command -v).
     *
     * @return array{status: 'absent'|'found'|'failed', path: ?string}
     */
    protected function runPathCommandDiscovery(): array
    {
        if (PHP_OS_FAMILY === 'Windows') {
            return ['status' => 'absent', 'path' => null];
        }

        $env = $this->pathLookupEnvironment();
        $shell = $this->pathDiscoveryShellExecutable();
        if ($shell === '') {
            return ['status' => 'failed', 'path' => null];
        }
        // Absolute shell paths must exist; bare names (e.g. "sh") are resolved via PATH by proc_open.
        if (str_starts_with($shell, '/') && !is_file($shell) && !is_link($shell)) {
            return ['status' => 'failed', 'path' => null];
        }

        // Validate the shell can execute before trusting command -v results.
        $probe = $this->runPathDiscoveryProcess($shell, 'exit 0', $env);
        if ($probe === null || $probe['code'] !== 0) {
            return ['status' => 'failed', 'path' => null];
        }

        $result = $this->runPathDiscoveryProcess($shell, 'command -v gemvc', $env);
        if ($result === null) {
            return ['status' => 'failed', 'path' => null];
        }

        $code = $result['code'];
        $path = trim($result['stdout']);

        if ($code === 0) {
            if ($path === '') {
                return ['status' => 'failed', 'path' => null];
            }

            return ['status' => 'found', 'path' => $path];
        }

        // bash: command -v not-found → 1; dash: often 127. Require empty stdout either way.
        if (($code === 1 || $code === 127) && $path === '') {
            return ['status' => 'absent', 'path' => null];
        }

        return ['status' => 'failed', 'path' => null];
    }

    /**
     * Shell used for PATH discovery (absolute path preferred).
     *
     * @internal Test seam
     */
    protected function pathDiscoveryShellExecutable(): string
    {
        foreach (['/bin/sh', '/usr/bin/sh'] as $candidate) {
            if (is_file($candidate) || is_link($candidate)) {
                return $candidate;
            }
        }

        return 'sh';
    }

    /**
     * @param array<string, string>|null $env
     * @return array{code: int, stdout: string}|null null when the process could not be started
     */
    private function runPathDiscoveryProcess(string $shell, string $script, ?array $env): ?array
    {
        $nullDevice = '/dev/null';
        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['file', $nullDevice, 'w'],
        ];
        $proc = @proc_open(
            [$shell, '-c', $script],
            $descriptors,
            $pipes,
            null,
            $env,
            ['bypass_shell' => true]
        );
        if (!is_resource($proc)) {
            return null;
        }
        fclose($pipes[0]);
        $out = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        $status = proc_get_status($proc);
        $code = proc_close($proc);
        // Prefer exitcode captured while the process was still known stopped.
        if ($status['running'] === false && $status['exitcode'] !== -1) {
            $code = $status['exitcode'];
        }
        if (!is_string($out)) {
            return null;
        }

        return ['code' => $code, 'stdout' => $out];
    }

    /**
     * @deprecated Use discoverGemvcOnPath(); retained only for older test overrides.
     */
    protected function findGemvcOnPath(): ?string
    {
        $result = $this->discoverGemvcOnPath();
        if ($result['status'] === 'found') {
            return $result['path'];
        }

        return null;
    }

    /**
     * @return array<string, string>|null
     *
     * @internal Test seam — allows PATH isolation in tests without stubbing discovery
     */
    protected function pathLookupEnvironment(): ?array
    {
        return null;
    }

    /**
     * @return 'missing'|'same'|'other_symlink'|'dangling'|'regular'|'non_regular'
     */
    protected function classifyGlobalDestination(string $path, string $intendedReal): string
    {
        if (is_link($path)) {
            $resolved = realpath($path);
            if ($resolved === false) {
                return 'dangling';
            }
            if ($resolved === $intendedReal) {
                return 'same';
            }

            return 'other_symlink';
        }

        if (!file_exists($path)) {
            return 'missing';
        }

        if (is_file($path)) {
            return 'regular';
        }

        return 'non_regular';
    }

    /**
     * @param 'other_symlink'|'dangling'|'regular'|'non_regular'|string $class
     */
    private function reportGlobalDestinationConflict(string $path, string $class): void
    {
        switch ($class) {
            case 'other_symlink':
                $target = readlink($path);
                $this->warning(
                    "Global installation skipped: {$path} is a symlink to another target"
                    . (is_string($target) ? " ({$target})" : '')
                    . '. Preserving it.'
                );
                break;
            case 'dangling':
                $this->warning(
                    "Global installation skipped: {$path} is a dangling symbolic link. Preserving it."
                );
                $this->write(
                    "Remove the dangling link manually only if you intend to replace it, then re-run init.\n",
                    CliColor::White
                );
                break;
            case 'regular':
                $this->warning(
                    "Global installation skipped: {$path} is an existing executable/file. Preserving it."
                );
                break;
            case 'non_regular':
                $this->warning(
                    "Global installation skipped: {$path} exists and is not a regular file or symlink. Refusing mutation."
                );
                break;
            default:
                $this->warning("Global installation skipped due to conflict at {$path}.");
                break;
        }
    }

    /**
     * Protected extension point (F-67) — previous signature preserved.
     *
     * Non-destructive guidance; never recommends sudo overwrite of existing commands.
     */
    protected function displayManualInstallationInstructions(string $wrapperPath): void
    {
        $intendedReal = realpath($wrapperPath);
        $this->warning('Could not create a global gemvc symlink in a writable directory.');
        $this->write("\nUse the project-local command:\n", CliColor::Blue);
        $this->write('  php ' . escapeshellarg($wrapperPath) . " [command]\n", CliColor::White);
        $home = getenv('HOME');
        if (is_string($home) && $home !== '' && $intendedReal !== false) {
            $userBin = $home . '/.local/bin/gemvc';
            $this->write(
                "\nIf no other 'gemvc' command exists on your PATH, you may create a user symlink:\n",
                CliColor::Blue
            );
            $this->write(
                '  ln -s ' . escapeshellarg($intendedReal) . ' ' . escapeshellarg($userBin) . "\n\n",
                CliColor::White
            );
        }
    }
}
