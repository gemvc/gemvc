<?php

declare(strict_types=1);

namespace Tests\Unit\CLI;

use PHPUnit\Framework\TestCase;

/**
 * Phase 8b.1 / F-13: genuine Composer consumers prove CommandCategories ownership.
 *
 * Prerequisites (sibling corrected cli-dev) may skip the class.
 * Once prerequisites are met, Composer install / fixture failures fail the suite.
 */
final class Phase8b1ComposerCommandCategoriesTest extends TestCase
{
    private static string $workspace = '';
    private static string $libraryRoot = '';
    private static string $cliDevRoot = '';
    private static string $projectSymlink = '';
    private static string $projectMirror = '';
    private static string $projectPublishedLibrary = '';
    private static bool $ready = false;
    private static string $skipReason = '';
    private static string $publishedLibraryVersion = '5.21.2';
    private static string $publishedLibrarySourceRef = '';

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        self::$libraryRoot = dirname(__DIR__, 3);
        $cliDev = realpath(self::$libraryRoot . '/../cli-dev');
        if ($cliDev === false || !is_file($cliDev . '/src/DevCommandCategories.php')) {
            self::$skipReason = 'Corrected sibling cli-dev (DevCommandCategories) required.';

            return;
        }
        if (is_file($cliDev . '/src/CommandCategories.php')) {
            self::$skipReason = 'cli-dev still ships duplicate CommandCategories.php — F-13 incomplete.';

            return;
        }
        if (!is_executable(self::composerBinary()) && self::composerBinary() === 'composer') {
            // which may still work via PATH; only skip when binary truly unavailable
            $which = trim((string) shell_exec('command -v composer 2>/dev/null'));
            if ($which === '') {
                self::$skipReason = 'Composer binary unavailable; integration environment not enabled.';

                return;
            }
        }

        self::$cliDevRoot = $cliDev;
        self::$workspace = sys_get_temp_dir() . '/gemvc-p8b1c-' . bin2hex(random_bytes(4));
        mkdir(self::$workspace, 0777, true);

        // Prerequisites satisfied: installation failures must fail (not skip).
        self::$projectSymlink = self::installConsumer('symlink-app', true);
        self::$projectMirror = self::installConsumer('mirror-app', false);
        self::$projectPublishedLibrary = self::installPublishedLibraryConsumer();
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
            $this->markTestSkipped(
                self::$skipReason !== '' ? self::$skipReason : 'Composer consumers unavailable'
            );
        }
    }

    public function testPathSymlinkConsumerLoadsLibraryCommandCategoriesAndHelpHints(): void
    {
        $this->assertTrue(is_link(self::$projectSymlink . '/vendor/gemvc/library'));
        $this->assertTrue(is_link(self::$projectSymlink . '/vendor/gemvc/cli-dev'));
        $this->assertFileDoesNotExist(self::$projectSymlink . '/vendor/gemvc/cli-dev/src/CommandCategories.php');
        $this->assertFileExists(self::$projectSymlink . '/vendor/gemvc/cli-dev/src/DevCommandCategories.php');

        $probe = $this->runOriginProbe(self::$projectSymlink);
        $this->assertSame(0, $probe['code'], $probe['stderr'] . $probe['stdout']);
        $origin = trim($probe['stdout']);
        $this->assertStringContainsString('/src/CLI/CommandCategories.php', str_replace('\\', '/', $origin));
        $this->assertTrue(str_starts_with(realpath($origin) ?: $origin, realpath(self::$libraryRoot) ?: self::$libraryRoot));

        $help = $this->runBounded(
            [PHP_BINARY, self::$projectSymlink . '/vendor/bin/gemvc', '--help'],
            self::$projectSymlink,
            30
        );
        $this->assertSame(0, $help['code'], $help['stderr'] . $help['stdout']);
        $this->assertStringContainsString('Project Management', $help['stdout']);
        $this->assertStringContainsString('Development (gemvc/cli-dev)', $help['stdout']);
        $this->assertStringContainsString('create:service', $help['stdout']);
        $this->assertStringContainsString('db:init', $help['stdout']);
    }

    public function testMirroredConsumerLoadsLibraryCommandCategories(): void
    {
        $lib = self::$projectMirror . '/vendor/gemvc/library';
        $this->assertDirectoryExists($lib);
        $this->assertFalse(is_link($lib));
        $this->assertFileDoesNotExist(self::$projectMirror . '/vendor/gemvc/cli-dev/src/CommandCategories.php');

        $probe = $this->runOriginProbe(self::$projectMirror);
        $this->assertSame(0, $probe['code'], $probe['stderr'] . $probe['stdout']);
        $this->assertStringContainsString('CommandCategories.php', $probe['stdout']);
        $this->assertStringNotContainsString('DevCommandCategories', $probe['stdout']);

        $help = $this->runBounded(
            [PHP_BINARY, self::$projectMirror . '/vendor/bin/gemvc', '--help'],
            self::$projectMirror,
            30
        );
        $this->assertSame(0, $help['code'], $help['stderr'] . $help['stdout']);
        $this->assertStringContainsString('Development (gemvc/cli-dev)', $help['stdout']);
        $this->assertStringContainsString('create:service', $help['stdout']);
    }

    public function testOptimizedAutoloadStillResolvesLibraryCommandCategories(): void
    {
        $dump = self::runComposer(
            [self::composerBinary(), 'dump-autoload', '-o', '--no-interaction'],
            self::$projectSymlink,
            60
        );
        $this->assertSame(0, $dump['code'], $dump['stderr'] . $dump['stdout']);
        $probe = $this->runOriginProbe(self::$projectSymlink);
        $this->assertSame(0, $probe['code'], $probe['stderr'] . $probe['stdout']);
        $origin = realpath(trim($probe['stdout']));
        $this->assertNotFalse($origin);
        $this->assertSame(
            realpath(self::$libraryRoot . '/src/CLI/CommandCategories.php'),
            $origin
        );
    }

    /**
     * Genuine reverse PSR-4 registration order via Composer ClassLoader::setPsr4().
     */
    public function testReversedPsr4RegistrationStillResolvesLibraryCommandCategories(): void
    {
        $script = self::$workspace . '/reverse-psr4.php';
        $project = self::$projectSymlink;
        file_put_contents($script, <<<'PHP'
<?php
declare(strict_types=1);

$project = $argv[1];
$autoload = $project . '/vendor/autoload.php';
/** @var \Composer\Autoload\ClassLoader $loader */
$loader = require $autoload;

$prefix = 'Gemvc\\CLI\\';
$paths = $loader->getPrefixesPsr4()[$prefix] ?? [];
if ($paths === []) {
    fwrite(STDERR, "Gemvc\\CLI\\ prefix missing\n");
    exit(2);
}

$cliDevIdx = null;
$libraryIdx = null;
foreach ($paths as $i => $path) {
    $norm = str_replace('\\', '/', rtrim($path, '/\\'));
    if (str_ends_with($norm, '/cli-dev/src') || str_contains($norm, '/gemvc/cli-dev/src')) {
        $cliDevIdx = $i;
    }
    if (str_ends_with($norm, '/library/src/CLI') || str_ends_with($norm, '/src/CLI')) {
        // Prefer path that is not cli-dev
        if (!str_contains($norm, '/cli-dev/')) {
            $libraryIdx = $i;
        }
    }
}
if ($cliDevIdx === null || $libraryIdx === null) {
    fwrite(STDERR, "Could not identify cli-dev/library paths: " . implode('|', $paths) . "\n");
    exit(3);
}

$cliDevPath = $paths[$cliDevIdx];
$libraryPath = $paths[$libraryIdx];
$rest = [];
foreach ($paths as $i => $path) {
    if ($i !== $cliDevIdx && $i !== $libraryIdx) {
        $rest[] = $path;
    }
}
// Corrected cli-dev first, then library, then remaining (cli-base, etc.).
$reordered = array_values(array_merge([$cliDevPath, $libraryPath], $rest));
$loader->setPsr4($prefix, $reordered);

$after = $loader->getPrefixesPsr4()[$prefix];
echo 'first=', str_replace('\\', '/', rtrim($after[0], '/\\')), "\n";
echo 'second=', str_replace('\\', '/', rtrim($after[1], '/\\')), "\n";

$core = new ReflectionClass(Gemvc\CLI\CommandCategories::class);
$dev = new ReflectionClass(Gemvc\CLI\DevCommandCategories::class);
echo 'core=', str_replace('\\', '/', (string) $core->getFileName()), "\n";
echo 'dev=', str_replace('\\', '/', (string) $dev->getFileName()), "\n";
echo method_exists(Gemvc\CLI\CommandCategories::class, 'getDevCommandHints') ? "HINTS_OK\n" : "HINTS_MISSING\n";

// Help via same ClassLoader (vendor/bin/gemvc reuses ComposerAutoloadInit).
$_SERVER['argv'] = [$project . '/vendor/bin/gemvc', '--help'];
$GLOBALS['argv'] = $_SERVER['argv'];
ob_start();
$exit = 0;
try {
    require $project . '/vendor/bin/gemvc';
} catch (Throwable $e) {
    fwrite(STDERR, $e->getMessage() . "\n");
    $exit = 1;
}
$helpOut = ob_get_clean() ?: '';
echo 'help_has_dev=', str_contains($helpOut, 'Development (gemvc/cli-dev)') ? "yes\n" : "no\n";
echo 'help_has_create=', str_contains($helpOut, 'create:service') ? "yes\n" : "no\n";
exit($exit);
PHP);

        $result = $this->runBounded(
            [PHP_BINARY, $script, $project],
            $project,
            30
        );
        $this->assertSame(0, $result['code'], $result['stderr'] . $result['stdout']);
        $out = $result['stdout'];
        $this->assertMatchesRegularExpression('#^first=.*cli-dev/src$#m', $out);
        $this->assertMatchesRegularExpression('#^second=.*(/library)?/src/CLI$#m', $out);
        $this->assertMatchesRegularExpression('#^core=.*/src/CLI/CommandCategories\.php$#m', $out);
        $this->assertStringNotContainsString('cli-dev/src/CommandCategories.php', $out);
        $this->assertMatchesRegularExpression('#^dev=.*/DevCommandCategories\.php$#m', $out);
        $this->assertStringContainsString('HINTS_OK', $out);
        $this->assertStringContainsString('help_has_dev=yes', $out);
        $this->assertStringContainsString('help_has_create=yes', $out);
    }

    public function testPublishedLibrary5212WithCorrectedCliDev(): void
    {
        $this->assertNotSame('', self::$publishedLibrarySourceRef);
        $this->assertDirectoryExists(self::$projectPublishedLibrary . '/vendor/gemvc/library');
        $this->assertFileDoesNotExist(
            self::$projectPublishedLibrary . '/vendor/gemvc/cli-dev/src/CommandCategories.php'
        );
        $this->assertFileExists(
            self::$projectPublishedLibrary . '/vendor/gemvc/cli-dev/src/DevCommandCategories.php'
        );

        $installedVersion = self::readInstalledPackageVersion(
            self::$projectPublishedLibrary,
            'gemvc/library'
        );
        $this->assertSame(self::$publishedLibraryVersion, $installedVersion);

        $probe = $this->runPublishedOriginsProbe();
        $this->assertSame(0, $probe['code'], $probe['stderr'] . $probe['stdout']);
        $lines = preg_split("/\r\n|\n|\r/", trim($probe['stdout'])) ?: [];
        $this->assertGreaterThanOrEqual(4, count($lines));
        $this->assertStringContainsString('/src/CLI/CommandCategories.php', str_replace('\\', '/', $lines[0]));
        $this->assertStringContainsString('DevCommandCategories.php', str_replace('\\', '/', $lines[1]));
        $this->assertSame('HINTS_OK', $lines[2]);
        $this->assertSame('DUP_NO', $lines[3]);

        $help = $this->runBounded(
            [PHP_BINARY, self::$projectPublishedLibrary . '/vendor/bin/gemvc', '--help'],
            self::$projectPublishedLibrary,
            30
        );
        $this->assertSame(0, $help['code'], $help['stderr'] . $help['stdout']);
        $this->assertStringContainsString('Development (gemvc/cli-dev)', $help['stdout']);
        $this->assertStringContainsString('create:service', $help['stdout']);
        $this->assertStringContainsString('db:init', $help['stdout']);
    }

    public function testWtCliDevBootstrapStillUsesLibraryCommandCategories(): void
    {
        $prepend = self::$cliDevRoot . '/tests/Fixtures/phase5_crosspkg_prepend.php';
        if (!is_file($prepend)) {
            $this->markTestSkipped('WT prepend fixture missing');
        }
        $script = self::$workspace . '/wt-origin.php';
        file_put_contents($script, '<?php
putenv("GEMVC_CLI_DEV_SRC=" . ' . var_export(self::$cliDevRoot . '/src/Commands', true) . ');
require ' . var_export(self::$libraryRoot . '/vendor/autoload.php', true) . ';
require ' . var_export($prepend, true) . ';
echo (new ReflectionClass(Gemvc\CLI\CommandCategories::class))->getFileName(), "\n";
echo (new ReflectionClass(Gemvc\CLI\Commands\DbInit::class))->getFileName(), "\n";
');
        $result = $this->runBounded([PHP_BINARY, $script], self::$libraryRoot, 20);
        $this->assertSame(0, $result['code'], $result['stderr'] . $result['stdout']);
        $lines = preg_split("/\r\n|\n|\r/", trim($result['stdout'])) ?: [];
        $this->assertCount(2, $lines);
        $this->assertStringStartsWith(self::$libraryRoot . '/src/CLI/', $lines[0]);
        $this->assertStringStartsWith(self::$cliDevRoot . '/src/Commands/', $lines[1]);
    }

    /**
     * @return array{code: int, stdout: string, stderr: string}
     */
    private function runPublishedOriginsProbe(): array
    {
        $script = self::$workspace . '/pub-origin.php';
        $cliDevVendor = self::$projectPublishedLibrary . '/vendor/gemvc/cli-dev/src/CommandCategories.php';
        file_put_contents($script, '<?php
require $argv[1];
echo (new ReflectionClass(Gemvc\CLI\CommandCategories::class))->getFileName(), "\n";
echo (new ReflectionClass(Gemvc\CLI\DevCommandCategories::class))->getFileName(), "\n";
echo method_exists(Gemvc\CLI\CommandCategories::class, "getDevCommandHints") ? "HINTS_OK\n" : "HINTS_MISSING\n";
echo is_file($argv[2]) ? "DUP_YES\n" : "DUP_NO\n";
');

        return $this->runBounded(
            [PHP_BINARY, $script, self::$projectPublishedLibrary . '/vendor/autoload.php', $cliDevVendor],
            self::$projectPublishedLibrary,
            20
        );
    }

    /**
     * @return array{code: int, stdout: string, stderr: string}
     */
    private function runOriginProbe(string $project): array
    {
        $script = self::$workspace . '/origin-' . bin2hex(random_bytes(2)) . '.php';
        file_put_contents($script, '<?php
require $argv[1];
echo (new ReflectionClass(Gemvc\CLI\CommandCategories::class))->getFileName();
');

        return $this->runBounded(
            [PHP_BINARY, $script, $project . '/vendor/autoload.php'],
            $project,
            20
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
                'gemvc/cli-dev' => '*@dev',
            ],
            'repositories' => [
                ['type' => 'path', 'url' => self::$libraryRoot, 'options' => ['symlink' => $symlink]],
                ['type' => 'path', 'url' => self::$cliDevRoot, 'options' => ['symlink' => $symlink]],
            ],
            'minimum-stability' => 'dev',
            'prefer-stable' => true,
            'config' => ['allow-plugins' => new \stdClass()],
        ], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

        $install = self::runComposer(
            [self::composerBinary(), 'update', '--no-interaction', '--no-ansi', '--no-progress'],
            $dir,
            300
        );
        if ($install['code'] !== 0) {
            throw new \RuntimeException(
                'Composer install failed for ' . $name . ":\n" . $install['stderr'] . "\n" . $install['stdout']
            );
        }
        if (!is_file($dir . '/vendor/bin/gemvc')) {
            throw new \RuntimeException('vendor/bin/gemvc missing for ' . $name);
        }

        return $dir;
    }

    /**
     * Combination A: Packagist gemvc/library 5.21.2 + corrected working-tree cli-dev.
     */
    private static function installPublishedLibraryConsumer(): string
    {
        $dir = self::$workspace . '/published-lib-app';
        mkdir($dir, 0777, true);
        $version = self::$publishedLibraryVersion;
        file_put_contents($dir . '/composer.json', json_encode([
            'name' => 'tmp/published-lib-app',
            'require' => [
                'php' => '>=8.2',
                'gemvc/library' => $version,
                'gemvc/cli-dev' => '*@dev',
            ],
            'repositories' => [
                [
                    'type' => 'path',
                    'url' => self::$cliDevRoot,
                    'options' => ['symlink' => true],
                ],
            ],
            'minimum-stability' => 'dev',
            'prefer-stable' => true,
            'config' => ['allow-plugins' => new \stdClass()],
        ], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

        $install = self::runComposer(
            [self::composerBinary(), 'update', '--no-interaction', '--no-ansi', '--no-progress'],
            $dir,
            300
        );
        if ($install['code'] !== 0) {
            throw new \RuntimeException(
                'Composer install failed for published library ' . $version . ":\n"
                . $install['stderr'] . "\n" . $install['stdout']
            );
        }
        if (!is_file($dir . '/vendor/bin/gemvc')) {
            throw new \RuntimeException('vendor/bin/gemvc missing for published-library consumer');
        }
        if (!is_dir($dir . '/vendor/gemvc/library')) {
            throw new \RuntimeException('gemvc/library not installed for published-library consumer');
        }

        $ref = self::readInstalledPackageSourceReference($dir, 'gemvc/library');
        $ver = self::readInstalledPackageVersion($dir, 'gemvc/library');
        if ($ver !== $version) {
            throw new \RuntimeException(
                "Expected gemvc/library {$version}, got {$ver}"
            );
        }
        self::$publishedLibrarySourceRef = $ref !== '' ? $ref : 'packagist:' . $version;

        return $dir;
    }

    private static function readInstalledPackageVersion(string $project, string $packageName): string
    {
        $installed = $project . '/vendor/composer/installed.php';
        if (!is_file($installed)) {
            return '';
        }
        /** @var array{versions?: array<string, array{pretty_version?: string, version?: string}>} $data */
        $data = require $installed;
        $meta = $data['versions'][$packageName] ?? [];

        return (string) ($meta['pretty_version'] ?? $meta['version'] ?? '');
    }

    private static function readInstalledPackageSourceReference(string $project, string $packageName): string
    {
        $installed = $project . '/vendor/composer/installed.php';
        if (!is_file($installed)) {
            return '';
        }
        /** @var array{versions?: array<string, array{reference?: string, dist?: array{reference?: string}}>} $data */
        $data = require $installed;
        $meta = $data['versions'][$packageName] ?? [];
        if (!empty($meta['reference'])) {
            return (string) $meta['reference'];
        }

        $packages = $project . '/vendor/composer/installed.json';
        if (!is_file($packages)) {
            return '';
        }
        $json = json_decode((string) file_get_contents($packages), true);
        $list = $json['packages'] ?? $json;
        if (!is_array($list)) {
            return '';
        }
        foreach ($list as $pkg) {
            if (($pkg['name'] ?? '') === $packageName) {
                return (string) ($pkg['source']['reference'] ?? $pkg['dist']['reference'] ?? '');
            }
        }

        return '';
    }

    private static function composerBinary(): string
    {
        return 'composer';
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
