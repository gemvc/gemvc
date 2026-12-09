<?php

declare(strict_types=1);

namespace Tests\Unit\CLI;

use Gemvc\CLI\InitComponents\InitFileOperations;
use PHPUnit\Framework\TestCase;

/**
 * Isolated filesystem policy tests (not full installer).
 */
final class InitFileOperationsTest extends TestCase
{
    private string $root = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = sys_get_temp_dir() . '/gemvc_init_files_' . uniqid('', true);
        mkdir($this->root, 0777, true);
    }

    protected function tearDown(): void
    {
        $this->removeTree($this->root);
        parent::tearDown();
    }

    public function testCreatesMissingFile(): void
    {
        $ops = $this->ops(true);
        $src = $this->root . '/src.txt';
        $dest = $this->root . '/a.txt';
        file_put_contents($src, 'hello');

        $this->assertSame(InitFileOperations::CREATED, $ops->copyFile($src, $dest, 'a.txt'));
        $this->assertSame('hello', (string) file_get_contents($dest));
    }

    public function testIdenticalIsUnchanged(): void
    {
        $ops = $this->ops(true);
        $src = $this->root . '/src.txt';
        $dest = $this->root . '/a.txt';
        file_put_contents($src, 'same');
        file_put_contents($dest, 'same');

        $this->assertSame(InitFileOperations::UNCHANGED, $ops->copyFile($src, $dest, 'a.txt'));
    }

    public function testNonInteractivePreservesDifferentFile(): void
    {
        $ops = $this->ops(true);
        $src = $this->root . '/src.txt';
        $dest = $this->root . '/a.txt';
        file_put_contents($src, 'new');
        file_put_contents($dest, 'old');

        $this->assertSame(InitFileOperations::SKIPPED, $ops->copyFile($src, $dest, 'a.txt'));
        $this->assertSame('old', (string) file_get_contents($dest));
    }

    public function testWriteFileNonInteractivePreservesEnvSecrets(): void
    {
        $ops = $this->ops(true);
        $path = $this->root . '/.env';
        file_put_contents($path, "DB_PASSWORD=\"secret\"\n");

        $status = $ops->writeFile($path, "DB_PASSWORD=\"other\"\n", '.env file');
        $this->assertSame(InitFileOperations::SKIPPED, $status);
        $this->assertSame("DB_PASSWORD=\"secret\"\n", (string) file_get_contents($path));
    }

    public function testWriteSensitiveFileAlwaysPreservesExisting(): void
    {
        $ops = $this->ops(false); // interactive would otherwise allow overwrite for writeFile
        $path = $this->root . '/.env';
        file_put_contents($path, "DB_PASSWORD=\"secret\"\n");

        $status = $ops->writeSensitiveFile($path, "DB_PASSWORD=\"other\"\n", '.env file');
        $this->assertSame(InitFileOperations::SKIPPED, $status);
        $this->assertSame("DB_PASSWORD=\"secret\"\n", (string) file_get_contents($path));
    }

    public function testWritePreserveExistingCreatesWithModeAndSkipsDivergent(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            $this->markTestSkipped('POSIX mode checks unavailable');
        }
        $ops = $this->ops(false);
        $path = $this->root . '/bin-wrapper';
        $status = $ops->writePreserveExisting($path, "#!/usr/bin/env php\n", 'wrapper', 0755);
        $this->assertSame(InitFileOperations::CREATED, $status);
        $this->assertSame(0755, fileperms($path) & 0777);

        $status2 = $ops->writePreserveExisting($path, "other\n", 'wrapper', 0755);
        $this->assertSame(InitFileOperations::SKIPPED, $status2);
        $this->assertSame("#!/usr/bin/env php\n", (string) file_get_contents($path));
    }

    public function testSensitiveFileCreatedWithRestrictivePermissions(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            $this->markTestSkipped('POSIX permission checks unavailable');
        }
        $previous = umask(0022);
        try {
            $ops = $this->ops(true);
            $path = $this->root . '/.env';
            $status = $ops->writeSensitiveFile($path, "DB_PASSWORD=\"dummy-secret\"\nDB_DRIVER=\"mysql\"\n", '.env file');
            $this->assertSame(InitFileOperations::CREATED, $status);
            $perms = fileperms($path);
            $this->assertNotFalse($perms);
            $this->assertSame(0600, $perms & 0777);
        } finally {
            umask($previous);
        }
    }

    public function testExclusiveHandleRestrictedWhileEmptyBeforeContent(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            $this->markTestSkipped('POSIX permission checks unavailable');
        }
        $previous = umask(0022);
        try {
            $ops = $this->ops(true);
            $path = $this->root . '/staging.env';
            $method = new \ReflectionMethod(InitFileOperations::class, 'createExclusiveRestrictedHandle');
            $handle = $method->invoke($ops, $path, 0600, 'staging');
            $this->assertIsResource($handle);
            clearstatcache(true, $path);
            $perms = fileperms($path);
            $this->assertNotFalse($perms);
            $this->assertSame(0600, $perms & 0777, 'must be restricted before any content write');
            $this->assertSame(0, filesize($path), 'must still be empty when permissions are applied');
            fclose($handle);
            $this->assertFileExists($path);
            $this->assertSame('', (string) file_get_contents($path));
        } finally {
            umask($previous);
        }
    }

    public function testWriteExclusiveRestrictedNeverLeavesWorldReadableContentUnderUmask(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            $this->markTestSkipped('POSIX permission checks unavailable');
        }
        $previous = umask(0022);
        try {
            $ops = $this->ops(true);
            $path = $this->root . '/secret.env';
            $method = new \ReflectionMethod(InitFileOperations::class, 'writeExclusiveRestrictedFile');
            $ok = $method->invoke(
                $ops,
                $path,
                "DB_PASSWORD=\"dummy-credential\"\n",
                0600,
                'secret staging'
            );
            $this->assertTrue($ok);
            clearstatcache(true, $path);
            $this->assertSame(0600, fileperms($path) & 0777);
            $this->assertSame("DB_PASSWORD=\"dummy-credential\"\n", (string) file_get_contents($path));
            // Under umask(0022), unrestricted create would be 0644 — prove we did not leave that mode.
            $this->assertNotSame(0644, fileperms($path) & 0777);
        } finally {
            umask($previous);
        }
    }

    public function testBackupRestrictedBeforeContentWithUmask(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            $this->markTestSkipped('POSIX permission checks unavailable');
        }
        $previous = umask(0022);
        try {
            $dest = $this->root . '/config.env';
            file_put_contents($dest, "DB_PASSWORD=\"dummy-original\"\n");
            chmod($dest, 0644);
            $ops = new InitFileOperations(
                true,
                static function (string $m): void {},
                static function (string $m): void {},
                $this->root,
            );
            // replaceFile uses overwriteWithBackup which must stage backup at 0600 before bytes.
            $probe = $this->root . '/probe-backup-mode';
            $create = new \ReflectionMethod(InitFileOperations::class, 'createExclusiveRestrictedHandle');
            $handle = $create->invoke($ops, $probe, 0600, 'backup probe');
            $this->assertIsResource($handle);
            $this->assertSame(0600, fileperms($probe) & 0777);
            $this->assertSame(0, filesize($probe));
            fclose($handle);
            @unlink($probe);

            $status = $ops->replaceFile($dest, "DB_PASSWORD=\"dummy-new\"\n", 'config.env');
            $this->assertSame(InitFileOperations::UPDATED, $status);
            $this->assertSame(0644, fileperms($dest) & 0777, 'existing destination mode preserved');
            $this->assertSame("DB_PASSWORD=\"dummy-new\"\n", (string) file_get_contents($dest));
            $this->assertFileDoesNotExist($dest . '.gemvc.bak');
        } finally {
            umask($previous);
        }
    }

    public function testPermissionFailureOnExclusiveCreateDoesNotCorruptOriginal(): void
    {
        $ops = new InitFileOperations(
            true,
            static function (string $m): void {},
            static function (string $m): void {},
            $this->root,
        );
        $path = $this->root . '/keep.env';
        file_put_contents($path, "DB_PASSWORD=\"dummy-keep\"\n");
        $locked = $this->root . '/locked-dir';
        mkdir($locked, 0555);
        $tempEscape = $locked . '/cannot-create.env';
        $method = new \ReflectionMethod(InitFileOperations::class, 'writeExclusiveRestrictedFile');
        $ok = $method->invoke($ops, $tempEscape, "DB_PASSWORD=\"dummy-leak\"\n", 0600, 'blocked');
        chmod($locked, 0755);
        $this->assertFalse($ok);
        $this->assertFileDoesNotExist($tempEscape);
        $this->assertSame("DB_PASSWORD=\"dummy-keep\"\n", (string) file_get_contents($path));
    }

    public function testExistingDestinationModePreservedAfterAtomicWrite(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            $this->markTestSkipped('POSIX permission checks unavailable');
        }
        $previous = umask(0022);
        try {
            $path = $this->root . '/keep-mode.txt';
            file_put_contents($path, 'old');
            chmod($path, 0640);
            $ops = new InitFileOperations(
                true,
                static function (string $m): void {},
                static function (string $m): void {},
                $this->root,
            );
            $this->assertTrue($ops->atomicWrite($path, 'new-content'));
            clearstatcache(true, $path);
            $this->assertSame(0640, fileperms($path) & 0777);
            $this->assertSame('new-content', (string) file_get_contents($path));
        } finally {
            umask($previous);
        }
    }

    public function testSymlinkDestinationIsSkipped(): void
    {
        $ops = $this->ops(true);
        $real = $this->root . '/real.txt';
        $link = $this->root . '/link.txt';
        $src = $this->root . '/src.txt';
        file_put_contents($real, 'real');
        file_put_contents($src, 'src');
        if (!@symlink($real, $link)) {
            $this->markTestSkipped('symlink not supported');
        }

        $this->assertSame(InitFileOperations::SKIPPED, $ops->copyFile($src, $link, 'link.txt'));
        $this->assertSame('real', (string) file_get_contents($real));
    }

    public function testWriteFailureReturnsFailed(): void
    {
        $ops = $this->ops(true);
        $dir = $this->root . '/locked';
        mkdir($dir, 0555);
        $path = $dir . '/new.txt';

        $status = $ops->writeFile($path, 'x', 'blocked');
        chmod($dir, 0755);

        $this->assertSame(InitFileOperations::FAILED, $status);
        $this->assertFileDoesNotExist($path);
    }

    public function testSymlinkedParentInsideProjectAllowsWrite(): void
    {
        $real = $this->root . '/real-parent';
        $link = $this->root . '/link-parent';
        mkdir($real, 0777);
        if (!@symlink($real, $link)) {
            $this->markTestSkipped('symlink not supported');
        }
        $ops = new InitFileOperations(
            true,
            static function (string $m): void {},
            static function (string $m): void {},
            $this->root,
        );
        $path = $link . '/child.txt';
        $this->assertTrue($ops->atomicWrite($path, 'ok'));
        $this->assertSame('ok', (string) file_get_contents($real . '/child.txt'));
    }

    public function testAtomicWriteRefusesEscapeOutsideProjectRoot(): void
    {
        $ops = new InitFileOperations(
            true,
            static function (string $m): void {},
            static function (string $m): void {},
            $this->root,
        );
        $outside = sys_get_temp_dir() . '/gemvc_escape_' . uniqid('', true) . '.txt';
        $this->assertFalse($ops->atomicWrite($outside, 'nope'));
        $this->assertFileDoesNotExist($outside);
    }

    public function testSymlinkedParentEscapingProjectRootIsRefused(): void
    {
        $outsideDir = sys_get_temp_dir() . '/gemvc_out_parent_' . uniqid('', true);
        mkdir($outsideDir, 0777, true);
        $link = $this->root . '/escape-parent';
        if (!@symlink($outsideDir, $link)) {
            @rmdir($outsideDir);
            $this->markTestSkipped('symlink not supported');
        }
        $ops = new InitFileOperations(
            true,
            static function (string $m): void {},
            static function (string $m): void {},
            $this->root,
        );
        $path = $link . '/child.txt';
        $this->assertFalse($ops->atomicWrite($path, 'escaped'));
        $this->assertFileDoesNotExist($outsideDir . '/child.txt');
        @rmdir($outsideDir);
    }

    public function testBackupFailureAbortsOverwriteViaSubprocessConfirm(): void
    {
        $src = $this->root . '/src.txt';
        $dest = $this->root . '/dest.txt';
        file_put_contents($src, 'new');
        file_put_contents($dest, 'old');
        mkdir($dest . '.gemvc.bak', 0755);

        $autoload = dirname(__DIR__, 3) . '/vendor/autoload.php';
        $script = <<<'PHP'
<?php
require $argv[1];
$ops = new Gemvc\CLI\InitComponents\InitFileOperations(
    false,
    static function (string $m): void {},
    static function (string $m): void {},
);
$status = $ops->copyFile($argv[2], $argv[3], 'dest.txt');
echo $status, "\n";
echo file_get_contents($argv[3]);
PHP;
        $tmp = tempnam(sys_get_temp_dir(), 'initfs_');
        file_put_contents($tmp, $script);
        $descriptors = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        $proc = proc_open([PHP_BINARY, $tmp, $autoload, $src, $dest], $descriptors, $pipes);
        self::assertIsResource($proc);
        fwrite($pipes[0], "y\n");
        fclose($pipes[0]);
        $stdout = stream_get_contents($pipes[1]) ?: '';
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($proc);
        @unlink($tmp);

        $this->assertStringContainsString(InitFileOperations::FAILED, $stdout);
        $this->assertSame('old', (string) file_get_contents($dest));
    }

    public function testBackupSymlinkRejectedBeforeMutation(): void
    {
        $outside = sys_get_temp_dir() . '/gemvc_bak_escape_' . uniqid('', true);
        mkdir($outside, 0777, true);
        $dest = $this->root . '/dest.txt';
        file_put_contents($dest, 'old');
        $backupLink = $dest . '.gemvc.bak';
        if (!@symlink($outside . '/external.bak', $backupLink)) {
            @rmdir($outside);
            $this->markTestSkipped('symlink not supported');
        }
        $ops = new InitFileOperations(
            false,
            static function (string $m): void {},
            static function (string $m): void {},
            $this->root,
        );
        $autoload = dirname(__DIR__, 3) . '/vendor/autoload.php';
        $script = <<<'PHP'
<?php
require $argv[1];
$ops = new Gemvc\CLI\InitComponents\InitFileOperations(
    false,
    static function (string $m): void {},
    static function (string $m): void {},
    $argv[4],
);
echo $ops->replaceFile($argv[2], 'new-content', 'dest.txt'), "\n";
echo file_get_contents($argv[2]);
PHP;
        $tmp = tempnam(sys_get_temp_dir(), 'initfs_');
        file_put_contents($tmp, $script);
        $proc = proc_open(
            [PHP_BINARY, $tmp, $autoload, $dest, 'unused', $this->root],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes
        );
        self::assertIsResource($proc);
        fclose($pipes[0]);
        $stdout = stream_get_contents($pipes[1]) ?: '';
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($proc);
        @unlink($tmp);

        $this->assertStringContainsString(InitFileOperations::FAILED, $stdout);
        $this->assertSame('old', (string) file_get_contents($dest));
        $this->assertFileDoesNotExist($outside . '/external.bak');
        @unlink($backupLink);
        @rmdir($outside);
    }

    public function testEnsureDirectoryRefusesOutsideProjectRoot(): void
    {
        $ops = new InitFileOperations(
            true,
            static function (string $m): void {},
            static function (string $m): void {},
            $this->root,
        );
        $outside = sys_get_temp_dir() . '/gemvc_mkdir_escape_' . uniqid('', true);
        $this->assertFalse($ops->ensureDirectory($outside));
        $this->assertDirectoryDoesNotExist($outside);
    }

    public function testCopyDirectoryScandirFailureIsFailed(): void
    {
        $ops = $this->ops(true);
        $missing = $this->root . '/no-such-dir-' . uniqid('', true);
        $statuses = $ops->copyDirectoryContents($missing, $this->root . '/out');
        $this->assertTrue($ops->hasFailure($statuses));
        $this->assertDirectoryDoesNotExist($this->root . '/out');
    }

    public function testFailedSourceReadDoesNotCreateEmptyDestination(): void
    {
        $ops = $this->ops(true);
        $src = $this->root . '/unreadable.txt';
        $dest = $this->root . '/dest.txt';
        file_put_contents($src, 'secret');
        chmod($src, 0000);
        $status = $ops->copyFile($src, $dest, 'unreadable.txt');
        chmod($src, 0644);
        $this->assertSame(InitFileOperations::FAILED, $status);
        $this->assertFileDoesNotExist($dest);
    }

    public function testReplaceFilePreservesOriginalOnFailedAtomicPath(): void
    {
        $ops = new InitFileOperations(
            true,
            static function (string $m): void {},
            static function (string $m): void {},
            $this->root,
        );
        $path = $this->root . '/composer.json';
        file_put_contents($path, "{\"name\":\"keep\"}\n");
        // Force failure by making destination a directory mid-path is hard; use backup collision.
        mkdir($path . '.gemvc.bak', 0755);
        $status = $ops->replaceFile($path, "{\"name\":\"new\"}\n", 'composer.json');
        $this->assertSame(InitFileOperations::FAILED, $status);
        $this->assertSame("{\"name\":\"keep\"}\n", (string) file_get_contents($path));
        $this->assertDirectoryExists($path . '.gemvc.bak');
    }

    private function ops(bool $nonInteractive): InitFileOperations
    {
        return new InitFileOperations(
            $nonInteractive,
            static function (string $message): void {},
            static function (string $message): void {},
        );
    }

    private function removeTree(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($it as $file) {
            $path = $file->getPathname();
            $file->isDir() ? @rmdir($path) : @unlink($path);
        }
        @rmdir($dir);
    }
}
