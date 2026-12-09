<?php

declare(strict_types=1);

namespace Tests\Unit\CLI;

use Gemvc\CLI\Commands\DbMigrate;
use Gemvc\Helper\ProjectHelper;
use PDO;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

/**
 * Phase 1b (F-20/F-21/F-22) DbMigrate regression tests.
 *
 * Uses real Command::success() (no exit-suppressing overrides). If terminating
 * success() were restored, these in-process tests would kill the PHPUnit runner.
 */
final class DbMigratePhase1bTest extends TestCase
{
    private string $tempRoot = '';
    private string $sqlitePath = '';
    private mixed $previousRootDir = null;

    protected function setUp(): void
    {
        parent::setUp();

        if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
            $this->markTestSkipped('pdo_sqlite driver not available');
        }

        $this->tempRoot = sys_get_temp_dir() . '/gemvc_dbmigrate_phase1b_' . uniqid('', true);
        mkdir($this->tempRoot . '/app/table', 0777, true);
        file_put_contents($this->tempRoot . '/composer.lock', "{}\n");

        $this->sqlitePath = $this->tempRoot . '/test.sqlite';
        file_put_contents(
            $this->tempRoot . '/.env',
            "DB_DRIVER=\"sqlite\"\nDB_NAME=\"{$this->sqlitePath}\"\n"
        );

        $ref = new ReflectionProperty(ProjectHelper::class, 'rootDir');
        $this->previousRootDir = $ref->getValue();
        $ref->setValue(null, $this->tempRoot);
    }

    protected function tearDown(): void
    {
        $ref = new ReflectionProperty(ProjectHelper::class, 'rootDir');
        $ref->setValue(null, $this->previousRootDir);
        $this->removeDirectory($this->tempRoot);
        parent::tearDown();
    }

    public function testN03StandaloneMigrateCreateReturnsWithoutExiting(): void
    {
        $this->writeTable('AlphaTable', <<<'PHP'
<?php
namespace App\Table;
use Gemvc\Database\Table;
class AlphaTable extends Table {
    public int $id;
    public string $name;
    public function getTable(): string { return 'alpha'; }
}
PHP);

        ob_start();
        $ok = (new DbMigrate(['AlphaTable']))->execute();
        $out = (string) ob_get_clean();

        $this->assertTrue($ok);
        $this->assertStringContainsString('created successfully', $out);
        $this->assertTrue($this->tableExists('alpha'));
    }

    public function testN04StandaloneMigrateFailureExitsNonZeroInSubprocess(): void
    {
        $result = $this->runMigrateSubprocess(['NoSuchTable']);
        $this->assertNotSame(0, $result['exitCode']);
        $this->assertStringNotContainsString('PHASE1B_AFTER_EXECUTE', $result['stdout']);
    }

    public function testN14ExistingTableSyncAppliesConstraintsBeforeSuccess(): void
    {
        $this->writeTable('BetaTable', <<<'PHP'
<?php
namespace App\Table;
use Gemvc\Database\Table;
class BetaTable extends Table {
    public int $id;
    public string $email;
    public function getTable(): string { return 'beta'; }
    public function defineSchema(): array { return []; }
}
PHP);

        ob_start();
        $this->assertTrue((new DbMigrate(['BetaTable']))->execute());
        ob_end_clean();
        $this->assertTrue($this->tableExists('beta'));

        // Sync path must invoke applySchemaConstraints before overall success (F-22).
        // Empty defineSchema() is a valid no-op; constraint handling still runs before success.
        ob_start();
        $ok = (new DbMigrate(['BetaTable']))->execute();
        $out = (string) ob_get_clean();

        $this->assertTrue($ok);
        $this->assertStringContainsString('No schema constraints defined', $out);
        $this->assertStringContainsString('synchronized successfully', $out);
        $posConstraints = strpos($out, 'No schema constraints defined');
        $posSyncSuccess = strpos($out, 'synchronized successfully');
        $this->assertNotFalse($posConstraints);
        $this->assertNotFalse($posSyncSuccess);
        $this->assertLessThan($posSyncSuccess, $posConstraints);
    }

    public function testN15NewTableAppliesConstraintsBeforeFinalSuccess(): void
    {
        $this->writeTable('GammaTable', <<<'PHP'
<?php
namespace App\Table;
use Gemvc\Database\Table;
use Gemvc\Database\Schema;
class GammaTable extends Table {
    public int $id;
    public string $code;
    public function getTable(): string { return 'gamma'; }
    public function defineSchema(): array {
        return [Schema::unique('code')];
    }
}
PHP);

        ob_start();
        $ok = (new DbMigrate(['GammaTable']))->execute();
        $out = (string) ob_get_clean();

        $this->assertTrue($ok);
        $posConstraints = strpos($out, 'Processing schema constraints');
        $posCreated = strpos($out, 'created successfully');
        $this->assertNotFalse($posConstraints);
        $this->assertNotFalse($posCreated);
        $this->assertLessThan($posCreated, $posConstraints);
        $this->assertTrue($this->tableExists('gamma'));
    }

    public function testN16TableWithoutSchemaConstraintsMigratesSuccessfully(): void
    {
        $this->writeTable('DeltaTable', <<<'PHP'
<?php
namespace App\Table;
use Gemvc\Database\Table;
class DeltaTable extends Table {
    public int $id;
    public string $label;
    public function getTable(): string { return 'delta'; }
}
PHP);

        ob_start();
        $ok = (new DbMigrate(['DeltaTable']))->execute();
        $out = (string) ob_get_clean();

        $this->assertTrue($ok);
        $this->assertStringContainsString('No schema constraints defined', $out);
        $this->assertTrue($this->tableExists('delta'));
    }

    /**
     * Empty defineSchema() + --sync-schema must still enter SchemaGenerator obsolete handling
     * (not early-return before applyConstraints(true)).
     */
    public function testSyncSchemaWithEmptyDefinitionStillProcessesConstraints(): void
    {
        $this->writeTable('SyncEmptyTable', <<<'PHP'
<?php
namespace App\Table;
use Gemvc\Database\Table;
class SyncEmptyTable extends Table {
    public int $id;
    public string $name;
    public function getTable(): string { return 'sync_empty'; }
    public function defineSchema(): array { return []; }
}
PHP);

        ob_start();
        $this->assertTrue((new DbMigrate(['SyncEmptyTable']))->execute());
        ob_end_clean();

        ob_start();
        $ok = (new DbMigrate(['SyncEmptyTable', '--sync-schema']))->execute();
        $out = (string) ob_get_clean();

        $this->assertTrue($ok, $out);
        $this->assertStringContainsString('Schema sync enabled', $out);
        $this->assertStringContainsString('Processing schema constraints', $out);
        $this->assertStringContainsString('synchronized successfully', $out);
        $posProcess = strpos($out, 'Processing schema constraints');
        $posSuccess = strpos($out, 'synchronized successfully');
        $this->assertNotFalse($posProcess);
        $this->assertNotFalse($posSuccess);
        $this->assertLessThan($posSuccess, $posProcess);
    }

    /** Missing defineSchema() + --sync-schema must still process (optional Table convention). */
    public function testSyncSchemaWithoutDefineSchemaMethodStillProcessesConstraints(): void
    {
        $this->writeTable('SyncNoMethodTable', <<<'PHP'
<?php
namespace App\Table;
use Gemvc\Database\Table;
class SyncNoMethodTable extends Table {
    public int $id;
    public string $name;
    public function getTable(): string { return 'sync_no_method'; }
}
PHP);

        ob_start();
        $this->assertTrue((new DbMigrate(['SyncNoMethodTable']))->execute());
        ob_end_clean();

        ob_start();
        $ok = (new DbMigrate(['SyncNoMethodTable', '--sync-schema']))->execute();
        $out = (string) ob_get_clean();

        $this->assertTrue($ok, $out);
        $this->assertStringContainsString('Processing schema constraints', $out);
        $this->assertStringContainsString('synchronized successfully', $out);
    }

    public function testN17ConstraintApplicationFailureExitsNonZeroInSubprocess(): void
    {
        $this->writeTable('BrokenFkTable', <<<'PHP'
<?php
namespace App\Table;
use Gemvc\Database\Table;
use Gemvc\Database\Schema;
class BrokenFkTable extends Table {
    public int $id;
    public int $missing_parent_id;
    public function getTable(): string { return 'broken_fk'; }
    public function defineSchema(): array {
        return [Schema::foreignKey('missing_parent_id', 'does_not_exist.id')];
    }
}
PHP);

        $result = $this->runMigrateSubprocess(['BrokenFkTable']);
        $this->assertNotSame(0, $result['exitCode']);
        $this->assertStringNotContainsString('PHASE1B_AFTER_EXECUTE', $result['stdout']);
    }

    /**
     * N13: --all must continue past the first successful table (F-21 premature exit).
     *
     * @runInSeparateProcess
     */
    public function testN13BatchMigratesBeyondFirstTable(): void
    {
        $this->writeTable('Phase1bFirstTable', <<<'PHP'
<?php
namespace App\Table;
use Gemvc\Database\Table;
class Phase1bFirstTable extends Table {
    public int $id;
    public function getTable(): string { return 'phase1b_first'; }
}
PHP);
        $this->writeTable('Phase1bSecondTable', <<<'PHP'
<?php
namespace App\Table;
use Gemvc\Database\Table;
class Phase1bSecondTable extends Table {
    public int $id;
    public string $label;
    public function getTable(): string { return 'phase1b_second'; }
}
PHP);

        ob_start();
        $ok = (new DbMigrate(['--all']))->execute();
        $out = (string) ob_get_clean();

        $this->assertTrue($ok, $out);
        $this->assertTrue($this->tableExists('phase1b_first'));
        $this->assertTrue($this->tableExists('phase1b_second'), 'Second table must migrate after first success returns');
        $this->assertStringContainsString('Migrating Phase1bFirstTable', $out);
        $this->assertStringContainsString('Migrating Phase1bSecondTable', $out);
        $this->assertStringContainsString('db:migrate --all completed successfully', $out);
    }

    /** @runInSeparateProcess */
    public function testN18BatchMigratesThreeTablesAndView(): void
    {
        $this->seedBatchFixtures();

        ob_start();
        $ok = (new DbMigrate(['--all']))->execute();
        $out = (string) ob_get_clean();

        $this->assertTrue($ok, $out);
        $this->assertStringContainsString('db:migrate --all completed successfully', $out);
        $this->assertTrue($this->tableExists('phase1b_parents'));
        $this->assertTrue($this->tableExists('phase1b_children'));
        $this->assertTrue($this->tableExists('phase1b_extras'));
        $this->assertTrue($this->viewExists('phase1b_parent_child_view'));

        // Recorded operations: each entity migrated (messages appear for all).
        $this->assertStringContainsString('Migrating Phase1bParentTable', $out);
        $this->assertStringContainsString('Migrating Phase1bChildTable', $out);
        $this->assertStringContainsString('Migrating Phase1bExtraTable', $out);
        $this->assertStringContainsString('Migrating Phase1bParentChildViewTable', $out);
    }

    /** @runInSeparateProcess */
    public function testN19BatchFailureDoesNotPrintFinalSuccess(): void
    {
        $this->writeTable('Phase1bOkTable', <<<'PHP'
<?php
namespace App\Table;
use Gemvc\Database\Table;
class Phase1bOkTable extends Table {
    public int $id;
    public function getTable(): string { return 'phase1b_ok_only'; }
}
PHP);
        // Intentionally broken companion that fails create via invalid defineSchema FK after create... 
        // Simpler: write a non-Table class file matching *Table.php that gets skipped, and use subprocess
        // with a table that fails constraint after create.
        $this->writeTable('Phase1bFailBatchTable', <<<'PHP'
<?php
namespace App\Table;
use Gemvc\Database\Table;
use Gemvc\Database\Schema;
class Phase1bFailBatchTable extends Table {
    public int $id;
    public int $bad_fk;
    public function getTable(): string { return 'phase1b_fail_batch'; }
    public function defineSchema(): array {
        return [Schema::foreignKey('bad_fk', 'missing_table.id')];
    }
}
PHP);

        $result = $this->runMigrateSubprocess(['--all']);
        $this->assertNotSame(0, $result['exitCode']);
        $this->assertStringNotContainsString('db:migrate --all completed successfully', $result['stdout']);
        $this->assertStringNotContainsString('PHASE1B_AFTER_EXECUTE', $result['stdout']);
    }

    /** @runInSeparateProcess */
    public function testN20ForeignKeyOrderingAndViewsLast(): void
    {
        $this->seedBatchFixtures();

        ob_start();
        $ok = (new DbMigrate(['--all']))->execute();
        $out = (string) ob_get_clean();
        $this->assertTrue($ok, $out);

        $parentPos = strpos($out, 'Migrating Phase1bParentTable');
        $childPos = strpos($out, 'Migrating Phase1bChildTable');
        $viewPos = strpos($out, 'Migrating Phase1bParentChildViewTable');
        $this->assertNotFalse($parentPos);
        $this->assertNotFalse($childPos);
        $this->assertNotFalse($viewPos);
        $this->assertLessThan($childPos, $parentPos, 'ParentTable must migrate before ChildTable (FK order)');
        $this->assertTrue(
            $viewPos > $parentPos && $viewPos > $childPos,
            'ViewTable must migrate after base tables (views-last)'
        );
    }

    /**
     * @param list<string> $args
     * @return array{exitCode: int, stdout: string, stderr: string}
     */
    private function runMigrateSubprocess(array $args): array
    {
        $autoload = dirname(__DIR__, 2) . '/vendor/autoload.php';
        $root = $this->tempRoot;
        $argExport = var_export($args, true);
        $script = <<<PHP
<?php
require {$this->export($autoload)};
\$ref = new ReflectionProperty(Gemvc\\Helper\\ProjectHelper::class, 'rootDir');
\$ref->setValue(null, {$this->export($root)});
ob_start();
\$ok = (new Gemvc\\CLI\\Commands\\DbMigrate({$argExport}))->execute();
\$out = ob_get_clean();
echo \$out;
echo "PHASE1B_AFTER_EXECUTE\\n";
exit(\$ok === true ? 0 : 1);
PHP;

        $tmp = tempnam(sys_get_temp_dir(), 'gemvc_mig_');
        file_put_contents($tmp, $script);

        $descriptors = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        $proc = proc_open([PHP_BINARY, $tmp], $descriptors, $pipes, dirname(__DIR__, 2));
        self::assertIsResource($proc);
        fclose($pipes[0]);
        $stdout = stream_get_contents($pipes[1]) ?: '';
        $stderr = stream_get_contents($pipes[2]) ?: '';
        fclose($pipes[1]);
        fclose($pipes[2]);
        $code = proc_close($proc);
        @unlink($tmp);

        return ['exitCode' => $code, 'stdout' => $stdout, 'stderr' => $stderr];
    }

    private function export(string $value): string
    {
        return var_export($value, true);
    }

    private function writeTable(string $classShort, string $contents): void
    {
        file_put_contents($this->tempRoot . '/app/table/' . $classShort . '.php', $contents);
    }

    private function seedBatchFixtures(): void
    {
        $this->writeTable('Phase1bParentTable', <<<'PHP'
<?php
namespace App\Table;
use Gemvc\Database\Table;
class Phase1bParentTable extends Table {
    public int $id;
    public string $name;
    public function getTable(): string { return 'phase1b_parents'; }
}
PHP);
        $this->writeTable('Phase1bChildTable', <<<'PHP'
<?php
namespace App\Table;
use Gemvc\Database\Table;
use Gemvc\Database\Schema;
class Phase1bChildTable extends Table {
    public int $id;
    public int $parent_id;
    public string $label;
    public function getTable(): string { return 'phase1b_children'; }
    public function defineSchema(): array {
        return [Schema::foreignKey('parent_id', 'phase1b_parents.id')];
    }
}
PHP);
        $this->writeTable('Phase1bExtraTable', <<<'PHP'
<?php
namespace App\Table;
use Gemvc\Database\Table;
class Phase1bExtraTable extends Table {
    public int $id;
    public string $note;
    public function getTable(): string { return 'phase1b_extras'; }
}
PHP);
        $this->writeTable('Phase1bParentChildViewTable', <<<'PHP'
<?php
namespace App\Table;
use Gemvc\Database\ViewTable;
use Gemvc\Database\Table;
class Phase1bParentChildViewTable extends ViewTable {
    public int $parent_id;
    public string $name;
    public function getTable(): string { return 'phase1b_parent_child_view'; }
    public function defineView(): string {
        return 'SELECT p.id AS parent_id, p.name AS name FROM phase1b_parents p';
    }
    /** @return list<class-string<Table>> */
    public function viewDependsOn(): array {
        return [Phase1bParentTable::class, Phase1bChildTable::class];
    }
}
PHP);
    }

    private function pdo(): PDO
    {
        $pdo = new PDO('sqlite:' . $this->sqlitePath);
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        return $pdo;
    }

    private function tableExists(string $name): bool
    {
        $stmt = $this->pdo()->query(
            "SELECT COUNT(*) FROM sqlite_master WHERE type='table' AND name=" . $this->pdo()->quote($name)
        );
        return $stmt !== false && (int) $stmt->fetchColumn() > 0;
    }

    private function viewExists(string $name): bool
    {
        $stmt = $this->pdo()->query(
            "SELECT COUNT(*) FROM sqlite_master WHERE type='view' AND name=" . $this->pdo()->quote($name)
        );
        return $stmt !== false && (int) $stmt->fetchColumn() > 0;
    }

    private function removeDirectory(string $dir): void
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
