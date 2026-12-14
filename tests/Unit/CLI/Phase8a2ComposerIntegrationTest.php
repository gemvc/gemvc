<?php

declare(strict_types=1);

namespace Tests\Unit\CLI;

use PHPUnit\Framework\TestCase;

/**
 * Phase 8a.2 genuine Composer + project-dependent command integration (F-97 / F-104–F-108).
 *
 * Builds isolated temporary consumers with real Composer-generated bin proxies against
 * local path packages (library + working-tree cli-dev). Does not mutate production vendor.
 */
final class Phase8a2ComposerIntegrationTest extends TestCase
{
    private static string $workspace = '';
    private static string $projectA = '';
    private static string $projectB = '';
    private static string $libraryRoot = '';
    private static string $cliDevRoot = '';
    private static bool $ready = false;
    private static string $skipReason = '';

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        self::$libraryRoot = dirname(__DIR__, 3);
        $cliDev = realpath(self::$libraryRoot . '/../cli-dev');
        if ($cliDev === false || !is_dir($cliDev . '/src/Commands')) {
            self::$skipReason = 'Sibling cli-dev checkout required for Phase 8a.2 Composer integration.';

            return;
        }
        self::$cliDevRoot = $cliDev;

        if (!is_file(self::$libraryRoot . '/bin/gemvc')) {
            self::$skipReason = 'Library bin/gemvc missing.';

            return;
        }

        self::$workspace = sys_get_temp_dir() . '/gemvc-p8a2c-' . bin2hex(random_bytes(4));
        mkdir(self::$workspace, 0777, true);

        try {
            self::$projectA = self::installConsumer('project-a', true);
            self::$projectB = self::installConsumer('project-b', false);
            self::$ready = true;
        } catch (\Throwable $e) {
            self::$skipReason = 'Composer consumer install failed: ' . $e->getMessage();
            self::$ready = false;
        }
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
            $this->markTestSkipped(self::$skipReason !== '' ? self::$skipReason : 'Composer consumers unavailable.');
        }
    }

    public function testGenuineComposerProxyIsGeneratedAndAnnotated(): void
    {
        $proxy = self::$projectA . '/vendor/bin/gemvc';
        $this->assertFileExists($proxy);
        $contents = (string) file_get_contents($proxy);
        $this->assertStringContainsString('@generated', $contents);
        $this->assertStringContainsString('_composer_autoload_path', $contents);
        $this->assertStringContainsString('_composer_bin_dir', $contents);
    }

    public function testHelpFromForeignCwdWithoutAutoloaderUsesProjectAProxy(): void
    {
        $foreign = self::$workspace . '/foreign-empty';
        mkdir($foreign, 0777, true);
        $proxy = self::$projectA . '/vendor/bin/gemvc';
        $result = $this->runBounded([PHP_BINARY, $proxy, '--help'], $foreign, 30);
        $this->assertSame(0, $result['code'], $result['stderr'] . $result['stdout']);
        $this->assertStringContainsString('GEMVC Framework CLI', $result['stdout']);
    }

    public function testHelpFromForeignCwdWithDecoyAutoloadDoesNotExecuteDecoy(): void
    {
        $foreign = self::$workspace . '/foreign-decoy';
        mkdir($foreign . '/vendor', 0777, true);
        $decoyMarker = $foreign . '/.decoy-hit';
        file_put_contents(
            $foreign . '/vendor/autoload.php',
            '<?php file_put_contents(' . var_export($decoyMarker, true) . ", \"DECOY\\n\"); exit(42);\n"
        );

        $proxy = self::$projectA . '/vendor/bin/gemvc';
        $result = $this->runBounded([PHP_BINARY, $proxy, '--help'], $foreign, 30);
        $this->assertSame(0, $result['code'], $result['stderr'] . $result['stdout']);
        $this->assertFileDoesNotExist($decoyMarker);
    }

    public function testCrossProjectInvocationOfProjectBFromProjectACwdFailsSafely(): void
    {
        @unlink(self::$projectA . '/database/gemvc.sqlite');
        @unlink(self::$projectB . '/database/gemvc.sqlite');
        @unlink(self::$projectB . '/.autoload-files-hit');
        $proxyB = self::$projectB . '/vendor/bin/gemvc';
        $result = $this->runBounded([PHP_BINARY, $proxyB, 'db:init'], self::$projectA, 30);
        $this->assertSame(1, $result['code']);
        $combined = $result['stderr'] . $result['stdout'];
        $this->assertStringContainsString('Project-dependent command', $combined);
        $this->assertStringContainsString(self::$projectB, $combined);
        $this->assertFileDoesNotExist(self::$projectA . '/database/gemvc.sqlite');
        $this->assertFileDoesNotExist(self::$projectB . '/database/gemvc.sqlite');
        $this->assertFileDoesNotExist(self::$projectB . '/.autoload-files-hit');
    }

    public function testDbInitSucceedsInCorrectRootAndCreatesSqlite(): void
    {
        $sqliteA = self::$projectA . '/database/gemvc.sqlite';
        $sqliteB = self::$projectB . '/database/gemvc.sqlite';
        @unlink($sqliteA);
        @unlink($sqliteB);
        @unlink(self::$projectA . '/.autoload-files-hit');
        @unlink(self::$projectA . '/storage/p8a2-evidence/dbinit-origin.txt');

        $proxy = self::$projectA . '/vendor/bin/gemvc';
        $result = $this->runBounded([PHP_BINARY, $proxy, 'db:init'], self::$projectA, 60);
        $this->assertSame(0, $result['code'], $result['stderr'] . $result['stdout']);
        $this->assertFileExists($sqliteA);
        $this->assertFileDoesNotExist($sqliteB);
        $this->assertFileExists(self::$projectA . '/.autoload-files-hit');

        // F-113: DbInit origin captured in the same process via autoload.files shutdown callback.
        $originFile = self::$projectA . '/storage/p8a2-evidence/dbinit-origin.txt';
        $this->assertFileExists($originFile);
        $dbInitOrigin = trim((string) file_get_contents($originFile));
        $this->assertStringStartsWith(self::$cliDevRoot . '/src/Commands/', $dbInitOrigin);
    }

    public function testAutoloadFilesNotExecutedOnRejectedCrossProjectCommand(): void
    {
        @unlink(self::$projectB . '/.autoload-files-hit');
        $proxyB = self::$projectB . '/vendor/bin/gemvc';
        $result = $this->runBounded([PHP_BINARY, $proxyB, 'db:init'], self::$projectA, 30);
        $this->assertSame(1, $result['code']);
        $this->assertFileDoesNotExist(self::$projectB . '/.autoload-files-hit');
        $this->assertStringContainsString('Project-dependent command', $result['stderr'] . $result['stdout']);
    }

    public function testProjectLocalCommandRecordsChildProcessEvidence(): void
    {
        $evidenceDir = self::$projectA . '/storage/p8a2-evidence';
        if (!is_dir($evidenceDir)) {
            mkdir($evidenceDir, 0777, true);
        }
        foreach (glob($evidenceDir . '/*') ?: [] as $f) {
            @unlink($f);
        }

        $proxy = self::$projectA . '/vendor/bin/gemvc';
        $result = $this->runBounded(
            [PHP_BINARY, $proxy, 'phase8a2:probe', '--token=alpha'],
            self::$projectA,
            30
        );
        $this->assertSame(0, $result['code'], $result['stderr'] . $result['stdout']);

        $cwdFile = $evidenceDir . '/cwd.txt';
        $envFile = $evidenceDir . '/env.txt';
        $appOrigin = $evidenceDir . '/app-origin.txt';
        $fwOrigin = $evidenceDir . '/fw-origin.txt';
        $destFile = $evidenceDir . '/dest.txt';
        $argsFile = $evidenceDir . '/args.txt';

        $this->assertFileExists($cwdFile);
        $this->assertFileExists($envFile);
        $this->assertFileExists($appOrigin);
        $this->assertFileExists($fwOrigin);
        $this->assertFileExists($destFile);
        $this->assertFileExists($argsFile);

        $cwdReal = realpath(trim((string) file_get_contents($cwdFile)));
        $projectReal = realpath(self::$projectA);
        $this->assertNotFalse($cwdReal);
        $this->assertNotFalse($projectReal);
        $this->assertSame($projectReal, $cwdReal);

        $this->assertSame('project-a', trim((string) file_get_contents($envFile)));

        $appOriginReal = realpath(trim((string) file_get_contents($appOrigin)));
        $this->assertNotFalse($appOriginReal);
        $this->assertSame(
            strtolower($projectReal . '/app/CLI/commands/Phase8a2Probe.php'),
            strtolower(str_replace('\\', '/', $appOriginReal))
        );

        $fwOriginPath = str_replace('\\', '/', trim((string) file_get_contents($fwOrigin)));
        $this->assertStringContainsString('/src/CLI/CommandCategories.php', $fwOriginPath);
        $fwReal = realpath(trim((string) file_get_contents($fwOrigin)));
        $this->assertNotFalse($fwReal);
        $this->assertStringStartsWith(self::$libraryRoot, $fwReal);

        $destReal = realpath(trim((string) file_get_contents($destFile)));
        $this->assertNotFalse($destReal);
        $this->assertSame($projectReal . '/storage/p8a2-evidence/dest.txt', $destReal);
        $this->assertStringContainsString('--token=alpha', (string) file_get_contents($argsFile));
        $this->assertFileExists(self::$projectA . '/.app-command-loaded');
        $this->assertFileExists(self::$projectA . '/.app-command-executed');

        // Project B unchanged / no evidence written there.
        $this->assertDirectoryDoesNotExist(self::$projectB . '/storage/p8a2-evidence');
    }

    public function testRejectedCrossProjectProbeDoesNotLoadOrRunForeignAppCommand(): void
    {
        $bEvidence = self::$projectB . '/storage/p8a2-evidence';
        if (is_dir($bEvidence)) {
            self::removeTreeStatic($bEvidence);
        }
        $loadMarker = self::$projectB . '/.app-command-loaded';
        $execMarker = self::$projectB . '/.app-command-executed';
        @unlink($loadMarker);
        @unlink($execMarker);
        @unlink(self::$projectB . '/.autoload-files-hit');

        $probeFile = self::$projectB . '/app/CLI/commands/Phase8a2Probe.php';
        $this->assertFileExists($probeFile);

        $proxyB = self::$projectB . '/vendor/bin/gemvc';
        $result = $this->runBounded(
            [PHP_BINARY, $proxyB, 'phase8a2:probe', '--token=evil'],
            self::$projectA,
            30
        );
        $this->assertSame(1, $result['code']);
        $this->assertStringContainsString('Project-dependent command', $result['stderr'] . $result['stdout']);
        $this->assertFileDoesNotExist($loadMarker);
        $this->assertFileDoesNotExist($execMarker);
        $this->assertFileDoesNotExist(self::$projectB . '/.autoload-files-hit');
        $this->assertDirectoryDoesNotExist($bEvidence);
    }

    public function testLocalGeneratedWrapperAndGlobalStyleSymlinkHelp(): void
    {
        $wrapper = self::$projectA . '/bin/gemvc';
        $this->assertFileExists($wrapper);
        // F-113: wrapper bytes match production GlobalCommandInstallerTrait generator.
        $harness = new class extends \Gemvc\CLI\Command {
            use \Gemvc\CLI\InitComponents\GlobalCommandInstallerTrait;
            public function execute(): bool { return true; }
            public function productionUnixWrapper(): string { return $this->unixWrapperContents(); }
        };
        $this->assertSame($harness->productionUnixWrapper(), (string) file_get_contents($wrapper));

        $foreign = self::$workspace . '/symlink-cwd';
        mkdir($foreign, 0777, true);

        $link = self::$workspace . '/global-style-gemvc';
        @unlink($link);
        $this->assertTrue(symlink($wrapper, $link));

        $viaWrapper = $this->runBounded([PHP_BINARY, $wrapper, '--help'], $foreign, 30);
        $this->assertSame(0, $viaWrapper['code'], $viaWrapper['stderr'] . $viaWrapper['stdout']);

        $viaLink = $this->runBounded([PHP_BINARY, $link, '--help'], $foreign, 30);
        $this->assertSame(0, $viaLink['code'], $viaLink['stderr'] . $viaLink['stdout']);
    }

    public function testPathSymlinkInstallUsesComposerProxyNotResolvedLibraryDir(): void
    {
        // project-a uses symlink:true; vendor/gemvc/library must be a real symlink.
        $installed = self::$projectA . '/vendor/gemvc/library';
        $this->assertDirectoryExists($installed);
        $this->assertTrue(is_link($installed), 'project-a must be a path-symlink Composer layout');
        $proxy = self::$projectA . '/vendor/bin/gemvc';
        $foreign = self::$workspace . '/path-symlink-cwd';
        mkdir($foreign . '/vendor', 0777, true);
        $decoy = $foreign . '/.decoy';
        file_put_contents(
            $foreign . '/vendor/autoload.php',
            '<?php file_put_contents(' . var_export($decoy, true) . ", \"X\\n\"); exit(42);\n"
        );
        $result = $this->runBounded([PHP_BINARY, $proxy, '--help'], $foreign, 30);
        $this->assertSame(0, $result['code'], $result['stderr'] . $result['stdout']);
        $this->assertFileDoesNotExist($decoy);
    }

    public function testMirroredInstallConsumerHelpAndCwdGate(): void
    {
        // project-b uses symlink:false (mirrored copy).
        $installed = self::$projectB . '/vendor/gemvc/library';
        $this->assertDirectoryExists($installed);
        $this->assertFalse(is_link($installed), 'project-b must be a mirrored Composer layout');
        $proxy = self::$projectB . '/vendor/bin/gemvc';
        $this->assertFileExists($proxy);
        $contents = (string) file_get_contents($proxy);
        $this->assertStringContainsString('@generated', $contents);

        $ok = $this->runBounded([PHP_BINARY, $proxy, '--help'], self::$projectB, 30);
        $this->assertSame(0, $ok['code'], $ok['stderr'] . $ok['stdout']);

        $foreign = self::$workspace . '/mirror-foreign';
        mkdir($foreign, 0777, true);
        $denied = $this->runBounded([PHP_BINARY, $proxy, 'db:init'], $foreign, 30);
        $this->assertSame(1, $denied['code']);
        $this->assertStringContainsString('Project-dependent command', $denied['stderr'] . $denied['stdout']);
    }

    public function testDirectLibraryCheckoutHelpFromForeignCwd(): void
    {
        $foreign = self::$workspace . '/lib-foreign';
        mkdir($foreign, 0777, true);
        $bin = self::$libraryRoot . '/bin/gemvc';
        $result = $this->runBounded([PHP_BINARY, $bin, '--help'], $foreign, 15);
        $this->assertSame(0, $result['code'], $result['stderr'] . $result['stdout']);
        $this->assertStringContainsString('GEMVC Framework CLI', $result['stdout']);
    }

    public function testMissingAutoloadPrerequisitesFailClosed(): void
    {
        $broken = self::$workspace . '/broken-root';
        mkdir($broken . '/vendor/bin', 0777, true);
        mkdir($broken . '/vendor/gemvc/library', 0777, true);
        file_put_contents($broken . '/composer.json', '{"name":"tmp/broken"}');
        file_put_contents(
            $broken . '/vendor/gemvc/library/composer.json',
            '{"name":"gemvc/library"}'
        );
        // Missing vendor/autoload.php
        $proxy = $broken . '/vendor/bin/gemvc';
        file_put_contents($proxy, '<?php
$GLOBALS["_composer_bin_dir"] = __DIR__;
$GLOBALS["_composer_autoload_path"] = __DIR__ . "/../autoload.php";
require ' . var_export(self::$libraryRoot . '/bin/gemvc', true) . ';
');
        $result = $this->runBounded([PHP_BINARY, $proxy, '--help'], $broken, 15);
        $this->assertSame(1, $result['code']);
        $this->assertStringContainsString('missing', strtolower($result['stderr'] . $result['stdout']));
    }

    /**
     * @return array{code: int, stdout: string, stderr: string}
     */
    private function runBounded(array $command, string $cwd, int $timeoutSec): array
    {
        $tag = bin2hex(random_bytes(3));
        $stdoutFile = self::$workspace . '/out-' . $tag . '.txt';
        $stderrFile = self::$workspace . '/err-' . $tag . '.txt';
        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['file', $stdoutFile, 'w'],
            2 => ['file', $stderrFile, 'w'],
        ];
        $proc = proc_open($command, $descriptors, $pipes, $cwd, null, ['bypass_shell' => true]);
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
            $this->fail('Command exceeded timeout: ' . implode(' ', $command));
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

    /**
     * @return array{code: int, stdout: string, stderr: string, out: string}
     */
    private function runChildProbe(string $project, string $phpBody): array
    {
        $script = self::$workspace . '/probe-' . bin2hex(random_bytes(2)) . '.php';
        $out = self::$workspace . '/probe-out-' . bin2hex(random_bytes(2)) . '.txt';
        file_put_contents($script, "<?php\n" . $phpBody . "\n");
        $result = $this->runBounded(
            [PHP_BINARY, $script, $project . '/vendor/autoload.php', $out],
            $project,
            30
        );
        $result['out'] = $out;

        return $result;
    }

    private function childEvidence(string $project, string $name): string
    {
        return $project . '/storage/p8a2-evidence/' . $name;
    }

    private static function installConsumer(string $name, bool $symlinkLibrary): string
    {
        $dir = self::$workspace . '/' . $name;
        mkdir($dir . '/app/CLI/commands', 0777, true);
        mkdir($dir . '/database', 0777, true);
        mkdir($dir . '/bin', 0777, true);
        mkdir($dir . '/storage', 0777, true);

        $token = $name; // project-a / project-b
        file_put_contents($dir . '/.env', implode("\n", [
            'APP_ENV=dev',
            'GEMVC_P8A2_PROJECT=' . $token,
            'DB_DRIVER=sqlite',
            'DB_NAME=database/gemvc.sqlite',
            'DB_HOST=',
            'DB_PORT=',
            'DB_USER=',
            'DB_PASSWORD=',
            '',
        ]));

        file_put_contents($dir . '/composer.json', json_encode([
            'name' => 'tmp/' . $name,
            'require' => [
                'php' => '>=8.2',
                'gemvc/library' => '*@dev',
                'gemvc/cli-dev' => '*@dev',
            ],
            'autoload' => [
                'psr-4' => [
                    'App\\' => 'app/',
                    'App\\CLI\\Commands\\' => 'app/CLI/commands/',
                ],
                'files' => [
                    'app/p8a2_autoload_files.php',
                ],
            ],
            'repositories' => [
                [
                    'type' => 'path',
                    'url' => self::$libraryRoot,
                    'options' => ['symlink' => $symlinkLibrary],
                ],
                [
                    'type' => 'path',
                    'url' => self::$cliDevRoot,
                    'options' => ['symlink' => true],
                ],
            ],
            'minimum-stability' => 'dev',
            'prefer-stable' => true,
            'config' => [
                'allow-plugins' => new \stdClass(),
            ],
        ], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

        self::writeAutoloadFilesSideEffect($dir);
        self::writeProjectProbeCommand($dir);

        $install = self::runComposer(
            ['composer', 'update', '--no-interaction', '--no-ansi', '--no-progress'],
            $dir,
            300
        );
        if ($install['code'] !== 0) {
            throw new \RuntimeException($install['stderr'] . "\n" . $install['stdout']);
        }

        if (!is_file($dir . '/vendor/bin/gemvc')) {
            throw new \RuntimeException('Composer did not generate vendor/bin/gemvc for ' . $name);
        }
        if (!is_file($dir . '/vendor/autoload.php')) {
            throw new \RuntimeException('Missing vendor/autoload.php for ' . $name);
        }

        // Refresh autoload for App\ CLI commands + files.
        $dump = self::runComposer(['composer', 'dump-autoload', '--no-interaction'], $dir, 60);
        if ($dump['code'] !== 0) {
            throw new \RuntimeException('dump-autoload failed: ' . $dump['stderr']);
        }

        // F-113: write local wrapper via production GlobalCommandInstallerTrait generator.
        self::writeProductionWrapper($dir);

        $libPath = $dir . '/vendor/gemvc/library';
        if ($symlinkLibrary) {
            if (!is_link($libPath)) {
                throw new \RuntimeException('Expected path-symlink layout for ' . $name . ' at ' . $libPath);
            }
        } elseif (is_link($libPath)) {
            throw new \RuntimeException('Expected mirrored (non-symlink) layout for ' . $name);
        }

        return $dir;
    }

    private static function writeAutoloadFilesSideEffect(string $dir): void
    {
        file_put_contents($dir . '/app/p8a2_autoload_files.php', <<<'PHP'
<?php
declare(strict_types=1);
// Genuine Composer autoload.files entry — executes on require of vendor/autoload.php.
$root = dirname(__DIR__);
file_put_contents($root . '/.autoload-files-hit', "FILES\n");
register_shutdown_function(static function () use ($root): void {
    if (!class_exists(\Gemvc\CLI\Commands\DbInit::class, false)) {
        return;
    }
    $evidence = $root . '/storage/p8a2-evidence';
    if (!is_dir($evidence)) {
        mkdir($evidence, 0777, true);
    }
    $origin = (new \ReflectionClass(\Gemvc\CLI\Commands\DbInit::class))->getFileName();
    file_put_contents($evidence . '/dbinit-origin.txt', is_string($origin) ? $origin : '');
});
PHP);
    }

    private static function writeProjectProbeCommand(string $dir): void
    {
        $code = <<<'PHP'
<?php

declare(strict_types=1);

namespace App\CLI\Commands;

use Gemvc\CLI\Command;
use Gemvc\CLI\CommandCategories;
use Gemvc\Helper\ProjectHelper;

// F-113: class-file load marker (runs when this file is required, before execute()).
file_put_contents(dirname(__DIR__, 3) . '/.app-command-loaded', "loaded\n");

final class Phase8a2Probe extends Command
{
    public function execute(): bool
    {
        $root = dirname(__DIR__, 3);
        file_put_contents($root . '/.app-command-executed', 'executed');

        $evidenceDir = $root . '/storage/p8a2-evidence';
        if (!is_dir($evidenceDir)) {
            mkdir($evidenceDir, 0777, true);
        }

        ProjectHelper::loadEnv();
        $projectToken = $_ENV['GEMVC_P8A2_PROJECT'] ?? getenv('GEMVC_P8A2_PROJECT') ?: '';

        file_put_contents($evidenceDir . '/cwd.txt', (string) getcwd());
        file_put_contents($evidenceDir . '/env.txt', (string) $projectToken);
        file_put_contents(
            $evidenceDir . '/app-origin.txt',
            (string) (new \ReflectionClass(self::class))->getFileName()
        );
        file_put_contents(
            $evidenceDir . '/fw-origin.txt',
            (string) (new \ReflectionClass(CommandCategories::class))->getFileName()
        );
        $dest = $evidenceDir . '/dest.txt';
        file_put_contents($dest, $dest);
        file_put_contents($evidenceDir . '/args.txt', implode(' ', $this->args));

        $this->success('phase8a2 probe ok', false);

        return true;
    }
}
PHP;
        file_put_contents($dir . '/app/CLI/commands/Phase8a2Probe.php', $code);
    }

    private static function writeProductionWrapper(string $dir): void
    {
        $harness = new class extends \Gemvc\CLI\Command {
            use \Gemvc\CLI\InitComponents\GlobalCommandInstallerTrait;

            public string $basePath = '';
            public bool $nonInteractive = true;

            public function execute(): bool
            {
                return true;
            }

            public function productionUnixWrapper(): string
            {
                return $this->unixWrapperContents();
            }
        };
        $harness->basePath = $dir;
        $contents = $harness->productionUnixWrapper();
        file_put_contents($dir . '/bin/gemvc', $contents);
        chmod($dir . '/bin/gemvc', 0755);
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
        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['file', $stdoutFile, 'w'],
            2 => ['file', $stderrFile, 'w'],
        ];
        $proc = proc_open($command, $descriptors, $pipes, $cwd, null, ['bypass_shell' => true]);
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

            return [
                'code' => 124,
                'stdout' => is_file($stdoutFile) ? (string) file_get_contents($stdoutFile) : '',
                'stderr' => 'composer timeout',
            ];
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
