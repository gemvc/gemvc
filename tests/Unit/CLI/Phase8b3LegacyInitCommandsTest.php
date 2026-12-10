<?php

declare(strict_types=1);

namespace Tests\Unit\CLI;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Phase 8b.3 / F-11 / F-117: legacy init:* / setup dispatch through InitProject validation.
 *
 * Uses a genuine Composer path-symlink consumer and bounded subprocesses against
 * vendor/bin/gemvc. Missing Composer may skip; install failures fail the suite.
 */
final class Phase8b3LegacyInitCommandsTest extends TestCase
{
    private static string $workspace = '';
    private static string $libraryRoot = '';
    private static string $project = '';
    private static bool $ready = false;
    private static string $skipReason = '';
    private static string $composerJsonHash = '';
    private static string $composerJsonBaseline = '';

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        self::$libraryRoot = dirname(__DIR__, 3);
        $which = trim((string) shell_exec('command -v composer 2>/dev/null'));
        if ($which === '') {
            self::$skipReason = 'Composer binary unavailable; integration environment not enabled.';

            return;
        }

        self::$workspace = sys_get_temp_dir() . '/gemvc-p8b3-' . bin2hex(random_bytes(4));
        mkdir(self::$workspace, 0777, true);
        self::$project = self::installConsumer();
        $composerPath = self::$project . '/composer.json';
        $baseline = file_get_contents($composerPath);
        if (!is_string($baseline) || $baseline === '') {
            throw new \RuntimeException('Unable to snapshot composer.json baseline');
        }
        self::$composerJsonBaseline = $baseline;
        self::$composerJsonHash = self::fileSha256($composerPath);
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
            $this->markTestSkipped(self::$skipReason !== '' ? self::$skipReason : 'Composer consumer unavailable');
        }
        $this->resetProjectScaffold();
    }

    /** @return array<string, array{0: string}> */
    public static function validDirectInitProvider(): array
    {
        return [
            'apache' => ['init:apache'],
            'nginx' => ['init:nginx'],
            'swoole' => ['init:swoole'],
            'frankenphp' => ['init:frankenphp'],
        ];
    }

    public function testCanonicalInitApacheNonInteractiveSucceeds(): void
    {
        $result = $this->runGemvc(['init', '--apache', '--non-interactive']);
        $this->assertSame(0, $result['code'], $result['stderr'] . $result['stdout']);
        $this->assertFileExists(self::$project . '/index.php');
        $this->assertDirectoryExists(self::$project . '/app');
    }

    #[DataProvider('validDirectInitProvider')]
    public function testValidDirectInitAliasSucceeds(string $command): void
    {
        $result = $this->runGemvc([$command, '--non-interactive']);
        $this->assertSame(0, $result['code'], $result['stderr'] . $result['stdout']);
        $this->assertFileExists(self::$project . '/index.php');
    }

    public function testDirectInitConflictingRuntimeFailsBeforeMutation(): void
    {
        $this->seedImmutableFixtures();
        $before = $this->projectContentFingerprint();
        $result = $this->runGemvc(['init:apache', '--nginx', '--non-interactive']);
        $this->assertSame(1, $result['code'], $result['stderr'] . $result['stdout']);
        $combined = $result['stderr'] . $result['stdout'];
        $this->assertStringContainsString('Conflicting runtime selectors', $combined);
        $this->assertSame($before, $this->projectContentFingerprint());
        $this->assertFileDoesNotExist(self::$project . '/index.php');
        $this->assertDirectoryDoesNotExist(self::$project . '/app');
    }

    /** @return array<string, array{0: string}> */
    public static function mixedCaseInitAliasProvider(): array
    {
        return [
            'INIT:APACHE' => ['INIT:APACHE'],
            'Init:Apache' => ['Init:Apache'],
            'init:Nginx' => ['init:Nginx'],
            'INIT:OPENSWOOLE' => ['INIT:OPENSWOOLE'],
        ];
    }

    #[DataProvider('mixedCaseInitAliasProvider')]
    public function testMixedCaseInitAliasSucceeds(string $command): void
    {
        $result = $this->runGemvc([$command, '--non-interactive']);
        $this->assertSame(0, $result['code'], $result['stderr'] . $result['stdout']);
        $this->assertFileExists(self::$project . '/index.php');
    }

    /** @return array<string, array{0: string}> */
    public static function mixedCaseConflictProvider(): array
    {
        return [
            'INIT:APACHE --nginx' => ['INIT:APACHE'],
            'Init:Apache --nginx' => ['Init:Apache'],
            'InitApache --nginx' => ['InitApache'],
            'initapache --nginx' => ['initapache'],
        ];
    }

    #[DataProvider('mixedCaseConflictProvider')]
    public function testMixedCaseAliasConflictFailsBeforeMutation(string $command): void
    {
        $this->seedImmutableFixtures();
        $before = $this->projectContentFingerprint();
        $result = $this->runGemvc([$command, '--nginx', '--non-interactive']);
        $this->assertSame(1, $result['code'], $result['stderr'] . $result['stdout']);
        $this->assertStringContainsString(
            'Conflicting runtime selectors',
            $result['stderr'] . $result['stdout']
        );
        $this->assertSame($before, $this->projectContentFingerprint());
        $this->assertFileDoesNotExist(self::$project . '/index.php');
        $this->assertDirectoryDoesNotExist(self::$project . '/app');
    }

    /** @return array<string, array{0: string}> */
    public static function malformedInitAliasProvider(): array
    {
        return [
            'double colon' => ['init::apache'],
            'leading colon' => [':init:apache'],
            'trailing colon' => ['init:apache:'],
        ];
    }

    #[DataProvider('malformedInitAliasProvider')]
    public function testMalformedInitAliasRejectedWithoutMutation(string $command): void
    {
        $this->seedImmutableFixtures();
        $before = $this->projectContentFingerprint();
        $result = $this->runGemvc([$command, '--nginx', '--non-interactive']);
        $this->assertSame(1, $result['code'], $result['stderr'] . $result['stdout']);
        $combined = $result['stderr'] . $result['stdout'];
        $this->assertStringContainsString('Malformed command', $combined);
        $this->assertSame($before, $this->projectContentFingerprint());
        $this->assertFileDoesNotExist(self::$project . '/index.php');
        $this->assertDirectoryDoesNotExist(self::$project . '/app');
    }

    public function testRepeatedRuntimeSelectorOnDirectAliasRemainsAccepted(): void
    {
        $result = $this->runGemvc(['init:apache', '--apache', '--non-interactive']);
        $this->assertSame(0, $result['code'], $result['stderr'] . $result['stdout']);
        $this->assertFileExists(self::$project . '/index.php');
    }

    public function testDirectInitMultipleRuntimeSelectorsFail(): void
    {
        $before = $this->projectFingerprint();
        $result = $this->runGemvc(['init:swoole', '--apache', '--frankenphp', '--non-interactive']);
        $this->assertSame(1, $result['code']);
        $this->assertStringContainsString('Conflicting runtime selectors', $result['stderr'] . $result['stdout']);
        $this->assertSame($before, $this->projectFingerprint());
        $this->assertFileDoesNotExist(self::$project . '/index.php');
    }

    public function testDirectInitInvalidServerSelectorFailsBeforeMutation(): void
    {
        $before = $this->projectFingerprint();
        $result = $this->runGemvc(['init:nginx', '--server=iis', '--non-interactive']);
        $this->assertSame(1, $result['code']);
        $this->assertStringContainsString("Unsupported --server value 'iis'", $result['stderr'] . $result['stdout']);
        $this->assertSame($before, $this->projectFingerprint());
        $this->assertFileDoesNotExist(self::$project . '/index.php');
        $this->assertFileDoesNotExist(self::$project . '/.env');
    }

    public function testArgumentForwardingPreservesDatabaseSelectorFailure(): void
    {
        $before = $this->projectFingerprint();
        $result = $this->runGemvc(['init:apache', '--mysql', '--sqlite', '--non-interactive']);
        $this->assertSame(1, $result['code']);
        $combined = strtolower($result['stderr'] . $result['stdout']);
        $this->assertTrue(
            str_contains($combined, 'conflict') || str_contains($combined, 'database') || str_contains($combined, 'db'),
            $result['stderr'] . $result['stdout']
        );
        $this->assertSame($before, $this->projectFingerprint());
        $this->assertFileDoesNotExist(self::$project . '/.env');
    }

    public function testCanonicalConflictParityWithDirectAlias(): void
    {
        $canonical = $this->runGemvc(['init', '--apache', '--nginx', '--non-interactive']);
        $this->resetProjectScaffold();
        $direct = $this->runGemvc(['init:apache', '--nginx', '--non-interactive']);
        $this->assertSame(1, $canonical['code']);
        $this->assertSame(1, $direct['code']);
        $this->assertStringContainsString('Conflicting runtime selectors', $canonical['stderr'] . $canonical['stdout']);
        $this->assertStringContainsString('Conflicting runtime selectors', $direct['stderr'] . $direct['stdout']);
    }

    public function testObsoleteSetupShowsMigrationGuidanceWithoutMutation(): void
    {
        $before = $this->projectFingerprint();
        $result = $this->runGemvc(['setup']);
        $this->assertSame(1, $result['code']);
        $combined = $result['stderr'] . $result['stdout'];
        $this->assertStringContainsString("Command 'setup' not found", $combined);
        $this->assertStringContainsString('obsolete', strtolower($combined));
        $this->assertStringContainsString('gemvc init', $combined);
        $this->assertSame($before, $this->projectFingerprint());
        $this->assertFileDoesNotExist(self::$project . '/index.php');
    }

    public function testObsoleteSetupApacheShowsMigrationGuidance(): void
    {
        $before = $this->projectFingerprint();
        $result = $this->runGemvc(['setup', 'apache']);
        $this->assertSame(1, $result['code']);
        $combined = $result['stderr'] . $result['stdout'];
        $this->assertStringContainsString('obsolete', strtolower($combined));
        $this->assertStringNotContainsString('Usage: gemvc setup [apache|swoole]', $combined);
        $this->assertSame($before, $this->projectFingerprint());
    }

    public function testApplicationLocalSetupCommandStillDispatches(): void
    {
        $cmdDir = self::$project . '/app/CLI/commands';
        mkdir($cmdDir, 0777, true);
        file_put_contents($cmdDir . '/Setup.php', <<<'PHP'
<?php
namespace App\CLI\Commands;
final class Setup
{
    /** @param list<string> $args */
    public function __construct(private array $args = []) {}
    public function execute(): bool
    {
        echo "APP_SETUP_OK\n";
        return true;
    }
}
PHP);
        $dump = self::runComposer(
            ['composer', 'dump-autoload', '--no-interaction', '--no-ansi'],
            self::$project,
            60
        );
        $this->assertSame(0, $dump['code'], $dump['stderr'] . $dump['stdout']);

        $result = $this->runGemvc(['setup']);
        $this->assertSame(0, $result['code'], $result['stderr'] . $result['stdout']);
        $this->assertStringContainsString('APP_SETUP_OK', $result['stdout']);
    }

    /**
     * @param list<string> $argv
     * @return array{code: int, stdout: string, stderr: string}
     */
    private function runGemvc(array $argv): array
    {
        $cmd = array_merge([PHP_BINARY, self::$project . '/vendor/bin/gemvc'], $argv);

        return $this->runBounded($cmd, self::$project, 90);
    }

    /**
     * @return array{files: list<string>, env: bool, index: bool, app: bool}
     */
    private function projectFingerprint(): array
    {
        $files = [];
        foreach (['index.php', '.env', '.env.example', '.htaccess', 'nginx.conf', 'Caddyfile', 'Dockerfile'] as $name) {
            if (is_file(self::$project . '/' . $name)) {
                $files[] = $name;
            }
        }

        return [
            'files' => $files,
            'env' => is_file(self::$project . '/.env'),
            'index' => is_file(self::$project . '/index.php'),
            'app' => is_dir(self::$project . '/app'),
        ];
    }

    /**
     * Content-hash fingerprint for failure-before-mutation (existence alone is insufficient).
     *
     * @return array{composer: string, env: string|null, index: bool, app: bool, scaffold: list<string>}
     */
    private function projectContentFingerprint(): array
    {
        $envPath = self::$project . '/.env';
        $scaffold = [];
        foreach (['index.php', '.env.example', '.htaccess', 'nginx.conf', 'Caddyfile', 'Dockerfile', 'landing.html'] as $name) {
            if (is_file(self::$project . '/' . $name)) {
                $scaffold[] = $name . ':' . self::fileSha256(self::$project . '/' . $name);
            }
        }

        return [
            'composer' => self::fileSha256(self::$project . '/composer.json'),
            'env' => is_file($envPath) ? self::fileSha256($envPath) : null,
            'index' => is_file(self::$project . '/index.php'),
            'app' => is_dir(self::$project . '/app'),
            'scaffold' => $scaffold,
        ];
    }

    private function seedImmutableFixtures(): void
    {
        file_put_contents(self::$project . '/.env', "FIXTURE_ENV=phase8b3\n");
        $this->assertSame(
            self::$composerJsonHash,
            self::fileSha256(self::$project . '/composer.json'),
            'composer.json drifted before rejection case; reset consumer'
        );
    }

    private static function fileSha256(string $path): string
    {
        $hash = hash_file('sha256', $path);
        if (!is_string($hash) || $hash === '') {
            throw new \RuntimeException('Unable to hash: ' . $path);
        }

        return $hash;
    }

    private function resetProjectScaffold(): void
    {
        foreach ([
            'index.php', '.env', '.env.example', '.htaccess', 'nginx.conf', 'Caddyfile', 'Caddyfile.worker',
            'worker.php', 'Dockerfile', '.gitignore', '.dockerignore', 'README.md', 'phpstan.neon', 'landing.html',
        ] as $file) {
            $path = self::$project . '/' . $file;
            if (is_file($path) || is_link($path)) {
                @unlink($path);
            }
        }
        foreach (['app', 'templates', 'bin', 'public'] as $dir) {
            $path = self::$project . '/' . $dir;
            if (is_dir($path)) {
                self::removeTreeStatic($path);
            }
        }
        // Keep composer + vendor; restore app/CLI only when needed per test.
        // Init may rewrite composer.json (autoload); restore the install-time baseline bytes.
        if (self::$composerJsonBaseline !== '') {
            file_put_contents(self::$project . '/composer.json', self::$composerJsonBaseline);
        }
    }

    private static function installConsumer(): string
    {
        $dir = self::$workspace . '/consumer';
        mkdir($dir, 0777, true);
        file_put_contents($dir . '/composer.json', json_encode([
            'name' => 'tmp/p8b3-consumer',
            'require' => [
                'php' => '>=8.2',
                'gemvc/library' => '*@dev',
            ],
            'autoload' => [
                'psr-4' => [
                    // Mirror AbstractInit BASE_PSR4 (F-130): explicit Commands map for
                    // lowercase app/CLI/commands/ on case-sensitive filesystems.
                    'App\\' => 'app/',
                    'App\\CLI\\Commands\\' => 'app/CLI/commands/',
                ],
            ],
            'repositories' => [
                ['type' => 'path', 'url' => self::$libraryRoot, 'options' => ['symlink' => true]],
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
            throw new \RuntimeException('Composer install failed: ' . $install['stderr'] . "\n" . $install['stdout']);
        }
        if (!is_file($dir . '/vendor/bin/gemvc')) {
            throw new \RuntimeException('vendor/bin/gemvc missing');
        }

        return $dir;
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
