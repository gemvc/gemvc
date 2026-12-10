<?php

declare(strict_types=1);

namespace Tests\Unit\CLI;

use Gemvc\CLI\Commands\InitApache;
use Gemvc\CLI\Commands\InitProject;
use Gemvc\CLI\Commands\InitSwoole;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * Phase 3 installation integrity (F-18 / F-08 / F-19 / F-23 / F-30–F-33).
 */
final class InitPhase3IntegrityTest extends TestCase
{
    private string $root = '';
    private string $fakeComposer = '';
    private string $probeFile = '';
    private string|false|null $prevComposerBinary = null;
    private string|false|null $prevComposerProbe = null;
    private string|false|null $prevComposerFail = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prevComposerBinary = getenv('COMPOSER_BINARY');
        $this->prevComposerProbe = getenv('GEMVC_COMPOSER_PROBE');
        $this->prevComposerFail = getenv('GEMVC_COMPOSER_FAIL');

        $this->root = sys_get_temp_dir() . '/gemvc_phase3_' . uniqid('', true);
        mkdir($this->root, 0777, true);
        $this->probeFile = $this->root . '/composer-cwd.txt';
        $this->fakeComposer = $this->root . '/fake-composer';
        $script = <<<'PHP'
#!/usr/bin/env php
<?php
$probe = getenv('GEMVC_COMPOSER_PROBE') ?: '';
if ($probe !== '') {
    file_put_contents($probe, getcwd() . "\n", FILE_APPEND);
}
if (in_array('--version', $argv, true)) {
    fwrite(STDOUT, "Composer (fake) 2.0\n");
    exit(0);
}
if (getenv('GEMVC_COMPOSER_FAIL') === '1') {
    fwrite(STDERR, "simulated failure\n");
    exit(1);
}
// Successful dump-autoload may produce empty output.
exit(0);
PHP;
        file_put_contents($this->fakeComposer, $script);
        chmod($this->fakeComposer, 0755);
        putenv('GEMVC_COMPOSER_PROBE=' . $this->probeFile);
        putenv('GEMVC_COMPOSER_FAIL');
        putenv('COMPOSER_BINARY=' . $this->fakeComposer);
    }

    protected function tearDown(): void
    {
        $this->restoreEnv('COMPOSER_BINARY', $this->prevComposerBinary);
        $this->restoreEnv('GEMVC_COMPOSER_PROBE', $this->prevComposerProbe);
        $this->restoreEnv('GEMVC_COMPOSER_FAIL', $this->prevComposerFail);
        $this->removeTree($this->root);
        parent::tearDown();
    }

    private function restoreEnv(string $name, string|false|null $previous): void
    {
        if ($previous === false || $previous === null) {
            putenv($name);
            return;
        }
        putenv($name . '=' . $previous);
    }

    public function testNonInteractiveMissingRuntimeFailsWithoutReadingStdin(): void
    {
        $project = new InitProject(['--non-interactive']);
        $this->expectOutputRegex('/requires an explicit runtime/');
        $ok = $project->execute();
        $this->assertFalse($ok);
    }

    public function testConflictingRuntimeSelectorsFail(): void
    {
        $project = new InitProject(['--non-interactive', '--apache', '--nginx']);
        $this->expectOutputRegex('/Conflicting runtime selectors/');
        $ok = $project->execute();
        $this->assertFalse($ok);
    }

    public function testRepeatedEquivalentRuntimeSelectorsAccepted(): void
    {
        $ref = new ReflectionClass(InitProject::class);
        $method = $ref->getMethod('resolveRuntimeChoice');
        $project = new InitProject(['--non-interactive', '--swoole', '--server=openswoole']);
        $this->expectOutputRegex('/OpenSwoole/');
        $choice = $method->invoke($project);
        $this->assertSame('1', $choice);
    }

    public function testInvalidServerValueFails(): void
    {
        $project = new InitProject(['--non-interactive', '--server=bogus']);
        $this->expectOutputRegex('/Unsupported --server value/');
        $ok = $project->execute();
        $this->assertFalse($ok);
    }

    public function testEmptyServerValueFails(): void
    {
        $project = new InitProject(['--non-interactive', '--server=']);
        $this->expectOutputRegex('/Empty --server value/');
        $ok = $project->execute();
        $this->assertFalse($ok);
    }

    public function testValidRuntimeCombinedWithInvalidServerFails(): void
    {
        $project = new InitProject(['--non-interactive', '--apache', '--server=bogus']);
        $this->expectOutputRegex('/Unsupported --server value/');
        $ok = $project->execute();
        $this->assertFalse($ok);
    }

    public function testMalformedNginxShorthandRejected(): void
    {
        $project = new InitProject(['--non-interactive', '--nginx=invalid']);
        $this->expectOutputRegex('/Malformed runtime selector/');
        $ok = $project->execute();
        $this->assertFalse($ok);
    }

    public function testMalformedMysqlShorthandRejected(): void
    {
        $init = new InitApache(['--non-interactive', '--mysql=invalid']);
        $ref = new ReflectionClass($init);
        ob_start();
        $ref->getMethod('initializeProject')->invoke($init);
        $ref->getProperty('basePath')->setValue($init, $this->root);
        try {
            $ref->getMethod('resolveDatabaseDriver')->invoke($init);
            ob_end_clean();
            $this->fail('Expected malformed --mysql= to fail');
        } catch (\RuntimeException $e) {
            ob_end_clean();
            $this->assertStringContainsString('Malformed database selector', $e->getMessage());
        }
    }

    public function testInteractiveEofFailsInsteadOfDefaultingToSwoole(): void
    {
        $autoload = dirname(__DIR__, 3) . '/vendor/autoload.php';
        $script = <<<PHP
<?php
require {$this->export($autoload)};
ob_start();
\$p = new Gemvc\\CLI\\Commands\\InitProject([]);
\$ref = new ReflectionClass(\$p);
try {
    \$ref->getMethod('displayWebserverMenu')->invoke(\$p);
    fwrite(STDOUT, "UNEXPECTED\\n");
    exit(0);
} catch (Throwable \$e) {
    fwrite(STDOUT, \$e->getMessage());
    exit(1);
}
PHP;
        $tmp = tempnam(sys_get_temp_dir(), 'p3eof_');
        file_put_contents($tmp, $script);
        $proc = proc_open(
            [PHP_BINARY, $tmp],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes
        );
        self::assertIsResource($proc);
        fclose($pipes[0]); // closed stdin → EOF
        $stdout = stream_get_contents($pipes[1]) ?: '';
        fclose($pipes[1]);
        fclose($pipes[2]);
        $code = proc_close($proc);
        @unlink($tmp);
        $this->assertSame(1, $code);
        $this->assertStringContainsString('EOF', $stdout);
    }

    public function testNonInteractiveClosedStdinWithRuntimeDoesNotPrompt(): void
    {
        $autoload = dirname(__DIR__, 3) . '/vendor/autoload.php';
        $script = <<<PHP
<?php
require {$this->export($autoload)};
ob_start();
\$p = new Gemvc\\CLI\\Commands\\InitProject(['--non-interactive', '--apache']);
\$ref = new ReflectionClass(\$p);
\$choice = \$ref->getMethod('resolveRuntimeChoice')->invoke(\$p);
ob_end_clean();
echo \$choice;
PHP;
        $tmp = tempnam(sys_get_temp_dir(), 'p3ni_');
        file_put_contents($tmp, $script);
        $proc = proc_open(
            [PHP_BINARY, $tmp],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes
        );
        self::assertIsResource($proc);
        fclose($pipes[0]);
        $stdout = stream_get_contents($pipes[1]) ?: '';
        fclose($pipes[1]);
        fclose($pipes[2]);
        $code = proc_close($proc);
        @unlink($tmp);
        $this->assertSame(0, $code);
        $this->assertSame('2', trim($stdout));
    }

    public function testExplicitDbConflictFailsViaExecuteWithoutMutationsOrSuccess(): void
    {
        file_put_contents($this->root . '/.env', "DB_DRIVER=\"pgsql\"\nDB_PASSWORD=\"keep-secret\"\n");
        file_put_contents($this->root . '/composer.json', "{\"name\":\"acme/app\",\"autoload\":{\"psr-4\":{}}}\n");
        $beforeComposer = (string) file_get_contents($this->root . '/composer.json');
        $beforeEnv = (string) file_get_contents($this->root . '/.env');

        $testRoot = $this->root;
        $init = new class(['--non-interactive', '--mysql'], $testRoot) extends InitApache {
            /** @var list<string> */
            public array $reached = [];
            public function __construct(array $args, private string $testRoot)
            {
                parent::__construct($args);
            }
            protected function initializeProject(): void
            {
                parent::initializeProject();
                $this->basePath = $this->testRoot;
                $this->initFiles = new \Gemvc\CLI\InitComponents\InitFileOperations(
                    true,
                    static function (string $m): void {},
                    static function (string $m): void {},
                    $this->testRoot,
                );
            }
            protected function setupProjectStructure(): void
            {
                $this->reached[] = 'structure';
                parent::setupProjectStructure();
            }
            protected function createGlobalCommand(): void
            {
                $this->reached[] = 'global';
            }
            protected function offerDockerServices(): void
            {
                $this->reached[] = 'docker';
            }
            protected function offerOptionalTools(): void
            {
                $this->reached[] = 'tools';
            }
            protected function displaySuccessGraphic(): void
            {
                $this->reached[] = 'success';
            }
        };

        ob_start();
        $ok = $init->execute();
        $out = (string) ob_get_clean();
        $this->assertFalse($ok);
        $this->assertStringContainsString('conflicts with preserved .env driver', $out);
        $this->assertStringNotContainsString('keep-secret', $out);
        $this->assertStringNotContainsString('success', strtolower($out));
        $this->assertSame([], $init->reached);
        $this->assertSame($beforeComposer, (string) file_get_contents($this->root . '/composer.json'));
        $this->assertSame($beforeEnv, (string) file_get_contents($this->root . '/.env'));
        $this->assertFileDoesNotExist($this->root . '/index.php');
    }

    public function testNonRegularEnvFailsDuringPreflightViaExecute(): void
    {
        mkdir($this->root . '/.env', 0777, true);
        $testRoot = $this->root;
        $init = new class(['--non-interactive', '--apache'], $testRoot) extends InitApache {
            /** @var list<string> */
            public array $reached = [];
            public function __construct(array $args, private string $testRoot)
            {
                parent::__construct($args);
            }
            protected function initializeProject(): void
            {
                parent::initializeProject();
                $this->basePath = $this->testRoot;
                $this->initFiles = new \Gemvc\CLI\InitComponents\InitFileOperations(
                    true,
                    static function (string $m): void {},
                    static function (string $m): void {},
                    $this->testRoot,
                );
            }
            protected function setupProjectStructure(): void
            {
                $this->reached[] = 'structure';
            }
            protected function displaySuccessGraphic(): void
            {
                $this->reached[] = 'success';
            }
        };
        ob_start();
        $ok = $init->execute();
        $out = (string) ob_get_clean();
        $this->assertFalse($ok);
        $this->assertStringContainsString('not a regular file', $out);
        $this->assertSame([], $init->reached);
    }

    public function testComposerUnavailableFailsViaExecuteBeforeScaffold(): void
    {
        putenv('COMPOSER_BINARY=/nonexistent-composer-binary-' . uniqid('', true));
        file_put_contents($this->root . '/composer.json', "{\"name\":\"acme/app\"}\n");
        $before = (string) file_get_contents($this->root . '/composer.json');

        $testRoot = $this->root;
        $init = new class(['--non-interactive'], $testRoot) extends InitApache {
            /** @var list<string> */
            public array $reached = [];
            public function __construct(array $args, private string $testRoot)
            {
                parent::__construct($args);
            }
            protected function initializeProject(): void
            {
                parent::initializeProject();
                $this->basePath = $this->testRoot;
                $this->initFiles = new \Gemvc\CLI\InitComponents\InitFileOperations(
                    true,
                    static function (string $m): void {},
                    static function (string $m): void {},
                    $this->testRoot,
                );
            }
            protected function setupProjectStructure(): void
            {
                $this->reached[] = 'structure';
                parent::setupProjectStructure();
            }
            protected function createGlobalCommand(): void
            {
                $this->reached[] = 'global';
            }
            protected function offerDockerServices(): void
            {
                $this->reached[] = 'docker';
            }
            protected function offerOptionalTools(): void
            {
                $this->reached[] = 'tools';
            }
            protected function displaySuccessGraphic(): void
            {
                $this->reached[] = 'success';
            }
        };

        ob_start();
        $ok = $init->execute();
        $out = (string) ob_get_clean();
        $this->assertFalse($ok);
        $this->assertStringContainsString('Composer is not available', $out);
        $this->assertSame([], $init->reached);
        $this->assertSame($before, (string) file_get_contents($this->root . '/composer.json'));
        $this->assertFileDoesNotExist($this->root . '/index.php');
    }

    public function testCliDispatcherNonZeroExitForComposerUnavailable(): void
    {
        $libraryRoot = dirname(__DIR__, 3);
        $libraryBin = $libraryRoot . '/bin/gemvc';
        $this->assertFileExists($libraryBin);

        // F-104: project-dependent init must target a verified consumer identity whose CWD matches.
        // Invoke via a Composer-style proxy rooted at the disposable fixture (not the library checkout).
        mkdir($this->root . '/vendor/bin', 0777, true);
        mkdir($this->root . '/vendor/gemvc/library', 0777, true);
        file_put_contents($this->root . '/composer.json', '{"name":"tmp/phase3-init"}');
        file_put_contents(
            $this->root . '/vendor/gemvc/library/composer.json',
            '{"name":"gemvc/library"}'
        );
        file_put_contents(
            $this->root . '/vendor/autoload.php',
            '<?php require ' . var_export($libraryRoot . '/vendor/autoload.php', true) . ";\n"
        );
        $proxy = $this->root . '/vendor/bin/gemvc';
        file_put_contents($proxy, '<?php
$GLOBALS["_composer_bin_dir"] = __DIR__;
$GLOBALS["_composer_autoload_path"] = __DIR__ . "/../autoload.php";
require ' . var_export($libraryBin, true) . ';
');

        putenv('COMPOSER_BINARY=/nonexistent-composer-binary-' . uniqid('', true));

        $proc = proc_open(
            [PHP_BINARY, $proxy, 'init', '--apache', '--non-interactive', '--mysql'],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            $this->root,
            null,
            ['bypass_shell' => true]
        );
        self::assertIsResource($proc);
        fclose($pipes[0]);
        $stdout = stream_get_contents($pipes[1]) ?: '';
        $stderr = stream_get_contents($pipes[2]) ?: '';
        fclose($pipes[1]);
        fclose($pipes[2]);
        $code = proc_close($proc);
        $combined = $stdout . $stderr;
        $this->assertNotSame(0, $code);
        $this->assertStringContainsString('Composer is not available', $combined);
        $this->assertFileDoesNotExist($this->root . '/index.php');
    }

    public function testComposerNonZeroExitIsMandatoryFailureWithoutSuccessBanner(): void
    {
        putenv('GEMVC_COMPOSER_FAIL=1');
        $testRoot = $this->root;
        $composer = $this->fakeComposer;
        $init = new class(['--non-interactive'], $testRoot, $composer) extends InitApache {
            /** @var list<string> */
            public array $reached = [];
            public function __construct(array $args, private string $testRoot, private string $composerBin)
            {
                parent::__construct($args);
            }
            protected function initializeProject(): void
            {
                parent::initializeProject();
                $this->basePath = $this->testRoot;
                $this->composerInvocation = [$this->composerBin];
                $this->initFiles = new \Gemvc\CLI\InitComponents\InitFileOperations(
                    true,
                    static function (string $m): void {},
                    static function (string $m): void {},
                    $this->testRoot,
                );
            }
            protected function assertRuntimePrerequisites(): void
            {
            }
            protected function offerDockerServices(): void
            {
                $this->reached[] = 'docker';
            }
            protected function offerOptionalTools(): void
            {
                $this->reached[] = 'tools';
            }
            protected function displaySuccessGraphic(): void
            {
                $this->reached[] = 'success';
            }
            protected function createGlobalCommand(): void
            {
                $this->reached[] = 'global';
            }
            protected function setupProjectStructure(): void
            {
                $this->reached[] = 'structure';
            }
            protected function copyCommonProjectFiles(): void
            {
            }
            protected function copyWebserverSpecificFiles(): void
            {
            }
            protected function assertRuntimeEntryCompatibility(): void
            {
            }
            protected function setupPsr4Autoload(): void
            {
            }
            protected function createEnvFile(): void
            {
            }
            protected function displayNextSteps(): void
            {
            }
            protected function offerContainerBuild(): void
            {
            }
        };
        ob_start();
        $ok = $init->execute();
        $out = (string) ob_get_clean();
        $this->assertFalse($ok);
        $this->assertStringContainsString('Mandatory Composer command failed', $out);
        $this->assertStringNotContainsString('simulated failure', $out);
        $this->assertNotContains('success', $init->reached);
        $this->assertNotContains('docker', $init->reached);
        $this->assertNotContains('tools', $init->reached);
        $this->assertNotContains('global', $init->reached);
        $this->assertContains('structure', $init->reached);
    }

    public function testComposerRunsInProjectRootWithoutChangingProcessCwd(): void
    {
        @unlink($this->probeFile);
        $previous = getcwd();
        $this->assertNotFalse($previous);
        $init = new InitApache(['--non-interactive']);
        $ref = new ReflectionClass($init);
        ob_start();
        $ref->getProperty('basePath')->setValue($init, $this->root);
        $ref->getProperty('composerInvocation')->setValue($init, [$this->fakeComposer]);
        $ref->getMethod('runComposerInProject')->invoke($init, ['dump-autoload']);
        ob_end_clean();
        $this->assertSame($previous, getcwd());
        $this->assertFileExists($this->probeFile);
        $probed = trim((string) file_get_contents($this->probeFile));
        $this->assertSame(realpath($this->root), realpath($probed));
    }

    public function testComposerSuccessWithEmptyOutput(): void
    {
        $init = new InitApache(['--non-interactive']);
        $ref = new ReflectionClass($init);
        ob_start();
        $ref->getProperty('basePath')->setValue($init, $this->root);
        $ref->getProperty('composerInvocation')->setValue($init, [$this->fakeComposer]);
        $ref->getMethod('finalizeAutoload')->invoke($init);
        $out = (string) ob_get_clean();
        $this->assertStringContainsString('Autoload finalized', $out);
    }

    public function testWorkingDirectoryUnchangedAfterComposerFailure(): void
    {
        putenv('GEMVC_COMPOSER_FAIL=1');
        $previous = getcwd();
        $this->assertNotFalse($previous);
        $init = new InitApache(['--non-interactive']);
        $ref = new ReflectionClass($init);
        ob_start();
        $ref->getProperty('basePath')->setValue($init, $this->root);
        $ref->getProperty('composerInvocation')->setValue($init, [$this->fakeComposer]);
        try {
            $ref->getMethod('runComposerInProject')->invoke($init, ['dump-autoload']);
            ob_end_clean();
            $this->fail('Expected composer failure');
        } catch (\RuntimeException $e) {
            ob_end_clean();
            $this->assertStringContainsString('Mandatory Composer command failed', $e->getMessage());
        }
        $this->assertSame($previous, getcwd());
    }

    public function testLargeStderrDoesNotDeadlockAndSucceeds(): void
    {
        $composer = $this->createLargeOutputComposer(false, true, false);
        $secret = 'SENSITIVE_STDERR_TOKEN_' . uniqid('', true);
        $this->assertComposerCompletesWithin(
            10,
            $composer,
            ['dump-autoload'],
            true,
            $secret
        );
    }

    public function testLargeStdoutAndStderrSucceedsWithoutExposingOutput(): void
    {
        $composer = $this->createLargeOutputComposer(true, true, false);
        $secret = 'SENSITIVE_BOTH_TOKEN_' . uniqid('', true);
        $out = $this->assertComposerCompletesWithin(
            10,
            $composer,
            ['dump-autoload'],
            true,
            $secret
        );
        $this->assertStringContainsString('Autoload finalized', $out);
    }

    public function testLargeOutputNonZeroExitPreservedWithoutExposingDiagnostics(): void
    {
        $composer = $this->createLargeOutputComposer(true, true, true);
        $secret = 'SENSITIVE_FAIL_TOKEN_' . uniqid('', true);
        $out = $this->assertComposerCompletesWithin(
            10,
            $composer,
            ['dump-autoload'],
            false,
            $secret
        );
        $this->assertStringContainsString('Mandatory Composer command failed', $out);
        $this->assertStringNotContainsString('simulated failure', $out);
    }

    /**
     * Fake Composer that emits >64KiB on selected streams (typical pipe buffer).
     */
    private function createLargeOutputComposer(bool $stdout, bool $stderr, bool $fail): string
    {
        $path = $this->root . '/large-composer-' . ($fail ? 'fail' : 'ok')
            . ($stdout ? '-out' : '') . ($stderr ? '-err' : '');
        $stdoutLit = $stdout ? 'true' : 'false';
        $stderrLit = $stderr ? 'true' : 'false';
        $failLit = $fail ? 'true' : 'false';
        $script = <<<PHP
#!/usr/bin/env php
<?php
\$chunk = str_repeat('X', 8192);
\$secret = getenv('GEMVC_COMPOSER_SECRET') ?: 'SECRET';
if (in_array('--version', \$argv, true)) {
    fwrite(STDOUT, "Composer (fake large) 2.0\\n");
    exit(0);
}
if ({$stdoutLit}) {
    for (\$i = 0; \$i < 20; \$i++) {
        fwrite(STDOUT, \$chunk);
    }
    fwrite(STDOUT, \$secret . "\\n");
}
if ({$stderrLit}) {
    for (\$i = 0; \$i < 20; \$i++) {
        fwrite(STDERR, \$chunk);
    }
    fwrite(STDERR, \$secret . "\\n");
    if ({$failLit}) {
        fwrite(STDERR, "simulated failure\\n");
    }
}
exit({$failLit} ? 1 : 0);
PHP;
        file_put_contents($path, $script);
        chmod($path, 0755);
        return $path;
    }

    /**
     * Run Composer via production path inside a bounded-timeout child process.
     *
     * @param list<string> $composerArgs
     */
    private function assertComposerCompletesWithin(
        int $timeoutSeconds,
        string $composerBinary,
        array $composerArgs,
        bool $expectSuccess,
        string $secret
    ): string {
        $autoload = dirname(__DIR__, 3) . '/vendor/autoload.php';
        $script = <<<PHP
<?php
require {$this->export($autoload)};
putenv('GEMVC_COMPOSER_SECRET=' . {$this->export($secret)});
\$init = new Gemvc\\CLI\\Commands\\InitApache(['--non-interactive']);
\$ref = new ReflectionClass(\$init);
\$ref->getProperty('basePath')->setValue(\$init, {$this->export($this->root)});
\$ref->getProperty('composerInvocation')->setValue(\$init, [{$this->export($composerBinary)}]);
ob_start();
try {
    if ({$this->export($expectSuccess)}) {
        \$ref->getMethod('finalizeAutoload')->invoke(\$init);
    } else {
        \$ref->getMethod('runComposerInProject')->invoke(\$init, {$this->export($composerArgs)});
    }
    \$out = (string) ob_get_clean();
    fwrite(STDOUT, \$out);
    exit(0);
} catch (Throwable \$e) {
    \$out = (string) ob_get_clean();
    fwrite(STDOUT, \$out . \$e->getMessage());
    exit(1);
}
PHP;
        $tmp = tempnam(sys_get_temp_dir(), 'p3comp_');
        self::assertNotFalse($tmp);
        file_put_contents($tmp, $script);

        $proc = proc_open(
            [PHP_BINARY, $tmp],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            $this->root,
            null,
            ['bypass_shell' => true]
        );
        self::assertIsResource($proc);
        fclose($pipes[0]);

        $deadline = microtime(true) + $timeoutSeconds;
        $stdout = '';
        $stderr = '';
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);
        while (true) {
            $status = proc_get_status($proc);
            $stdout .= (string) stream_get_contents($pipes[1]);
            $stderr .= (string) stream_get_contents($pipes[2]);
            if (!$status['running']) {
                break;
            }
            if (microtime(true) > $deadline) {
                proc_terminate($proc, 9);
                fclose($pipes[1]);
                fclose($pipes[2]);
                proc_close($proc);
                @unlink($tmp);
                $this->fail("Composer subprocess exceeded {$timeoutSeconds}s (possible pipe deadlock)");
            }
            usleep(20000);
        }
        $stdout .= (string) stream_get_contents($pipes[1]);
        $stderr .= (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        // After proc_get_status() observes a finished child, the exit code lives in
        // $status['exitcode']; proc_close() often returns -1 (PHP runtime quirk),
        // which falsely failed these large-pipe tests on Linux PHP 8.2.
        $code = $status['exitcode'];
        $closed = proc_close($proc);
        if ($code < 0) {
            $code = $closed;
        }
        @unlink($tmp);

        $combined = $stdout . $stderr;
        $this->assertStringNotContainsString($secret, $combined);
        if ($expectSuccess) {
            $this->assertSame(0, $code, $combined);
        } else {
            $this->assertNotSame(0, $code, $combined);
        }
        return $combined;
    }

    public function testComposerBinaryWithSpacesIsUsable(): void
    {
        $dir = $this->root . '/bin with spaces';
        mkdir($dir, 0777, true);
        $spaced = $dir . '/fake composer';
        copy($this->fakeComposer, $spaced);
        chmod($spaced, 0755);
        putenv('COMPOSER_BINARY=' . $spaced);

        $init = new InitApache(['--non-interactive']);
        $ref = new ReflectionClass($init);
        $ref->getProperty('basePath')->setValue($init, $this->root);
        ob_start();
        $ref->getMethod('assertComposerAvailable')->invoke($init);
        ob_end_clean();
        $invocation = $ref->getProperty('composerInvocation')->getValue($init);
        $this->assertSame([$spaced], $invocation);
    }

    public function testShellLikeComposerBinaryRejected(): void
    {
        putenv('COMPOSER_BINARY=composer; rm -rf /tmp/unsafe');
        $init = new InitApache(['--non-interactive']);
        $ref = new ReflectionClass($init);
        $ref->getProperty('basePath')->setValue($init, $this->root);
        try {
            $ref->getMethod('assertComposerAvailable')->invoke($init);
            $this->fail('Expected shell-like COMPOSER_BINARY rejection');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('Composer is not available', $e->getMessage());
        }
    }

    public function testRelativeComposerBinaryResolvedDeterministically(): void
    {
        $relativeName = 'rel-composer';
        $absolute = $this->root . '/' . $relativeName;
        copy($this->fakeComposer, $absolute);
        chmod($absolute, 0755);
        putenv('COMPOSER_BINARY=' . $relativeName);

        $init = new InitApache(['--non-interactive']);
        $ref = new ReflectionClass($init);
        $ref->getProperty('basePath')->setValue($init, $this->root);
        ob_start();
        $invocation = $ref->getMethod('resolveComposerInvocation')->invoke($init);
        ob_end_clean();
        $this->assertSame([$absolute], $invocation);
    }

    public function testProjectLocalComposerPharUsesPhpBinary(): void
    {
        $phar = $this->root . '/composer.phar';
        // Minimal readable stub executed via PHP_BINARY (COMPOSER_BINARY is a PHAR path, not a shell command).
        file_put_contents($phar, "<?php\nif (in_array('--version', \$argv, true)) { echo \"Composer PHAR\\n\"; exit(0);} exit(0);\n");
        chmod($phar, 0644);
        putenv('COMPOSER_BINARY=' . $phar);

        $init = new InitApache(['--non-interactive']);
        $ref = new ReflectionClass($init);
        $ref->getProperty('basePath')->setValue($init, $this->root);
        ob_start();
        $invocation = $ref->getMethod('resolveComposerInvocation')->invoke($init);
        ob_end_clean();
        $this->assertSame([PHP_BINARY, $phar], $invocation);

        // Discovery without COMPOSER_BINARY also prefers project-local phar via PHP_BINARY
        // when PATH candidates are unavailable.
        putenv('COMPOSER_BINARY');
        $isolated = $this->root . '/isolated-phar-project';
        mkdir($isolated, 0777, true);
        $isolatedPhar = $isolated . '/composer.phar';
        copy($phar, $isolatedPhar);
        chmod($isolatedPhar, 0644);
        // Point COMPOSER_BINARY at a deliberately invalid path-like value so PATH is not used;
        // instead exercise normalizeComposerPath on the project phar through resolve after clearing.
        // Use resolveComposerInvocation with only project phar: temporarily rename by testing normalize.
        $normalized = $ref->getMethod('normalizeComposerPath')->invoke($init, $isolatedPhar);
        $this->assertSame([PHP_BINARY, $isolatedPhar], $normalized);
    }

    public function testProbeAndExecutionUseSameResolvedInvocation(): void
    {
        $init = new InitApache(['--non-interactive']);
        $ref = new ReflectionClass($init);
        $ref->getProperty('basePath')->setValue($init, $this->root);
        ob_start();
        $ref->getMethod('assertComposerAvailable')->invoke($init);
        $invocation = $ref->getProperty('composerInvocation')->getValue($init);
        $ref->getMethod('runComposerInProject')->invoke($init, ['dump-autoload']);
        ob_end_clean();
        $this->assertSame([$this->fakeComposer], $invocation);
        $this->assertFileExists($this->probeFile);
    }

    public function testUnrelatedInstalledVersionsCannotSatisfyTargetProject(): void
    {
        // Process-wide InstalledVersions may know gemvc packages; target project has none.
        $this->assertTrue(
            class_exists(\Composer\InstalledVersions::class)
            && \Composer\InstalledVersions::isInstalled('gemvc/library')
        );
        $init = new InitSwoole(['--non-interactive']);
        $ref = new ReflectionClass($init);
        $ref->getProperty('basePath')->setValue($init, $this->root);
        $method = $ref->getMethod('isPackageInstalled');
        $this->assertFalse($method->invoke($init, 'gemvc/library'));
        $this->assertFalse($method->invoke($init, 'gemvc/connection-openswoole'));
    }

    public function testEmptyPackageDirectoryDoesNotCountAsInstalled(): void
    {
        $pkg = 'acme/empty-pkg';
        $vendorComposer = $this->root . '/vendor/composer';
        mkdir($vendorComposer, 0777, true);
        mkdir($this->root . '/vendor/acme/empty-pkg', 0777, true);
        file_put_contents($vendorComposer . '/installed.json', json_encode([
            'packages' => [[
                'name' => $pkg,
                'version' => '1.0.0',
                'install-path' => '../acme/empty-pkg',
            ]],
        ], JSON_THROW_ON_ERROR));

        $init = new InitApache(['--non-interactive']);
        $ref = new ReflectionClass($init);
        $ref->getProperty('basePath')->setValue($init, $this->root);
        $this->assertFalse($ref->getMethod('isPackageInstalled')->invoke($init, $pkg));
    }

    public function testStaleMetadataWithoutPackageComposerJsonIsNotInstalled(): void
    {
        $pkg = 'acme/stale';
        $vendorComposer = $this->root . '/vendor/composer';
        $pkgDir = $this->root . '/vendor/acme/stale';
        mkdir($vendorComposer, 0777, true);
        mkdir($pkgDir, 0777, true);
        file_put_contents($pkgDir . '/README.md', "stale\n");
        file_put_contents($vendorComposer . '/installed.json', json_encode([
            'packages' => [[
                'name' => $pkg,
                'version' => '1.0.0',
                'install-path' => '../acme/stale',
            ]],
        ], JSON_THROW_ON_ERROR));

        $init = new InitApache(['--non-interactive']);
        $ref = new ReflectionClass($init);
        $ref->getProperty('basePath')->setValue($init, $this->root);
        $this->assertFalse($ref->getMethod('isPackageInstalled')->invoke($init, $pkg));
    }

    public function testComposerLockAloneDoesNotProveInstallation(): void
    {
        file_put_contents($this->root . '/composer.lock', json_encode([
            'packages' => [['name' => 'acme/from-lock', 'version' => '1.0.0']],
        ], JSON_THROW_ON_ERROR));

        $init = new InitApache(['--non-interactive']);
        $ref = new ReflectionClass($init);
        $ref->getProperty('basePath')->setValue($init, $this->root);
        $this->assertFalse($ref->getMethod('isPackageInstalled')->invoke($init, 'acme/from-lock'));
    }

    public function testInstalledPhpAloneIsUnverifiableAndNotExecuted(): void
    {
        $vendorComposer = $this->root . '/vendor/composer';
        mkdir($vendorComposer, 0777, true);
        $marker = $this->root . '/installed-php-executed';
        file_put_contents(
            $vendorComposer . '/installed.php',
            "<?php file_put_contents(" . var_export($marker, true) . ", 'ran'); return ['versions' => ['acme/x' => []]];\n"
        );

        $init = new InitApache(['--non-interactive']);
        $ref = new ReflectionClass($init);
        $ref->getProperty('basePath')->setValue($init, $this->root);
        try {
            $ref->getMethod('isPackageInstalled')->invoke($init, 'acme/x');
            $this->fail('Expected unverifiable layout diagnostic');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('unverifiable', $e->getMessage());
        }
        $this->assertFileDoesNotExist($marker);
    }

    public function testSupportedInstalledJsonLayoutWithPackageComposerJson(): void
    {
        $pkg = 'acme/real';
        $vendorComposer = $this->root . '/vendor/composer';
        $pkgDir = $this->root . '/vendor/acme/real';
        mkdir($pkgDir, 0777, true);
        mkdir($vendorComposer, 0777, true);
        file_put_contents($pkgDir . '/composer.json', json_encode(['name' => $pkg], JSON_THROW_ON_ERROR));
        file_put_contents($vendorComposer . '/installed.json', json_encode([
            'packages' => [[
                'name' => $pkg,
                'version' => '1.0.0',
                'install-path' => '../acme/real',
            ]],
        ], JSON_THROW_ON_ERROR));

        $init = new InitApache(['--non-interactive']);
        $ref = new ReflectionClass($init);
        $ref->getProperty('basePath')->setValue($init, $this->root);
        $this->assertTrue($ref->getMethod('isPackageInstalled')->invoke($init, $pkg));
    }

    public function testInitSwooleConstructDoesNotInvokeComposerBinary(): void
    {
        @unlink($this->probeFile);
        new InitSwoole(['--non-interactive']);
        $this->assertFileDoesNotExist($this->probeFile);
    }

    private function export(mixed $value): string
    {
        return var_export($value, true);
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
            if ($file->isDir()) {
                @rmdir($path);
            } else {
                @unlink($path);
            }
        }
        @rmdir($dir);
    }
}
