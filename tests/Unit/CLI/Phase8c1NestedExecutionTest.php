<?php

declare(strict_types=1);

namespace Tests\Unit\CLI;

use Gemvc\CLI\Commands\DbConnect;
use Gemvc\CLI\Commands\DbMigrate;
use Gemvc\Helper\ProjectHelper;
use PDO;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

/**
 * Phase 8c.1 / F-02: nestable DbConnect / DbMigrate soft-fail (no hard exit).
 *
 * Uses production classes and parent continuation markers. Does not suppress
 * child Command::error(); after the fix, failure paths use warning() + return.
 */
final class Phase8c1NestedExecutionTest extends TestCase
{
    private string $tempRoot = '';
    private mixed $previousRootDir = null;

    protected function setUp(): void
    {
        parent::setUp();
        if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
            $this->markTestSkipped('pdo_sqlite driver not available');
        }

        $this->tempRoot = sys_get_temp_dir() . '/gemvc_p8c1_' . bin2hex(random_bytes(4));
        mkdir($this->tempRoot . '/app/table', 0777, true);
        file_put_contents($this->tempRoot . '/composer.lock', "{}\n");

        $ref = new ReflectionProperty(ProjectHelper::class, 'rootDir');
        $this->previousRootDir = $ref->getValue();
        $ref->setValue(null, $this->tempRoot);
    }

    protected function tearDown(): void
    {
        $ref = new ReflectionProperty(ProjectHelper::class, 'rootDir');
        $ref->setValue(null, $this->previousRootDir);
        $this->removeTree($this->tempRoot);
        unset(
            $_ENV['DB_DRIVER'],
            $_ENV['DB_NAME'],
            $_ENV['DB_HOST_CLI_DEV'],
            $_ENV['DB_USER'],
            $_ENV['DB_PASSWORD'],
            $_ENV['DB_PORT']
        );
        parent::tearDown();
    }

    public function testDbConnectFailureReturnsNullAndParentContinues(): void
    {
        file_put_contents(
            $this->tempRoot . '/.env',
            "DB_DRIVER=\"sqlite\"\nDB_NAME=\"/no/such/dir/p8c1.sqlite\"\n"
        );

        ob_start();
        echo "BEFORE_CONNECT\n";
        $pdo = DbConnect::connect();
        echo 'AFTER_CONNECT=' . ($pdo === null ? 'null' : 'pdo') . "\n";
        echo "PARENT_CONTINUED\n";
        $out = (string) ob_get_clean();

        $this->assertNull($pdo);
        $this->assertStringContainsString('BEFORE_CONNECT', $out);
        $this->assertStringContainsString('AFTER_CONNECT=null', $out);
        $this->assertStringContainsString('PARENT_CONTINUED', $out);
        $this->assertStringContainsString('Failed to connect to the SQLite database', $out);
        $this->assertStringNotContainsString('Error:', $out);
    }

    public function testDbConnectAsRootSqliteReturnsNullWithoutExiting(): void
    {
        file_put_contents($this->tempRoot . '/.env', "DB_DRIVER=\"sqlite\"\nDB_NAME=\":memory:\"\n");

        ob_start();
        echo "BEFORE_ROOT\n";
        $pdo = DbConnect::connectAsRoot();
        echo 'AFTER_ROOT=' . ($pdo === null ? 'null' : 'pdo') . "\n";
        echo "PARENT_CONTINUED\n";
        $out = (string) ob_get_clean();

        $this->assertNull($pdo);
        $this->assertStringContainsString('PARENT_CONTINUED', $out);
        $this->assertStringContainsString('not applicable', $out);
    }

    public function testDbMigrateMissingTableReturnsFalseAndParentContinues(): void
    {
        $sqlite = $this->tempRoot . '/ok.sqlite';
        file_put_contents(
            $this->tempRoot . '/.env',
            "DB_DRIVER=\"sqlite\"\nDB_NAME=\"{$sqlite}\"\n"
        );

        ob_start();
        echo "BEFORE_MIGRATE\n";
        $ok = (new DbMigrate(['NoSuchTable']))->execute();
        echo 'AFTER_MIGRATE=' . ($ok ? 'true' : 'false') . "\n";
        echo "PARENT_CONTINUED\n";
        $out = (string) ob_get_clean();

        $this->assertFalse($ok);
        $this->assertStringContainsString('AFTER_MIGRATE=false', $out);
        $this->assertStringContainsString('PARENT_CONTINUED', $out);
        $this->assertStringContainsString('Table file not found', $out);
        $this->assertFileDoesNotExist($this->tempRoot . '/app/table/NoSuchTable.php');
    }

    public function testSuccessfulSqliteConnectAndMigrateStillWork(): void
    {
        $sqlite = $this->tempRoot . '/ok.sqlite';
        file_put_contents(
            $this->tempRoot . '/.env',
            "DB_DRIVER=\"sqlite\"\nDB_NAME=\"{$sqlite}\"\n"
        );
        file_put_contents($this->tempRoot . '/app/table/P8c1AlphaTable.php', <<<'PHP'
<?php
namespace App\Table;
use Gemvc\Database\Table;
class P8c1AlphaTable extends Table {
    public int $id;
    public string $name;
    public function getTable(): string { return 'p8c1_alpha'; }
}
PHP);

        ob_start();
        $pdo = DbConnect::connect();
        $ok = (new DbMigrate(['P8c1AlphaTable']))->execute();
        $out = (string) ob_get_clean();

        $this->assertInstanceOf(PDO::class, $pdo);
        $this->assertTrue($ok, $out);
        $this->assertStringContainsString('created successfully', $out);
    }

    public function testStandaloneMigrateFailureStillExitsNonZeroInSubprocess(): void
    {
        $sqlite = $this->tempRoot . '/sub.sqlite';
        file_put_contents(
            $this->tempRoot . '/.env',
            "DB_DRIVER=\"sqlite\"\nDB_NAME=\"{$sqlite}\"\n"
        );

        $autoload = var_export(dirname(__DIR__, 3) . '/vendor/autoload.php', true);
        $rootExport = var_export($this->tempRoot, true);
        $script = <<<PHP
<?php
require {$autoload};
use Gemvc\CLI\Commands\DbMigrate;
use Gemvc\Helper\ProjectHelper;
\$ref = new ReflectionProperty(ProjectHelper::class, 'rootDir');
\$ref->setValue(null, {$rootExport});
echo "SUB_BEFORE\n";
\$ok = (new DbMigrate(['NoSuchTable']))->execute();
echo "SUB_AFTER\n";
exit(\$ok === true ? 0 : 1);
PHP;
        $scriptFile = $this->tempRoot . '/migrate_fail.php';
        file_put_contents($scriptFile, $script);

        $result = $this->runPhp($scriptFile);
        $this->assertSame(1, $result['code'], $result['stdout'] . $result['stderr']);
        $this->assertStringContainsString('SUB_BEFORE', $result['stdout']);
        $this->assertStringContainsString('SUB_AFTER', $result['stdout']);
    }

    public function testSetAdminLikeParentSkipsWorkAfterRealDbMigrateFailure(): void
    {
        $sqlite = $this->tempRoot . '/nest.sqlite';
        file_put_contents(
            $this->tempRoot . '/.env',
            "DB_DRIVER=\"sqlite\"\nDB_NAME=\"{$sqlite}\"\n"
        );

        $adminCreated = false;
        ob_start();
        echo "BEFORE_PARENT\n";
        $migrateOk = (new DbMigrate(['UserTable']))->execute();
        echo 'MIGRATE_OK=' . ($migrateOk ? 'true' : 'false') . "\n";
        if ($migrateOk) {
            $adminCreated = true;
            echo "ADMIN_CREATED\n";
        } else {
            echo "SKIP_ADMIN\n";
        }
        echo "PARENT_CONTINUED\n";
        $out = (string) ob_get_clean();

        $this->assertFalse($migrateOk);
        $this->assertFalse($adminCreated);
        $this->assertStringContainsString('SKIP_ADMIN', $out);
        $this->assertStringContainsString('PARENT_CONTINUED', $out);
        $this->assertStringNotContainsString('ADMIN_CREATED', $out);
        $this->assertFileDoesNotExist($this->tempRoot . '/app/table/UserTable.php');
    }

    public function testStandaloneDbConnectExecuteFailureExitsNonZero(): void
    {
        $autoload = var_export(dirname(__DIR__, 3) . '/vendor/autoload.php', true);
        $rootExport = var_export($this->tempRoot, true);
        file_put_contents(
            $this->tempRoot . '/.env',
            "DB_DRIVER=\"sqlite\"\nDB_NAME=\"/no/such/dir/exec.sqlite\"\n"
        );
        $script = <<<PHP
<?php
require {$autoload};
use Gemvc\CLI\Commands\DbConnect;
use Gemvc\Helper\ProjectHelper;
\$ref = new ReflectionProperty(ProjectHelper::class, 'rootDir');
\$ref->setValue(null, {$rootExport});
echo "EXEC_BEFORE\n";
\$ok = (new DbConnect())->execute();
echo "EXEC_AFTER\n";
exit(\$ok === true ? 0 : 1);
PHP;
        $scriptFile = $this->tempRoot . '/connect_exec.php';
        file_put_contents($scriptFile, $script);
        $result = $this->runPhp($scriptFile);
        // execute() still uses error() on failure → process exits 1 before EXEC_AFTER.
        $this->assertSame(1, $result['code']);
        $this->assertStringContainsString('EXEC_BEFORE', $result['stdout'] . $result['stderr']);
        $this->assertStringNotContainsString('EXEC_AFTER', $result['stdout']);
    }

    /**
     * Bounded subprocess (Phase 8a.2 / 8b.3 pattern): closed stdin, output files,
     * explicit deadline, terminate only the child on timeout.
     *
     * @return array{code: int, stdout: string, stderr: string}
     */
    private function runPhp(string $scriptFile, int $timeoutSec = 30): array
    {
        return $this->runBounded([PHP_BINARY, $scriptFile], $this->tempRoot, $timeoutSec);
    }

    /**
     * @param list<string> $command
     * @return array{code: int, stdout: string, stderr: string}
     */
    private function runBounded(array $command, string $cwd, int $timeoutSec): array
    {
        $tag = bin2hex(random_bytes(3));
        $stdoutFile = $this->tempRoot . '/out-' . $tag . '.txt';
        $stderrFile = $this->tempRoot . '/err-' . $tag . '.txt';
        $proc = proc_open(
            $command,
            [
                0 => ['pipe', 'r'],
                1 => ['file', $stdoutFile, 'w'],
                2 => ['file', $stderrFile, 'w'],
            ],
            $pipes,
            $cwd,
            null,
            ['bypass_shell' => true]
        );
        $this->assertIsResource($proc);
        fclose($pipes[0]);
        $deadline = microtime(true) + $timeoutSec;
        $status = ['running' => true, 'exitcode' => -1];
        while (microtime(true) < $deadline) {
            $status = proc_get_status($proc);
            if (!$status['running']) {
                break;
            }
            usleep(50000);
        }
        if (!empty($status['running'])) {
            proc_terminate($proc, 9);
            proc_close($proc);
            $this->fail('timeout: ' . implode(' ', $command));
        }
        $code = $status['exitcode'] >= 0 ? $status['exitcode'] : proc_close($proc);
        if ($status['exitcode'] >= 0) {
            proc_close($proc);
        }

        return [
            'code' => $code,
            'stdout' => is_file($stdoutFile) ? (string) file_get_contents($stdoutFile) : '',
            'stderr' => is_file($stderrFile) ? (string) file_get_contents($stderrFile) : '',
        ];
    }

    private function removeTree(string $path): void
    {
        if ($path === '' || !is_dir($path)) {
            return;
        }
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($it as $file) {
            $p = $file->getPathname();
            if ($file->isDir()) {
                @rmdir($p);
            } else {
                @unlink($p);
            }
        }
        @rmdir($path);
    }
}
