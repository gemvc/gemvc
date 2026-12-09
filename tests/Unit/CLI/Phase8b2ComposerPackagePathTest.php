<?php

declare(strict_types=1);

namespace Tests\Unit\CLI;

use PHPUnit\Framework\TestCase;

/**
 * Phase 8b.2 / F-12: genuine Composer consumers verify library package-path origin.
 *
 * Missing sibling prerequisites may skip. Once the environment is available,
 * Composer install failures fail the suite (not skip).
 */
final class Phase8b2ComposerPackagePathTest extends TestCase
{
    private static string $workspace = '';
    private static string $libraryRoot = '';
    private static string $projectSymlink = '';
    private static string $projectMirror = '';
    private static bool $ready = false;
    private static string $skipReason = '';

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        self::$libraryRoot = dirname(__DIR__, 3);
        $which = trim((string) shell_exec('command -v composer 2>/dev/null'));
        if ($which === '') {
            self::$skipReason = 'Composer binary unavailable; integration environment not enabled.';

            return;
        }
        if (!is_file(self::$libraryRoot . '/src/CLI/AbstractInit.php')) {
            self::$skipReason = 'Library AbstractInit missing.';

            return;
        }

        self::$workspace = sys_get_temp_dir() . '/gemvc-p8b2c-' . bin2hex(random_bytes(4));
        mkdir(self::$workspace, 0777, true);
        self::$projectSymlink = self::installConsumer('symlink-app', true);
        self::$projectMirror = self::installConsumer('mirror-app', false);
        self::$ready = true;
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$workspace !== '' && is_dir(self::$workspace)) {
            self::removeTreeStatic(self::$workspace);
        }
        parent::tearDownAfterClass();
    }

    protected function setUp(): void
    {
        parent::setUp();
        if (!self::$ready) {
            $this->markTestSkipped(self::$skipReason !== '' ? self::$skipReason : 'Composer consumers unavailable');
        }
    }

    public function testPathSymlinkInstallResolvesVerifiedLibraryPackageRoot(): void
    {
        $this->assertTrue(is_link(self::$projectSymlink . '/vendor/gemvc/library'));
        $probe = $this->runPackagePathProbe(self::$projectSymlink);
        $this->assertSame(0, $probe['code'], $probe['stderr'] . $probe['stdout']);
        $lines = preg_split("/\r\n|\n|\r/", trim($probe['stdout'])) ?: [];
        $this->assertGreaterThanOrEqual(3, count($lines));
        $origin = realpath($lines[0]);
        $this->assertNotFalse($origin);
        $this->assertSame(realpath(self::$libraryRoot), $origin);
        $this->assertSame('gemvc/library', $lines[1]);
        $this->assertSame('OK', $lines[2]);
    }

    public function testMirroredInstallResolvesVendorLibraryPackageRoot(): void
    {
        $lib = self::$projectMirror . '/vendor/gemvc/library';
        $this->assertDirectoryExists($lib);
        $this->assertFalse(is_link($lib));
        $probe = $this->runPackagePathProbe(self::$projectMirror);
        $this->assertSame(0, $probe['code'], $probe['stderr'] . $probe['stdout']);
        $lines = preg_split("/\r\n|\n|\r/", trim($probe['stdout'])) ?: [];
        $this->assertGreaterThanOrEqual(3, count($lines));
        $origin = realpath($lines[0]);
        $this->assertNotFalse($origin);
        $this->assertSame(realpath($lib), $origin);
        $this->assertSame('gemvc/library', $lines[1]);
        $this->assertStringContainsString('/vendor/gemvc/library', str_replace('\\', '/', $origin));
        $this->assertSame('OK', $lines[2]);
    }

    public function testInitFailsClosedWhenLibraryTemplatesRemovedWithoutMutatingProject(): void
    {
        // Isolated mirror clone of installed library metadata with templates deleted.
        $brokenConsumer = self::$workspace . '/broken-templates';
        mkdir($brokenConsumer, 0777, true);
        file_put_contents($brokenConsumer . '/composer.json', json_encode([
            'name' => 'tmp/broken-templates',
            'require' => ['php' => '>=8.2'],
        ], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT));

        $fakeLib = $brokenConsumer . '/vendor/gemvc/library';
        mkdir($fakeLib . '/src/CLI', 0777, true);
        file_put_contents($fakeLib . '/composer.json', json_encode(['name' => 'gemvc/library']));
        // Intentionally omit src/startup — identity incomplete / templates missing.

        $script = self::$workspace . '/broken-probe.php';
        file_put_contents($script, '<?php
require ' . var_export(self::$projectMirror . '/vendor/autoload.php', true) . ';
$project = ' . var_export($brokenConsumer, true) . ';
$fakeLib = ' . var_export($fakeLib, true) . ';
$init = new class(["--non-interactive"], $project, $fakeLib) extends Gemvc\CLI\Commands\InitApache {
    private string $project;
    private string $fakeLib;
    public function __construct(array $args, string $project, string $fakeLib) {
        $this->project = $project;
        $this->fakeLib = $fakeLib;
        parent::__construct($args);
    }
    protected function determineProjectRoot(): string { return $this->project; }
    protected function collectLibraryPackagePathCandidates(): array { return [$this->fakeLib]; }
};
ob_start();
$ok = $init->execute();
ob_end_clean();
echo $ok ? "OK\n" : "FAIL\n";
echo is_file($project . "/index.php") ? "MUTATED_INDEX\n" : "NO_INDEX\n";
echo is_dir($project . "/app") ? "MUTATED_APP\n" : "NO_APP\n";
');

        $result = $this->runBounded([PHP_BINARY, $script], $brokenConsumer, 60);
        $this->assertSame(0, $result['code'], $result['stderr'] . $result['stdout']);
        $this->assertStringContainsString('FAIL', $result['stdout']);
        $this->assertStringContainsString('NO_INDEX', $result['stdout']);
        $this->assertStringContainsString('NO_APP', $result['stdout']);
    }

    /**
     * @return array{code: int, stdout: string, stderr: string}
     */
    private function runPackagePathProbe(string $project): array
    {
        $script = self::$workspace . '/pkg-origin-' . bin2hex(random_bytes(2)) . '.php';
        file_put_contents($script, '<?php
require $argv[1];
$init = new Gemvc\CLI\Commands\InitApache(["--non-interactive"]);
$ref = new ReflectionClass($init);
ob_start();
$path = $ref->getMethod("determinePackagePath")->invoke($init);
ob_end_clean();
echo $path, "\n";
$json = json_decode((string) file_get_contents($path . "/composer.json"), true);
echo is_array($json) ? (string) ($json["name"] ?? "") : "", "\n";
$startup = $path . "/src/startup/apache";
$common = $path . "/src/startup/common";
echo (is_dir($startup) && is_dir($common)) ? "OK\n" : "BAD\n";
echo (new ReflectionClass(Gemvc\CLI\AbstractInit::class))->getFileName(), "\n";
');

        return $this->runBounded(
            [PHP_BINARY, $script, $project . '/vendor/autoload.php'],
            $project,
            30
        );
    }

    /**
     * @param list<string> $command
     * @return array{code: int, stdout: string, stderr: string}
     */
    private function runBounded(array $command, string $cwd, int $timeoutSec): array
    {
        $tag = bin2hex(random_bytes(3));
        $stdoutFile = self::$workspace . '/out-' . $tag . '.txt';
        $stderrFile = self::$workspace . '/err-' . $tag . '.txt';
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
            $this->fail('timeout');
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

    private static function installConsumer(string $name, bool $symlink): string
    {
        $dir = self::$workspace . '/' . $name;
        mkdir($dir, 0777, true);
        file_put_contents($dir . '/composer.json', json_encode([
            'name' => 'tmp/' . $name,
            'require' => [
                'php' => '>=8.2',
                'gemvc/library' => '*@dev',
            ],
            'repositories' => [
                ['type' => 'path', 'url' => self::$libraryRoot, 'options' => ['symlink' => $symlink]],
            ],
            'minimum-stability' => 'dev',
            'prefer-stable' => true,
            'config' => ['allow-plugins' => new \stdClass()],
        ], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

        $install = self::runComposer(
            ['composer', 'update', '--no-interaction', '--no-ansi', '--no-progress'],
            $dir,
            300
        );
        if ($install['code'] !== 0) {
            throw new \RuntimeException(
                'Composer install failed for ' . $name . ":\n" . $install['stderr'] . "\n" . $install['stdout']
            );
        }
        if (!is_dir($dir . '/vendor/gemvc/library')) {
            throw new \RuntimeException('vendor/gemvc/library missing for ' . $name);
        }

        return $dir;
    }

    /**
     * @param list<string> $command
     * @return array{code: int, stdout: string, stderr: string}
     */
    private static function runComposer(array $command, string $cwd, int $timeoutSec): array
    {
        $tag = bin2hex(random_bytes(3));
        $stdoutFile = self::$workspace . '/c-out-' . $tag . '.txt';
        $stderrFile = self::$workspace . '/c-err-' . $tag . '.txt';
        $proc = proc_open(
            $command,
            [0 => ['pipe', 'r'], 1 => ['file', $stdoutFile, 'w'], 2 => ['file', $stderrFile, 'w']],
            $pipes,
            $cwd,
            null,
            ['bypass_shell' => true]
        );
        if (!is_resource($proc)) {
            return ['code' => 1, 'stdout' => '', 'stderr' => 'proc_open failed'];
        }
        fclose($pipes[0]);
        $deadline = microtime(true) + $timeoutSec;
        $status = ['running' => true, 'exitcode' => -1];
        while (microtime(true) < $deadline) {
            $status = proc_get_status($proc);
            if (!$status['running']) {
                break;
            }
            usleep(100000);
        }
        if (!empty($status['running'])) {
            proc_terminate($proc, 9);
            proc_close($proc);

            return ['code' => 124, 'stdout' => '', 'stderr' => 'timeout'];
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

    private static function removeTreeStatic(string $path): void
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
            if ($file->isLink() || $file->isFile()) {
                @unlink($p);
            } else {
                @rmdir($p);
            }
        }
        @rmdir($path);
    }
}
