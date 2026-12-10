<?php

declare(strict_types=1);

namespace Tests\Unit\CLI;

use PDO;
use PHPUnit\Framework\TestCase;

/**
 * Phase 8c.1 / F-02 final: genuine cross-package nested execution.
 *
 * Uses production cli-dev SetAdmin / DbInit and production library DbMigrate /
 * DbConnect via sibling checkout prepend (same mechanism as WT bootstrap).
 * Child exits are not suppressed. Parent SuppressesCliExit is disclosed where
 * used only to observe boolean results inside a bounded subprocess.
 */
final class Phase8c1CrossPackageNestedExecutionTest extends TestCase
{
    private string $workspace = '';
    private string $libraryRoot = '';
    private string $cliDevRoot = '';

    protected function setUp(): void
    {
        parent::setUp();
        if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
            $this->fail('pdo_sqlite required for Phase 8c.1 cross-package nested execution');
        }

        $this->libraryRoot = dirname(__DIR__, 3);
        $cliDev = getenv('GEMVC_CLI_DEV_PATH');
        if (!is_string($cliDev) || $cliDev === '' || !is_dir($cliDev . '/src/Commands')) {
            $sibling = dirname($this->libraryRoot) . '/cli-dev';
            $cliDev = is_dir($sibling . '/src/Commands') ? $sibling : '';
        }
        if ($cliDev === '' || !is_dir($cliDev . '/src/Commands')) {
            $this->fail(
                'Sibling cli-dev checkout required for genuine SetAdmin/DbInit cross-package F-02 regressions '
                . '(set GEMVC_CLI_DEV_PATH or place ../cli-dev next to the library).'
            );
        }
        $resolved = realpath($cliDev);
        $this->assertNotFalse($resolved);
        $this->cliDevRoot = $resolved;

        $this->workspace = sys_get_temp_dir() . '/gemvc-p8c1x-' . bin2hex(random_bytes(4));
        mkdir($this->workspace, 0777, true);
    }

    protected function tearDown(): void
    {
        if ($this->workspace !== '' && is_dir($this->workspace)) {
            $this->removeTree($this->workspace);
        }
        parent::tearDown();
    }

    public function testActualSetAdminStopsAfterRealDbMigrateFailureOnSqlite(): void
    {
        $project = $this->workspace . '/setadmin-migrate';
        mkdir($project . '/app/table', 0777, true);
        mkdir($project . '/app/model', 0777, true);
        file_put_contents($project . '/composer.lock', "{}\n");
        $sqlite = $project . '/app.sqlite';
        file_put_contents(
            $project . '/.env',
            "DB_DRIVER=\"sqlite\"\nDB_NAME=\"{$sqlite}\"\n"
        );
        // No UserTable.php → production DbMigrate must fail before admin creation.

        $script = $this->writeScript('setadmin_migrate.php', $this->buildSetAdminMigrateScript($project));
        $result = $this->runBounded([PHP_BINARY, $script], $project, 45);

        $combined = $result['stdout'] . $result['stderr'];
        $this->assertSame(0, $result['code'], $combined); // harness exit 0; SetAdmin returned false inside
        $this->assertStringContainsString('SETADMIN_RESULT=false', $combined);
        $this->assertStringContainsString('PARENT_HANDLED_MIGRATE_FAILURE', $combined);
        $this->assertStringContainsString('ADMIN_CREATED=false', $combined);
        $this->assertStringNotContainsString('Admin user created successfully', $combined);
        $this->assertStringNotContainsString('ADMIN_CREATE_REACHED', $combined);
        $this->assertStringContainsString('ORIGIN_SETADMIN=' . $this->cliDevRoot . '/src/Commands/SetAdmin.php', $combined);
        $this->assertStringContainsString(
            'ORIGIN_DBMIGRATE=' . $this->libraryRoot . '/src/CLI/commands/DbMigrate.php',
            $combined
        );
        $this->assertFileDoesNotExist($project . '/app/table/UserTable.php');
    }

    public function testProductionDbInitContinuesAfterRealDbConnectAsRootFailure(): void
    {
        if (!in_array('mysql', PDO::getAvailableDrivers(), true)) {
            $this->fail(
                'Missing prerequisite: pdo_mysql extension required to exercise production '
                . 'DbConnect::connectAsRoot() connection failure (not stubbed).'
            );
        }

        $project = $this->workspace . '/dbinit-connect';
        mkdir($project, 0777, true);
        file_put_contents($project . '/composer.lock', "{}\n");
        // Deterministic refused local port; ATTR_TIMEOUT=5 in DbConnect keeps this bounded.
        file_put_contents(
            $project . '/.env',
            "DB_DRIVER=\"mysql\"\n"
            . "DB_HOST_CLI_DEV=\"127.0.0.1\"\n"
            . "DB_PORT=\"1\"\n"
            . "DB_NAME=\"phase8c1_f02\"\n"
            . "DB_USER=\"phase8c1_nobody\"\n"
            . "DB_PASSWORD=\"phase8c1_nobody\"\n"
        );

        $script = $this->writeScript('dbinit_connect.php', $this->buildDbInitConnectScript($project));
        $result = $this->runBounded([PHP_BINARY, $script], $project, 30);

        $combined = $result['stdout'] . $result['stderr'];
        $this->assertSame(0, $result['code'], $combined);
        $this->assertStringContainsString('BEFORE_INIT', $combined);
        $this->assertStringContainsString('AFTER_INIT=false', $combined);
        $this->assertStringContainsString('PARENT_CONTINUED_AFTER_DBINIT', $combined);
        $this->assertStringContainsString('ORIGIN_DBINIT=' . $this->cliDevRoot . '/src/Commands/DbInit.php', $combined);
        $this->assertStringContainsString(
            'ORIGIN_DBCONNECT=' . $this->libraryRoot . '/src/CLI/commands/DbConnect.php',
            $combined
        );
        $this->assertStringContainsString('Failed to connect to the database as root', $combined);
    }

    private function buildSetAdminMigrateScript(string $project): string
    {
        $autoload = var_export($this->libraryRoot . '/vendor/autoload.php', true);
        $prepend = var_export($this->cliDevRoot . '/tests/Fixtures/phase5_crosspkg_prepend.php', true);
        $cliSrc = var_export($this->cliDevRoot . '/src/Commands', true);
        $projectExport = var_export($project, true);

        return <<<PHP
<?php
declare(strict_types=1);
require {$autoload};
putenv('GEMVC_CLI_DEV_SRC=' . {$cliSrc});
\$_ENV['GEMVC_CLI_DEV_SRC'] = {$cliSrc};
require {$prepend};

use Gemvc\CLI\Commands\DbMigrate;
use Gemvc\CLI\Commands\SetAdmin;
use Gemvc\CLI\CliColor;
use Gemvc\Helper\ProjectHelper;

\$ref = new ReflectionProperty(ProjectHelper::class, 'rootDir');
\$ref->setValue(null, {$projectExport});

\$setAdminFile = (new ReflectionClass(SetAdmin::class))->getFileName();
\$migrateFile = (new ReflectionClass(DbMigrate::class))->getFileName();
echo 'ORIGIN_SETADMIN=' . \$setAdminFile . PHP_EOL;
echo 'ORIGIN_DBMIGRATE=' . \$migrateFile . PHP_EOL;

\$adminCreated = false;
\$command = new class(\$adminCreated) extends SetAdmin {
    // Disclosed: parent-only terminal suppression so the harness can observe return values.
    // Child DbMigrate/DbConnect are production classes with no exit suppression.
    protected function error(string \$message): void
    {
        \$this->write(\$message . "\\n", CliColor::Red);
    }
    protected function success(string \$message, bool \$shouldExit = true): void
    {
        \$this->write('SUCCESS: ' . \$message . "\\n", CliColor::Green);
    }
    public function __construct(private bool &\$adminCreated)
    {
        parent::__construct();
    }
    protected function createAdminUser(string \$name, string \$email, string \$password): bool
    {
        \$this->adminCreated = true;
        echo "ADMIN_CREATE_REACHED\\n";
        return parent::createAdminUser(\$name, \$email, \$password);
    }
    protected function readInput(string \$prompt): string
    {
        if (str_contains(\$prompt, 'migrate')) {
            return 'y';
        }
        if (str_contains(\$prompt, 'initialize')) {
            return 'n';
        }
        if (str_contains(\$prompt, 'name')) {
            return 'Admin';
        }
        if (str_contains(\$prompt, 'email')) {
            return 'admin@example.com';
        }
        return 'n';
    }
    protected function readPassword(string \$prompt): string
    {
        return 'password123';
    }
};

echo "BEFORE_SETADMIN\\n";
\$ok = \$command->execute();
echo 'SETADMIN_RESULT=' . (\$ok ? 'true' : 'false') . PHP_EOL;
echo 'ADMIN_CREATED=' . (\$adminCreated ? 'true' : 'false') . PHP_EOL;
echo "PARENT_HANDLED_MIGRATE_FAILURE\\n";
exit(0);
PHP;
    }

    private function buildDbInitConnectScript(string $project): string
    {
        $autoload = var_export($this->libraryRoot . '/vendor/autoload.php', true);
        $prepend = var_export($this->cliDevRoot . '/tests/Fixtures/phase5_crosspkg_prepend.php', true);
        $cliSrc = var_export($this->cliDevRoot . '/src/Commands', true);
        $projectExport = var_export($project, true);

        return <<<PHP
<?php
declare(strict_types=1);
require {$autoload};
putenv('GEMVC_CLI_DEV_SRC=' . {$cliSrc});
\$_ENV['GEMVC_CLI_DEV_SRC'] = {$cliSrc};
require {$prepend};

use Gemvc\CLI\Commands\DbConnect;
use Gemvc\CLI\Commands\DbInit;
use Gemvc\Helper\ProjectHelper;

\$ref = new ReflectionProperty(ProjectHelper::class, 'rootDir');
\$ref->setValue(null, {$projectExport});

echo 'ORIGIN_DBINIT=' . (new ReflectionClass(DbInit::class))->getFileName() . PHP_EOL;
echo 'ORIGIN_DBCONNECT=' . (new ReflectionClass(DbConnect::class))->getFileName() . PHP_EOL;

echo "BEFORE_INIT\\n";
\$ok = (new DbInit())->execute();
echo 'AFTER_INIT=' . (\$ok ? 'true' : 'false') . PHP_EOL;
echo "PARENT_CONTINUED_AFTER_DBINIT\\n";
exit(0);
PHP;
    }

    private function writeScript(string $name, string $contents): string
    {
        $path = $this->workspace . '/' . $name;
        file_put_contents($path, $contents);

        return $path;
    }

    /**
     * @param list<string> $command
     * @return array{code: int, stdout: string, stderr: string}
     */
    private function runBounded(array $command, string $cwd, int $timeoutSec): array
    {
        $tag = bin2hex(random_bytes(3));
        $stdoutFile = $this->workspace . '/out-' . $tag . '.txt';
        $stderrFile = $this->workspace . '/err-' . $tag . '.txt';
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
