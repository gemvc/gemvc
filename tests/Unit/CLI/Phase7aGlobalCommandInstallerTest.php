<?php

declare(strict_types=1);

namespace Tests\Unit\CLI;

use Gemvc\CLI\Command;
use Gemvc\CLI\FileSystemManager;
use Gemvc\CLI\InitComponents\GlobalCommandInstallerTrait;
use Gemvc\CLI\InitComponents\InitFileOperations;
use PHPUnit\Framework\TestCase;

/**
 * Phase 7a (F-34 / F-35 / F-66–F-69) — local wrappers and global symlink policy.
 *
 * Real filesystem fixtures under sys_get_temp_dir(); never mutates real /usr bins.
 */
final class Phase7aGlobalCommandInstallerTest extends TestCase
{
    private const SUBPROCESS_TIMEOUT_SEC = 15;

    private string $root = '';

    /** @var list<string> */
    private array $extraCleanup = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = sys_get_temp_dir() . '/gemvc_p7a_' . bin2hex(random_bytes(4));
        mkdir($this->root . '/bin', 0777, true);
        mkdir($this->root . '/vendor/bin', 0777, true);
        $this->seedVendorBinaryStub($this->root);
    }

    protected function tearDown(): void
    {
        foreach ($this->extraCleanup as $path) {
            if (is_link($path) || is_file($path)) {
                @unlink($path);
            } elseif (is_dir($path)) {
                $this->removeTree($path);
            }
        }
        $this->extraCleanup = [];
        $this->removeTree($this->root);
        parent::tearDown();
    }

    public function testFreshUnixWrapperCreationIsExecutable(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            $this->markTestSkipped('Unix wrapper executable bit is POSIX-focused');
        }
        $installer = $this->installer($this->root, true);
        ob_start();
        $installer->exposeCreateLocalWrapper();
        ob_end_clean();

        $path = $this->root . '/bin/gemvc';
        $this->assertFileExists($path);
        $this->assertSame($installer->exposeUnixContents(), (string) file_get_contents($path));
        $this->assertTrue(is_executable($path));
        $this->assertSame('created', $installer->exposeUnixOutcome());
        $this->assertTrue($installer->exposeIsVerified($path));
    }

    public function testByteIdenticalWrapperUnchangedWithoutChmod(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            $this->markTestSkipped('POSIX mode preservation');
        }
        $path = $this->root . '/bin/gemvc';
        $installer = $this->installer($this->root, true);
        $content = $installer->exposeUnixContents();
        file_put_contents($path, $content);
        chmod($path, 0755);
        // Keep executable canonical; custom mode other than umask default still preserved on UNCHANGED
        chmod($path, 0755);

        ob_start();
        $installer->exposeCreateLocalWrapper();
        ob_end_clean();

        $this->assertSame($content, (string) file_get_contents($path));
        $this->assertSame('unchanged', $installer->exposeUnixOutcome());
        $this->assertTrue($installer->exposeIsVerified($path));
    }

    public function testCustomWrapperPreservedButNotVerified(): void
    {
        $path = $this->root . '/bin/gemvc';
        $custom = "#!/bin/sh\necho custom\n";
        file_put_contents($path, $custom);
        if (PHP_OS_FAMILY !== 'Windows') {
            chmod($path, 0711);
        }

        $installer = $this->installer($this->root, true);
        ob_start();
        $installer->exposeCreateLocalWrapper();
        ob_end_clean();

        $this->assertSame($custom, (string) file_get_contents($path));
        $this->assertSame('preserved', $installer->exposeUnixOutcome());
        $this->assertFalse($installer->exposeIsVerified($path));
        if (PHP_OS_FAMILY !== 'Windows') {
            $this->assertSame(0711, fileperms($path) & 0777);
        }
    }

    public function testCreateGlobalCommandDoesNotOfferGlobalForPreservedCustom(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            $this->markTestSkipped('Global install is POSIX-focused');
        }
        file_put_contents($this->root . '/bin/gemvc', "#!/bin/sh\necho custom\n");
        chmod($this->root . '/bin/gemvc', 0755);

        $globalDir = $this->root . '/global-bin';
        mkdir($globalDir);
        $installer = $this->installer($this->root, false);
        $installer->globalDirs = [$globalDir];
        $installer->pathDiscovery = ['status' => 'absent', 'path' => null];
        $installer->consent = true;

        ob_start();
        $installer->exposeCreateGlobalCommand();
        $out = (string) ob_get_clean();

        $this->assertStringContainsString('not a verified canonical', $out);
        $this->assertStringContainsString('preserved', strtolower($out));
        $this->assertFileDoesNotExist($globalDir . '/gemvc');
        $this->assertFalse($installer->promptCalled);
    }

    public function testCreateGlobalCommandOffersGlobalOnlyForVerifiedWrapper(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            $this->markTestSkipped('Global install is POSIX-focused');
        }
        $globalDir = $this->root . '/global-bin';
        mkdir($globalDir);
        $installer = $this->installer($this->root, false);
        $installer->globalDirs = [$globalDir];
        $installer->pathDiscovery = ['status' => 'absent', 'path' => null];
        $installer->consent = true;

        ob_start();
        $installer->exposeCreateGlobalCommand();
        $out = (string) ob_get_clean();

        $this->assertTrue($installer->promptCalled);
        $this->assertStringContainsString('CLI commands ready', $out);
        $this->assertTrue(is_link($globalDir . '/gemvc'));
        $this->assertSame(
            realpath($this->root . '/bin/gemvc'),
            realpath($globalDir . '/gemvc')
        );
    }

    public function testSymlinkDestinationPreservedAndNotUsedAsGlobalSource(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            $this->markTestSkipped('Symlink cases are POSIX-focused');
        }
        $target = $this->root . '/bin/real-target';
        file_put_contents($target, $this->installer($this->root, true)->exposeUnixContents());
        chmod($target, 0755);
        $link = $this->root . '/bin/gemvc';
        symlink($target, $link);

        $globalDir = $this->root . '/global-bin';
        mkdir($globalDir);
        $installer = $this->installer($this->root, false);
        $installer->globalDirs = [$globalDir];
        $installer->pathDiscovery = ['status' => 'absent', 'path' => null];
        $installer->consent = true;

        ob_start();
        $installer->exposeCreateGlobalCommand();
        $out = (string) ob_get_clean();

        $this->assertTrue(is_link($link));
        $this->assertSame($target, readlink($link));
        $this->assertStringContainsString('not a verified canonical', $out);
        $this->assertFileDoesNotExist($globalDir . '/gemvc');
    }

    public function testAttemptGlobalRejectsSymlinkSourceEvenIfBytesMatch(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            $this->markTestSkipped('Symlink cases are POSIX-focused');
        }
        $installer = $this->installer($this->root, false);
        $canonical = $installer->exposeUnixContents();
        $target = $this->root . '/bin/canonical-target';
        file_put_contents($target, $canonical);
        chmod($target, 0755);
        symlink($target, $this->root . '/bin/gemvc');

        $globalDir = $this->root . '/global-bin';
        mkdir($globalDir);
        $installer->globalDirs = [$globalDir];
        $installer->pathDiscovery = ['status' => 'absent', 'path' => null];

        ob_start();
        $installer->exposeAttemptGlobalInstallation();
        $out = (string) ob_get_clean();

        $this->assertStringContainsString('symbolic link', $out);
        $this->assertFileDoesNotExist($globalDir . '/gemvc');
    }

    public function testDanglingSymlinkPreserved(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            $this->markTestSkipped('Symlink cases are POSIX-focused');
        }
        $link = $this->root . '/bin/gemvc';
        symlink($this->root . '/bin/missing-target', $link);

        $installer = $this->installer($this->root, true);
        ob_start();
        $installer->exposeCreateLocalWrapper();
        ob_end_clean();

        $this->assertSame('preserved', $installer->exposeUnixOutcome());
        $this->assertTrue(is_link($link));
        $this->assertFalse($installer->exposeIsVerified($link));
    }

    public function testNonRegularDestinationRefused(): void
    {
        $dir = $this->root . '/bin/gemvc';
        mkdir($dir);

        $installer = $this->installer($this->root, true);
        ob_start();
        $installer->exposeCreateLocalWrapper();
        ob_end_clean();

        $this->assertSame('unavailable', $installer->exposeUnixOutcome());
        $this->assertDirectoryExists($dir);
    }

    public function testNonExecutableCanonicalMarkedUnavailable(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            $this->markTestSkipped('POSIX executable checks');
        }
        $path = $this->root . '/bin/gemvc';
        $installer = $this->installer($this->root, true);
        file_put_contents($path, $installer->exposeUnixContents());
        chmod($path, 0644);

        ob_start();
        $installer->exposeCreateLocalWrapper();
        ob_end_clean();

        $this->assertSame('unavailable', $installer->exposeUnixOutcome());
        $this->assertFalse($installer->exposeIsVerified($path));
    }

    public function testWindowsBatchUsesCrlfAndPreservesCustom(): void
    {
        $path = $this->root . '/bin/gemvc.bat';
        $installer = $this->installer($this->root, true);
        $expected = $installer->exposeBatContents();
        $this->assertStringContainsString("\r\n", $expected);

        ob_start();
        $installer->exposeCreateWindowsBatch();
        ob_end_clean();
        $this->assertSame($expected, (string) file_get_contents($path));
        $this->assertSame('created', $installer->exposeBatOutcome());

        file_put_contents($path, "@echo off\r\nrem custom\r\n");
        ob_start();
        $installer->exposeCreateWindowsBatch();
        ob_end_clean();
        $this->assertStringContainsString('custom', (string) file_get_contents($path));
        $this->assertSame('preserved', $installer->exposeBatOutcome());
    }

    public function testSubclassVoidSignatureCompatibility(): void
    {
        $subclass = new class ($this->root) extends Phase7aInstallerHarness {
            public int $localCalls = 0;
            public int $batCalls = 0;
            public int $manualCalls = 0;

            public function __construct(string $basePath)
            {
                parent::__construct();
                $this->basePath = $basePath;
                $this->nonInteractive = true;
                $this->fileSystem = new FileSystemManager(true, false);
                $this->initFiles = new InitFileOperations(
                    true,
                    static function (string $m): void {
                        echo $m . "\n";
                    },
                    static function (string $m): void {
                        echo $m . "\n";
                    },
                    $basePath
                );
            }

            protected function createLocalWrapper(): void
            {
                $this->localCalls++;
                parent::createLocalWrapper();
            }

            protected function createWindowsBatch(): void
            {
                $this->batCalls++;
                parent::createWindowsBatch();
            }

            protected function displayManualInstallationInstructions(string $wrapperPath): void
            {
                $this->manualCalls++;
                parent::displayManualInstallationInstructions($wrapperPath);
            }
        };

        ob_start();
        $subclass->exposeCreateGlobalCommand();
        ob_end_clean();

        $this->assertSame(1, $subclass->localCalls);
        $this->assertSame(1, $subclass->batCalls);

        $ref = new \ReflectionMethod(Phase7aInstallerHarness::class, 'createLocalWrapper');
        $this->assertSame('void', (string) $ref->getReturnType());
        $manual = new \ReflectionMethod(Phase7aInstallerHarness::class, 'displayManualInstallationInstructions');
        $this->assertTrue($manual->getNumberOfParameters() >= 1);
    }

    public function testProjectPathWithSpacesWrapperSubprocess(): void
    {
        $spaced = $this->root . '/project with spaces';
        mkdir($spaced . '/bin', 0777, true);
        mkdir($spaced . '/vendor/bin', 0777, true);
        $this->seedVendorBinaryStub($spaced, 'echo-args');

        $installer = $this->installer($spaced, true);
        ob_start();
        $installer->exposeCreateLocalWrapper();
        ob_end_clean();

        $wrapper = $spaced . '/bin/gemvc';
        $otherCwd = $this->root . '/other-cwd';
        mkdir($otherCwd);

        $result = $this->runBounded([PHP_BINARY, $wrapper, 'alpha', 'beta gamma', ''], $otherCwd);
        $this->assertSame(0, $result['code'], $result['stderr']);
        $this->assertStringContainsString('alpha', $result['stdout']);
        $this->assertStringContainsString('beta gamma', $result['stdout']);
    }

    public function testWrapperPropagatesExitCode(): void
    {
        $this->seedVendorBinaryStub($this->root, 'exit-code');
        $installer = $this->installer($this->root, true);
        ob_start();
        $installer->exposeCreateLocalWrapper();
        ob_end_clean();

        $result = $this->runBounded([PHP_BINARY, $this->root . '/bin/gemvc', '42'], $this->root);
        $this->assertSame(42, $result['code']);
    }

    public function testMissingVendorBinaryFails(): void
    {
        @unlink($this->root . '/vendor/bin/gemvc');
        $installer = $this->installer($this->root, true);
        ob_start();
        $installer->exposeCreateLocalWrapper();
        ob_end_clean();

        $result = $this->runBounded([PHP_BINARY, $this->root . '/bin/gemvc'], $this->root);
        $this->assertNotSame(0, $result['code']);
        $this->assertStringContainsString('vendor binary not found', $result['stderr'] . $result['stdout']);
    }

    public function testNonInteractiveSkipsGlobalWithoutStdin(): void
    {
        $installer = $this->installer($this->root, true);
        $installer->consent = true;
        $installer->pathDiscovery = ['status' => 'absent', 'path' => null];
        $installer->globalDirs = [$this->root . '/global-bin'];
        mkdir($installer->globalDirs[0]);

        ob_start();
        $installer->exposeCreateGlobalCommand();
        $out = (string) ob_get_clean();

        $this->assertStringContainsString('non-interactive', $out);
        $this->assertFalse($installer->promptCalled);
        $this->assertFileDoesNotExist($installer->globalDirs[0] . '/gemvc');
    }

    public function testPathDiscoveryFailureBlocksInstall(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            $this->markTestSkipped('Global symlink install is POSIX-focused');
        }
        $globalDir = $this->root . '/global-bin';
        mkdir($globalDir);
        $installer = $this->installer($this->root, false);
        ob_start();
        $installer->exposeCreateLocalWrapper();
        ob_end_clean();
        $installer->globalDirs = [$globalDir];
        $installer->pathDiscovery = ['status' => 'failed', 'path' => null];
        $installer->consent = true;

        ob_start();
        $installer->exposeAttemptGlobalInstallation();
        $out = (string) ob_get_clean();

        $this->assertStringContainsString('could not verify PATH', $out);
        $this->assertFileDoesNotExist($globalDir . '/gemvc');
    }

    public function testRealControlledPathDiscoveryAbsentAndFound(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            $this->markTestSkipped('command -v PATH discovery is POSIX-focused');
        }

        $emptyPathDir = $this->root . '/empty-path';
        mkdir($emptyPathDir);
        $installer = $this->installer($this->root, true);
        // Force production discovery with isolated PATH (no gemvc).
        $installer->useProductionPathDiscovery = true;
        $installer->pathEnv = $this->buildIsolatedPathEnv($emptyPathDir);

        $absent = $installer->exposeRunPathCommandDiscovery();
        $this->assertSame('absent', $absent['status']);
        $this->assertNull($absent['path']);

        // Place a decoy gemvc on PATH and discover it.
        $decoyDir = $this->root . '/decoy-path';
        mkdir($decoyDir);
        $decoy = $decoyDir . '/gemvc';
        file_put_contents($decoy, "#!/bin/sh\necho decoy\n");
        chmod($decoy, 0755);
        $installer->pathEnv = $this->buildIsolatedPathEnv($decoyDir);

        $found = $installer->exposeRunPathCommandDiscovery();
        $this->assertSame('found', $found['status']);
        $this->assertNotNull($found['path']);
        $this->assertSame(realpath($decoy), realpath((string) $found['path']));
    }

    public function testRealPathDiscoveryFailureViaUnusableShell(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            $this->markTestSkipped('PATH discovery shell probe is POSIX-focused');
        }

        $installer = $this->installer($this->root, true);
        $installer->useProductionPathDiscovery = true;
        $installer->pathEnv = $this->buildIsolatedPathEnv($this->root . '/empty-path');
        mkdir($this->root . '/empty-path');
        $installer->pathDiscoveryShell = $this->root . '/no-such-shell-' . bin2hex(random_bytes(3));

        $failed = $installer->exposeRunPathCommandDiscovery();
        $this->assertSame('failed', $failed['status']);
        $this->assertNull($failed['path']);

        // Unexpected non-zero exit (not command-not-found's exit 1) must also be failed.
        $oddShell = $this->root . '/odd-sh';
        file_put_contents($oddShell, "#!/bin/sh\nexit 99\n");
        chmod($oddShell, 0755);
        $installer->pathDiscoveryShell = $oddShell;
        $failedOdd = $installer->exposeRunPathCommandDiscovery();
        $this->assertSame('failed', $failedOdd['status']);
    }

    public function testWrapperSelfRecursionViaSymlinkFailsBounded(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            $this->markTestSkipped('Symlink self-recursion check is POSIX-focused');
        }

        $installer = $this->installer($this->root, true);
        ob_start();
        $installer->exposeCreateLocalWrapper();
        ob_end_clean();

        @unlink($this->root . '/vendor/bin/gemvc');
        symlink($this->root . '/bin/gemvc', $this->root . '/vendor/bin/gemvc');

        $result = $this->runBounded([PHP_BINARY, $this->root . '/bin/gemvc', 'x'], $this->root);
        $this->assertNotSame(0, $result['code']);
        $this->assertStringContainsString('self-recursion', $result['stderr'] . $result['stdout']);
        $this->assertFalse($result['timedOut']);
    }

    public function testConflictInNonWritableCandidateBlocksShadowInstall(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            $this->markTestSkipped('Global symlink install is POSIX-focused');
        }
        $conflictDir = $this->root . '/conflict-bin';
        $shadowDir = $this->root . '/shadow-bin';
        mkdir($conflictDir);
        mkdir($shadowDir);
        file_put_contents($conflictDir . '/gemvc', "#!/bin/sh\necho other\n");
        chmod($conflictDir . '/gemvc', 0755);

        $installer = $this->installer($this->root, false);
        ob_start();
        $installer->exposeCreateLocalWrapper();
        ob_end_clean();
        // First candidate not writable but has conflict; second is writable empty.
        if (!function_exists('posix_geteuid') || posix_geteuid() === 0) {
            // Still assert logical scan: conflict is detected before shadow create.
            $installer->globalDirs = [$conflictDir, $shadowDir];
        } else {
            chmod($conflictDir, 0555);
            $installer->globalDirs = [$conflictDir, $shadowDir];
        }
        $installer->pathDiscovery = ['status' => 'absent', 'path' => null];
        $installer->consent = true;

        try {
            ob_start();
            $installer->exposeAttemptGlobalInstallation();
            ob_end_clean();
            $this->assertFileDoesNotExist($shadowDir . '/gemvc');
            $this->assertFileExists($conflictDir . '/gemvc');
            $this->assertFalse(is_link($conflictDir . '/gemvc'));
        } finally {
            @chmod($conflictDir, 0755);
        }
    }

    public function testGlobalSymlinkToOtherProjectPreserved(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            $this->markTestSkipped('Global symlink install is POSIX-focused');
        }
        $other = $this->root . '/other-project/bin';
        mkdir($other, 0777, true);
        file_put_contents($other . '/gemvc', "#!/usr/bin/env php\n<?php\n");
        $otherReal = realpath($other . '/gemvc');
        $this->assertNotFalse($otherReal);

        $globalDir = $this->root . '/global-bin';
        mkdir($globalDir);
        symlink($otherReal, $globalDir . '/gemvc');

        $installer = $this->installer($this->root, false);
        ob_start();
        $installer->exposeCreateLocalWrapper();
        ob_end_clean();
        $installer->globalDirs = [$globalDir, $this->root . '/shadow-bin'];
        mkdir($this->root . '/shadow-bin');
        $installer->pathDiscovery = ['status' => 'absent', 'path' => null];
        $installer->consent = true;

        ob_start();
        $installer->exposeAttemptGlobalInstallation();
        ob_end_clean();

        $this->assertTrue(is_link($globalDir . '/gemvc'));
        $this->assertSame($otherReal, realpath($globalDir . '/gemvc'));
        $this->assertFileDoesNotExist($this->root . '/shadow-bin/gemvc');
    }

    public function testPathConflictFromDiscoveryPreventsInstall(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            $this->markTestSkipped('Global symlink install is POSIX-focused');
        }
        $other = $this->root . '/path-other';
        mkdir($other);
        file_put_contents($other . '/gemvc', "#!/bin/sh\n");
        chmod($other . '/gemvc', 0755);
        $shadow = $this->root . '/shadow-bin';
        mkdir($shadow);

        $installer = $this->installer($this->root, false);
        ob_start();
        $installer->exposeCreateLocalWrapper();
        ob_end_clean();
        $installer->globalDirs = [$shadow];
        $installer->pathDiscovery = ['status' => 'found', 'path' => $other . '/gemvc'];
        $installer->consent = true;

        ob_start();
        $installer->exposeAttemptGlobalInstallation();
        $out = (string) ob_get_clean();

        $this->assertStringContainsString('already resolves', $out);
        $this->assertFileDoesNotExist($shadow . '/gemvc');
    }

    public function testManualInstructionsQuotesPathsWithSpaces(): void
    {
        $spaced = $this->root . '/proj with spaces';
        mkdir($spaced . '/bin', 0777, true);
        $installer = $this->installer($spaced, true);
        ob_start();
        $installer->exposeCreateLocalWrapper();
        ob_end_clean();

        ob_start();
        $installer->exposeDisplayManual($spaced . '/bin/gemvc');
        $out = (string) ob_get_clean();
        $this->assertStringContainsString(escapeshellarg($spaced . '/bin/gemvc'), $out);
    }

    public function testRealDispatcherViaComposerStyleProxyAndGlobalSymlink(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            $this->markTestSkipped('POSIX symlink + dispatcher fixture');
        }

        $libraryRoot = dirname(__DIR__, 3);
        $dispatcher = $libraryRoot . '/bin/gemvc';
        if (!is_file($dispatcher)) {
            $this->markTestSkipped('Library bin/gemvc dispatcher not available');
        }

        $fixture = $this->root . '/dispatcher-fixture';
        mkdir($fixture . '/bin', 0777, true);
        mkdir($fixture . '/vendor/bin', 0777, true);
        mkdir($fixture . '/vendor/gemvc', 0777, true);
        if (!@symlink($libraryRoot, $fixture . '/vendor/gemvc/library')) {
            $this->markTestSkipped('Unable to symlink library into fixture');
        }
        file_put_contents(
            $fixture . '/vendor/autoload.php',
            "<?php\nrequire " . var_export($libraryRoot . '/vendor/autoload.php', true) . ";\n"
        );
        // Composer-style bin proxy (simplified @generated proxy including package bin).
        $proxy = <<<'PHP'
#!/usr/bin/env php
<?php
/**
 * Proxy PHP file generated by Composer
 *
 * @generated
 */
namespace Composer;

$GLOBALS['_composer_bin_dir'] = __DIR__;
$GLOBALS['_composer_autoload_path'] = __DIR__ . '/../autoload.php';

return include __DIR__ . '/../gemvc/library/bin/gemvc';
PHP;
        file_put_contents($fixture . '/vendor/bin/gemvc', $proxy);
        chmod($fixture . '/vendor/bin/gemvc', 0755);

        $installer = $this->installer($fixture, true);
        ob_start();
        $installer->exposeCreateLocalWrapper();
        ob_end_clean();
        $this->assertTrue($installer->exposeIsVerified($fixture . '/bin/gemvc'));

        $otherCwd = $this->root . '/disp-cwd';
        mkdir($otherCwd);
        $run = $this->runBounded(
            [PHP_BINARY, $fixture . '/bin/gemvc', 'definitely-not-a-command'],
            $otherCwd
        );
        // F-104: unknown commands are project-dependent; foreign CWD fails closed before discovery.
        $combined = $run['stdout'] . $run['stderr'];
        $this->assertSame(1, $run['code']);
        $this->assertStringContainsString('Project-dependent command', $combined);
        $this->assertStringContainsString('definitely-not-a-command', $combined);
        $this->assertStringContainsString('Change directory into the project root', $combined);

        // From the verified project root, unknown commands still report not found.
        $fromRoot = $this->runBounded(
            [PHP_BINARY, $fixture . '/bin/gemvc', 'definitely-not-a-command'],
            $fixture
        );
        $this->assertStringContainsString('not found', $fromRoot['stdout'] . $fromRoot['stderr']);
        $this->assertSame(1, $fromRoot['code']);

        // Args with spaces through real dispatcher path (help listing).
        $help = $this->runBounded([PHP_BINARY, $fixture . '/bin/gemvc'], $otherCwd);
        $this->assertSame(0, $help['code']);
        $this->assertStringContainsString('GEMVC', $help['stdout']);

        // Global symlink invocation
        $globalDir = $this->root . '/disp-global';
        mkdir($globalDir);
        $installer2 = $this->installer($fixture, false);
        $installer2->globalDirs = [$globalDir];
        $installer2->pathDiscovery = ['status' => 'absent', 'path' => null];
        $installer2->consent = true;
        ob_start();
        $installer2->exposeAttemptGlobalInstallation();
        ob_end_clean();
        $this->assertTrue(is_link($globalDir . '/gemvc'));

        $viaLink = $this->runBounded([PHP_BINARY, $globalDir . '/gemvc'], $otherCwd);
        $this->assertSame(0, $viaLink['code']);
        $this->assertStringContainsString('GEMVC', $viaLink['stdout']);

        // This fixture uses a handcrafted Composer-style proxy include, not a
        // `composer install`-generated vendor/bin proxy. Genuine Composer proxy
        // validation remains a release-validation requirement (no Composer download here).
        $this->assertStringContainsString('@generated', (string) file_get_contents($fixture . '/vendor/bin/gemvc'));
    }

    public function testOptionalGlobalFailureDoesNotThrow(): void
    {
        $installer = $this->installer($this->root, false);
        @unlink($this->root . '/bin/gemvc');
        $installer->globalDirs = [$this->root . '/nope'];
        $installer->pathDiscovery = ['status' => 'absent', 'path' => null];

        ob_start();
        $installer->exposeAttemptGlobalInstallation();
        $out = (string) ob_get_clean();

        $this->assertStringContainsString('Cannot create global command', $out);
    }

    /**
     * @param list<string> $cmd
     * @return array{code:int,stdout:string,stderr:string,timedOut:bool}
     */
    private function runBounded(array $cmd, string $cwd): array
    {
        $stdout = $this->root . '/sub-' . bin2hex(random_bytes(2)) . '.out';
        $stderr = $this->root . '/sub-' . bin2hex(random_bytes(2)) . '.err';
        @unlink($stdout);
        @unlink($stderr);
        $proc = proc_open(
            $cmd,
            [
                0 => ['pipe', 'r'],
                1 => ['file', $stdout, 'w'],
                2 => ['file', $stderr, 'w'],
            ],
            $pipes,
            $cwd,
            null,
            ['bypass_shell' => true]
        );
        $this->assertIsResource($proc);
        fclose($pipes[0]);

        $deadline = microtime(true) + self::SUBPROCESS_TIMEOUT_SEC;
        $timedOut = false;
        $status = ['running' => true, 'exitcode' => -1];
        do {
            $status = proc_get_status($proc);
            if (!$status['running']) {
                break;
            }
            if (microtime(true) >= $deadline) {
                $timedOut = true;
                proc_terminate($proc, 9);
                break;
            }
            usleep(20000);
        } while (true);

        $code = proc_close($proc);
        if ($status['running'] === false && isset($status['exitcode']) && $status['exitcode'] !== -1) {
            $code = $status['exitcode'];
        }
        $this->assertFalse($timedOut, 'Subprocess timed out: ' . implode(' ', $cmd));

        return [
            'code' => $code,
            'stdout' => is_file($stdout) ? (string) file_get_contents($stdout) : '',
            'stderr' => is_file($stderr) ? (string) file_get_contents($stderr) : '',
            'timedOut' => $timedOut,
        ];
    }

    /**
     * @return array<string, string>
     */
    private function buildIsolatedPathEnv(string $binDir): array
    {
        $env = [];
        foreach ($_SERVER as $key => $value) {
            if (is_string($key) && is_string($value) && preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $key) === 1) {
                $env[$key] = $value;
            }
        }
        $env['PATH'] = $binDir;
        $env['PATH'] = $binDir;

        return $env;
    }

    private function seedVendorBinaryStub(string $projectRoot, string $mode = 'echo-args'): void
    {
        $bin = $projectRoot . '/vendor/bin/gemvc';
        if ($mode === 'exit-code') {
            $code = <<<'PHP'
#!/usr/bin/env php
<?php
$code = isset($argv[1]) && is_numeric($argv[1]) ? (int) $argv[1] : 0;
exit($code);
PHP;
        } else {
            $code = <<<'PHP'
#!/usr/bin/env php
<?php
fwrite(STDOUT, implode("\n", array_slice($argv, 1)) . "\n");
exit(0);
PHP;
        }
        file_put_contents($bin, $code);
        if (PHP_OS_FAMILY !== 'Windows') {
            chmod($bin, 0755);
        }
    }

    private function installer(string $basePath, bool $nonInteractive): Phase7aInstallerHarness
    {
        $harness = new Phase7aInstallerHarness();
        $harness->basePath = $basePath;
        $harness->nonInteractive = $nonInteractive;
        $harness->fileSystem = new FileSystemManager($nonInteractive, false);
        $harness->initFiles = new InitFileOperations(
            $nonInteractive,
            static function (string $m): void {
                echo $m . "\n";
            },
            static function (string $m): void {
                echo $m . "\n";
            },
            $basePath
        );

        return $harness;
    }

    private function removeTree(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $items = scandir($dir) ?: [];
        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $path = $dir . '/' . $item;
            if (is_dir($path) && !is_link($path)) {
                $this->removeTree($path);
            } else {
                @unlink($path);
            }
        }
        @rmdir($dir);
    }
}

/**
 * @internal
 */
class Phase7aInstallerHarness extends Command
{
    use GlobalCommandInstallerTrait;

    public string $basePath = '';
    public bool $nonInteractive = false;
    public FileSystemManager $fileSystem;
    public InitFileOperations $initFiles;

    /** @var list<string> */
    public array $globalDirs = [];

    /** @var array{status:'absent'|'found'|'failed', path:?string}|null */
    public ?array $pathDiscovery = null;

    public bool $useProductionPathDiscovery = false;

    /** @var array<string, string>|null */
    public ?array $pathEnv = null;

    public ?string $pathDiscoveryShell = null;

    public bool $consent = false;

    public bool $promptCalled = false;

    public function execute(): bool
    {
        return true;
    }

    // F-103: trait provides a no-op recordOptionalOperation(); consumers need not implement it.

    public function exposeCreateLocalWrapper(): void
    {
        $this->createLocalWrapper();
    }

    public function exposeCreateWindowsBatch(): void
    {
        $this->createWindowsBatch();
    }

    public function exposeCreateGlobalCommand(): void
    {
        $this->createGlobalCommand();
    }

    public function exposeAttemptGlobalInstallation(): void
    {
        $this->attemptGlobalInstallation();
    }

    public function exposeDisplayManual(string $path): void
    {
        $this->displayManualInstallationInstructions($path);
    }

    public function exposeUnixContents(): string
    {
        return $this->unixWrapperContents();
    }

    public function exposeBatContents(): string
    {
        return $this->windowsBatchContents();
    }

    public function exposeUnixOutcome(): ?string
    {
        $ref = new \ReflectionProperty($this, 'unixWrapperOutcome');

        return $ref->getValue($this);
    }

    public function exposeBatOutcome(): ?string
    {
        $ref = new \ReflectionProperty($this, 'windowsWrapperOutcome');

        return $ref->getValue($this);
    }

    public function exposeIsVerified(string $path): bool
    {
        return $this->isVerifiedCanonicalUnixWrapper($path);
    }

    /**
     * @return array{status:'absent'|'found'|'failed', path:?string}
     */
    public function exposeRunPathCommandDiscovery(): array
    {
        return $this->runPathCommandDiscovery();
    }

    protected function globalInstallDirectories(): array
    {
        return $this->globalDirs;
    }

    protected function discoverGemvcOnPath(): array
    {
        if ($this->useProductionPathDiscovery) {
            return $this->runPathCommandDiscovery();
        }
        if ($this->pathDiscovery !== null) {
            return $this->pathDiscovery;
        }

        return ['status' => 'absent', 'path' => null];
    }

    protected function pathLookupEnvironment(): ?array
    {
        return $this->pathEnv;
    }

    protected function pathDiscoveryShellExecutable(): string
    {
        if ($this->pathDiscoveryShell !== null) {
            return $this->pathDiscoveryShell;
        }

        foreach (['/bin/sh', '/usr/bin/sh'] as $candidate) {
            if (is_file($candidate) || is_link($candidate)) {
                return $candidate;
            }
        }

        return 'sh';
    }

    protected function promptGlobalInstallConsent(): bool
    {
        $this->promptCalled = true;

        return $this->consent;
    }
}
