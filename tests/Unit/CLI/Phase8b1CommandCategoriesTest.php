<?php

declare(strict_types=1);

namespace Tests\Unit\CLI;

use Gemvc\CLI\CommandCategories;
use PHPUnit\Framework\TestCase;

/**
 * Phase 8b.1 / F-13: library owns Gemvc\CLI\CommandCategories uniquely.
 */
final class Phase8b1CommandCategoriesTest extends TestCase
{
    private string $root = '';
    private string $libraryRoot = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = sys_get_temp_dir() . '/gemvc-p8b1-' . bin2hex(random_bytes(4));
        mkdir($this->root, 0777, true);
        $this->libraryRoot = dirname(__DIR__, 3);
    }

    protected function tearDown(): void
    {
        $this->removeTree($this->root);
        parent::tearDown();
    }

    public function testLibraryOwnsCommandCategoriesFqcnAndDevHints(): void
    {
        $origin = (new \ReflectionClass(CommandCategories::class))->getFileName();
        $this->assertIsString($origin);
        $this->assertSame(
            realpath($this->libraryRoot . '/src/CLI/CommandCategories.php'),
            realpath($origin)
        );
        $this->assertTrue(method_exists(CommandCategories::class, 'getDevCommandHints'));
        $hints = CommandCategories::getDevCommandHints();
        $this->assertArrayHasKey('create:service', $hints);
        $this->assertArrayHasKey('db:init', $hints);
        $this->assertArrayHasKey('init', CommandCategories::CATEGORIES['Project Management']);
        $this->assertArrayHasKey('db:migrate', CommandCategories::CATEGORIES['Database (production)']);
    }

    public function testLibraryOnlyHelpRendersCategoriesAndDevHints(): void
    {
        $bin = $this->libraryRoot . '/bin/gemvc';
        $cwd = $this->root . '/help-cwd';
        mkdir($cwd, 0777, true);
        $result = $this->runBounded([PHP_BINARY, $bin, '--help'], $cwd, 15);
        $this->assertSame(0, $result['code'], $result['stderr'] . $result['stdout']);
        $out = $result['stdout'];
        $this->assertStringContainsString('Project Management', $out);
        $this->assertStringContainsString('db:migrate', $out);
        $this->assertStringContainsString('Development (gemvc/cli-dev)', $out);
        $this->assertStringContainsString('create:service', $out);
    }

    public function testForcedIncompatibleDuplicateWithoutHintsFatalsOnHelpMethod(): void
    {
        // Documents pre-fix collision: if an incompatible CommandCategories wins, hints are missing.
        $dup = $this->root . '/DupCommandCategories.php';
        file_put_contents($dup, <<<'PHP'
<?php
namespace Gemvc\CLI;
class CommandCategories {
    public const CATEGORIES = ['X' => ['y' => 'z']];
}
PHP);
        $script = $this->root . '/probe.php';
        file_put_contents($script, '<?php
require ' . var_export($dup, true) . ';
echo method_exists(Gemvc\CLI\CommandCategories::class, "getDevCommandHints") ? "HAS\n" : "MISSING\n";
echo (new ReflectionClass(Gemvc\CLI\CommandCategories::class))->getFileName(), "\n";
');
        $result = $this->runBounded([PHP_BINARY, $script], $this->root, 10);
        $this->assertSame(0, $result['code']);
        $this->assertStringContainsString('MISSING', $result['stdout']);
        $this->assertStringContainsString('DupCommandCategories.php', $result['stdout']);
    }

    public function testUnknownCommandExitCodeFromProjectRoot(): void
    {
        $bin = $this->libraryRoot . '/bin/gemvc';
        $result = $this->runBounded(
            [PHP_BINARY, $bin, 'definitely-not-a-real-command'],
            $this->libraryRoot,
            15
        );
        $this->assertSame(1, $result['code']);
        $this->assertStringContainsString('not found', $result['stderr'] . $result['stdout']);
    }

    /**
     * @param list<string> $command
     * @return array{code: int, stdout: string, stderr: string}
     */
    private function runBounded(array $command, string $cwd, int $timeoutSec): array
    {
        $tag = bin2hex(random_bytes(3));
        $stdoutFile = $this->root . '/out-' . $tag . '.txt';
        $stderrFile = $this->root . '/err-' . $tag . '.txt';
        $proc = proc_open(
            $command,
            [0 => ['pipe', 'r'], 1 => ['file', $stdoutFile, 'w'], 2 => ['file', $stderrFile, 'w']],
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
        if (!is_dir($path)) {
            return;
        }
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($it as $file) {
            $p = $file->getPathname();
            $file->isDir() ? @rmdir($p) : @unlink($p);
        }
        @rmdir($path);
    }
}
