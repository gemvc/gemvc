<?php

declare(strict_types=1);

namespace Tests\Unit\CLI;

use Gemvc\CLI\AbstractInit;
use Gemvc\CLI\Commands\InitApache;
use Gemvc\CLI\Commands\InitFrankenPHP;
use Gemvc\CLI\Commands\InitNginx;
use Gemvc\CLI\Commands\InitSwoole;
use Gemvc\CLI\InitComponents\InitFileOperations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;

/**
 * Phase 8b.2 / F-12: verified gemvc/library package-path resolution.
 */
final class Phase8b2PackagePathTest extends TestCase
{
    private string $root = '';
    private string $libraryRoot = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = sys_get_temp_dir() . '/gemvc-p8b2-' . bin2hex(random_bytes(4));
        mkdir($this->root, 0777, true);
        $library = realpath(dirname(__DIR__, 3));
        $this->assertNotFalse($library);
        $this->libraryRoot = $library;
    }

    protected function tearDown(): void
    {
        $this->removeTree($this->root);
        parent::tearDown();
    }

    /** @return array<string, array{0: class-string<AbstractInit>}> */
    public static function runtimeProvider(): array
    {
        return [
            'swoole' => [InitSwoole::class],
            'apache' => [InitApache::class],
            'nginx' => [InitNginx::class],
            'frankenphp' => [InitFrankenPHP::class],
        ];
    }

    public function testDevelopmentCheckoutResolvesVerifiedLibraryRoot(): void
    {
        $init = new InitApache(['--non-interactive']);
        $path = $this->invokeDeterminePackagePath($init);
        $this->assertSame($this->libraryRoot, $path);
        $this->assertSame('gemvc/library', $this->readComposerName($path));
        $this->assertDirectoryExists($path . '/src/startup/apache');
        $this->assertDirectoryExists($path . '/src/startup/common');
    }

    #[DataProvider('runtimeProvider')]
    public function testStartupTemplateSelectionUsesVerifiedPackagePath(string $initClass): void
    {
        $init = new $initClass(['--non-interactive']);
        $ref = new ReflectionClass($init);
        ob_start();
        $packagePath = $ref->getMethod('determinePackagePath')->invoke($init);
        $ref->getProperty('packagePath')->setValue($init, $packagePath);
        $startup = $ref->getMethod('findStartupPath')->invoke($init);
        ob_end_clean();

        $this->assertSame($this->libraryRoot, $packagePath);
        $dir = $ref->getMethod('resolveStartupDirectoryName')->invoke($init);
        $this->assertSame(
            $this->libraryRoot . '/src/startup/' . $dir,
            str_replace('\\', '/', $startup)
        );
        $this->assertDirectoryExists($startup);
    }

    public function testSetPackageNameAndSignaturesPreserved(): void
    {
        $ref = new ReflectionClass(AbstractInit::class);
        $determine = $ref->getMethod('determinePackagePath');
        $this->assertTrue($determine->isProtected());
        $this->assertSame('string', (string) $determine->getReturnType());

        $set = $ref->getMethod('setPackageName');
        $this->assertTrue($set->isProtected());

        $init = new InitApache(['--non-interactive']);
        ob_start();
        $set->invoke($init, 'apache');
        $path = $determine->invoke($init);
        ob_end_clean();
        // Runtime package name must not redirect away from gemvc/library.
        $this->assertSame($this->libraryRoot, $path);
        $this->assertSame('apache', $ref->getProperty('packageName')->getValue($init));
    }

    public function testUnrelatedDirectoryWithSrcStartupIsRejected(): void
    {
        $decoy = $this->root . '/decoy-app';
        mkdir($decoy . '/src/startup/apache', 0777, true);
        mkdir($decoy . '/src/startup/common', 0777, true);
        file_put_contents($decoy . '/composer.json', json_encode(['name' => 'acme/not-gemvc']));

        $init = new InitApache(['--non-interactive']);
        $verified = (new ReflectionClass($init))
            ->getMethod('verifyLibraryPackageRoot')
            ->invoke($init, $decoy);
        $this->assertNull($verified);
    }

    public function testMissingStartupDirectoryIsRejected(): void
    {
        $fake = $this->root . '/fake-library';
        mkdir($fake, 0777, true);
        file_put_contents($fake . '/composer.json', json_encode(['name' => 'gemvc/library']));

        $init = new InitApache(['--non-interactive']);
        $verified = (new ReflectionClass($init))
            ->getMethod('verifyLibraryPackageRoot')
            ->invoke($init, $fake);
        $this->assertNull($verified);
    }

    public function testIncorrectPackageIdentityIsRejected(): void
    {
        $fake = $this->root . '/wrong-name';
        mkdir($fake . '/src/startup/apache', 0777, true);
        mkdir($fake . '/src/startup/common', 0777, true);
        file_put_contents($fake . '/composer.json', json_encode(['name' => 'gemvc/framework']));

        $init = new InitApache(['--non-interactive']);
        $this->assertNull(
            (new ReflectionClass($init))->getMethod('verifyLibraryPackageRoot')->invoke($init, $fake)
        );
    }

    public function testStaleRuntimePackageCandidateIsNotAcceptedAsLibraryRoot(): void
    {
        $stale = $this->root . '/vendor/gemvc/apache';
        mkdir($stale . '/src/startup/apache', 0777, true);
        mkdir($stale . '/src/startup/common', 0777, true);
        file_put_contents($stale . '/composer.json', json_encode(['name' => 'gemvc/apache']));

        $init = new InitApache(['--non-interactive']);
        $ref = new ReflectionClass($init);
        $this->assertNull($ref->getMethod('verifyLibraryPackageRoot')->invoke($init, $stale));

        ob_start();
        $resolved = $ref->getMethod('determinePackagePath')->invoke($init);
        ob_end_clean();
        $this->assertSame($this->libraryRoot, $resolved);
        $this->assertStringNotContainsString('/vendor/gemvc/apache', $resolved);
    }

    public function testConflictingAuthoritativePackagePathsFailClosed(): void
    {
        $alt = $this->makeMinimalLibraryFixture('alt-library');
        $init = new class(['--non-interactive'], $alt) extends InitApache {
            /** @var string */
            private string $altRoot;

            /** @param array<int, mixed> $args */
            public function __construct(array $args, string $altRoot)
            {
                $this->altRoot = $altRoot;
                parent::__construct($args);
            }

            protected function collectLibraryPackagePathCandidates(): array
            {
                return [$this->altRoot, dirname((string) (new ReflectionClass(AbstractInit::class))->getFileName(), 3)];
            }
        };

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Conflicting gemvc/library package roots');
        ob_start();
        try {
            (new ReflectionClass($init))->getMethod('determinePackagePath')->invoke($init);
        } finally {
            ob_end_clean();
        }
    }

    public function testNoTrustworthyPackageDirectoryFailsClosed(): void
    {
        $init = new class(['--non-interactive']) extends InitApache {
            protected function collectLibraryPackagePathCandidates(): array
            {
                return [$this->unreachableCandidate()];
            }

            private function unreachableCandidate(): string
            {
                return sys_get_temp_dir() . '/gemvc-missing-package-' . bin2hex(random_bytes(4));
            }
        };

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Authoritative gemvc/library package candidate is invalid');
        ob_start();
        try {
            (new ReflectionClass($init))->getMethod('determinePackagePath')->invoke($init);
        } finally {
            ob_end_clean();
        }
    }

    public function testValidCandidatePlusInvalidAuthoritativeCandidateFailsClosed(): void
    {
        $invalid = $this->root . '/invalid-authoritative';
        mkdir($invalid . '/src/startup/apache', 0777, true);
        mkdir($invalid . '/src/startup/common', 0777, true);
        file_put_contents($invalid . '/composer.json', json_encode(['name' => 'acme/other']));

        $init = new class(['--non-interactive'], $this->libraryRoot, $invalid) extends InitApache {
            private string $validRoot;
            private string $invalidRoot;

            /** @param array<int, mixed> $args */
            public function __construct(array $args, string $validRoot, string $invalidRoot)
            {
                $this->validRoot = $validRoot;
                $this->invalidRoot = $invalidRoot;
                parent::__construct($args);
            }

            protected function collectLibraryPackagePathCandidates(): array
            {
                return [$this->validRoot, $this->invalidRoot];
            }
        };

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Authoritative gemvc/library package candidate is invalid');
        ob_start();
        try {
            (new ReflectionClass($init))->getMethod('determinePackagePath')->invoke($init);
        } finally {
            ob_end_clean();
        }
    }

    public function testCanonicalPathAliasesDeduplicateToOneRoot(): void
    {
        $init = new class(['--non-interactive'], $this->libraryRoot) extends InitApache {
            private string $libraryRoot;

            /** @param array<int, mixed> $args */
            public function __construct(array $args, string $libraryRoot)
            {
                $this->libraryRoot = $libraryRoot;
                parent::__construct($args);
            }

            protected function collectLibraryPackagePathCandidates(): array
            {
                // Same canonical root via distinct path spellings / redundant entries.
                return [
                    $this->libraryRoot,
                    $this->libraryRoot . '/.',
                    $this->libraryRoot . '/src/../',
                ];
            }
        };

        ob_start();
        $path = (new ReflectionClass($init))->getMethod('determinePackagePath')->invoke($init);
        ob_end_clean();
        $this->assertSame($this->libraryRoot, $path);
    }

    public function testEscapingStartupSymlinkIsRejected(): void
    {
        $pkg = $this->makeMinimalLibraryFixture('escape-pkg');
        $outside = $this->root . '/outside-startup';
        mkdir($outside . '/apache', 0777, true);
        mkdir($outside . '/common', 0777, true);
        file_put_contents($outside . '/apache/index.php', "<?php\n// outside\n");

        // Replace contained startup with symlink escaping the package root.
        $this->removeTree($pkg . '/src/startup');
        if (!@symlink($outside, $pkg . '/src/startup')) {
            $this->markTestSkipped('Unable to create escaping startup symlink');
        }

        $init = new InitApache(['--non-interactive']);
        $this->assertNull(
            (new ReflectionClass($init))->getMethod('verifyLibraryPackageRoot')->invoke($init, $pkg)
        );
    }

    public function testEmptyStartupDirectoryFailsMandatoryPreflightBeforeMutation(): void
    {
        $pkg = $this->makeMinimalLibraryFixture('empty-startup');
        // Directories exist but mandatory index.php template is absent.
        $project = $this->root . '/empty-preflight-project';
        mkdir($project, 0777, true);
        file_put_contents($project . '/composer.json', json_encode(['name' => 'tmp/empty-preflight']));

        $init = new class(['--non-interactive'], $project, $pkg) extends InitApache {
            private string $forcedProject;
            private string $forcedPackage;

            /** @param array<int, mixed> $args */
            public function __construct(array $args, string $forcedProject, string $forcedPackage)
            {
                $this->forcedProject = $forcedProject;
                $this->forcedPackage = $forcedPackage;
                parent::__construct($args);
            }

            protected function determineProjectRoot(): string
            {
                return $this->forcedProject;
            }

            protected function collectLibraryPackagePathCandidates(): array
            {
                return [$this->forcedPackage];
            }
        };

        ob_start();
        $ok = $init->execute();
        $out = ob_get_clean() ?: '';
        $this->assertFalse($ok);
        $this->assertStringContainsString('Mandatory scaffold source missing for index.php', $out);
        $this->assertFileDoesNotExist($project . '/index.php');
        $this->assertDirectoryDoesNotExist($project . '/app');
    }

    public function testMissingSourceWithUsableDestinationPreservesDestination(): void
    {
        $pkg = $this->makeMinimalLibraryFixture('preserve-dest');
        $project = $this->root . '/preserve-project';
        mkdir($project, 0777, true);
        file_put_contents($project . '/composer.json', json_encode(['name' => 'tmp/preserve']));
        file_put_contents($project . '/index.php', "<?php\n// keep customized entry\nuse Gemvc\\Http\\StandardHttpRequest;\n");

        $init = new class(['--non-interactive'], $project, $pkg) extends InitApache {
            private string $forcedProject;
            private string $forcedPackage;

            /** @param array<int, mixed> $args */
            public function __construct(array $args, string $forcedProject, string $forcedPackage)
            {
                $this->forcedProject = $forcedProject;
                $this->forcedPackage = $forcedPackage;
                parent::__construct($args);
            }

            protected function determineProjectRoot(): string
            {
                return $this->forcedProject;
            }

            protected function collectLibraryPackagePathCandidates(): array
            {
                return [$this->forcedPackage];
            }

            protected function assertComposerAvailable(): void
            {
            }

            protected function assertRuntimePrerequisites(): void
            {
            }

            protected function setupProjectStructure(): void
            {
                throw new \RuntimeException('setupProjectStructure must not run before preflight success path completes');
            }
        };

        // Preflight alone via initializeProject should succeed (destination preserved).
        $ref = new ReflectionClass($init);
        ob_start();
        $ref->getMethod('initializeProject')->invoke($init);
        ob_end_clean();
        $this->assertSame(
            "<?php\n// keep customized entry\nuse Gemvc\\Http\\StandardHttpRequest;\n",
            (string) file_get_contents($project . '/index.php')
        );
        $this->assertDirectoryDoesNotExist($project . '/app');
    }

    public function testEscapingMandatoryTemplateSourceIsRejected(): void
    {
        $pkg = $this->makeMinimalLibraryFixture('escape-index');
        $outsideFile = $this->root . '/outside-index.php';
        file_put_contents($outsideFile, "<?php\nevil\n");
        $target = $pkg . '/src/startup/apache/index.php';
        if (is_file($target)) {
            unlink($target);
        }
        if (!@symlink($outsideFile, $target)) {
            $this->markTestSkipped('Unable to create escaping index.php symlink');
        }

        $project = $this->root . '/escape-index-project';
        mkdir($project, 0777, true);
        file_put_contents($project . '/composer.json', json_encode(['name' => 'tmp/escape-index']));
        // Even with a usable destination, escaping source must fail.
        file_put_contents($project . '/index.php', "<?php\nuse Gemvc\\Http\\StandardHttpRequest;\n");

        $init = new class(['--non-interactive'], $project, $pkg) extends InitApache {
            private string $forcedProject;
            private string $forcedPackage;

            /** @param array<int, mixed> $args */
            public function __construct(array $args, string $forcedProject, string $forcedPackage)
            {
                $this->forcedProject = $forcedProject;
                $this->forcedPackage = $forcedPackage;
                parent::__construct($args);
            }

            protected function determineProjectRoot(): string
            {
                return $this->forcedProject;
            }

            protected function collectLibraryPackagePathCandidates(): array
            {
                return [$this->forcedPackage];
            }
        };

        ob_start();
        $ok = $init->execute();
        $out = ob_get_clean() ?: '';
        $this->assertFalse($ok);
        $this->assertStringContainsString('escapes the verified package root', $out);
        $this->assertSame(
            "<?php\nuse Gemvc\\Http\\StandardHttpRequest;\n",
            (string) file_get_contents($project . '/index.php')
        );
        $this->assertDirectoryDoesNotExist($project . '/app');
    }

    public function testOptionalMissingTemplatesRemainOptionalDuringPreflight(): void
    {
        $pkg = $this->makeMinimalLibraryFixture('optional-missing');
        file_put_contents($pkg . '/src/startup/apache/index.php', "<?php\necho 'ok';\n");
        // Deliberately omit .htaccess / Dockerfile (optional).
        $project = $this->root . '/optional-project';
        mkdir($project, 0777, true);
        file_put_contents($project . '/composer.json', json_encode(['name' => 'tmp/optional']));

        $init = new class(['--non-interactive'], $project, $pkg) extends InitApache {
            private string $forcedProject;
            private string $forcedPackage;

            /** @param array<int, mixed> $args */
            public function __construct(array $args, string $forcedProject, string $forcedPackage)
            {
                $this->forcedProject = $forcedProject;
                $this->forcedPackage = $forcedPackage;
                parent::__construct($args);
            }

            protected function determineProjectRoot(): string
            {
                return $this->forcedProject;
            }

            protected function collectLibraryPackagePathCandidates(): array
            {
                return [$this->forcedPackage];
            }
        };

        $ref = new ReflectionClass($init);
        ob_start();
        $ref->getMethod('initializeProject')->invoke($init);
        ob_end_clean();
        $this->assertSame($pkg, $ref->getProperty('packagePath')->getValue($init));
        $this->assertFileDoesNotExist($project . '/.htaccess');
    }

    public function testCopyScaffoldFileRejectsEscapingParentDirectorySymlink(): void
    {
        $pkg = $this->makeMinimalLibraryFixture('copy-escape-parent');
        file_put_contents($pkg . '/src/startup/apache/index.php', "<?php\ninside\n");

        $outside = $this->root . '/outside-apache-templates';
        mkdir($outside, 0777, true);
        file_put_contents($outside . '/index.php', "<?php\nESCAPED\n");
        file_put_contents($outside . '/.htaccess', "evil\n");

        // Replace runtime startup dir with escaping parent symlink; leaf files are regular.
        $this->removeTree($pkg . '/src/startup/apache');
        if (!@symlink($outside, $pkg . '/src/startup/apache')) {
            $this->markTestSkipped('Unable to create escaping parent-directory symlink');
        }

        $project = $this->root . '/copy-escape-project';
        mkdir($project, 0777, true);
        $init = $this->bootScaffoldInit($project, $pkg);
        $source = $pkg . '/src/startup/apache/index.php';
        $this->assertTrue(is_file($source));
        $this->assertFalse(is_link($source));

        try {
            ob_start();
            (new ReflectionClass($init))->getMethod('copyScaffoldFile')->invoke(
                $init,
                $source,
                $project . '/index.php',
                'index.php',
                true
            );
            ob_end_clean();
            $this->fail('Expected escaping parent-directory source to fail copyScaffoldFile');
        } catch (\RuntimeException $e) {
            ob_end_clean();
            $this->assertStringContainsString('escapes the verified package root', $e->getMessage());
        }
        $this->assertFileDoesNotExist($project . '/index.php');
    }

    public function testCopyScaffoldFileCopiesValidContainedPackageSource(): void
    {
        $pkg = $this->makeMinimalLibraryFixture('copy-valid');
        file_put_contents($pkg . '/src/startup/apache/index.php', "<?php\nuse Gemvc\\Http\\StandardHttpRequest;\n");
        $project = $this->root . '/copy-valid-project';
        mkdir($project, 0777, true);
        $init = $this->bootScaffoldInit($project, $pkg);

        ob_start();
        (new ReflectionClass($init))->getMethod('copyScaffoldFile')->invoke(
            $init,
            $pkg . '/src/startup/apache/index.php',
            $project . '/index.php',
            'index.php',
            true
        );
        ob_end_clean();
        $this->assertFileExists($project . '/index.php');
        $this->assertStringContainsString('StandardHttpRequest', (string) file_get_contents($project . '/index.php'));
    }

    public function testCopyScaffoldFilePreservesUsableDestinationWhenSourceMissing(): void
    {
        $pkg = $this->makeMinimalLibraryFixture('copy-preserve');
        // No index.php template in package.
        $project = $this->root . '/copy-preserve-project';
        mkdir($project, 0777, true);
        file_put_contents($project . '/index.php', "<?php\n// customized\nuse Gemvc\\Http\\StandardHttpRequest;\n");
        $init = $this->bootScaffoldInit($project, $pkg);

        ob_start();
        (new ReflectionClass($init))->getMethod('copyScaffoldFile')->invoke(
            $init,
            $pkg . '/src/startup/apache/index.php',
            $project . '/index.php',
            'index.php',
            true
        );
        ob_end_clean();
        $this->assertSame(
            "<?php\n// customized\nuse Gemvc\\Http\\StandardHttpRequest;\n",
            (string) file_get_contents($project . '/index.php')
        );
    }

    public function testCopyScaffoldFileMissingOptionalRemainsOptional(): void
    {
        $pkg = $this->makeMinimalLibraryFixture('copy-optional');
        file_put_contents($pkg . '/src/startup/apache/index.php', "<?php\nok\n");
        $project = $this->root . '/copy-optional-project';
        mkdir($project, 0777, true);
        $init = $this->bootScaffoldInit($project, $pkg);

        ob_start();
        (new ReflectionClass($init))->getMethod('copyScaffoldFile')->invoke(
            $init,
            $pkg . '/src/startup/apache/.htaccess',
            $project . '/.htaccess',
            '.htaccess',
            false
        );
        $out = ob_get_clean() ?: '';
        $this->assertFileDoesNotExist($project . '/.htaccess');
        $this->assertStringContainsString('Optional scaffold source missing', $out);
    }

    public function testCopyScaffoldFileUnsafePresentOptionalIsNotTreatedAsMissing(): void
    {
        $pkg = $this->makeMinimalLibraryFixture('copy-unsafe-optional');
        $outside = $this->root . '/outside-optional';
        mkdir($outside, 0777, true);
        file_put_contents($outside . '/index.php', "<?php\nok\n");
        file_put_contents($outside . '/.htaccess', "evil\n");
        $this->removeTree($pkg . '/src/startup/apache');
        if (!@symlink($outside, $pkg . '/src/startup/apache')) {
            $this->markTestSkipped('Unable to create escaping parent-directory symlink');
        }

        $project = $this->root . '/copy-unsafe-optional-project';
        mkdir($project, 0777, true);
        $init = $this->bootScaffoldInit($project, $pkg);
        $source = $pkg . '/src/startup/apache/.htaccess';
        $this->assertTrue(is_file($source));
        $this->assertFalse(is_link($source));

        try {
            ob_start();
            (new ReflectionClass($init))->getMethod('copyScaffoldFile')->invoke(
                $init,
                $source,
                $project . '/.htaccess',
                '.htaccess',
                false
            );
            ob_end_clean();
            $this->fail('Expected unsafe present optional source to fail, not skip as missing');
        } catch (\RuntimeException $e) {
            ob_end_clean();
            $this->assertStringContainsString('escapes the verified package root', $e->getMessage());
            $this->assertStringNotContainsString('Optional scaffold source missing', $e->getMessage());
        }
        $this->assertFileDoesNotExist($project . '/.htaccess');
    }

    public function testInvalidPackagePathFailsBeforeFilesystemMutation(): void
    {
        $project = $this->root . '/early-project';
        mkdir($project, 0777, true);
        // Valid early init target: composer.json without app/
        file_put_contents($project . '/composer.json', json_encode([
            'name' => 'tmp/early-init',
            'require' => ['php' => '>=8.2'],
        ], JSON_PRETTY_PRINT));

        $init = new class(['--non-interactive'], $project) extends InitApache {
            private string $forcedProject;

            /** @param array<int, mixed> $args */
            public function __construct(array $args, string $forcedProject)
            {
                $this->forcedProject = $forcedProject;
                parent::__construct($args);
            }

            protected function determineProjectRoot(): string
            {
                return $this->forcedProject;
            }

            protected function collectLibraryPackagePathCandidates(): array
            {
                return [$this->forcedProject . '/not-a-library'];
            }
        };

        ob_start();
        $ok = $init->execute();
        ob_end_clean();
        $this->assertFalse($ok);
        $this->assertFileDoesNotExist($project . '/index.php');
        $this->assertFileDoesNotExist($project . '/app');
        $this->assertFileDoesNotExist($project . '/.env.example');
        $this->assertDirectoryDoesNotExist($project . '/app');
    }

    public function testUnresolvedSymlinkCandidateIsRejected(): void
    {
        $link = $this->root . '/broken-link';
        @unlink($link);
        if (!@symlink($this->root . '/does-not-exist-' . bin2hex(random_bytes(2)), $link)) {
            $this->markTestSkipped('Unable to create symlink in this environment');
        }

        $init = new InitApache(['--non-interactive']);
        $this->assertNull(
            (new ReflectionClass($init))->getMethod('verifyLibraryPackageRoot')->invoke($init, $link)
        );
    }

    public function testEarlyProjectWithoutAppStillResolvesLibraryPackagePath(): void
    {
        $project = $this->root . '/no-app-yet';
        mkdir($project, 0777, true);
        file_put_contents($project . '/composer.json', json_encode(['name' => 'tmp/no-app']));

        $init = new class(['--non-interactive'], $project) extends InitApache {
            private string $forcedProject;

            /** @param array<int, mixed> $args */
            public function __construct(array $args, string $forcedProject)
            {
                $this->forcedProject = $forcedProject;
                parent::__construct($args);
            }

            protected function determineProjectRoot(): string
            {
                return $this->forcedProject;
            }
        };

        $ref = new ReflectionClass($init);
        ob_start();
        $ref->getMethod('initializeProject')->invoke($init);
        ob_end_clean();
        $this->assertSame($project, $ref->getProperty('basePath')->getValue($init));
        $this->assertSame($this->libraryRoot, $ref->getProperty('packagePath')->getValue($init));
        $this->assertDirectoryDoesNotExist($project . '/app');
    }

    /**
     * @return non-empty-string
     */
    private function invokeDeterminePackagePath(AbstractInit $init): string
    {
        $method = new ReflectionMethod($init, 'determinePackagePath');
        ob_start();
        $path = $method->invoke($init);
        ob_end_clean();
        $this->assertIsString($path);
        $this->assertNotSame('', $path);

        return $path;
    }

    private function readComposerName(string $packageRoot): string
    {
        $json = json_decode((string) file_get_contents($packageRoot . '/composer.json'), true);
        $this->assertIsArray($json);

        return (string) ($json['name'] ?? '');
    }

    /**
     * Boot InitApache with project/package paths for production copyScaffoldFile exercises.
     */
    private function bootScaffoldInit(string $project, string $packageRoot): InitApache
    {
        $init = new InitApache(['--non-interactive']);
        $ref = new ReflectionClass($init);
        ob_start();
        $ref->getMethod('initializeProject')->invoke($init);
        ob_end_clean();
        $ref->getProperty('basePath')->setValue($init, $project);
        $ref->getProperty('packagePath')->setValue($init, $packageRoot);
        $ref->getProperty('initFiles')->setValue(
            $init,
            new InitFileOperations(
                true,
                static function (string $m): void {},
                static function (string $m): void {},
                $project,
            )
        );

        return $init;
    }

    private function makeMinimalLibraryFixture(string $name): string
    {
        $dir = $this->root . '/' . $name;
        mkdir($dir . '/src/startup/apache', 0777, true);
        mkdir($dir . '/src/startup/common', 0777, true);
        file_put_contents($dir . '/composer.json', json_encode(['name' => 'gemvc/library']));
        // Default fixture has no index.php so callers can test empty vs populated mandatory templates.
        $real = realpath($dir);
        $this->assertNotFalse($real);

        return $real;
    }

    private function removeTree(string $path): void
    {
        if (!is_dir($path) && !is_link($path)) {
            return;
        }
        if (is_link($path) || is_file($path)) {
            @unlink($path);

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
