<?php

declare(strict_types=1);

namespace Tests\Unit\CLI;

use PHPUnit\Framework\TestCase;
use Gemvc\CLI\Commands\InitSwoole;
use ReflectionClass;

/**
 * InitSwoole structural tests (F-23: construction is side-effect-free).
 */
class InitSwooleTest extends TestCase
{
    public function testInitSwooleExtendsAbstractInit(): void
    {
        $reflection = new ReflectionClass(InitSwoole::class);
        $parent = $reflection->getParentClass();
        $this->assertNotNull($parent);
        $this->assertSame('Gemvc\CLI\AbstractInit', $parent->getName());
    }

    public function testInitSwooleUsesInheritedGetStartupTemplatePath(): void
    {
        $reflection = new ReflectionClass(InitSwoole::class);
        $method = $reflection->getMethod('getStartupTemplatePath');
        $this->assertSame('Gemvc\CLI\AbstractInit', $method->getDeclaringClass()->getName());
    }

    public function testInitSwooleUsesInheritedIsPackageInstalled(): void
    {
        $reflection = new ReflectionClass(InitSwoole::class);
        $method = $reflection->getMethod('isPackageInstalled');
        $this->assertSame('Gemvc\CLI\AbstractInit', $method->getDeclaringClass()->getName());
    }

    public function testInitSwooleUsesInheritedInstallPackage(): void
    {
        $reflection = new ReflectionClass(InitSwoole::class);
        $method = $reflection->getMethod('installPackage');
        $this->assertSame('Gemvc\CLI\AbstractInit', $method->getDeclaringClass()->getName());
    }

    public function testInitSwooleReturnsCorrectWebserverType(): void
    {
        $initSwoole = new InitSwoole(['--non-interactive']);
        $method = (new ReflectionClass($initSwoole))->getMethod('getWebserverType');
        $this->assertSame('OpenSwoole', $method->invoke($initSwoole));
    }

    public function testInitSwooleConstructorSetsPackageName(): void
    {
        $initSwoole = new InitSwoole(['--non-interactive']);
        $property = (new ReflectionClass($initSwoole))->getProperty('packageName');
        $this->assertSame('swoole', $property->getValue($initSwoole));
    }

    public function testInitSwooleConstructorDoesNotInstallDependencies(): void
    {
        $reflection = new ReflectionClass(InitSwoole::class);
        $this->assertFalse(
            $reflection->hasMethod('installSwooleDependencies'),
            'Redundant installSwooleDependencies must be removed (F-23)'
        );
        $filename = $reflection->getFileName();
        $this->assertNotFalse($filename);
        $source = (string) file_get_contents($filename);
        // F-23: constructor stays side-effect free. OpenSwoole may install
        // gemvc/connection-openswoole later in assertRuntimePrerequisites only.
        $this->assertMatchesRegularExpression(
            '/public function __construct\(array \$args = \[\], array \$options = \[\]\)\s*\{\s*parent::__construct\(\$args, \$options\);\s*\$this->setPackageName\(\'swoole\'\);\s*\}/s',
            $source
        );
        $this->assertStringContainsString('function assertRuntimePrerequisites', $source);
        $this->assertStringContainsString('installPackage(', $source);
        $this->assertStringContainsString('gemvc/connection-openswoole', $source);
    }

    public function testInitSwooleConstructionDoesNotMutateComposerManifest(): void
    {
        $root = sys_get_temp_dir() . '/gemvc_swoole_ctor_' . uniqid('', true);
        mkdir($root);
        $composer = $root . '/composer.json';
        $lock = $root . '/composer.lock';
        $manifest = "{\"name\":\"acme/app\",\"require\":{}}\n";
        $lockBody = "{\"packages\":[]}\n";
        file_put_contents($composer, $manifest);
        file_put_contents($lock, $lockBody);
        $previous = getcwd();
        chdir($root);
        try {
            $beforeJson = (string) file_get_contents($composer);
            $beforeLock = (string) file_get_contents($lock);
            $mtimeJson = filemtime($composer);
            $mtimeLock = filemtime($lock);
            new InitSwoole(['--non-interactive']);
            clearstatcache(true, $composer);
            clearstatcache(true, $lock);
            $this->assertSame($beforeJson, (string) file_get_contents($composer));
            $this->assertSame($beforeLock, (string) file_get_contents($lock));
            $this->assertSame($mtimeJson, filemtime($composer));
            $this->assertSame($mtimeLock, filemtime($lock));
        } finally {
            if (is_string($previous)) {
                chdir($previous);
            }
            @unlink($composer);
            @unlink($lock);
            @rmdir($root);
        }
    }

    public function testInitSwooleDoesNotHaveDuplicateMethods(): void
    {
        $reflection = new ReflectionClass(InitSwoole::class);
        foreach ($reflection->getMethods() as $method) {
            if ($method->getDeclaringClass()->getName() === InitSwoole::class) {
                $methodName = $method->getName();
                $this->assertNotSame('getStartupTemplatePath', $methodName);
                $this->assertNotSame('isPackageInstalled', $methodName);
                $this->assertNotSame('installPackage', $methodName);
            }
        }
    }
}
