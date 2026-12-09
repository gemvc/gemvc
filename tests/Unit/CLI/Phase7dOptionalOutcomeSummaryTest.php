<?php

declare(strict_types=1);

namespace Tests\Unit\CLI;

use Gemvc\CLI\AbstractInit;
use Gemvc\CLI\Commands\OptionalToolsInstaller;
use PHPUnit\Framework\TestCase;

/**
 * Phase 7d Slice B: optional outcome collection and mixed final summary.
 */
final class Phase7dOptionalOutcomeSummaryTest extends TestCase
{
    private string $project;

    protected function setUp(): void
    {
        parent::setUp();
        $this->project = sys_get_temp_dir() . '/gemvc-p7d-summary-' . bin2hex(random_bytes(4));
        mkdir($this->project . '/bin', 0777, true);
    }

    protected function tearDown(): void
    {
        $this->removeTree($this->project);
        parent::tearDown();
    }

    public function testSummaryDistinguishesMandatorySuccessFromOptionalFailures(): void
    {
        $installer = $this->makeHarness();
        $installer->seedOutcomes([
            'local_wrapper' => ['status' => 'completed', 'reason' => 'unix_wrapper_created'],
            'global_cli' => ['status' => 'skipped', 'reason' => 'user_decline'],
            'docker_config' => ['status' => 'completed', 'reason' => 'compose_ready'],
            'docker_build' => ['status' => 'failed', 'reason' => 'compose_up_failed'],
            'optional_tools' => ['status' => 'partial', 'reason' => 'aggregated_from_tools'],
            'optional_tools.phpstan' => ['status' => 'completed', 'reason' => 'configuration_created'],
            'optional_tools.phpunit' => ['status' => 'failed', 'reason' => 'package_install_failed'],
            'optional_tools.pest' => ['status' => 'skipped', 'reason' => 'user_decline'],
        ]);

        $out = $installer->renderSummary();
        $this->assertStringContainsString('mandatory installation succeeded', $out);
        $this->assertStringContainsString('MANDATORY SUCCESS (optional incomplete)', $out);
        $this->assertStringContainsString('Docker build/start: failed (compose_up_failed)', $out);
        $this->assertStringContainsString('phpunit: failed', $out);
        $this->assertStringContainsString('containers were not verified running', $out);
        $this->assertStringNotContainsString('compose up completed', $out);
        // Must not claim Docker is running solely because compose was configured.
        $this->assertStringNotContainsString('Docker is installed and running', $out);
    }

    public function testSummaryDoesNotInferDockerFromComposeFileAlone(): void
    {
        file_put_contents($this->project . '/docker-compose.yml', "services: {}\n");
        $installer = $this->makeHarness();
        $installer->seedOutcomes([
            'docker_config' => ['status' => 'skipped', 'reason' => 'existing_compose_preserved'],
            'docker_build' => ['status' => 'skipped', 'reason' => 'docker_config_not_ready'],
        ]);
        $out = $installer->renderSummary();
        $this->assertStringContainsString('Docker services were not configured in this run', $out);
        $this->assertStringNotContainsString('compose up completed', $out);
    }

    public function testLegacyOptionalToolsWithoutGetterIsUnconfirmed(): void
    {
        $installer = $this->makeHarness();
        $legacy = new class($this->project, $this->project, true) extends OptionalToolsInstaller {
            public function offerOptionalTools(): void
            {
                // Released 1.3.0 style: no getOptionalToolsSessionOutcomes.
            }
        };
        // Remove getter via anonymous class that doesn't inherit the new method... 
        // OptionalToolsInstaller now has the method in WT. Simulate unavailability:
        $fake = new class {
            public function offerOptionalTools(): void
            {
            }
        };
        $installer->captureToolsPublic($fake);
        $outcomes = $installer->getOptionalOperationOutcomes();
        $this->assertSame('unconfirmed', $outcomes['optional_tools']['status']);
        $this->assertStringContainsString('f96', strtolower((string) $outcomes['optional_tools']['reason']));
        unset($legacy);
    }

    public function testAllCompletedOptionalKeepsPlainSuccessTitle(): void
    {
        $installer = $this->makeHarness();
        $installer->seedOutcomes([
            'local_wrapper' => ['status' => 'completed', 'reason' => 'unix_wrapper_created'],
            'global_cli' => ['status' => 'skipped', 'reason' => 'user_decline'],
            'docker_config' => ['status' => 'skipped', 'reason' => 'no_services_selected'],
            'docker_build' => ['status' => 'skipped', 'reason' => 'docker_config_not_ready'],
            'optional_tools' => ['status' => 'skipped', 'reason' => 'non_interactive'],
        ]);
        $out = $installer->renderSummary();
        $this->assertStringContainsString('✓ SUCCESS! ✓', $out);
        $this->assertStringNotContainsString('optional incomplete', $out);
    }

    /**
     * @return object&AbstractInit&object{
     *   seedOutcomes: callable,
     *   renderSummary: callable,
     *   captureToolsPublic: callable
     * }
     */
    private function makeHarness(): object
    {
        $project = $this->project;

        return new class($project) extends AbstractInit {
            public function __construct(string $basePath)
            {
                $this->basePath = $basePath;
                $this->packagePath = dirname(__DIR__, 3);
                $this->nonInteractive = true;
                $this->databaseDriver = 'mysql';
            }

            protected function getWebserverType(): string
            {
                return 'openswoole';
            }

            protected function getDefaultPort(): int
            {
                return 9501;
            }

            protected function getWebserverSpecificDirectories(): array
            {
                return [];
            }

            protected function copyWebserverSpecificFiles(): void
            {
            }

            protected function getWebserverSpecificFileMappings(): array
            {
                return [];
            }

            protected function getStartCommand(): string
            {
                return 'php bin/console';
            }

            /**
             * @param array<string, array{status: string, reason: string|null}> $outcomes
             */
            public function seedOutcomes(array $outcomes): void
            {
                $this->optionalOperationOutcomes = $outcomes;
            }

            public function renderSummary(): string
            {
                ob_start();
                $this->displaySuccessGraphic();

                return (string) ob_get_clean();
            }

            public function captureToolsPublic(object $installer): void
            {
                $ref = new \ReflectionClass($this);
                $method = $ref->getMethod('captureOptionalToolsOutcomes');
                $method->invoke($this, $installer);
            }
        };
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
