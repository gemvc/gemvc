<?php

declare(strict_types=1);

namespace Tests\Unit\CLI;

use PHPUnit\Framework\TestCase;

/**
 * Phase 1a subprocess regression tests against workspace bin/gemvc.
 *
 * Baseline at authoring time (do not edit vendor to "fix" drift):
 * - gemvc/cli-base 1.0.1 @ 84a832c66f1e52ad10c9501376a7ddd2a4ff60c5
 * - gemvc/cli-dev 1.3.0 @ 79e7e0d9a7aaf30c260ac5cc18cf0f0f000174ff
 * - library workspace source via Composer root package path install
 *
 * Fixtures are loaded through php -d auto_prepend_file=... so composer.json /
 * vendor packages remain untouched.
 */
final class BinGemvcExitCodeTest extends TestCase
{
    private string $binGemvc;
    private string $prependFile;
    private string $projectRoot;

    protected function setUp(): void
    {
        $this->projectRoot = dirname(__DIR__, 3);
        $bin = $this->projectRoot . '/bin/gemvc';
        $prepend = $this->projectRoot . '/tests/Fixtures/CLI/phase1a_prepend.php';

        self::assertFileExists($bin);
        self::assertFileExists($prepend);

        $this->binGemvc = $bin;
        $this->prependFile = $prepend;
    }

    /**
     * @param list<string> $args
     * @return array{exitCode: int, stdout: string, stderr: string}
     */
    private function runGemvc(array $args, bool $withFixtures = true): array
    {
        $cmd = [PHP_BINARY];
        if ($withFixtures) {
            $cmd[] = '-d';
            $cmd[] = 'auto_prepend_file=' . $this->prependFile;
        }
        $cmd[] = $this->binGemvc;
        foreach ($args as $arg) {
            $cmd[] = $arg;
        }

        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];

        $process = proc_open(
            $cmd,
            $descriptors,
            $pipes,
            $this->projectRoot,
            null
        );

        self::assertIsResource($process, 'Failed to start bin/gemvc subprocess');

        fclose($pipes[0]);
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        $exitCode = proc_close($process);

        return [
            'exitCode' => $exitCode,
            'stdout' => $stdout === false ? '' : $stdout,
            'stderr' => $stderr === false ? '' : $stderr,
        ];
    }

    public function testT01CommandReturnsTrue(): void
    {
        $result = $this->runGemvc(['phase1a:ok']);

        self::assertSame(0, $result['exitCode']);
        self::assertStringContainsString('PHASE1A_OK', $result['stdout']);
        self::assertSame('', $result['stderr']);
    }

    public function testT02CommandReturnsFalse(): void
    {
        $result = $this->runGemvc(['phase1a:fail']);

        self::assertSame(1, $result['exitCode']);
        self::assertStringContainsString('PHASE1A_FAIL', $result['stdout']);
        self::assertSame('', $result['stderr']);
    }

    public function testT03CommandThrowsException(): void
    {
        $result = $this->runGemvc(['phase1a:exception']);

        self::assertSame(1, $result['exitCode']);
        self::assertStringContainsString('phase1a-exception-message', $result['stderr']);
        self::assertStringNotContainsString('Stack trace', $result['stderr']);
        self::assertStringNotContainsString('Stack trace', $result['stdout']);
        self::assertStringNotContainsString('phase1a-exception-message', $result['stdout']);
    }

    public function testT04CommandThrowsError(): void
    {
        $result = $this->runGemvc(['phase1a:error']);

        self::assertSame(1, $result['exitCode']);
        self::assertStringContainsString('phase1a-error-message', $result['stderr']);
        self::assertStringNotContainsString('Stack trace', $result['stderr']);
        self::assertStringNotContainsString('phase1a-error-message', $result['stdout']);
    }

    public function testT05CommandConstructorThrowsThrowable(): void
    {
        $result = $this->runGemvc(['phase1a:ctorfail']);

        self::assertSame(1, $result['exitCode']);
        self::assertStringContainsString('phase1a-ctor-failure', $result['stderr']);
        self::assertStringNotContainsString('Stack trace', $result['stderr']);
        self::assertStringNotContainsString('phase1a-ctor-failure', $result['stdout']);
    }

    public function testT06LegacyCommandCallsError(): void
    {
        $result = $this->runGemvc(['phase1a:legacyerror']);

        self::assertSame(1, $result['exitCode']);
        self::assertStringContainsString('phase1a-legacy-error', $result['stdout']);
        self::assertStringNotContainsString('SHOULD_NOT_PRINT', $result['stdout']);
    }

    public function testT07LegacyCommandCallsSuccess(): void
    {
        $result = $this->runGemvc(['phase1a:legacysuccess']);

        self::assertSame(0, $result['exitCode']);
        self::assertStringContainsString('phase1a-legacy-success', $result['stdout']);
        self::assertStringNotContainsString('SHOULD_NOT_PRINT', $result['stdout']);
    }

    public function testT08SuccessFalseAllowsExecutionToContinue(): void
    {
        $result = $this->runGemvc(['phase1a:softsuccess']);

        self::assertSame(0, $result['exitCode']);
        self::assertStringContainsString('phase1a-soft-success', $result['stdout']);
        self::assertStringContainsString('PHASE1A_CONTINUED', $result['stdout']);
    }

    public function testT09UnknownCommand(): void
    {
        $result = $this->runGemvc(['phase1a:does-not-exist'], withFixtures: false);

        self::assertSame(1, $result['exitCode']);
        self::assertStringContainsString("Command 'phase1a:does-not-exist' not found", $result['stdout']);
    }

    public function testT10HelpLongAndShortFlags(): void
    {
        foreach (['--help', '-h'] as $flag) {
            $result = $this->runGemvc([$flag], withFixtures: false);

            self::assertSame(0, $result['exitCode'], "Expected exit 0 for {$flag}");
            self::assertStringContainsString('GEMVC Framework CLI', $result['stdout']);
            self::assertStringContainsString('Usage: gemvc <command> [options]', $result['stdout']);
        }
    }

    public function testT11CustomAppCommandResolution(): void
    {
        $result = $this->runGemvc(['phase1a:apponly']);

        self::assertSame(0, $result['exitCode']);
        self::assertStringContainsString('PHASE1A_APP_ONLY', $result['stdout']);
    }

    public function testT12FrameworkCommandPrecedence(): void
    {
        $result = $this->runGemvc(['phase1a:precedence']);

        self::assertSame(0, $result['exitCode']);
        self::assertStringContainsString('PHASE1A_FRAMEWORK', $result['stdout']);
        self::assertStringNotContainsString('PHASE1A_APP', $result['stdout']);
    }

    public function testT13ArgumentForwardingUnchanged(): void
    {
        $result = $this->runGemvc(['phase1a:args', 'alpha', '--flag', 'beta']);

        self::assertSame(0, $result['exitCode']);
        self::assertStringContainsString('PHASE1A_ARGS:["alpha","--flag","beta"]', $result['stdout']);
    }

    public function testT14AutoloadDuringResolutionThrowsException(): void
    {
        $result = $this->runGemvc(['phase1a:autoloadexc']);

        self::assertSame(1, $result['exitCode']);
        self::assertStringContainsString('phase1a-autoload-exception', $result['stderr']);
        self::assertStringNotContainsString('Stack trace', $result['stderr']);
        self::assertStringNotContainsString('Stack trace', $result['stdout']);
        self::assertStringNotContainsString('phase1a-autoload-exception', $result['stdout']);
        self::assertStringNotContainsString('PHASE1A_SHOULD_NOT_RUN_APP_AUTOLOAD_EXC', $result['stdout']);
    }

    public function testT15AutoloadDuringResolutionThrowsError(): void
    {
        $result = $this->runGemvc(['phase1a:autoloaderr']);

        self::assertSame(1, $result['exitCode']);
        self::assertStringContainsString('phase1a-autoload-error', $result['stderr']);
        self::assertStringNotContainsString('Stack trace', $result['stderr']);
        self::assertStringNotContainsString('Stack trace', $result['stdout']);
        self::assertStringNotContainsString('phase1a-autoload-error', $result['stdout']);
        self::assertStringNotContainsString('PHASE1A_SHOULD_NOT_RUN_APP_AUTOLOAD_ERR', $result['stdout']);
    }
}
