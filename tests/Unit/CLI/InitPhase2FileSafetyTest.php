<?php

declare(strict_types=1);

namespace Tests\Unit\CLI;

use Gemvc\CLI\Commands\InitApache;
use Gemvc\CLI\Commands\InitFrankenPHP;
use Gemvc\CLI\Commands\InitNginx;
use Gemvc\CLI\Commands\InitSwoole;
use Gemvc\CLI\InitComponents\InitFileOperations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * Phase 2 installer file-safety (F-03/F-04/F-16).
 *
 * Uses real temp directories and production Init* classes. Docker/optional-tools
 * offers are not exercised (deferred). OpenSwoole ctor composer require is F-23.
 */
final class InitPhase2FileSafetyTest extends TestCase
{
    private string $root = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = sys_get_temp_dir() . '/gemvc_phase2_init_' . uniqid('', true);
        mkdir($this->root . '/vendor/gemvc/library/src/startup', 0777, true);
        // Point packagePath at real library so startup templates resolve.
    }

    protected function tearDown(): void
    {
        $this->removeTree($this->root);
        parent::tearDown();
    }

    /** @return array<string, array{0: class-string}> */
    public static function runtimeProvider(): array
    {
        return [
            'swoole' => [InitSwoole::class],
            'apache' => [InitApache::class],
            'nginx' => [InitNginx::class],
            'frankenphp' => [InitFrankenPHP::class],
        ];
    }

    #[DataProvider('runtimeProvider')]
    public function testDoesNotReplaceExistingComposerJson(string $initClass): void
    {
        $custom = [
            'name' => 'acme/custom',
            'require' => ['acme/lib' => '^1.0', 'gemvc/library' => '^5.0'],
            'require-dev' => ['phpunit/phpunit' => '^10'],
            'scripts' => ['test' => 'phpunit'],
            'repositories' => [['type' => 'composer', 'url' => 'https://example.com']],
            'config' => ['sort-packages' => true],
            'extra' => ['custom' => true],
            'autoload' => ['psr-4' => ['Acme\\' => 'src/']],
            'license' => 'MIT',
        ];
        file_put_contents($this->root . '/composer.json', json_encode($custom, JSON_PRETTY_PRINT));

        $init = $this->bootInit($initClass);
        $ref = new ReflectionClass($init);
        ob_start();
        $ref->getMethod('setupPsr4Autoload')->invoke($init);
        ob_end_clean();

        $after = json_decode((string) file_get_contents($this->root . '/composer.json'), true);
        $this->assertSame('acme/custom', $after['name']);
        $this->assertSame('^1.0', $after['require']['acme/lib']);
        $this->assertSame('phpunit', $after['scripts']['test']);
        $this->assertTrue($after['extra']['custom']);
        $this->assertSame('src/', $after['autoload']['psr-4']['Acme\\']);
        $this->assertSame('app/api/', $after['autoload']['psr-4']['App\\Api\\']);
        $this->assertFileDoesNotExist($this->root . '/composer.json.old.backup');
    }

    public function testConflictingPsr4MappingFailsWithoutRewrite(): void
    {
        $before = json_encode([
            'name' => 'acme/app',
            'autoload' => ['psr-4' => ['App\\Api\\' => 'custom-api/']],
            'extra' => ['keep' => true],
        ], JSON_PRETTY_PRINT);
        file_put_contents($this->root . '/composer.json', $before);

        $init = $this->bootInit(InitApache::class);
        $this->expectOutputRegex('/Configuring PSR-4/');
        try {
            (new ReflectionClass($init))->getMethod('setupPsr4Autoload')->invoke($init);
            $this->fail('Expected RuntimeException');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('Conflicting PSR-4 mapping', $e->getMessage());
        }

        $this->assertSame($before, (string) file_get_contents($this->root . '/composer.json'));
    }

    public function testValidCustomizedClassicIndexIsAllowedWhenSelectingNginx(): void
    {
        file_put_contents(
            $this->root . '/index.php',
            "<?php\nuse Gemvc\\Http\\StandardHttpRequest;\nuse Gemvc\\Core\\Bootstrap;\n// customized classic\n"
        );
        $init = $this->bootInit(InitNginx::class);
        ob_start();
        (new ReflectionClass($init))->getMethod('assertRuntimeEntryCompatibility')->invoke($init);
        ob_end_clean();
        $this->assertStringContainsString('StandardHttpRequest', (string) file_get_contents($this->root . '/index.php'));
    }

    public function testModeSpecificScaffoldFileSelection(): void
    {
        /** @var array<class-string, array{expect: list<string>, forbid: list<string>}> $cases */
        $cases = [
            InitApache::class => [
                'expect' => ['.htaccess'],
                'forbid' => ['nginx.conf', 'Caddyfile', 'worker.php'],
            ],
            InitNginx::class => [
                'expect' => ['nginx.conf'],
                'forbid' => ['.htaccess', 'Caddyfile', 'worker.php'],
            ],
            InitFrankenPHP::class => [
                'expect' => ['Caddyfile', 'worker.php'],
                'forbid' => ['.htaccess', 'nginx.conf'],
            ],
            InitSwoole::class => [
                'expect' => ['index.php'],
                'forbid' => ['.htaccess', 'nginx.conf', 'Caddyfile', 'worker.php'],
            ],
        ];
        foreach ($cases as $class => $spec) {
            $init = $this->bootInit($class);
            ob_start();
            (new ReflectionClass($init))->getMethod('copyWebserverSpecificFiles')->invoke($init);
            ob_end_clean();

            foreach ($spec['expect'] as $file) {
                $this->assertFileExists($this->root . '/' . $file, "{$class} should copy {$file}");
            }
            foreach ($spec['forbid'] as $file) {
                $this->assertFileDoesNotExist($this->root . '/' . $file, "{$class} must not copy {$file}");
            }
            $this->removeTree($this->root);
            mkdir($this->root, 0777, true);
        }
    }

    public function testOpenSwooleEntryIncompatibleWithApache(): void
    {
        file_put_contents(
            $this->root . '/index.php',
            "<?php\nuse Gemvc\\Core\\OpenSwooleServer;\n\$server = new OpenSwooleServer();\n"
        );
        $init = $this->bootInit(InitApache::class);
        try {
            (new ReflectionClass($init))->getMethod('assertRuntimeEntryCompatibility')->invoke($init);
            $this->fail('Expected incompatible entry failure');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('Incompatible index.php', $e->getMessage());
            $this->assertStringContainsString('OpenSwooleServer', $e->getMessage());
        }
    }

    public function testClassicEntryIncompatibleWithOpenSwoole(): void
    {
        file_put_contents(
            $this->root . '/index.php',
            "<?php\nuse Gemvc\\Http\\StandardHttpRequest;\nuse Gemvc\\Core\\Bootstrap;\n"
        );
        // Avoid InitSwoole construction (F-23); use Apache instance then override type via subclassing reflection on method.
        $init = new class(['--non-interactive']) extends InitApache {
            protected function getWebserverType(): string
            {
                return 'OpenSwoole';
            }
        };
        $ref = new ReflectionClass($init);
        ob_start();
        $ref->getMethod('initializeProject')->invoke($init);
        ob_end_clean();
        $ref->getProperty('basePath')->setValue($init, $this->root);
        $ref->getProperty('packagePath')->setValue($init, dirname(__DIR__, 3));
        $ref->getProperty('initFiles')->setValue(
            $init,
            new InitFileOperations(
                true,
                static function (string $m): void {},
                static function (string $m): void {},
                $this->root,
            )
        );
        try {
            $ref->getMethod('assertRuntimeEntryCompatibility')->invoke($init);
            $this->fail('Expected incompatible entry failure');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('Incompatible index.php for OpenSwoole', $e->getMessage());
        }
    }

    public function testOptionalFilePreservationDoesNotFail(): void
    {
        file_put_contents($this->root . '/.gitignore', "custom-ignore\n");
        $init = $this->bootInit(InitApache::class);
        $src = dirname(__DIR__, 3) . '/src/startup/apache/.gitignore';
        if (!is_file($src)) {
            $this->markTestSkipped('Apache .gitignore template missing');
        }
        ob_start();
        (new ReflectionClass($init))->getMethod('copyScaffoldFile')->invoke(
            $init,
            $src,
            $this->root . '/.gitignore',
            '.gitignore',
            false
        );
        ob_end_clean();
        $this->assertSame("custom-ignore\n", (string) file_get_contents($this->root . '/.gitignore'));
    }

    public function testReadmePreservedNonInteractive(): void
    {
        // Self-contained fixture: production copyReadmeToRoot() resolves PROJECT_README.md
        // via packagePath (third candidate). Do not depend on a workspace PROJECT_README.md.
        $fixtureLibrary = $this->root . '/fixture-library';
        mkdir($fixtureLibrary, 0777, true);
        file_put_contents(
            $fixtureLibrary . '/PROJECT_README.md',
            "Framework README template — must not overwrite customizations\n"
        );
        file_put_contents($this->root . '/README.md', "My app docs\n");

        $init = $this->bootInit(InitApache::class);
        $ref = new ReflectionClass($init);
        $ref->getProperty('packagePath')->setValue($init, $fixtureLibrary);

        ob_start();
        $ref->getMethod('copyReadmeToRoot')->invoke($init);
        ob_end_clean();

        $this->assertSame("My app docs\n", (string) file_get_contents($this->root . '/README.md'));
        $this->assertSame(
            "Framework README template — must not overwrite customizations\n",
            (string) file_get_contents($fixtureLibrary . '/PROJECT_README.md')
        );
    }

    public function testTemplatesPreservedNonInteractive(): void
    {
        $templates = dirname(__DIR__, 3) . '/src/CLI/templates';
        if (!is_dir($templates)) {
            $this->markTestSkipped('templates directory missing');
        }
        mkdir($this->root . '/templates/view', 0777, true);
        file_put_contents($this->root . '/templates/view/landing.html', 'CUSTOM');
        $init = $this->bootInit(InitApache::class);
        ob_start();
        (new ReflectionClass($init))->getMethod('copyTemplatesFolder')->invoke($init);
        ob_end_clean();
        $this->assertSame('CUSTOM', (string) file_get_contents($this->root . '/templates/view/landing.html'));
    }

    public function testExplicitDatabaseDriverConflictFails(): void
    {
        file_put_contents($this->root . '/.env', "DB_DRIVER=\"pgsql\"\nDB_PASSWORD=\"keep\"\n");
        $init = $this->bootInit(InitApache::class);
        $ref = new ReflectionClass($init);
        $ref->getProperty('databaseDriver')->setValue($init, 'mysql');
        $ref->getProperty('databaseDriverExplicit')->setValue($init, true);
        try {
            $ref->getMethod('assertPreservedEnvCompatibleWithExplicitDriver')->invoke(
                $init,
                $this->root . '/.env'
            );
            $this->fail('Expected driver conflict');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('conflicts with preserved .env driver', $e->getMessage());
            $this->assertStringNotContainsString('keep', $e->getMessage());
        }
        $this->assertSame("DB_DRIVER=\"pgsql\"\nDB_PASSWORD=\"keep\"\n", (string) file_get_contents($this->root . '/.env'));
    }

    public function testEnvPreservedWithoutExplicitDriverConflict(): void
    {
        file_put_contents($this->root . '/.env', "DB_DRIVER=\"mysql\"\nDB_PASSWORD=\"keep\"\n");
        $init = $this->bootInit(InitApache::class);
        $ref = new ReflectionClass($init);
        $ref->getProperty('databaseDriver')->setValue($init, 'mysql');
        $ref->getProperty('databaseDriverExplicit')->setValue($init, false);
        ob_start();
        $ref->getMethod('assertPreservedEnvCompatibleWithExplicitDriver')->invoke($init, $this->root . '/.env');
        ob_end_clean();
        $this->assertSame("DB_DRIVER=\"mysql\"\nDB_PASSWORD=\"keep\"\n", (string) file_get_contents($this->root . '/.env'));
    }

    public function testEffectiveDriverTakenFromPreservedEnv(): void
    {
        file_put_contents($this->root . '/.env', "DB_DRIVER=\"pgsql\"\nDB_PASSWORD=\"keep\"\n");
        $init = $this->bootInit(InitApache::class);
        $ref = new ReflectionClass($init);
        $ref->getProperty('databaseDriver')->setValue($init, 'mysql');
        $ref->getProperty('databaseDriverExplicit')->setValue($init, false);
        ob_start();
        $ref->getMethod('reconcileExistingEnvConfiguration')->invoke($init);
        $ref->getMethod('createEnvFile')->invoke($init);
        ob_end_clean();
        $this->assertSame('postgres', $ref->getProperty('databaseDriver')->getValue($init));
        $this->assertSame("DB_DRIVER=\"pgsql\"\nDB_PASSWORD=\"keep\"\n", (string) file_get_contents($this->root . '/.env'));
    }

    public function testExplicitDriverWithUnknownPreservedDriverFails(): void
    {
        file_put_contents($this->root . '/.env', "DB_DRIVER=\"oracle\"\nDB_PASSWORD=\"keep\"\n");
        $init = $this->bootInit(InitApache::class);
        $ref = new ReflectionClass($init);
        $ref->getProperty('databaseDriver')->setValue($init, 'mysql');
        $ref->getProperty('databaseDriverExplicit')->setValue($init, true);
        try {
            $ref->getMethod('reconcilePreservedEnv')->invoke($init, $this->root . '/.env');
            $this->fail('Expected unresolved explicit driver failure');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('no readable/known DB_DRIVER', $e->getMessage());
            $this->assertStringNotContainsString('keep', $e->getMessage());
        }
        $this->assertSame("DB_DRIVER=\"oracle\"\nDB_PASSWORD=\"keep\"\n", (string) file_get_contents($this->root . '/.env'));
    }

    public function testMissingIndexPhpFailsRequiredArtifactCheck(): void
    {
        $init = $this->bootInit(InitApache::class);
        try {
            (new ReflectionClass($init))->getMethod('assertRuntimeEntryCompatibility')->invoke($init);
            $this->fail('Expected missing index.php failure');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('Required artifact index.php', $e->getMessage());
        }
    }

    public function testEmptyIndexPhpFailsRequiredArtifactCheck(): void
    {
        file_put_contents($this->root . '/index.php', '');
        $init = $this->bootInit(InitApache::class);
        try {
            (new ReflectionClass($init))->getMethod('assertRuntimeEntryCompatibility')->invoke($init);
            $this->fail('Expected empty index.php failure');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('Required artifact index.php', $e->getMessage());
        }
    }

    public function testMissingRequiredScaffoldSourceWithoutDestinationFails(): void
    {
        $init = $this->bootInit(InitApache::class);
        try {
            (new ReflectionClass($init))->getMethod('copyScaffoldFile')->invoke(
                $init,
                $this->root . '/missing-source-index.php',
                $this->root . '/index.php',
                'index.php',
                true
            );
            $this->fail('Expected missing mandatory source failure');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('Mandatory scaffold source missing', $e->getMessage());
        }
        $this->assertFileDoesNotExist($this->root . '/index.php');
    }

    public function testStructurallyInvalidRequireFails(): void
    {
        file_put_contents($this->root . '/composer.json', json_encode([
            'name' => 'acme/app',
            'require' => 'gemvc/library',
        ]));
        $init = $this->bootInit(InitApache::class);
        $this->expectOutputRegex('/Configuring PSR-4/');
        try {
            (new ReflectionClass($init))->getMethod('setupPsr4Autoload')->invoke($init);
            $this->fail('Expected RuntimeException');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('require', $e->getMessage());
        }
    }

    public function testAtomicWriteFailureLeavesOriginalIntact(): void
    {
        $ops = new InitFileOperations(
            true,
            static function (string $m): void {},
            static function (string $m): void {},
        );
        $path = $this->root . '/keep.txt';
        file_put_contents($path, 'original');
        $dirAsFile = $this->root . '/not-a-file';
        mkdir($dirAsFile, 0777);
        $this->assertFalse($ops->atomicWrite($dirAsFile, 'x'));
        $this->assertSame('original', (string) file_get_contents($path));
        $this->assertDirectoryExists($dirAsFile);
    }

    public function testDispatcherNonZeroOnIncompatibleRuntimeEntry(): void
    {
        $libraryRoot = dirname(__DIR__, 3);
        $autoload = $libraryRoot . '/vendor/autoload.php';
        $project = $this->root . '/proj';
        mkdir($project);
        file_put_contents(
            $project . '/index.php',
            "<?php\nuse Gemvc\\Core\\OpenSwooleServer;\n"
        );
        file_put_contents($project . '/.env', "DB_PASSWORD=\"secret\"\n");
        $script = <<<PHP
<?php
require {$this->export($autoload)};
\$root = {$this->export($project)};
ob_start();
\$init = new Gemvc\\CLI\\Commands\\InitApache(['--non-interactive']);
\$ref = new ReflectionClass(\$init);
\$ref->getMethod('initializeProject')->invoke(\$init);
ob_end_clean();
\$ref->getProperty('basePath')->setValue(\$init, \$root);
try {
    \$ref->getMethod('assertRuntimeEntryCompatibility')->invoke(\$init);
    fwrite(STDOUT, "UNEXPECTED_SUCCESS\\n");
    exit(0);
} catch (Throwable \$e) {
    fwrite(STDOUT, \$e->getMessage() . "\\n");
    exit(1);
}
PHP;
        $tmp = tempnam(sys_get_temp_dir(), 'p2req_');
        file_put_contents($tmp, $script);
        $proc = proc_open(
            [PHP_BINARY, $tmp],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            $libraryRoot
        );
        self::assertIsResource($proc);
        fclose($pipes[0]);
        $stdout = stream_get_contents($pipes[1]) ?: '';
        $stderr = stream_get_contents($pipes[2]) ?: '';
        fclose($pipes[1]);
        fclose($pipes[2]);
        $code = proc_close($proc);
        @unlink($tmp);

        $this->assertSame(1, $code, $stdout . "\n" . $stderr);
        $this->assertStringContainsString('Incompatible index.php', $stdout);
        $this->assertStringNotContainsString('secret', $stdout . $stderr);
    }

    private function export(string $value): string
    {
        return var_export($value, true);
    }

    public function testMalformedComposerJsonFailsWithoutReplacement(): void
    {
        $raw = '{broken';
        file_put_contents($this->root . '/composer.json', $raw);
        $init = $this->bootInit(InitNginx::class);

        $this->expectOutputRegex('/Configuring PSR-4/');
        try {
            (new ReflectionClass($init))->getMethod('setupPsr4Autoload')->invoke($init);
            $this->fail('Expected RuntimeException');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('malformed', $e->getMessage());
        }

        $this->assertSame($raw, (string) file_get_contents($this->root . '/composer.json'));
    }

    public function testCreateEnvFilePreservesExistingAndReportsSkipped(): void
    {
        file_put_contents($this->root . '/.env', "DB_DRIVER=\"mysql\"\nDB_PASSWORD=\"keep-me\"\nAPP_ENV=\"production\"\n");
        $init = $this->bootInit(InitApache::class);
        $ref = new ReflectionClass($init);
        $ref->getProperty('databaseDriver')->setValue($init, 'mysql');
        $ref->getProperty('databaseDriverExplicit')->setValue($init, false);

        ob_start();
        $ref->getMethod('createEnvFile')->invoke($init);
        $out = (string) ob_get_clean();

        $this->assertStringContainsString('preserved', strtolower($out));
        $this->assertStringNotContainsString('Environment file created', $out);
        $this->assertStringNotContainsString('keep-me', $out);
        $this->assertSame(
            "DB_DRIVER=\"mysql\"\nDB_PASSWORD=\"keep-me\"\nAPP_ENV=\"production\"\n",
            (string) file_get_contents($this->root . '/.env')
        );
    }

    public function testNonInteractiveCopyPreservesUserModifiedIndex(): void
    {
        $ops = new InitFileOperations(
            true,
            static function (string $m): void {},
            static function (string $m): void {},
        );
        $dest = $this->root . '/app/api/Index.php';
        mkdir(dirname($dest), 0777, true);
        file_put_contents($dest, '<?php // user');
        $src = $this->root . '/src-Index.php';
        file_put_contents($src, '<?php // framework');

        $this->assertSame(InitFileOperations::SKIPPED, $ops->copyFile($src, $dest, 'appIndex.php'));
        $this->assertSame('<?php // user', (string) file_get_contents($dest));
    }

    public function testApacheNginxFrankenphpDoNotListComposerJsonInCopy(): void
    {
        foreach ([InitApache::class, InitNginx::class, InitFrankenPHP::class] as $class) {
            $src = (string) file_get_contents((new ReflectionClass($class))->getFileName() ?: '');
            $this->assertDoesNotMatchRegularExpression(
                "/filesToCopy\s*=\s*\[[^\]]*['\"]composer\.json['\"]/s",
                $src,
                $class . ' must not copy composer.json template'
            );
        }
    }

    public function testF23OpenSwooleConstructorHasNoComposerSideEffects(): void
    {
        $src = (string) file_get_contents((new ReflectionClass(InitSwoole::class))->getFileName() ?: '');
        $this->assertStringNotContainsString('installSwooleDependencies', $src);
        $this->assertStringContainsString('function assertRuntimePrerequisites', $src);
        $this->assertStringContainsString('installPackage(', $src);

        $reachable = $this->sourcesReachableFromConstructor(InitSwoole::class);
        $this->assertNotEmpty($reachable);
        foreach ($reachable as $methodSource) {
            $this->assertFalse(
                $this->sourceHasConstructorComposerSideEffect($methodSource),
                'F-23: constructor reachability must not include Composer installation'
            );
        }

        $spy = new class extends InitSwoole {
            public int $installCalls = 0;
            public int $prerequisiteCalls = 0;

            protected function installPackage(string $packageName): bool
            {
                $this->installCalls++;

                return false;
            }

            protected function assertRuntimePrerequisites(): void
            {
                $this->prerequisiteCalls++;
            }
        };
        $this->assertSame(0, $spy->installCalls);
        $this->assertSame(0, $spy->prerequisiteCalls);
        $this->assertSame('swoole', (new ReflectionClass($spy))->getProperty('packageName')->getValue($spy));
    }

    public function testF23DetectorFlagsConstructorComposerSideEffects(): void
    {
        $direct = <<<'PHP'
public function __construct(array $args = [], array $options = [])
{
    parent::__construct($args, $options);
    $this->installPackage('gemvc/connection-openswoole:^2.0');
}
PHP;
        $indirect = <<<'PHP'
public function __construct(array $args = [], array $options = [])
{
    parent::__construct($args, $options);
    $this->assertRuntimePrerequisites();
}
PHP;
        $this->assertTrue($this->sourceHasConstructorComposerSideEffect($direct));
        $this->assertTrue($this->sourceHasConstructorComposerSideEffect($indirect));
        $this->assertFalse($this->sourceHasConstructorComposerSideEffect($this->methodSource(InitSwoole::class, '__construct')));
    }

    public function testMissingComposerJsonCreatesMinimalManifest(): void
    {
        $init = $this->bootInit(InitFrankenPHP::class);
        ob_start();
        (new ReflectionClass($init))->getMethod('setupPsr4Autoload')->invoke($init);
        ob_get_clean();

        $after = json_decode((string) file_get_contents($this->root . '/composer.json'), true);
        $this->assertSame('app/gemvc-project', $after['name']);
        $this->assertSame('^5.0', $after['require']['gemvc/library']);
        $this->assertSame('app/api/', $after['autoload']['psr-4']['App\\Api\\']);
    }

    public function testBannerDoesNotClaimOverwriteInNonInteractiveMode(): void
    {
        ob_start();
        $init = new InitApache(['--non-interactive']);
        (new ReflectionClass($init))->getMethod('initializeProject')->invoke($init);
        $out = (string) ob_get_clean();
        $this->assertStringContainsString('preserved', strtolower($out));
        $this->assertStringNotContainsString('overwrite files', strtolower($out));
    }

    /**
     * @param class-string $initClass
     */
    private function bootInit(string $initClass): object
    {
        ob_start();
        $init = new $initClass(['--non-interactive']);
        $ref = new ReflectionClass($init);
        $ref->getMethod('initializeProject')->invoke($init);
        ob_end_clean();
        $ref->getProperty('basePath')->setValue($init, $this->root);
        $libraryRoot = dirname(__DIR__, 3);
        $ref->getProperty('packagePath')->setValue($init, $libraryRoot);
        $ref->getProperty('initFiles')->setValue(
            $init,
            new InitFileOperations(
                true,
                static function (string $m): void {},
                static function (string $m): void {},
                $this->root,
            )
        );
        return $init;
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

    /**
     * @return list<string>
     */
    private function sourcesReachableFromConstructor(string $class): array
    {
        $seen = [];
        $pending = [[$class, '__construct']];
        $sources = [];
        while ($pending !== []) {
            [$currentClass, $method] = array_shift($pending);
            $reflection = new ReflectionClass($currentClass);
            if (!$reflection->hasMethod($method)) {
                continue;
            }
            $reflectionMethod = $reflection->getMethod($method);
            $declaring = $reflectionMethod->getDeclaringClass()->getName();
            $key = $declaring . '::' . $method;
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $source = $this->methodSource($declaring, $method);
            $sources[] = $source;
            if (preg_match_all('/\$this->([A-Za-z_][A-Za-z0-9_]*)\s*\(/', $source, $matches) > 0) {
                foreach ($matches[1] as $called) {
                    $owner = $this->declaringClassFor($declaring, $called);
                    if ($owner !== null) {
                        $pending[] = [$owner, $called];
                    }
                }
            }
            if (preg_match('/parent::__construct\s*\(/', $source) === 1) {
                $parent = (new ReflectionClass($declaring))->getParentClass();
                if ($parent instanceof ReflectionClass && $parent->hasMethod('__construct')) {
                    $pending[] = [$parent->getName(), '__construct'];
                }
            }
        }

        return $sources;
    }

    private function declaringClassFor(string $class, string $method): ?string
    {
        $reflection = new ReflectionClass($class);
        if (!$reflection->hasMethod($method)) {
            return null;
        }

        return $reflection->getMethod($method)->getDeclaringClass()->getName();
    }

    private function methodSource(string $class, string $method): string
    {
        $reflectionMethod = (new ReflectionClass($class))->getMethod($method);
        $file = $reflectionMethod->getFileName();
        $start = $reflectionMethod->getStartLine();
        $end = $reflectionMethod->getEndLine();
        if ($file === false || $start === false || $end === false) {
            return '';
        }
        $lines = file($file);
        if ($lines === false) {
            return '';
        }

        return implode('', array_slice($lines, $start - 1, $end - $start + 1));
    }

    private function sourceHasConstructorComposerSideEffect(string $source): bool
    {
        return preg_match(
            '/installPackage\s*\(|assertRuntimePrerequisites\s*\(|assertComposerAvailable\s*\(|installSwooleDependencies\s*\(/',
            $source
        ) === 1;
    }
}
