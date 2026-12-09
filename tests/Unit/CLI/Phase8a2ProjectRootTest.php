<?php

declare(strict_types=1);

namespace Tests\Unit\CLI;

use PHPUnit\Framework\TestCase;

/**
 * Phase 8a.2 unit regressions (F-97 / F-104–F-112).
 *
 * Handcrafted proxy fixtures here are intentionally NOT Composer-generated.
 * Genuine Composer proxy coverage lives in Phase8a2ComposerIntegrationTest.
 */
final class Phase8a2ProjectRootTest extends TestCase
{
    private string $root = '';
    private string $libraryRoot = '';
    private string $libraryBin = '';
    private string $libraryAutoload = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = sys_get_temp_dir() . '/gemvc-p8a2u-' . bin2hex(random_bytes(4));
        mkdir($this->root, 0777, true);
        $this->libraryRoot = dirname(__DIR__, 3);
        $this->libraryBin = $this->libraryRoot . '/bin/gemvc';
        $this->libraryAutoload = $this->libraryRoot . '/vendor/autoload.php';
        $this->assertFileExists($this->libraryBin);
        $this->assertFileExists($this->libraryAutoload);
    }

    protected function tearDown(): void
    {
        $this->removeTree($this->root);
        parent::tearDown();
    }

    public function testHandcraftedProxyPrefersComposerGlobalsOverForeignDecoy(): void
    {
        $consumer = $this->makeGemvcConsumerSkeleton('consumer');
        $other = $this->root . '/other';
        mkdir($other . '/vendor', 0777, true);

        $marker = $consumer . '/.autoload-marker';
        $this->writeTrackingAutoload($consumer, $marker, 'CONSUMER');
        file_put_contents(
            $other . '/vendor/autoload.php',
            '<?php fwrite(STDERR, "FOREIGN_AUTOLOAD\\n"); exit(42);'
        );

        $proxy = $this->writeHandcraftedProxy($consumer);
        $result = $this->runBounded([PHP_BINARY, $proxy, '--help'], $other, 15);

        $this->assertSame(0, $result['code'], $result['stderr'] . $result['stdout']);
        $this->assertFileExists($marker);
        $this->assertSame("CONSUMER\n", (string) file_get_contents($marker));
        $this->assertStringNotContainsString('FOREIGN_AUTOLOAD', $result['stderr']);
        $this->assertStringContainsString('GEMVC Framework CLI', $result['stdout']);
    }

    public function testForeignGetcwdDecoyNotExecutedForLibraryBinHelp(): void
    {
        $other = $this->root . '/noise';
        mkdir($other . '/vendor', 0777, true);
        file_put_contents(
            $other . '/vendor/autoload.php',
            '<?php fwrite(STDERR, "FOREIGN_AUTOLOAD\\n"); exit(42);'
        );

        $result = $this->runBounded([PHP_BINARY, $this->libraryBin, '--help'], $other, 15);
        $this->assertSame(0, $result['code'], $result['stderr'] . $result['stdout']);
        $this->assertStringNotContainsString('FOREIGN_AUTOLOAD', $result['stderr']);
        $this->assertStringContainsString('Project Management', $result['stdout']);
    }

    public function testProjectDependentCommandRequiresMatchingCwd(): void
    {
        $foreign = $this->root . '/foreign-cwd';
        mkdir($foreign, 0777, true);
        $result = $this->runBounded([PHP_BINARY, $this->libraryBin, 'db:migrate'], $foreign, 15);
        $this->assertSame(1, $result['code']);
        $combined = $result['stderr'] . $result['stdout'];
        $this->assertStringContainsString('Project-dependent command', $combined);
        $this->assertStringContainsString('Change directory into the project root', $combined);
        $this->assertStringContainsString($this->libraryRoot, $combined);
    }

    public function testGenericAppPlusComposerJsonIsNotAcceptedAsGemvc(): void
    {
        $laravelish = $this->root . '/laravelish';
        mkdir($laravelish . '/app', 0777, true);
        mkdir($laravelish . '/vendor/bin', 0777, true);
        file_put_contents($laravelish . '/composer.json', '{"name":"acme/laravelish"}');
        file_put_contents($laravelish . '/composer.lock', '{}');
        file_put_contents($laravelish . '/vendor/autoload.php', '<?php fwrite(STDERR, "LARAVEL_AUTOLOAD\\n");');

        $proxy = $laravelish . '/vendor/bin/gemvc';
        file_put_contents($proxy, '<?php
$GLOBALS["_composer_bin_dir"] = __DIR__;
$GLOBALS["_composer_autoload_path"] = __DIR__ . "/../autoload.php";
require ' . var_export($this->libraryBin, true) . ';
');

        $result = $this->runBounded([PHP_BINARY, $proxy, '--help'], $laravelish, 15);
        $this->assertSame(1, $result['code']);
        $combined = $result['stderr'] . $result['stdout'];
        $this->assertStringContainsString('does not identify a supported GEMVC project', $combined);
        $this->assertStringNotContainsString('LARAVEL_AUTOLOAD', $combined);
    }

    public function testGenericAppAutoloadIsNotExecutedOnReject(): void
    {
        $laravelish = $this->root . '/laravelish2';
        mkdir($laravelish . '/app', 0777, true);
        mkdir($laravelish . '/vendor/bin', 0777, true);
        file_put_contents($laravelish . '/composer.json', '{"name":"acme/laravelish"}');
        file_put_contents($laravelish . '/composer.lock', '{}');
        $marker = $laravelish . '/.executed';
        file_put_contents(
            $laravelish . '/vendor/autoload.php',
            '<?php file_put_contents(' . var_export($marker, true) . ", \"HIT\\n\");\n"
        );

        $proxy = $laravelish . '/vendor/bin/gemvc';
        file_put_contents($proxy, '<?php
$GLOBALS["_composer_bin_dir"] = __DIR__;
$GLOBALS["_composer_autoload_path"] = __DIR__ . "/../autoload.php";
require ' . var_export($this->libraryBin, true) . ';
');

        $result = $this->runBounded([PHP_BINARY, $proxy, '--help'], $laravelish, 15);
        $this->assertSame(1, $result['code']);
        $this->assertFileDoesNotExist($marker);
        $this->assertStringContainsString('does not identify a supported GEMVC project', $result['stderr'] . $result['stdout']);
    }

    public function testInvalidAuthoritativeComposerContextDoesNotFallBackToGetcwd(): void
    {
        $bad = $this->root . '/bad-composer';
        $good = $this->makeGemvcConsumerSkeleton('good-cwd');
        mkdir($bad . '/vendor/bin', 0777, true);
        file_put_contents($bad . '/composer.json', '{"name":"acme/not-gemvc"}');
        $badMarker = $bad . '/.bad';
        $goodMarker = $good . '/.good';
        file_put_contents(
            $bad . '/vendor/autoload.php',
            '<?php file_put_contents(' . var_export($badMarker, true) . ", \"BAD\\n\");\n"
        );
        $this->writeTrackingAutoload($good, $goodMarker, 'GOOD');

        $proxy = $bad . '/vendor/bin/gemvc';
        file_put_contents($proxy, '<?php
$GLOBALS["_composer_bin_dir"] = __DIR__;
$GLOBALS["_composer_autoload_path"] = __DIR__ . "/../autoload.php";
require ' . var_export($this->libraryBin, true) . ';
');

        $result = $this->runBounded([PHP_BINARY, $proxy, '--help'], $good, 15);
        $this->assertSame(1, $result['code']);
        $this->assertFileDoesNotExist($badMarker);
        $this->assertFileDoesNotExist($goodMarker);
        $this->assertStringContainsString('does not identify a supported GEMVC project', $result['stderr'] . $result['stdout']);
    }

    public function testConflictingPredefinedProjectRootFailsClosed(): void
    {
        $consumer = $this->makeGemvcConsumerSkeleton('conflict');
        $this->writeTrackingAutoload($consumer, $consumer . '/.m', 'X');
        $wrapper = $consumer . '/vendor/bin/gemvc';
        file_put_contents($wrapper, '<?php
define("PROJECT_ROOT", "/tmp/definitely-not-this-project");
$GLOBALS["_composer_bin_dir"] = __DIR__;
$GLOBALS["_composer_autoload_path"] = __DIR__ . "/../autoload.php";
require ' . var_export($this->libraryBin, true) . ';
');

        $result = $this->runBounded([PHP_BINARY, $wrapper, '--help'], $consumer, 15);
        $this->assertSame(1, $result['code']);
        $this->assertStringContainsString('Conflicting pre-defined PROJECT_ROOT', $result['stderr'] . $result['stdout']);
    }

    public function testCustomVendorDirConfigIsRejected(): void
    {
        $consumer = $this->root . '/custom-vendor';
        mkdir($consumer . '/vendor/gemvc/library', 0777, true);
        mkdir($consumer . '/vendor/bin', 0777, true);
        file_put_contents($consumer . '/composer.json', json_encode([
            'name' => 'tmp/custom-vendor',
            'config' => ['vendor-dir' => 'libs'],
        ], JSON_THROW_ON_ERROR));
        file_put_contents(
            $consumer . '/vendor/gemvc/library/composer.json',
            '{"name":"gemvc/library"}'
        );
        $marker = $consumer . '/.custom';
        file_put_contents(
            $consumer . '/vendor/autoload.php',
            '<?php file_put_contents(' . var_export($marker, true) . ", \"HIT\\n\");\n"
            . 'require ' . var_export($this->libraryAutoload, true) . ";\n"
        );
        $proxy = $consumer . '/vendor/bin/gemvc';
        file_put_contents($proxy, '<?php
$GLOBALS["_composer_bin_dir"] = __DIR__;
$GLOBALS["_composer_autoload_path"] = __DIR__ . "/../autoload.php";
require ' . var_export($this->libraryBin, true) . ';
');

        $result = $this->runBounded([PHP_BINARY, $proxy, '--help'], $consumer, 15);
        $this->assertSame(1, $result['code']);
        $this->assertFileDoesNotExist($marker);
        $combined = $result['stderr'] . $result['stdout'];
        $this->assertStringContainsString('vendor-dir', $combined);
    }

    public function testFailClosedWhenNoSafeProjectCanBeResolved(): void
    {
        $empty = $this->root . '/empty-cwd';
        mkdir($empty, 0777, true);
        $orphanBin = $empty . '/orphan-gemvc';
        copy($this->libraryBin, $orphanBin);

        $result = $this->runBounded([PHP_BINARY, $orphanBin, '--help'], $empty, 15);
        $this->assertSame(1, $result['code']);
        $this->assertStringContainsString('Could not safely resolve', $result['stderr'] . $result['stdout']);
    }

    public function testMalformedComposerAutoloadPathTypeFailsClosed(): void
    {
        $consumer = $this->makeGemvcConsumerSkeleton('bad-type');
        $this->writeTrackingAutoload($consumer, $consumer . '/.m', 'X');
        $proxy = $consumer . '/vendor/bin/gemvc';
        file_put_contents($proxy, '<?php
$GLOBALS["_composer_autoload_path"] = ["not", "a", "string"];
$GLOBALS["_composer_bin_dir"] = __DIR__;
require ' . var_export($this->libraryBin, true) . ';
');
        $result = $this->runBounded([PHP_BINARY, $proxy, '--help'], $consumer, 15);
        $this->assertSame(1, $result['code']);
        $this->assertStringContainsString('invalid type', $result['stderr'] . $result['stdout']);
        $this->assertFileDoesNotExist($consumer . '/.m');
    }

    public function testPresentNullComposerAutoloadPathFailsClosed(): void
    {
        $consumer = $this->makeGemvcConsumerSkeleton('null-autoload');
        $this->writeTrackingAutoload($consumer, $consumer . '/.m', 'X');
        $proxy = $consumer . '/vendor/bin/gemvc';
        file_put_contents($proxy, '<?php
$GLOBALS["_composer_autoload_path"] = null;
$GLOBALS["_composer_bin_dir"] = __DIR__;
require ' . var_export($this->libraryBin, true) . ';
');
        $result = $this->runBounded([PHP_BINARY, $proxy, '--help'], $consumer, 15);
        $this->assertSame(1, $result['code']);
        $this->assertStringContainsString('invalid type', $result['stderr'] . $result['stdout']);
        $this->assertFileDoesNotExist($consumer . '/.m');
    }

    public function testPresentNullComposerBinDirFailsClosed(): void
    {
        $consumer = $this->makeGemvcConsumerSkeleton('null-bindir');
        $this->writeTrackingAutoload($consumer, $consumer . '/.m', 'X');
        $proxy = $consumer . '/vendor/bin/gemvc';
        file_put_contents($proxy, '<?php
$GLOBALS["_composer_autoload_path"] = __DIR__ . "/../autoload.php";
$GLOBALS["_composer_bin_dir"] = null;
require ' . var_export($this->libraryBin, true) . ';
');
        $result = $this->runBounded([PHP_BINARY, $proxy, '--help'], $consumer, 15);
        $this->assertSame(1, $result['code']);
        $this->assertStringContainsString('invalid type', $result['stderr'] . $result['stdout']);
        $this->assertFileDoesNotExist($consumer . '/.m');
    }

    public function testInconsistentAuthoritativeAutoloadCandidateRejected(): void
    {
        $consumer = $this->makeGemvcConsumerSkeleton('inconsistent-autoload');
        $other = $this->makeGemvcConsumerSkeleton('other-autoload');
        $marker = $consumer . '/.m';
        $otherMarker = $other . '/.other';
        $this->writeTrackingAutoload($consumer, $marker, 'CONSUMER');
        $this->writeTrackingAutoload($other, $otherMarker, 'OTHER');

        $proxy = $consumer . '/vendor/bin/gemvc';
        file_put_contents($proxy, '<?php
$GLOBALS["_composer_bin_dir"] = __DIR__;
// Authoritative path points at another project\'s autoload while bin-dir is this project.
$GLOBALS["_composer_autoload_path"] = ' . var_export($other . '/vendor/autoload.php', true) . ';
require ' . var_export($this->libraryBin, true) . ';
');
        $result = $this->runBounded([PHP_BINARY, $proxy, '--help'], $consumer, 15);
        $this->assertSame(1, $result['code']);
        $this->assertFileDoesNotExist($marker);
        $this->assertFileDoesNotExist($otherMarker);
        $combined = $result['stderr'] . $result['stdout'];
        $this->assertTrue(
            str_contains($combined, 'inconsistent')
            || str_contains($combined, 'supported GEMVC project')
            || str_contains($combined, 'vendor-dir'),
            $combined
        );
    }

    public function testEmptyComposerAutoloadPathFailsClosed(): void
    {
        $consumer = $this->makeGemvcConsumerSkeleton('empty-path');
        $this->writeTrackingAutoload($consumer, $consumer . '/.m', 'X');
        $proxy = $consumer . '/vendor/bin/gemvc';
        file_put_contents($proxy, '<?php
$GLOBALS["_composer_autoload_path"] = "";
$GLOBALS["_composer_bin_dir"] = __DIR__;
require ' . var_export($this->libraryBin, true) . ';
');
        $result = $this->runBounded([PHP_BINARY, $proxy, '--help'], $consumer, 15);
        $this->assertSame(1, $result['code']);
        $this->assertStringContainsString('empty string', $result['stderr'] . $result['stdout']);
    }

    public function testInconsistentComposerBinDirFailsClosed(): void
    {
        $consumer = $this->makeGemvcConsumerSkeleton('bad-bindir');
        $this->writeTrackingAutoload($consumer, $consumer . '/.m', 'X');
        $proxy = $consumer . '/vendor/bin/gemvc';
        file_put_contents($proxy, '<?php
$GLOBALS["_composer_autoload_path"] = __DIR__ . "/../autoload.php";
$GLOBALS["_composer_bin_dir"] = "/tmp";
require ' . var_export($this->libraryBin, true) . ';
');
        $result = $this->runBounded([PHP_BINARY, $proxy, '--help'], $consumer, 15);
        $this->assertSame(1, $result['code']);
        $this->assertStringContainsString('inconsistent', strtolower($result['stderr'] . $result['stdout']));
        $this->assertFileDoesNotExist($consumer . '/.m');
    }

    public function testSymlinkedAutoloadIntoOtherProjectIsRejected(): void
    {
        $projectA = $this->makeGemvcConsumerSkeleton('symlink-a');
        $projectB = $this->makeGemvcConsumerSkeleton('symlink-b');
        $markerB = $projectB . '/.b-hit';
        $this->writeTrackingAutoload($projectB, $markerB, 'B');
        @unlink($projectA . '/vendor/autoload.php');
        $this->assertTrue(symlink($projectB . '/vendor/autoload.php', $projectA . '/vendor/autoload.php'));

        $proxy = $this->writeHandcraftedProxy($projectA);
        $result = $this->runBounded([PHP_BINARY, $proxy, '--help'], $projectA, 15);
        $this->assertSame(1, $result['code']);
        $this->assertFileDoesNotExist($markerB);
        $combined = $result['stderr'] . $result['stdout'];
        $this->assertTrue(
            str_contains($combined, 'inconsistent')
            || str_contains($combined, 'supported GEMVC project')
            || str_contains($combined, 'symlink'),
            $combined
        );
    }

    public function testBrokenLauncherDoesNotFallBackToForeignGemvcCwd(): void
    {
        $projectA = $this->makeGemvcConsumerSkeleton('broken-a');
        $projectB = $this->makeGemvcConsumerSkeleton('valid-b');
        $markerB = $projectB . '/.b-hit';
        $this->writeTrackingAutoload($projectB, $markerB, 'B');
        @unlink($projectA . '/vendor/autoload.php');

        $proxy = $projectA . '/vendor/bin/gemvc';
        file_put_contents($proxy, '<?php
$GLOBALS["_composer_bin_dir"] = __DIR__;
$GLOBALS["_composer_autoload_path"] = __DIR__ . "/../autoload.php";
require ' . var_export($this->libraryBin, true) . ';
');
        $result = $this->runBounded([PHP_BINARY, $proxy, 'db:init'], $projectB, 15);
        $this->assertSame(1, $result['code']);
        $this->assertFileDoesNotExist($markerB);
        $this->assertFileDoesNotExist($projectA . '/database/gemvc.sqlite');
        $this->assertFileDoesNotExist($projectB . '/database/gemvc.sqlite');
        $combined = $result['stderr'] . $result['stdout'];
        $this->assertTrue(
            str_contains($combined, 'missing') || str_contains($combined, 'Refusing to fall back'),
            $combined
        );
    }

    public function testProjectDependentRejectedBeforeAutoloadFilesSideEffect(): void
    {
        $consumer = $this->makeGemvcConsumerSkeleton('files-gate');
        $foreign = $this->root . '/files-foreign';
        mkdir($foreign, 0777, true);
        $filesHit = $consumer . '/.autoload-files-hit';
        // Simulate Composer autoload.files by making vendor/autoload.php record a hit immediately.
        file_put_contents(
            $consumer . '/vendor/autoload.php',
            '<?php file_put_contents(' . var_export($filesHit, true) . ", \"FILES\\n\");\n"
            . 'require ' . var_export($this->libraryAutoload, true) . ";\n"
        );
        $proxy = $this->writeHandcraftedProxy($consumer);
        $denied = $this->runBounded([PHP_BINARY, $proxy, 'db:init'], $foreign, 15);
        $this->assertSame(1, $denied['code']);
        $this->assertFileDoesNotExist($filesHit);
        $this->assertStringContainsString('Project-dependent command', $denied['stderr'] . $denied['stdout']);

        $ok = $this->runBounded([PHP_BINARY, $proxy, '--help'], $foreign, 15);
        $this->assertSame(0, $ok['code'], $ok['stderr'] . $ok['stdout']);
        $this->assertFileExists($filesHit);
    }

    public function testNonCommandExecuteCompatibleExtensionDispatches(): void
    {
        $consumer = $this->makeGemvcConsumerSkeleton('ext-cmd');
        mkdir($consumer . '/app/CLI/commands', 0777, true);
        file_put_contents($consumer . '/app/CLI/commands/Phase8a2Plain.php', <<<'PHP'
<?php
namespace App\CLI\Commands;
final class Phase8a2Plain
{
    /** @param list<string> $args */
    public function __construct(private array $args = []) {}
    public function execute(): bool
    {
        $root = dirname(__DIR__, 3);
        file_put_contents($root . '/.plain-ran', implode(',', $this->args));
        return true;
    }
}
PHP);
        $this->writeAppCommandAutoload($consumer);
        $proxy = $this->writeHandcraftedProxy($consumer);
        $result = $this->runBounded([PHP_BINARY, $proxy, 'phase8a2:plain', 'ok'], $consumer, 15);
        $this->assertSame(0, $result['code'], $result['stderr'] . $result['stdout']);
        $this->assertFileExists($consumer . '/.plain-ran');
        $this->assertSame('ok', trim((string) file_get_contents($consumer . '/.plain-ran')));
    }

    public function testInvalidCommandWithoutExecuteFails(): void
    {
        $consumer = $this->makeGemvcConsumerSkeleton('bad-cmd');
        mkdir($consumer . '/app/CLI/commands', 0777, true);
        file_put_contents($consumer . '/app/CLI/commands/Phase8a2Broken.php', <<<'PHP'
<?php
namespace App\CLI\Commands;
final class Phase8a2Broken
{
    public function __construct(array $args = []) {}
}
PHP);
        $this->writeAppCommandAutoload($consumer);
        $proxy = $this->writeHandcraftedProxy($consumer);
        $result = $this->runBounded([PHP_BINARY, $proxy, 'phase8a2:broken'], $consumer, 15);
        $this->assertSame(1, $result['code']);
        $this->assertStringContainsString('execute()', $result['stderr'] . $result['stdout']);
    }

    public function testLocalWrapperPatternForwardsUnderForeignCwdForHelp(): void
    {
        $consumer = $this->makeGemvcConsumerSkeleton('wrap-app');
        $other = $this->root . '/wrap-other';
        mkdir($other . '/vendor', 0777, true);
        $marker = $consumer . '/.wrap-marker';
        $this->writeTrackingAutoload($consumer, $marker, 'WRAP_OK');
        file_put_contents(
            $other . '/vendor/autoload.php',
            '<?php fwrite(STDERR, "FOREIGN_AUTOLOAD\\n"); exit(42);'
        );

        $proxy = $this->writeHandcraftedProxy($consumer);
        mkdir($consumer . '/bin', 0777, true);
        $wrapper = $consumer . '/bin/gemvc';
        file_put_contents($wrapper, "#!/usr/bin/env php\n<?php\n"
            . "\$bin = __DIR__ . '/../vendor/bin/gemvc';\n"
            . "require \$bin;\n");
        chmod($wrapper, 0755);

        $result = $this->runBounded([PHP_BINARY, $wrapper, '--help'], $other, 15);
        $this->assertSame(0, $result['code'], $result['stderr'] . $result['stdout']);
        $this->assertFileExists($marker);
        $this->assertSame("WRAP_OK\n", (string) file_get_contents($marker));
        $this->assertStringNotContainsString('FOREIGN_AUTOLOAD', $result['stderr']);
    }

    /**
     * @param list<string> $command
     * @return array{code: int, stdout: string, stderr: string}
     */
    private function runBounded(array $command, string $cwd, int $timeoutSec): array
    {
        if (!is_dir($cwd)) {
            mkdir($cwd, 0777, true);
        }
        $stdoutFile = $this->root . '/rb-out-' . bin2hex(random_bytes(3)) . '.txt';
        $stderrFile = $this->root . '/rb-err-' . bin2hex(random_bytes(3)) . '.txt';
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

    private function makeGemvcConsumerSkeleton(string $name): string
    {
        $dir = $this->root . '/' . $name;
        mkdir($dir . '/app', 0777, true);
        mkdir($dir . '/vendor/bin', 0777, true);
        mkdir($dir . '/vendor/gemvc/library', 0777, true);
        file_put_contents($dir . '/composer.json', '{"name":"tmp/' . $name . '"}');
        file_put_contents($dir . '/composer.lock', json_encode([
            'packages' => [
                ['name' => 'gemvc/library', 'version' => 'dev-main'],
            ],
        ], JSON_THROW_ON_ERROR));
        file_put_contents(
            $dir . '/vendor/gemvc/library/composer.json',
            '{"name":"gemvc/library"}'
        );

        return $dir;
    }

    private function writeTrackingAutoload(string $consumer, string $marker, string $token): void
    {
        file_put_contents(
            $consumer . '/vendor/autoload.php',
            '<?php file_put_contents(' . var_export($marker, true) . ', ' . var_export($token . "\n", true) . ");\n"
            . 'require ' . var_export($this->libraryAutoload, true) . ";\n"
        );
    }

    private function writeHandcraftedProxy(string $consumer): string
    {
        $proxy = $consumer . '/vendor/bin/gemvc';
        file_put_contents($proxy, '<?php
// Handcrafted fixture — not a Composer @generated proxy.
$GLOBALS["_composer_bin_dir"] = __DIR__;
$GLOBALS["_composer_autoload_path"] = __DIR__ . "/../autoload.php";
require ' . var_export($this->libraryBin, true) . ';
');

        return $proxy;
    }

    private function writeAppCommandAutoload(string $consumer): void
    {
        $commandsDir = $consumer . '/app/CLI/commands/';
        $autoload = $this->libraryAutoload;
        file_put_contents($consumer . '/vendor/autoload.php', <<<PHP
<?php
spl_autoload_register(static function (string \$class): void {
    \$prefix = 'App\\\\CLI\\\\Commands\\\\';
    if (!str_starts_with(\$class, \$prefix)) {
        return;
    }
    \$rel = str_replace('\\\\', '/', substr(\$class, strlen(\$prefix)));
    \$file = '{$commandsDir}' . \$rel . '.php';
    if (is_file(\$file)) {
        require_once \$file;
    }
});
require '{$autoload}';
PHP);
    }

    private function removeTree(string $path): void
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
            $file->isDir() ? @rmdir($p) : @unlink($p);
        }
        @rmdir($path);
    }
}
