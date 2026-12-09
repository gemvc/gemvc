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
 * Phase 4 scaffold integrity (F-09 layout / startup guidance).
 */
final class InitPhase4RuntimeIntegrityTest extends TestCase
{
    private string $root = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = sys_get_temp_dir() . '/gemvc_phase4_' . uniqid('', true);
        mkdir($this->root, 0777, true);
    }

    protected function tearDown(): void
    {
        $this->removeTree($this->root);
        parent::tearDown();
    }

    /** @return array<string, array{0: class-string}> */
    public static function classicRuntimeProvider(): array
    {
        return [
            'apache' => [InitApache::class],
            'nginx' => [InitNginx::class],
            'frankenphp' => [InitFrankenPHP::class],
        ];
    }

    /** @return array<string, array{0: class-string}> */
    public static function allRuntimeProvider(): array
    {
        return [
            'apache' => [InitApache::class],
            'nginx' => [InitNginx::class],
            'frankenphp' => [InitFrankenPHP::class],
            'swoole' => [InitSwoole::class],
        ];
    }

    #[DataProvider('classicRuntimeProvider')]
    public function testDoesNotCreateEmptyPublicDirectory(string $initClass): void
    {
        $init = $this->bootInit($initClass);
        $ref = new ReflectionClass($init);
        ob_start();
        $ref->getMethod('setupProjectStructure')->invoke($init);
        $ref->getMethod('copyWebserverSpecificFiles')->invoke($init);
        ob_end_clean();

        $this->assertDirectoryDoesNotExist($this->root . '/public');
        $this->assertFileExists($this->root . '/index.php');
    }

    public function testExistingPublicAssetsArePreservedAndNotDeleted(): void
    {
        mkdir($this->root . '/public/assets', 0777, true);
        file_put_contents($this->root . '/public/assets/app.css', 'body{color:red}');
        $before = (string) file_get_contents($this->root . '/public/assets/app.css');

        $init = $this->bootInit(InitApache::class);
        $ref = new ReflectionClass($init);
        ob_start();
        $ref->getMethod('setupProjectStructure')->invoke($init);
        $ref->getMethod('copyWebserverSpecificFiles')->invoke($init);
        ob_end_clean();

        $this->assertFileExists($this->root . '/public/assets/app.css');
        $this->assertSame($before, (string) file_get_contents($this->root . '/public/assets/app.css'));
        $this->assertFileExists($this->root . '/index.php');
        $this->assertFileDoesNotExist($this->root . '/public/index.php');
    }

    #[DataProvider('allRuntimeProvider')]
    public function testRootEntrypointLocations(string $initClass): void
    {
        $init = $this->bootInit($initClass);
        $ref = new ReflectionClass($init);
        ob_start();
        $ref->getMethod('copyWebserverSpecificFiles')->invoke($init);
        ob_end_clean();

        $this->assertFileExists($this->root . '/index.php');
        $this->assertFileDoesNotExist($this->root . '/public/index.php');

        if ($initClass === InitFrankenPHP::class) {
            $this->assertFileExists($this->root . '/worker.php');
            $this->assertFileExists($this->root . '/Caddyfile');
            $this->assertFileExists($this->root . '/Caddyfile.worker');
        }
    }

    public function testApacheStartCommandIsNotPhpBuiltInServer(): void
    {
        $init = new InitApache(['--non-interactive']);
        $cmd = (new ReflectionClass($init))->getMethod('getStartCommand')->invoke($init);
        $this->assertIsString($cmd);
        $this->assertStringNotContainsString('php -S', $cmd);
        $this->assertStringNotContainsString('-t public', $cmd);
        $this->assertStringNotContainsString('-t .', $cmd);
    }

    public function testNginxStartCommandIsNotPhpBuiltInServer(): void
    {
        $init = new InitNginx(['--non-interactive']);
        $cmd = (new ReflectionClass($init))->getMethod('getStartCommand')->invoke($init);
        $this->assertIsString($cmd);
        $this->assertStringNotContainsString('php -S', $cmd);
        $this->assertStringNotContainsString('-t public', $cmd);
    }

    public function testFrankenPHPClassicStartCommandAndWorkerDocumented(): void
    {
        $init = new InitFrankenPHP(['--non-interactive']);
        $ref = new ReflectionClass($init);
        $cmd = $ref->getMethod('getStartCommand')->invoke($init);
        $this->assertSame('frankenphp run --config Caddyfile', $cmd);
        $extra = $ref->getMethod('getAdditionalInstructions')->invoke($init);
        $joined = implode("\n", $extra);
        $this->assertStringContainsString('frankenphp run --config Caddyfile.worker', $joined);
        $this->assertStringContainsString('worker.php', $joined);
        $this->assertStringContainsString('not create it', $joined);
        $this->assertStringContainsString('root * .', $joined);
    }

    public function testApacheInstructionsDescribeProjectRootNotPublicDocroot(): void
    {
        $init = new InitApache(['--non-interactive']);
        $extra = (new ReflectionClass($init))->getMethod('getAdditionalInstructions')->invoke($init);
        $joined = implode("\n", $extra);
        $this->assertStringContainsString('NOT public/', $joined);
        $this->assertStringNotContainsString('public/index.php', $joined);
        $this->assertStringContainsString('php -S', $joined); // warning against it
        $this->assertStringContainsString('Do not serve', $joined);
    }

    public function testCustomizedHtaccessIsPreserved(): void
    {
        $custom = "# custom deny rules\nRequire all denied\n";
        file_put_contents($this->root . '/.htaccess', $custom);
        $init = $this->bootInit(InitApache::class);
        ob_start();
        (new ReflectionClass($init))->getMethod('copyWebserverSpecificFiles')->invoke($init);
        ob_end_clean();
        $this->assertSame($custom, (string) file_get_contents($this->root . '/.htaccess'));
    }

    public function testCustomizedNginxConfIsPreserved(): void
    {
        $custom = "server { listen 8080; # custom }\n";
        file_put_contents($this->root . '/nginx.conf', $custom);
        $init = $this->bootInit(InitNginx::class);
        ob_start();
        (new ReflectionClass($init))->getMethod('copyWebserverSpecificFiles')->invoke($init);
        ob_end_clean();
        $this->assertSame($custom, (string) file_get_contents($this->root . '/nginx.conf'));
    }

    public function testCustomizedCaddyfilesArePreserved(): void
    {
        file_put_contents($this->root . '/Caddyfile', "# custom classic\n");
        file_put_contents($this->root . '/Caddyfile.worker', "# custom worker\n");
        $init = $this->bootInit(InitFrankenPHP::class);
        ob_start();
        (new ReflectionClass($init))->getMethod('copyWebserverSpecificFiles')->invoke($init);
        ob_end_clean();
        $this->assertSame("# custom classic\n", (string) file_get_contents($this->root . '/Caddyfile'));
        $this->assertSame("# custom worker\n", (string) file_get_contents($this->root . '/Caddyfile.worker'));
    }

    /**
     * @param class-string $class
     */
    private function bootInit(string $class): object
    {
        /** @var InitApache|InitNginx|InitFrankenPHP|InitSwoole $init */
        $init = new $class(['--non-interactive']);
        $ref = new ReflectionClass($init);
        ob_start();
        $ref->getMethod('initializeProject')->invoke($init);
        ob_end_clean();
        $ref->getProperty('basePath')->setValue($init, $this->root);
        $ref->getProperty('initFiles')->setValue(
            $init,
            new InitFileOperations(
                true,
                static function (string $m): void {},
                static function (string $m): void {},
                $this->root,
            )
        );
        $library = dirname(__DIR__, 3);
        $ref->getProperty('packagePath')->setValue($init, $library);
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
            if ($file->isDir()) {
                @rmdir($path);
            } else {
                @unlink($path);
            }
        }
        @rmdir($dir);
    }
}
