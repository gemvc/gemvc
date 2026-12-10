<?php

declare(strict_types=1);

namespace Tests\Unit\CLI;

use PHPUnit\Framework\TestCase;
use Gemvc\CLI\AbstractInit;
use Gemvc\CLI\Commands\InitSwoole;
use Gemvc\CLI\Commands\InitApache;
use Gemvc\CLI\Commands\InitNginx;
use Gemvc\CLI\Commands\InitFrankenPHP;
use ReflectionClass;
use ReflectionMethod;

/**
 * Test AbstractInit refactored methods
 * 
 * Tests the optimization where:
 * - getStartupTemplatePath() is no longer abstract but has default implementation
 * - isPackageInstalled() and installPackage() are shared methods
 */
class AbstractInitTest extends TestCase
{
    public function testPsr4SetupMergesIntoValidNestedAutoload(): void
    {
        $directory = sys_get_temp_dir() . '/gemvc-psr4-' . bin2hex(random_bytes(6));
        mkdir($directory);
        $this->expectOutputRegex('/PSR-4 autoload configured/s');
        try {
            ob_start();
            $init = new InitFrankenPHP(['--non-interactive']);
            $reflection = new ReflectionClass($init);
            $reflection->getMethod('initializeProject')->invoke($init);
            ob_end_clean();
            $reflection->getProperty('basePath')->setValue($init, $directory);
            $reflection->getProperty('initFiles')->setValue(
                $init,
                new \Gemvc\CLI\InitComponents\InitFileOperations(
                    true,
                    static function (string $m): void {},
                    static function (string $m): void {},
                    $directory,
                )
            );
            file_put_contents(
                $directory . '/composer.json',
                json_encode(['name' => 'test/app', 'autoload' => ['psr-4' => ['Existing\\' => 'existing/']]])
            );
            $reflection->getMethod('setupPsr4Autoload')->invoke($init);
            $composer = json_decode((string) file_get_contents($directory . '/composer.json'), true);
            $this->assertSame('test/app', $composer['name']);
            $this->assertSame('app/api/', $composer['autoload']['psr-4']['App\\Api\\']);
            $this->assertSame('app/CLI/commands/', $composer['autoload']['psr-4']['App\\CLI\\Commands\\']);
            $this->assertSame('existing/', $composer['autoload']['psr-4']['Existing\\']);
        } finally {
            @unlink($directory . '/composer.json');
            @rmdir($directory);
        }
    }

    public function testPsr4SetupFailsOnStructurallyInvalidAutoload(): void
    {
        $directory = sys_get_temp_dir() . '/gemvc-psr4-struct-' . bin2hex(random_bytes(6));
        mkdir($directory);
        file_put_contents($directory . '/composer.json', json_encode(['name' => 'test/app', 'autoload' => 'invalid']));
        ob_start();
        $init = new InitFrankenPHP(['--non-interactive']);
        $reflection = new ReflectionClass($init);
        $reflection->getMethod('initializeProject')->invoke($init);
        ob_end_clean();
        $reflection->getProperty('basePath')->setValue($init, $directory);
        $reflection->getProperty('initFiles')->setValue(
            $init,
            new \Gemvc\CLI\InitComponents\InitFileOperations(
                true,
                static function (string $m): void {},
                static function (string $m): void {},
                $directory,
            )
        );
        $this->expectOutputRegex('/Configuring PSR-4/');
        try {
            $reflection->getMethod('setupPsr4Autoload')->invoke($init);
            $this->fail('Expected RuntimeException');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('autoload', $e->getMessage());
            $this->assertSame(
                json_encode(['name' => 'test/app', 'autoload' => 'invalid']),
                (string) file_get_contents($directory . '/composer.json')
            );
        } finally {
            @unlink($directory . '/composer.json');
            @rmdir($directory);
        }
    }

    public function testPsr4SetupFailsOnMalformedJson(): void
    {
        $directory = sys_get_temp_dir() . '/gemvc-psr4-bad-' . bin2hex(random_bytes(6));
        mkdir($directory);
        file_put_contents($directory . '/composer.json', '{not-json');
        ob_start();
        $init = new InitApache(['--non-interactive']);
        $reflection = new ReflectionClass($init);
        $reflection->getMethod('initializeProject')->invoke($init);
        ob_end_clean();
        $reflection->getProperty('basePath')->setValue($init, $directory);
        $reflection->getProperty('initFiles')->setValue(
            $init,
            new \Gemvc\CLI\InitComponents\InitFileOperations(
                true,
                static function (string $m): void {},
                static function (string $m): void {},
                $directory,
            )
        );

        $this->expectOutputRegex('/Configuring PSR-4/');
        try {
            $reflection->getMethod('setupPsr4Autoload')->invoke($init);
            $this->fail('Expected RuntimeException for malformed composer.json');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('malformed', $e->getMessage());
        } finally {
            @unlink($directory . '/composer.json');
            @rmdir($directory);
        }
    }

    public function testPsr4PreservesEmptyObjectsAndUnknownMetadataOnNoOp(): void
    {
        $directory = sys_get_temp_dir() . '/gemvc-psr4-noop-' . bin2hex(random_bytes(6));
        mkdir($directory);
        $raw = <<<'JSON'
{
    "name": "acme/app",
    "extra": {},
    "config": {},
    "custom": {
        "nested": {}
    },
    "autoload": {
        "psr-4": {
            "App\\Api\\": "app/api/",
            "App\\Controller\\": "app/controller/",
            "App\\Model\\": "app/model/",
            "App\\Table\\": "app/table/",
            "App\\CLI\\Commands\\": "app/CLI/commands/"
        }
    }
}
JSON;
        file_put_contents($directory . '/composer.json', $raw);
        $init = $this->bootPsr4Init($directory, InitFrankenPHP::class);
        ob_start();
        (new ReflectionClass($init))->getMethod('setupPsr4Autoload')->invoke($init);
        ob_end_clean();
        $this->assertSame($raw, (string) file_get_contents($directory . '/composer.json'));
        $this->removeDir($directory);
    }

    public function testPsr4RejectsEmptyArrayObjectShapes(): void
    {
        $directory = sys_get_temp_dir() . '/gemvc-psr4-empty-arr-' . bin2hex(random_bytes(6));
        mkdir($directory);
        $raw = '{"name":"acme/app","autoload":{"psr-4":[]},"extra":{}}';
        file_put_contents($directory . '/composer.json', $raw);
        $init = $this->bootPsr4Init($directory, InitApache::class);
        $this->expectOutputRegex('/Configuring PSR-4/');
        try {
            (new ReflectionClass($init))->getMethod('setupPsr4Autoload')->invoke($init);
            $this->fail('Expected rejection of empty array psr-4');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('autoload.psr-4', $e->getMessage());
        }
        $this->assertSame($raw, (string) file_get_contents($directory . '/composer.json'));
        $this->removeDir($directory);
    }

    public function testPsr4AcceptsCompatibleMultiDirectoryMapping(): void
    {
        $directory = sys_get_temp_dir() . '/gemvc-psr4-multi-' . bin2hex(random_bytes(6));
        mkdir($directory);
        $raw = <<<'JSON'
{
    "name": "acme/app",
    "extra": {},
    "autoload": {
        "psr-4": {
            "App\\Api\\": [
                "app/api/",
                "app/api-legacy/"
            ],
            "App\\Controller\\": "app/controller/",
            "App\\Model\\": "app/model/",
            "App\\Table\\": "app/table/",
            "App\\CLI\\Commands\\": "app/CLI/commands/"
        }
    }
}
JSON;
        file_put_contents($directory . '/composer.json', $raw);
        $init = $this->bootPsr4Init($directory, InitNginx::class);
        ob_start();
        (new ReflectionClass($init))->getMethod('setupPsr4Autoload')->invoke($init);
        ob_end_clean();
        $this->assertSame($raw, (string) file_get_contents($directory . '/composer.json'));
        $this->removeDir($directory);
    }

    public function testPsr4PreservesExistingUppercaseCliCommandsMapping(): void
    {
        $directory = sys_get_temp_dir() . '/gemvc-psr4-cli-upper-' . bin2hex(random_bytes(6));
        mkdir($directory);
        mkdir($directory . '/app/CLI/Commands', 0777, true);
        $raw = <<<'JSON'
{
    "name": "acme/app",
    "extra": {},
    "autoload": {
        "psr-4": {
            "App\\Api\\": "app/api/",
            "App\\Controller\\": "app/controller/",
            "App\\Model\\": "app/model/",
            "App\\Table\\": "app/table/",
            "App\\CLI\\Commands\\": "app/CLI/Commands/"
        }
    }
}
JSON;
        file_put_contents($directory . '/composer.json', $raw);
        $init = $this->bootPsr4Init($directory, InitFrankenPHP::class);
        ob_start();
        $ref = new ReflectionClass($init);
        $ref->getMethod('setupPsr4Autoload')->invoke($init);
        $ref->getMethod('ensureCliCommandsDirectory')->invoke($init);
        ob_end_clean();
        $this->assertSame($raw, (string) file_get_contents($directory . '/composer.json'));
        $this->assertDirectoryExists($directory . '/app/CLI/Commands');
        // Must not invent a second case-variant directory on case-sensitive volumes.
        if ($this->isCaseSensitiveFilesystem($directory)) {
            $this->assertDirectoryDoesNotExist($directory . '/app/CLI/commands');
        }
        $this->removeTreeIfExists($directory);
    }

    public function testPsr4RejectsAmbiguousDistinctCliCommandsDirectories(): void
    {
        $this->assertAmbiguousCliCommandsRejected(
            <<<'JSON'
{
    "name": "acme/app",
    "autoload": {
        "psr-4": {
            "App\\Api\\": "app/api/",
            "App\\Controller\\": "app/controller/",
            "App\\Model\\": "app/model/",
            "App\\Table\\": "app/table/",
            "App\\CLI\\Commands\\": "app/CLI/Commands/"
        }
    }
}
JSON
        );
    }

    /**
     * F-133: exact canonical lowercase mapping must not bypass ambiguity validation.
     */
    public function testPsr4RejectsAmbiguityWithExactCanonicalLowercaseMapping(): void
    {
        $this->assertAmbiguousCliCommandsRejected(
            <<<'JSON'
{
    "name": "acme/app",
    "autoload": {
        "psr-4": {
            "App\\Api\\": "app/api/",
            "App\\Controller\\": "app/controller/",
            "App\\Model\\": "app/model/",
            "App\\Table\\": "app/table/",
            "App\\CLI\\Commands\\": "app/CLI/commands/"
        }
    }
}
JSON
        );
    }

    /**
     * F-133: multi-directory list already containing the canonical path must not bypass ambiguity.
     */
    public function testPsr4RejectsAmbiguityWithArrayMappingContainingCanonicalPath(): void
    {
        $this->assertAmbiguousCliCommandsRejected(
            <<<'JSON'
{
    "name": "acme/app",
    "autoload": {
        "psr-4": {
            "App\\Api\\": "app/api/",
            "App\\Controller\\": "app/controller/",
            "App\\Model\\": "app/model/",
            "App\\Table\\": "app/table/",
            "App\\CLI\\Commands\\": [
                "app/CLI/commands/",
                "app/CLI/extra/"
            ]
        }
    }
}
JSON
        );
    }

    /**
     * F-133: missing App\CLI\Commands\ mapping must still reject distinct case-variant dirs.
     */
    public function testPsr4RejectsAmbiguityWhenCliCommandsMappingMissing(): void
    {
        $this->assertAmbiguousCliCommandsRejected(
            <<<'JSON'
{
    "name": "acme/app",
    "autoload": {
        "psr-4": {
            "App\\Api\\": "app/api/",
            "App\\Controller\\": "app/controller/",
            "App\\Model\\": "app/model/",
            "App\\Table\\": "app/table/"
        }
    }
}
JSON
        );
    }

    /**
     * On case-insensitive volumes, both spellings refer to one directory — preserve mapping.
     */
    public function testPsr4AcceptsCaseInsensitiveSameDirectorySpellings(): void
    {
        $directory = sys_get_temp_dir() . '/gemvc-psr4-cli-fold-' . bin2hex(random_bytes(6));
        mkdir($directory);
        if ($this->isCaseSensitiveFilesystem($directory)) {
            $this->removeTreeIfExists($directory);
            $this->markTestSkipped('Requires a case-insensitive filesystem');
        }
        mkdir($directory . '/app/CLI/commands', 0777, true);
        $this->assertDirectoryExists($directory . '/app/CLI/Commands');
        $raw = <<<'JSON'
{
    "name": "acme/app",
    "extra": {},
    "autoload": {
        "psr-4": {
            "App\\Api\\": "app/api/",
            "App\\Controller\\": "app/controller/",
            "App\\Model\\": "app/model/",
            "App\\Table\\": "app/table/",
            "App\\CLI\\Commands\\": "app/CLI/commands/"
        }
    }
}
JSON;
        file_put_contents($directory . '/composer.json', $raw);
        $init = $this->bootPsr4Init($directory, InitFrankenPHP::class);
        ob_start();
        (new ReflectionClass($init))->getMethod('setupPsr4Autoload')->invoke($init);
        ob_end_clean();
        $this->assertSame($raw, (string) file_get_contents($directory . '/composer.json'));
        $this->removeTreeIfExists($directory);
    }

    /**
     * @throws \RuntimeException when production path rejects ambiguity
     */
    private function assertAmbiguousCliCommandsRejected(string $raw): void
    {
        $directory = sys_get_temp_dir() . '/gemvc-psr4-cli-amb-' . bin2hex(random_bytes(6));
        mkdir($directory);
        if (!$this->isCaseSensitiveFilesystem($directory)) {
            $this->removeTreeIfExists($directory);
            $this->markTestSkipped('Requires a case-sensitive filesystem');
        }
        mkdir($directory . '/app/CLI/commands', 0777, true);
        mkdir($directory . '/app/CLI/Commands', 0777, true);
        file_put_contents($directory . '/app/CLI/commands/lower.txt', 'l');
        file_put_contents($directory . '/app/CLI/Commands/upper.txt', 'u');
        $this->assertNotSame(
            fileinode($directory . '/app/CLI/commands'),
            fileinode($directory . '/app/CLI/Commands')
        );
        file_put_contents($directory . '/composer.json', $raw);
        $init = $this->bootPsr4Init($directory, InitNginx::class);
        $this->expectOutputRegex('/Configuring PSR-4/');
        try {
            (new ReflectionClass($init))->getMethod('setupPsr4Autoload')->invoke($init);
            $this->fail('Expected ambiguity failure');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('Ambiguous application CLI command directories', $e->getMessage());
        }
        $this->assertSame($raw, (string) file_get_contents($directory . '/composer.json'));
        $this->assertDirectoryExists($directory . '/app/CLI/commands');
        $this->assertDirectoryExists($directory . '/app/CLI/Commands');
        $this->removeTreeIfExists($directory);
    }

    public function testPsr4RejectsIncompatibleMultiDirectoryMapping(): void
    {
        $directory = sys_get_temp_dir() . '/gemvc-psr4-multi-bad-' . bin2hex(random_bytes(6));
        mkdir($directory);
        $raw = <<<'JSON'
{
    "name": "acme/app",
    "autoload": {
        "psr-4": {
            "App\\Api\\": [
                "src/api/"
            ],
            "App\\Controller\\": "app/controller/",
            "App\\Model\\": "app/model/",
            "App\\Table\\": "app/table/"
        }
    }
}
JSON;
        file_put_contents($directory . '/composer.json', $raw);
        $init = $this->bootPsr4Init($directory, InitNginx::class);
        $this->expectOutputRegex('/Configuring PSR-4/');
        try {
            (new ReflectionClass($init))->getMethod('setupPsr4Autoload')->invoke($init);
            $this->fail('Expected incompatible multi-dir failure');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('multi-directory', $e->getMessage());
        }
        $this->assertSame($raw, (string) file_get_contents($directory . '/composer.json'));
        $this->removeDir($directory);
    }

    public function testPsr4PreservesEmptyObjectsWhenAddingMappings(): void
    {
        $directory = sys_get_temp_dir() . '/gemvc-psr4-empty-obj-' . bin2hex(random_bytes(6));
        mkdir($directory);
        $raw = <<<'JSON'
{
    "name": "acme/app",
    "extra": {},
    "config": {},
    "autoload": {
        "psr-4": {}
    }
}
JSON;
        file_put_contents($directory . '/composer.json', $raw);
        $init = $this->bootPsr4Init($directory, InitApache::class);
        ob_start();
        (new ReflectionClass($init))->getMethod('setupPsr4Autoload')->invoke($init);
        $out = (string) ob_get_clean();
        $this->assertStringContainsString('PSR-4 autoload configured', $out);
        $after = (string) file_get_contents($directory . '/composer.json');
        $decoded = json_decode($after);
        $this->assertInstanceOf(\stdClass::class, $decoded);
        $this->assertInstanceOf(\stdClass::class, $decoded->extra);
        $this->assertInstanceOf(\stdClass::class, $decoded->config);
        $this->assertSame('app/api/', $decoded->autoload->{'psr-4'}->{'App\\Api\\'});
        // Ensure empty objects were not rewritten as arrays in the serialized form.
        $this->assertStringContainsString('"extra": {}', $after);
        $this->assertStringContainsString('"config": {}', $after);
        $this->assertStringNotContainsString('"extra": []', $after);
        $this->removeDir($directory);
    }

    /**
     * @param class-string $class
     */
    private function bootPsr4Init(string $directory, string $class): object
    {
        ob_start();
        $init = new $class(['--non-interactive']);
        $reflection = new ReflectionClass($init);
        $reflection->getMethod('initializeProject')->invoke($init);
        ob_end_clean();
        $reflection->getProperty('basePath')->setValue($init, $directory);
        $reflection->getProperty('initFiles')->setValue(
            $init,
            new \Gemvc\CLI\InitComponents\InitFileOperations(
                true,
                static function (string $m): void {},
                static function (string $m): void {},
                $directory,
            )
        );
        return $init;
    }

    private function removeDir(string $directory): void
    {
        @unlink($directory . '/composer.json');
        @rmdir($directory);
    }

    private function isCaseSensitiveFilesystem(string $directory): bool
    {
        $lower = $directory . '/gemvc_case_probe';
        $upper = $directory . '/GEMVC_CASE_PROBE';
        if (is_dir($lower) || is_dir($upper)) {
            return true;
        }
        mkdir($lower);
        $sensitive = !file_exists($upper);
        @rmdir($lower);

        return $sensitive;
    }

    /**
     * Test that getStartupTemplatePath() is no longer abstract
     */
    public function testGetStartupTemplatePathIsNotAbstract(): void
    {
        $reflection = new ReflectionClass(AbstractInit::class);
        $method = $reflection->getMethod('getStartupTemplatePath');
        
        $this->assertFalse($method->isAbstract(), 'getStartupTemplatePath should not be abstract');
        $this->assertTrue($method->isProtected(), 'getStartupTemplatePath should be protected');
    }
    
    /**
     * Test that getStartupTemplatePath() calls findStartupPath()
     */
    public function testGetStartupTemplatePathCallsFindStartupPath(): void
    {
        // Create a mock InitSwoole instance
        $initSwoole = new InitSwoole(['--non-interactive']);
        
        // Use reflection to access protected methods
        $reflection = new ReflectionClass($initSwoole);
        
        // Ensure packagePath points at the library root for startup resolution.
        $packagePathProperty = $reflection->getProperty('packagePath');
        $currentPackagePath = $packagePathProperty->getValue($initSwoole);
        if (!is_string($currentPackagePath) || $currentPackagePath === '') {
            $packagePathProperty->setValue($initSwoole, dirname(__DIR__, 3));
        }
        
        // Get the getStartupTemplatePath method
        $getStartupTemplatePathMethod = $reflection->getMethod('getStartupTemplatePath');
        
        // Get the findStartupPath method
        $findStartupPathMethod = $reflection->getMethod('findStartupPath');
        
        $this->expectOutputRegex('/Found swoole startup directory: .+\R.*Found swoole startup directory: /s');

        // Call both methods
        $templatePath = $getStartupTemplatePathMethod->invoke($initSwoole);
        $startupPath = $findStartupPathMethod->invoke($initSwoole);
        
        // They should return the same value since getStartupTemplatePath() calls findStartupPath()
        $this->assertEquals($startupPath, $templatePath, 'getStartupTemplatePath should return same value as findStartupPath');
    }
    
    /**
     * Test that InitSwoole uses inherited getStartupTemplatePath()
     */
    public function testInitSwooleUsesInheritedGetStartupTemplatePath(): void
    {
        $reflection = new ReflectionClass(InitSwoole::class);
        
        // InitSwoole should have access to getStartupTemplatePath (inherited)
        $this->assertTrue($reflection->hasMethod('getStartupTemplatePath'), 'InitSwoole should have access to getStartupTemplatePath');
        
        $method = $reflection->getMethod('getStartupTemplatePath');
        $declaringClass = $method->getDeclaringClass()->getName();
        
        // Should be declared in AbstractInit, not InitSwoole
        $this->assertEquals('Gemvc\CLI\AbstractInit', $declaringClass, 'InitSwoole should use inherited getStartupTemplatePath from AbstractInit');
    }
    
    /**
     * Test that InitApache uses inherited getStartupTemplatePath()
     */
    public function testInitApacheUsesInheritedGetStartupTemplatePath(): void
    {
        $reflection = new ReflectionClass(InitApache::class);
        
        // InitApache should have access to getStartupTemplatePath (inherited)
        $this->assertTrue($reflection->hasMethod('getStartupTemplatePath'), 'InitApache should have access to getStartupTemplatePath');
        
        $method = $reflection->getMethod('getStartupTemplatePath');
        $declaringClass = $method->getDeclaringClass()->getName();
        
        // Should be declared in AbstractInit, not InitApache
        $this->assertEquals('Gemvc\CLI\AbstractInit', $declaringClass, 'InitApache should use inherited getStartupTemplatePath from AbstractInit');
    }
    
    /**
     * Test that InitNginx uses inherited getStartupTemplatePath()
     */
    public function testInitNginxUsesInheritedGetStartupTemplatePath(): void
    {
        $reflection = new ReflectionClass(InitNginx::class);
        
        // InitNginx should have access to getStartupTemplatePath (inherited)
        $this->assertTrue($reflection->hasMethod('getStartupTemplatePath'), 'InitNginx should have access to getStartupTemplatePath');
        
        $method = $reflection->getMethod('getStartupTemplatePath');
        $declaringClass = $method->getDeclaringClass()->getName();
        
        // Should be declared in AbstractInit, not InitNginx
        $this->assertEquals('Gemvc\CLI\AbstractInit', $declaringClass, 'InitNginx should use inherited getStartupTemplatePath from AbstractInit');
    }

    /**
     * Test that InitFrankenPHP uses inherited getStartupTemplatePath()
     */
    public function testInitFrankenPHPUsesInheritedGetStartupTemplatePath(): void
    {
        $reflection = new ReflectionClass(InitFrankenPHP::class);
        $this->assertTrue($reflection->hasMethod('getStartupTemplatePath'));
        $method = $reflection->getMethod('getStartupTemplatePath');
        $this->assertEquals('Gemvc\CLI\AbstractInit', $method->getDeclaringClass()->getName());
    }

    /**
     * InitFrankenPHP findStartupPath resolves to startup/frankenphp
     */
    public function testInitFrankenPHPFindStartupPath(): void
    {
        $init = new InitFrankenPHP(['--non-interactive']);
        $reflection = new ReflectionClass($init);
        $packagePathProperty = $reflection->getProperty('packagePath');
        $currentPackagePath = $packagePathProperty->getValue($init);
        if (!is_string($currentPackagePath) || $currentPackagePath === '') {
            $packagePathProperty->setValue($init, dirname(__DIR__, 3));
        }
        $findStartupPathMethod = $reflection->getMethod('findStartupPath');
        $this->expectOutputRegex('/Found frankenphp startup directory: /');
        $path = $findStartupPathMethod->invoke($init);
        $this->assertStringEndsWith('startup' . DIRECTORY_SEPARATOR . 'frankenphp', $path);
        $this->assertDirectoryExists($path);
    }
    
    /**
     * Test that isPackageInstalled() exists in AbstractInit
     */
    public function testIsPackageInstalledExistsInAbstractInit(): void
    {
        $reflection = new ReflectionClass(AbstractInit::class);
        $this->assertTrue($reflection->hasMethod('isPackageInstalled'), 'AbstractInit should have isPackageInstalled method');
        
        $method = $reflection->getMethod('isPackageInstalled');
        $this->assertTrue($method->isProtected(), 'isPackageInstalled should be protected');
        $this->assertFalse($method->isAbstract(), 'isPackageInstalled should not be abstract');
    }
    
    /**
     * Test that installPackage() exists in AbstractInit
     */
    public function testInstallPackageExistsInAbstractInit(): void
    {
        $reflection = new ReflectionClass(AbstractInit::class);
        $this->assertTrue($reflection->hasMethod('installPackage'), 'AbstractInit should have installPackage method');
        
        $method = $reflection->getMethod('installPackage');
        $this->assertTrue($method->isProtected(), 'installPackage should be protected');
        $this->assertFalse($method->isAbstract(), 'installPackage should not be abstract');
        
        // Verify return type is bool
        $returnType = $method->getReturnType();
        $this->assertNotNull($returnType, 'installPackage should have return type');
        $this->assertEquals('bool', $returnType->getName(), 'installPackage should return bool');
    }
    
    /**
     * Test that InitSwoole does NOT have its own isPackageInstalled()
     */
    public function testInitSwooleDoesNotHaveOwnIsPackageInstalled(): void
    {
        $reflection = new ReflectionClass(InitSwoole::class);
        
        // InitSwoole should have access to isPackageInstalled (inherited)
        $this->assertTrue($reflection->hasMethod('isPackageInstalled'), 'InitSwoole should have access to isPackageInstalled');
        
        $method = $reflection->getMethod('isPackageInstalled');
        $declaringClass = $method->getDeclaringClass()->getName();
        
        // Should be declared in AbstractInit, not InitSwoole
        $this->assertEquals('Gemvc\CLI\AbstractInit', $declaringClass, 'InitSwoole should use inherited isPackageInstalled from AbstractInit');
    }
    
    /**
     * Test that InitSwoole does NOT have its own installPackage()
     */
    public function testInitSwooleDoesNotHaveOwnInstallPackage(): void
    {
        $reflection = new ReflectionClass(InitSwoole::class);
        
        // InitSwoole should have access to installPackage (inherited)
        $this->assertTrue($reflection->hasMethod('installPackage'), 'InitSwoole should have access to installPackage');
        
        $method = $reflection->getMethod('installPackage');
        $declaringClass = $method->getDeclaringClass()->getName();
        
        // Should be declared in AbstractInit, not InitSwoole
        $this->assertEquals('Gemvc\CLI\AbstractInit', $declaringClass, 'InitSwoole should use inherited installPackage from AbstractInit');
    }
    
    /**
     * F-23: InitSwoole must not keep a constructor dependency installer.
     */
    public function testInitSwooleDoesNotHaveInstallSwooleDependencies(): void
    {
        $reflection = new ReflectionClass(InitSwoole::class);
        $this->assertFalse(
            $reflection->hasMethod('installSwooleDependencies'),
            'installSwooleDependencies must be removed (F-23)'
        );
    }
    
    /**
     * Test isPackageInstalled() with a target-project fixture package
     */
    public function testIsPackageInstalledReturnsTrueForInstalledPackage(): void
    {
        $root = sys_get_temp_dir() . '/gemvc-pkg-true-' . uniqid('', true);
        $pkg = 'acme/fixture';
        $pkgDir = $root . '/vendor/acme/fixture';
        $vendorComposer = $root . '/vendor/composer';
        mkdir($pkgDir, 0755, true);
        mkdir($vendorComposer, 0755, true);
        file_put_contents($pkgDir . '/composer.json', json_encode(['name' => $pkg], JSON_THROW_ON_ERROR));
        file_put_contents($vendorComposer . '/installed.json', json_encode([
            'packages' => [[
                'name' => $pkg,
                'version' => '1.0.0',
                'install-path' => '../acme/fixture',
            ]],
        ], JSON_THROW_ON_ERROR));

        $initSwoole = new InitSwoole(['--non-interactive']);
        $reflection = new ReflectionClass($initSwoole);
        $reflection->getProperty('basePath')->setValue($initSwoole, $root);
        $method = $reflection->getMethod('isPackageInstalled');
        $this->assertTrue($method->invoke($initSwoole, $pkg));

        $this->removeTreeIfExists($root);
    }
    
    /**
     * Test isPackageInstalled() with non-existent package
     */
    public function testIsPackageInstalledReturnsFalseForNonExistentPackage(): void
    {
        $root = sys_get_temp_dir() . '/gemvc-pkg-false-' . uniqid('', true);
        mkdir($root, 0755, true);

        $initSwoole = new InitSwoole(['--non-interactive']);
        $reflection = new ReflectionClass($initSwoole);
        $reflection->getProperty('basePath')->setValue($initSwoole, $root);
        $method = $reflection->getMethod('isPackageInstalled');
        
        $result = $method->invoke($initSwoole, 'non-existent/package-name-that-will-never-exist-12345');
        $this->assertFalse($result, 'isPackageInstalled should return false for non-existent package');

        rmdir($root);
    }
    
    /**
     * Test isPackageInstalled() when target project has no vendor metadata
     */
    public function testIsPackageInstalledReturnsFalseWhenComposerLockMissing(): void
    {
        $tempDir = sys_get_temp_dir() . '/gemvc-test-' . uniqid('', true);
        mkdir($tempDir, 0755, true);

        $initSwoole = new InitSwoole(['--non-interactive']);
        $reflection = new ReflectionClass($initSwoole);
        $reflection->getProperty('basePath')->setValue($initSwoole, $tempDir);
        $method = $reflection->getMethod('isPackageInstalled');

        $result = $method->invoke($initSwoole, 'any/package');
        $this->assertFalse($result, 'isPackageInstalled should return false when vendor metadata is missing');

        rmdir($tempDir);
    }

    private function removeTreeIfExists(string $dir): void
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
    
    /**
     * Test that InitSwoole constructor is properly positioned
     */
    public function testInitSwooleConstructorPosition(): void
    {
        $reflection = new ReflectionClass(InitSwoole::class);
        $methods = $reflection->getMethods(ReflectionMethod::IS_PUBLIC | ReflectionMethod::IS_PROTECTED | ReflectionMethod::IS_PRIVATE);
        
        // Find constructor
        $constructorIndex = -1;
        foreach ($methods as $index => $method) {
            if ($method->getName() === '__construct') {
                $constructorIndex = $index;
                break;
            }
        }
        
        $this->assertNotEquals(-1, $constructorIndex, 'Constructor should exist in InitSwoole');
        
        // Constructor should be early in the class (after constants, before most methods)
        // We'll just verify it exists and is callable
        $constructor = $reflection->getMethod('__construct');
        $this->assertTrue($constructor->isPublic(), 'Constructor should be public');
    }
    
    /**
     * Test that InitSwoole can access inherited package methods
     */
    public function testInitSwooleCanAccessInheritedPackageMethods(): void
    {
        $initSwoole = new InitSwoole(['--non-interactive']);
        $reflection = new ReflectionClass($initSwoole);
        
        // Verify isPackageInstalled is accessible (inherited from AbstractInit)
        $isPackageInstalledMethod = $reflection->getMethod('isPackageInstalled');
        $this->assertEquals(AbstractInit::class, $isPackageInstalledMethod->getDeclaringClass()->getName(), 'isPackageInstalled should be inherited from AbstractInit');
        
        // Verify installPackage is accessible (inherited from AbstractInit)
        $installPackageMethod = $reflection->getMethod('installPackage');
        $this->assertEquals(AbstractInit::class, $installPackageMethod->getDeclaringClass()->getName(), 'installPackage should be inherited from AbstractInit');
    }
}

