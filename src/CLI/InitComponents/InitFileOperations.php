<?php

declare(strict_types=1);

namespace Gemvc\CLI\InitComponents;

/**
 * Installer-scoped filesystem policy for gemvc init (F-03/F-04/F-16 + F-25/F-26/F-29).
 *
 * Kept out of gemvc/cli-base FileSystemManager so codegen consumers retain
 * legacy confirmation/overwrite behavior until a dedicated cli-base release.
 *
 * Status contract:
 * - created / updated / unchanged — successful outcomes
 * - skipped — existing different destination preserved (callers decide if that is acceptable)
 * - failed — operation could not complete safely
 *
 * Containment checks are best-effort and fail closed when a project root is set.
 * They are not a complete defense against concurrent symlink races.
 */
final class InitFileOperations
{
    public const CREATED = 'created';
    public const UPDATED = 'updated';
    public const UNCHANGED = 'unchanged';
    public const SKIPPED = 'skipped';
    public const FAILED = 'failed';

    private const BACKUP_SUFFIX = '.gemvc.bak';
    private const TEMP_PREFIX = '.gemvc.tmp.';
    private const MODE_FILE = 0644;
    private const MODE_SENSITIVE = 0600;
    private const MODE_BACKUP = 0600;

    /** @param \Closure(string):void $info */
    /** @param \Closure(string):void $warning */
    public function __construct(
        private readonly bool $nonInteractive,
        private readonly \Closure $info,
        private readonly \Closure $warning,
        private readonly ?string $projectRoot = null,
    ) {
    }

    /**
     * Atomically replace (or create) a regular file via temp + rename.
     * Does not create backups; callers that overwrite must back up first.
     *
     * @param int|null $mode Explicit POSIX mode for new files; existing mode preserved when null and file exists
     * @return bool true when the final path contains exactly $content
     */
    public function atomicWrite(string $path, string $content, ?int $mode = null): bool
    {
        if (is_link($path)) {
            ($this->warning)('Refusing atomic write through symbolic link: ' . $path);
            return false;
        }
        if (file_exists($path) && is_dir($path)) {
            ($this->warning)('Refusing atomic write: destination is a directory: ' . $path);
            return false;
        }
        if (file_exists($path) && !is_file($path)) {
            ($this->warning)('Refusing atomic write: destination is not a regular file: ' . $path);
            return false;
        }

        $dir = dirname($path);
        if (!$this->assertContainedPath($dir, 'destination directory')
            || !$this->assertContainedPath($path, 'destination file')) {
            return false;
        }

        if (is_link($dir)) {
            ($this->info)('Destination parent is a symbolic link: ' . $dir);
            if (!$this->assertContainedPath((string) realpath($dir), 'resolved destination directory')) {
                return false;
            }
        }

        if (!is_dir($dir) && !$this->ensureDirectory($dir)) {
            return false;
        }

        $previousMode = null;
        // Symlink destinations are rejected above; is_file() here means a regular file.
        if (is_file($path)) {
            $perms = @fileperms($path);
            $previousMode = $perms !== false ? ($perms & 0777) : null;
        }

        $targetMode = $previousMode ?? ($mode ?? self::MODE_FILE);
        $tempPath = $path . self::TEMP_PREFIX . bin2hex(random_bytes(4));

        // Stage at restrictive mode before any bytes are written, then adjust to final mode.
        if (!$this->writeExclusiveRestrictedFile($tempPath, $content, self::MODE_SENSITIVE, 'temporary file')) {
            return false;
        }
        if (($targetMode & 0777) !== (self::MODE_SENSITIVE & 0777)
            && !$this->applyMode($tempPath, $targetMode, 'temporary file final mode')) {
            $this->cleanupPath($tempPath);
            return false;
        }

        $existedBefore = is_file($path);
        if (!@rename($tempPath, $path)) {
            ($this->warning)("Failed to finalize atomic write: {$path}");
            $this->cleanupPath($tempPath);
            return false;
        }

        $verify = @file_get_contents($path);
        if ($verify === false || hash('sha256', $verify) !== hash('sha256', $content)) {
            ($this->warning)("Post-write verification failed for: {$path}");
            if (!$existedBefore) {
                $this->cleanupPath($path);
            }
            return false;
        }

        return true;
    }

    /**
     * Create a directory after containment validation (fail closed when root is set).
     */
    public function ensureDirectory(string $dir): bool
    {
        if (is_link($dir)) {
            $resolved = realpath($dir);
            if ($resolved === false || !is_dir($resolved)) {
                ($this->warning)("Refusing directory symlink that does not resolve to a directory: {$dir}");
                return false;
            }
            if (!$this->assertContainedPath($resolved, 'directory symlink target')) {
                return false;
            }
            return true;
        }

        if (is_dir($dir)) {
            return $this->assertContainedPath($dir, 'directory');
        }

        if (file_exists($dir)) {
            ($this->warning)("Path exists and is not a directory: {$dir}");
            return false;
        }

        if (!$this->assertContainedPath($dir, 'directory to create')) {
            return false;
        }

        // Validate each path segment that must be created.
        $probe = $dir;
        while ($probe !== '' && $probe !== DIRECTORY_SEPARATOR && !is_dir($probe)) {
            if (is_link($probe)) {
                ($this->warning)("Refusing mkdir through symlink segment: {$probe}");
                return false;
            }
            if (file_exists($probe)) {
                ($this->warning)("Refusing mkdir: non-directory segment exists: {$probe}");
                return false;
            }
            if (!$this->assertContainedPath($probe, 'mkdir segment')) {
                return false;
            }
            $parent = dirname($probe);
            if ($parent === $probe) {
                break;
            }
            $probe = $parent;
        }

        if (!@mkdir($dir, 0755, true) && !is_dir($dir)) {
            ($this->warning)("Failed to create directory: {$dir}");
            return false;
        }

        return $this->assertContainedPath($dir, 'created directory');
    }

    /**
     * Copy a file under the Phase 2 conflict policy.
     *
     * @return self::CREATED|self::UPDATED|self::UNCHANGED|self::SKIPPED|self::FAILED
     */
    public function copyFile(string $sourcePath, string $targetPath, string $fileName): string
    {
        if (!is_file($sourcePath) || is_link($sourcePath) || !is_readable($sourcePath)) {
            ($this->warning)("Source file missing or unreadable: {$sourcePath}");
            return self::FAILED;
        }

        if ($this->isUnsafeDestination($targetPath, $fileName)) {
            return self::FAILED;
        }

        if (is_link($targetPath)) {
            ($this->warning)("Skipped {$fileName}: destination is a symbolic link ({$targetPath})");
            return self::SKIPPED;
        }

        $sourceContent = file_get_contents($sourcePath);
        if ($sourceContent === false) {
            ($this->warning)("Failed to read source file: {$sourcePath}");
            return self::FAILED;
        }

        if (!file_exists($targetPath)) {
            return $this->commitContent($targetPath, $sourceContent, $fileName, self::CREATED, null);
        }

        if (!is_file($targetPath)) {
            ($this->warning)("Failed {$fileName}: destination exists and is not a regular file");
            return self::FAILED;
        }

        $targetContent = file_get_contents($targetPath);
        if ($targetContent === false) {
            ($this->warning)("Failed to read existing destination: {$targetPath}");
            return self::FAILED;
        }
        if (hash('sha256', $sourceContent) === hash('sha256', $targetContent)) {
            ($this->info)("Unchanged: {$fileName}");
            return self::UNCHANGED;
        }

        if ($this->nonInteractive) {
            ($this->info)("Preserved existing file (non-interactive): {$fileName}");
            return self::SKIPPED;
        }

        if (!$this->confirmOverwrite($targetPath)) {
            ($this->info)("Skipped: {$fileName}");
            return self::SKIPPED;
        }

        return $this->overwriteWithBackup($targetPath, $sourceContent, $fileName, null);
    }

    /**
     * Write content under the Phase 2 conflict policy (may prompt to overwrite).
     *
     * @return self::CREATED|self::UPDATED|self::UNCHANGED|self::SKIPPED|self::FAILED
     */
    public function writeFile(string $path, string $content, string $fileType): string
    {
        return $this->writeContent($path, $content, $fileType, false, null);
    }

    /**
     * Write a sensitive file (e.g. .env). Existing files are always preserved — never
     * overwritten via generic confirmation. New files use restrictive POSIX permissions.
     *
     * @return self::CREATED|self::UNCHANGED|self::SKIPPED|self::FAILED
     */
    public function writeSensitiveFile(string $path, string $content, string $fileType): string
    {
        $status = $this->writeContent($path, $content, $fileType, true, self::MODE_SENSITIVE);
        // alwaysPreserveExisting prevents UPDATED; treat it as failure if it ever appears.
        if ($status === self::UPDATED) {
            ($this->warning)('Unexpected overwrite of sensitive file; treating as failure');
            return self::FAILED;
        }
        return $status;
    }

    /**
     * Write a file that never overwrites divergent existing content and never prompts.
     * Used for local CLI wrappers (F-34): create when missing, leave customizations alone.
     *
     * @param int|null $mode Mode applied only when creating a new regular file
     * @return self::CREATED|self::UNCHANGED|self::SKIPPED|self::FAILED
     */
    public function writePreserveExisting(string $path, string $content, string $fileType, ?int $mode = null): string
    {
        $status = $this->writeContent($path, $content, $fileType, true, $mode);
        if ($status === self::UPDATED) {
            ($this->warning)('Unexpected overwrite of preserved file; treating as failure');
            return self::FAILED;
        }

        return $status;
    }

    /**
     * Replace (or create) a file with backup-safe overwrite. Used for installer-controlled
     * updates such as composer.json PSR-4 merges — never prompts.
     *
     * @return self::CREATED|self::UPDATED|self::UNCHANGED|self::FAILED
     */
    public function replaceFile(string $path, string $content, string $label, ?int $mode = null): string
    {
        if ($this->isUnsafeDestination($path, $label)) {
            return self::FAILED;
        }
        if (is_link($path)) {
            ($this->warning)("Failed {$label}: destination is a symbolic link");
            return self::FAILED;
        }
        if (!file_exists($path)) {
            return $this->commitContent($path, $content, $label, self::CREATED, $mode);
        }
        if (!is_file($path)) {
            ($this->warning)("Failed {$label}: destination exists and is not a regular file");
            return self::FAILED;
        }
        $existing = file_get_contents($path);
        if ($existing === false) {
            ($this->warning)("Failed to read existing {$label}");
            return self::FAILED;
        }
        if (hash('sha256', $existing) === hash('sha256', $content)) {
            ($this->info)("Unchanged: {$label}");
            return self::UNCHANGED;
        }
        return $this->overwriteWithBackup($path, $content, $label, $mode);
    }

    /**
     * Recursively copy directory contents using {@see copyFile()}.
     *
     * @return list<string> statuses of leaf file operations
     */
    public function copyDirectoryContents(string $sourceDir, string $targetDir): array
    {
        if (!is_dir($sourceDir) || is_link($sourceDir)) {
            ($this->warning)("Source directory missing or is a symlink: {$sourceDir}");
            return [self::FAILED];
        }

        if (!$this->ensureDirectory($targetDir)) {
            return [self::FAILED];
        }

        $entries = scandir($sourceDir);
        if ($entries === false) {
            ($this->warning)("Failed to list directory: {$sourceDir}");
            return [self::FAILED];
        }

        $statuses = [];
        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $sourcePath = $sourceDir . DIRECTORY_SEPARATOR . $entry;
            $targetPath = $targetDir . DIRECTORY_SEPARATOR . $entry;
            if (is_link($sourcePath)) {
                ($this->warning)("Skipped symlink during directory copy: {$sourcePath}");
                $statuses[] = self::SKIPPED;
                continue;
            }
            if (is_dir($sourcePath)) {
                $statuses = array_merge($statuses, $this->copyDirectoryContents($sourcePath, $targetPath));
                continue;
            }
            if (!is_file($sourcePath)) {
                ($this->warning)("Skipped non-regular source entry: {$sourcePath}");
                $statuses[] = self::FAILED;
                continue;
            }
            $statuses[] = $this->copyFile($sourcePath, $targetPath, $entry);
        }

        return $statuses;
    }

    public function isFailure(string $status): bool
    {
        return $status === self::FAILED;
    }

    /**
     * @param list<string> $statuses
     */
    public function hasFailure(array $statuses): bool
    {
        return in_array(self::FAILED, $statuses, true);
    }

    /**
     * Public containment probe for installer call sites (directories, required artifacts).
     */
    public function isInsideProject(string $path): bool
    {
        return $this->isPathInsideProject($path);
    }

    /**
     * @param int|null $mode Mode for newly created files
     * @return self::CREATED|self::UPDATED|self::UNCHANGED|self::SKIPPED|self::FAILED
     */
    private function writeContent(
        string $path,
        string $content,
        string $fileType,
        bool $alwaysPreserveExisting,
        ?int $mode
    ): string {
        if ($this->isUnsafeDestination($path, $fileType)) {
            return self::FAILED;
        }

        if (is_link($path)) {
            ($this->warning)('Skipped ' . $fileType . ': destination is a symbolic link (' . basename($path) . ')');
            return self::SKIPPED;
        }

        if (!file_exists($path)) {
            return $this->commitContent($path, $content, $fileType, self::CREATED, $mode);
        }

        if (!is_file($path)) {
            ($this->warning)('Failed ' . $fileType . ': destination exists and is not a regular file');
            return self::FAILED;
        }

        $existing = file_get_contents($path);
        if ($existing === false) {
            ($this->warning)('Failed to read existing ' . $fileType . ': ' . basename($path));
            return self::FAILED;
        }
        if (hash('sha256', $existing) === hash('sha256', $content)) {
            ($this->info)('Unchanged ' . $fileType . ': ' . basename($path));
            return self::UNCHANGED;
        }

        if ($alwaysPreserveExisting || $this->nonInteractive) {
            ($this->info)('Preserved existing ' . $fileType . ': ' . basename($path));
            return self::SKIPPED;
        }

        if (!$this->confirmOverwrite($path)) {
            ($this->info)('Skipped ' . $fileType . ': ' . basename($path));
            return self::SKIPPED;
        }

        return $this->overwriteWithBackup($path, $content, $fileType, $mode);
    }

    private function confirmOverwrite(string $filePath): bool
    {
        if ($this->nonInteractive) {
            return false;
        }

        echo "File already exists: {$filePath}" . PHP_EOL;
        echo 'Do you want to overwrite it? (y/N): ';
        $handle = fopen('php://stdin', 'r');
        if ($handle === false) {
            return false;
        }
        $line = fgets($handle);
        fclose($handle);

        return $line !== false && strtolower(trim($line)) === 'y';
    }

    private function isUnsafeDestination(string $path, string $label): bool
    {
        if (file_exists($path) && is_dir($path) && !is_link($path)) {
            ($this->warning)("Failed {$label}: destination is a directory ({$path})");
            return true;
        }
        return false;
    }

    /**
     * @param self::CREATED|self::UPDATED $successStatus
     * @return self::CREATED|self::UPDATED|self::FAILED
     */
    private function commitContent(
        string $path,
        string $content,
        string $label,
        string $successStatus,
        ?int $mode
    ): string {
        if (!$this->atomicWrite($path, $content, $mode)) {
            return self::FAILED;
        }
        $verb = $successStatus === self::CREATED ? 'Created' : 'Updated';
        ($this->info)("{$verb}: {$label}");
        return $successStatus;
    }

    /**
     * @return self::UPDATED|self::FAILED
     */
    private function overwriteWithBackup(string $path, string $content, string $label, ?int $mode): string
    {
        $backupPath = $path . self::BACKUP_SUFFIX;

        if (!$this->assertContainedPath($path, 'overwrite destination')
            || !$this->assertContainedPath($backupPath, 'backup path')) {
            return self::FAILED;
        }

        if (is_link($path)) {
            ($this->warning)("Refusing overwrite through symbolic link: {$path}");
            return self::FAILED;
        }
        if (!is_file($path)) {
            ($this->warning)("Overwrite aborted for {$label}: destination is not a regular file");
            return self::FAILED;
        }

        // Reject existing backup path including dangling symlinks (is_link, not file_exists).
        if (is_link($backupPath) || file_exists($backupPath)) {
            ($this->warning)("Backup path already exists for {$label}; overwrite aborted ({$backupPath})");
            return self::FAILED;
        }

        $originalContent = file_get_contents($path);
        if ($originalContent === false) {
            ($this->warning)("Failed to read original before backup for {$label}");
            return self::FAILED;
        }

        // Exclusive create + restrict before any original bytes are written into the backup.
        if (!$this->writeExclusiveRestrictedFile(
            $backupPath,
            $originalContent,
            self::MODE_BACKUP,
            'backup file'
        )) {
            ($this->warning)("Backup failed for {$label}; overwrite aborted");
            $this->cleanupPath($backupPath);
            return self::FAILED;
        }

        if (!$this->atomicWrite($path, $content, $mode)) {
            $restored = $this->restoreFromBackup($path, $backupPath, $label);
            if (!$restored) {
                ($this->warning)(
                    "Overwrite failed for {$label}; recovery from backup also failed — inspect "
                    . basename($path) . ' and ' . basename($backupPath)
                );
            } else {
                ($this->warning)("Overwrite failed for {$label}; original preserved via backup when needed");
            }
            return self::FAILED;
        }

        $this->cleanupPath($backupPath);
        ($this->info)("Updated: {$label}");
        return self::UPDATED;
    }

    /**
     * Restore destination from backup only when destination content diverged from the backup.
     * Never follows unsafe symlinks.
     */
    private function restoreFromBackup(string $path, string $backupPath, string $label): bool
    {
        if (is_link($path) || is_link($backupPath)) {
            ($this->warning)("Refusing recovery through symbolic link for {$label}");
            return false;
        }
        if (!is_file($backupPath)) {
            ($this->warning)("Backup missing during recovery for {$label}");
            return false;
        }

        $backup = file_get_contents($backupPath);
        if ($backup === false) {
            ($this->warning)("Failed to read backup during recovery for {$label}");
            return false;
        }

        if (is_file($path)) {
            $current = file_get_contents($path);
            if ($current !== false && hash('sha256', $current) === hash('sha256', $backup)) {
                // Untouched original — do not restore unnecessarily.
                $this->cleanupPath($backupPath);
                return true;
            }
        }

        if (!@copy($backupPath, $path)) {
            ($this->warning)("Failed to copy backup onto destination for {$label}");
            return false;
        }
        if (!is_file($path)) {
            ($this->warning)("Recovery produced a non-regular file for {$label}");
            return false;
        }
        $restored = file_get_contents($path);
        if ($restored === false || hash('sha256', $restored) !== hash('sha256', $backup)) {
            ($this->warning)("Recovery verification failed for {$label}");
            return false;
        }
        $this->cleanupPath($backupPath);
        return true;
    }

    /**
     * Create a new file exclusively, apply restrictive permissions while it is still empty,
     * verify those permissions, then write content. Eliminates the umask window where
     * sensitive bytes would otherwise be written under 0644 before chmod.
     *
     * @return bool true when the path exists as a regular file containing exactly $content
     */
    private function writeExclusiveRestrictedFile(
        string $path,
        string $content,
        int $mode,
        string $label
    ): bool {
        $handle = $this->createExclusiveRestrictedHandle($path, $mode, $label);
        if ($handle === false) {
            return false;
        }

        $written = @fwrite($handle, $content);
        if ($written === false || $written !== strlen($content)) {
            ($this->warning)("Incomplete exclusive write for {$label}: {$path}");
            fclose($handle);
            $this->cleanupPath($path);
            return false;
        }
        if (!@fflush($handle)) {
            ($this->warning)("Failed to flush exclusive write for {$label}: {$path}");
            fclose($handle);
            $this->cleanupPath($path);
            return false;
        }
        if (!fclose($handle)) {
            ($this->warning)("Failed to close exclusive write for {$label}: {$path}");
            $this->cleanupPath($path);
            return false;
        }

        $verify = @file_get_contents($path);
        if ($verify === false || hash('sha256', $verify) !== hash('sha256', $content)) {
            ($this->warning)("Exclusive write verification failed for {$label}: {$path}");
            $this->cleanupPath($path);
            return false;
        }

        if ($this->isPosix()) {
            $perms = @fileperms($path);
            if ($perms === false || ($perms & 0777) !== ($mode & 0777)) {
                ($this->warning)("Post-write permission verification failed for {$label}: {$path}");
                $this->cleanupPath($path);
                return false;
            }
        }

        return true;
    }

    /**
     * Exclusively create an empty regular file, restrict permissions, and verify mode
     * before any content is written. Returns an open handle positioned at offset 0.
     *
     * @return resource|false
     */
    private function createExclusiveRestrictedHandle(string $path, int $mode, string $label)
    {
        if (file_exists($path) || is_link($path)) {
            ($this->warning)("Exclusive create aborted; path already exists ({$label}): {$path}");
            return false;
        }

        $handle = @fopen($path, 'x+b');
        if ($handle === false) {
            ($this->warning)("Failed to create exclusive file ({$label}): {$path}");
            return false;
        }

        // Restrict while empty — before any sensitive bytes are written.
        if (!$this->applyMode($path, $mode, $label)) {
            fclose($handle);
            $this->cleanupPath($path);
            return false;
        }

        return $handle;
    }

    private function applyMode(string $path, int $mode, string $label): bool
    {
        if (!$this->isPosix()) {
            return true;
        }
        if (!@chmod($path, $mode)) {
            ($this->warning)("Failed to apply permissions ({$label}): {$path}");
            return false;
        }
        // PHP 8.2 caches fileperms()/stat after chmod; 8.3+ refreshes. Always clear (F-131).
        clearstatcache(true, $path);
        $perms = @fileperms($path);
        if ($perms === false || ($perms & 0777) !== ($mode & 0777)) {
            ($this->warning)("Permission verification failed ({$label}): {$path}");
            return false;
        }
        return true;
    }

    private function cleanupPath(string $path): void
    {
        if (is_link($path) || is_file($path)) {
            @unlink($path);
        }
    }

    private function assertContainedPath(string $path, string $label): bool
    {
        if ($this->isPathInsideProject($path)) {
            return true;
        }
        ($this->warning)("Refusing {$label} outside project root: {$path}");
        return false;
    }

    private function isPosix(): bool
    {
        return PHP_OS_FAMILY !== 'Windows';
    }

    /**
     * Best-effort containment check (not a security boundary against all symlink races).
     * When a project root is configured, unresolved/unsafe paths are rejected (fail closed).
     */
    private function isPathInsideProject(string $path): bool
    {
        if ($this->projectRoot === null || $this->projectRoot === '') {
            return true;
        }
        $root = realpath($this->projectRoot);
        if ($root === false) {
            return false;
        }

        if (str_contains($path, "\0")) {
            return false;
        }

        $resolved = realpath($path);
        if ($resolved !== false) {
            return $resolved === $root
                || str_starts_with($resolved, $root . DIRECTORY_SEPARATOR);
        }

        // Path does not exist yet — resolve against an existing ancestor, then append remainder.
        $normalized = str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $path);
        if (
            !str_starts_with($normalized, DIRECTORY_SEPARATOR)
            && !preg_match('#^[A-Za-z]:' . preg_quote(DIRECTORY_SEPARATOR, '#') . '#', $normalized)
        ) {
            $normalized = $root . DIRECTORY_SEPARATOR . ltrim($normalized, DIRECTORY_SEPARATOR);
        }

        $probe = $normalized;
        $parts = [];
        while (!is_dir($probe) && realpath($probe) === false) {
            if (is_link($probe)) {
                // Dangling or intermediate symlink — resolve parent only if link itself can be realpath'd.
                return false;
            }
            $base = basename($probe);
            if ($base === '..' || $base === '.') {
                return false;
            }
            array_unshift($parts, $base);
            $parent = dirname($probe);
            if ($parent === $probe) {
                return false;
            }
            $probe = $parent;
            if ($probe === DIRECTORY_SEPARATOR || preg_match('#^[A-Za-z]:' . preg_quote(DIRECTORY_SEPARATOR, '#') . '?$#', $probe)) {
                break;
            }
        }

        $base = realpath($probe);
        if ($base === false) {
            return false;
        }

        $candidate = $base;
        foreach ($parts as $part) {
            if ($part === '' || $part === '.' || $part === '..') {
                return false;
            }
            $candidate .= DIRECTORY_SEPARATOR . $part;
        }

        return $candidate === $root
            || str_starts_with($candidate, $root . DIRECTORY_SEPARATOR);
    }
}
