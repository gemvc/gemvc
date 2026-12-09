<?php

declare(strict_types=1);

namespace Tests\Unit\CLI;

use Gemvc\CLI\AbstractInit;
use Gemvc\CLI\Commands\InitApache;
use Gemvc\CLI\DockerComposeInit;
use Gemvc\CLI\DockerContainerBuilder;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Phase 7d review corrections F-98–F-103.
 */
final class Phase7dReviewCorrectionsTest extends TestCase
{
    private string $project;

    private string|false|null $prevComposerBinary = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prevComposerBinary = getenv('COMPOSER_BINARY');
        $this->project = sys_get_temp_dir() . '/gemvc-p7d-rev-' . bin2hex(random_bytes(4));
        mkdir($this->project . '/bin', 0777, true);
    }

    protected function tearDown(): void
    {
        if ($this->prevComposerBinary === false || $this->prevComposerBinary === null) {
            putenv('COMPOSER_BINARY');
            unset($_ENV['COMPOSER_BINARY']);
        } else {
            putenv('COMPOSER_BINARY=' . $this->prevComposerBinary);
            $_ENV['COMPOSER_BINARY'] = $this->prevComposerBinary;
        }
        $this->removeTree($this->project);
        parent::tearDown();
    }

    public function testExecuteResetsStaleOptionalOutcomesBetweenRuns(): void
    {
        $fake = $this->writeFakeComposer();
        putenv('COMPOSER_BINARY=' . $fake);
        $_ENV['COMPOSER_BINARY'] = $fake;

        $cwd = getcwd() ?: null;
        chdir($this->project);
        try {
            $init = new InitApache(['--non-interactive', '--sqlite']);
            $ref = new \ReflectionProperty(AbstractInit::class, 'optionalOperationOutcomes');
            $ref->setValue($init, [
                'docker_build' => ['status' => 'failed', 'reason' => 'stale_from_prior_run'],
                'optional_tools' => ['status' => 'failed', 'reason' => 'stale'],
            ]);

            ob_start();
            $ok = $init->execute();
            ob_end_clean();
            $this->assertTrue($ok);

            $outcomes = $init->getOptionalOperationOutcomes();
            $this->assertNotSame('failed', $outcomes['docker_build']['status'] ?? null);
            $this->assertNotSame('stale_from_prior_run', $outcomes['docker_build']['reason'] ?? null);
            $this->assertSame('skipped', $outcomes['docker_config']['status'] ?? null);
            $this->assertSame('skipped', $outcomes['docker_build']['status'] ?? null);
        } finally {
            if ($cwd !== null) {
                chdir($cwd);
            }
        }
    }

    /**
     * @param array<string, string> $perTool
     */
    #[DataProvider('aggregateProvider')]
    public function testOptionalToolsAggregationSemantics(array $perTool, string $expected): void
    {
        $harness = $this->makeHarness();
        $this->assertSame($expected, $harness->aggregatePublic($perTool));
    }

    /**
     * @return array<string, array{0: array<string, string>, 1: string}>
     */
    public static function aggregateProvider(): array
    {
        return [
            'completed_plus_skipped_plus_not_attempted' => [
                ['phpstan' => 'completed', 'phpunit' => 'skipped', 'pest' => 'not_attempted'],
                'completed',
            ],
            'completed_plus_failed' => [
                ['phpstan' => 'completed', 'phpunit' => 'failed', 'pest' => 'not_attempted'],
                'partial',
            ],
            'all_failed' => [
                ['phpstan' => 'failed', 'phpunit' => 'failed', 'pest' => 'not_attempted'],
                'failed',
            ],
            'all_declined' => [
                ['phpstan' => 'skipped', 'phpunit' => 'skipped', 'pest' => 'skipped'],
                'skipped',
            ],
            'none_attempted' => [
                ['phpstan' => 'not_attempted', 'phpunit' => 'not_attempted', 'pest' => 'not_attempted'],
                'not_attempted',
            ],
            'all_completed' => [
                ['phpstan' => 'completed', 'phpunit' => 'completed', 'pest' => 'completed'],
                'completed',
            ],
            'unconfirmed_alone' => [
                ['phpstan' => 'unconfirmed', 'phpunit' => 'not_attempted', 'pest' => 'skipped'],
                'unconfirmed',
            ],
            'unconfirmed_plus_completed' => [
                ['phpstan' => 'completed', 'phpunit' => 'unconfirmed', 'pest' => 'not_attempted'],
                'partial',
            ],
            'partial_plus_completed' => [
                ['phpstan' => 'completed', 'phpunit' => 'partial', 'pest' => 'skipped'],
                'partial',
            ],
        ];
    }

    public function testFailedPortReconciliationMarksDockerConfigPartialInSummary(): void
    {
        $example = (string) file_get_contents(dirname(__DIR__, 3) . '/src/startup/apache/example.env');
        // Force setInitialServerPort failure by removing APP_ENV_* keys after compose ready path.
        file_put_contents($this->project . '/.env', $example);

        $compose = new DockerComposeInit($this->project, false, 'apache', 80, 'mysql', true);
        $ref = new \ReflectionClass($compose);
        $ref->getProperty('selectedServices')->setValue($compose, ['db', 'redis', 'phpmyadmin']);
        ob_start();
        $ref->getMethod('createDockerComposeFile')->invoke($compose);
        ob_end_clean();
        $this->assertTrue($compose->isConfigurationReady());

        $harness = $this->makeDockerOfferHarness();
        $harness->injectComposeReady($compose);

        // Incompatible existing APP_ENV_PUBLIC_SERVER_PORT fails verification (F-91/F-100).
        $env = (string) file_get_contents($this->project . '/.env');
        if (preg_match('/^APP_ENV_PUBLIC_SERVER_PORT=/m', $env) === 1) {
            $env = preg_replace('/^APP_ENV_PUBLIC_SERVER_PORT=.*$/m', 'APP_ENV_PUBLIC_SERVER_PORT=9999', $env) ?? $env;
        } else {
            $env .= "APP_ENV_PUBLIC_SERVER_PORT=9999\n";
        }
        file_put_contents($this->project . '/.env', $env);

        ob_start();
        $harness->runOfferDocker();
        $out = (string) ob_get_clean();
        $outcomes = $harness->getOptionalOperationOutcomes();
        $this->assertSame('partial', $outcomes['docker_config']['status'] ?? null);
        $this->assertSame('server_port_reconciliation_failed', $outcomes['docker_config']['reason'] ?? null);
        $this->assertSame('skipped', $outcomes['docker_build']['status'] ?? null);
        $this->assertFalse($harness->automationReadyPublic());

        $summary = $harness->renderSummary();
        $this->assertStringContainsString('Docker configuration: partial', $summary);
        $this->assertStringContainsString('Docker configuration is incomplete', $summary);
        $this->assertStringNotContainsString('compose up completed', $summary);
        unset($out);
    }

    public function testNonExecutableCanonicalUnixWrapperIsNotCompleted(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            $this->markTestSkipped('Unix executable-bit verification is POSIX-oriented.');
        }

        $recorded = new class extends \Gemvc\CLI\Command {
            use \Gemvc\CLI\InitComponents\GlobalCommandInstallerTrait;

            public string $basePath = '';
            public bool $nonInteractive = true;
            public \Gemvc\CLI\InitComponents\InitFileOperations $initFiles;
            /** @var array<string, array{status: string, reason: string|null}> */
            public array $recorded = [];

            public function execute(): bool
            {
                return true;
            }

            protected function recordOptionalOperation(
                string $key,
                array|string $statusOrEntry,
                ?string $reason = null
            ): void {
                if (is_array($statusOrEntry)) {
                    $this->recorded[$key] = [
                        'status' => $statusOrEntry['status'],
                        'reason' => $statusOrEntry['reason'],
                    ];

                    return;
                }
                $this->recorded[$key] = ['status' => $statusOrEntry, 'reason' => $reason];
            }

            public function unixContents(): string
            {
                return $this->unixWrapperContents();
            }

            public function isVerified(string $path): bool
            {
                return $this->isVerifiedCanonicalUnixWrapper($path);
            }
        };
        $recorded->basePath = $this->project;
        $recorded->initFiles = new \Gemvc\CLI\InitComponents\InitFileOperations(
            true,
            static function (string $m): void {},
            static function (string $m): void {},
            $this->project
        );

        $wrapper = $this->project . '/bin/gemvc';
        file_put_contents($wrapper, $recorded->unixContents());
        chmod($wrapper, 0644);
        $this->assertFalse($recorded->isVerified($wrapper));

        $method = new \ReflectionMethod($recorded, 'recordLocalWrapperOptionalOutcome');
        $method->invoke($recorded, 'created', 'created', false);

        $this->assertSame('partial', $recorded->recorded['local_wrapper']['status'] ?? null);
        $this->assertSame(
            'unix_wrapper_unverified_executable',
            $recorded->recorded['local_wrapper']['reason'] ?? null
        );
        $this->assertNotSame('completed', $recorded->recorded['local_wrapper']['status'] ?? null);
    }

    public function testTraitConsumerDoesNotRequireRecordOptionalOperationOverride(): void
    {
        $consumer = new class extends \Gemvc\CLI\Command {
            use \Gemvc\CLI\InitComponents\GlobalCommandInstallerTrait;

            public string $basePath = '';
            public bool $nonInteractive = true;
            public \Gemvc\CLI\InitComponents\InitFileOperations $initFiles;

            public function execute(): bool
            {
                return true;
            }

            public function createWrappers(): void
            {
                $this->createLocalWrapper();
                $this->createWindowsBatch();
            }
        };
        $consumer->basePath = $this->project;
        $consumer->initFiles = new \Gemvc\CLI\InitComponents\InitFileOperations(
            true,
            static function (string $m): void {},
            static function (string $m): void {},
            $this->project
        );
        ob_start();
        $consumer->createWrappers();
        ob_end_clean();
        $this->assertFileExists($this->project . '/bin/gemvc');
        $ref = new \ReflectionClass($consumer);
        $method = $ref->getMethod('recordOptionalOperation');
        // Trait method is imported; consumer did not declare its own override (F-103).
        $this->assertStringContainsString(
            'GlobalCommandInstallerTrait.php',
            (string) $method->getFileName()
        );
        $method->invoke($consumer, 'local_wrapper', 'completed', 'noop_ok');
    }

    public function testMalformedOptionalToolOutcomesAreSanitized(): void
    {
        $harness = $this->makeHarness();
        $fake = new class {
            /** @return array<string, mixed> */
            public function getOptionalToolsSessionOutcomes(): array
            {
                return [
                    'phpstan' => [
                        'status' => 'HACKED',
                        'reason' => "PASSWORD=secret\n\x00evil",
                    ],
                    'phpunit' => ['status' => 'completed', 'reason' => 'configuration_created'],
                    // pest missing
                ];
            }
        };
        $harness->captureToolsPublic($fake);
        $outcomes = $harness->getOptionalOperationOutcomes();
        $this->assertSame('unconfirmed', $outcomes['optional_tools.phpstan']['status']);
        $this->assertSame('unsupported_status', $outcomes['optional_tools.phpstan']['reason']);
        $this->assertSame('completed', $outcomes['optional_tools.phpunit']['status']);
        $this->assertSame('configuration_created', $outcomes['optional_tools.phpunit']['reason']);
        $this->assertSame('unconfirmed', $outcomes['optional_tools.pest']['status']);
        $this->assertSame('partial', $outcomes['optional_tools']['status']);
        $serialized = json_encode($outcomes);
        $this->assertIsString($serialized);
        $this->assertStringNotContainsString('PASSWORD=', $serialized);
        $this->assertStringNotContainsString('secret', $serialized);
    }

    /**
     * F-102 final: explicit allowlist — known tokens visible; unknown/hex/control → details_omitted.
     */
    public function testOptionalReasonAllowlistOmitsUnknownAndSecretLikeTokens(): void
    {
        $harness = $this->makeHarness();
        $ref = new \ReflectionClass($harness);
        $sanitize = $ref->getMethod('sanitizeOptionalReason');

        $this->assertNull($sanitize->invoke($harness, null));
        $this->assertNull($sanitize->invoke($harness, ''));
        $this->assertSame('user_decline', $sanitize->invoke($harness, 'user_decline'));
        $this->assertSame('configuration_created', $sanitize->invoke($harness, 'configuration_created'));
        $this->assertSame('compose_up_failed', $sanitize->invoke($harness, 'compose_up_failed'));
        $this->assertSame('details_omitted', $sanitize->invoke($harness, 'details_omitted'));

        // Unknown lowercase alphanumeric (would pass prior regex) must be omitted.
        $this->assertSame('details_omitted', $sanitize->invoke($harness, 'unknown_token_abc'));
        $this->assertSame('details_omitted', $sanitize->invoke($harness, 's3cr3t_token_value'));

        // Hexadecimal secret-like values must be omitted.
        $this->assertSame(
            'details_omitted',
            $sanitize->invoke($harness, 'deadbeefcafebabe0123456789abcdef')
        );

        // Control characters / credential-shaped strings must be omitted.
        $this->assertSame('details_omitted', $sanitize->invoke($harness, "PASSWORD=secret\n\x00evil"));
        $this->assertSame('details_omitted', $sanitize->invoke($harness, "user_decline\n"));

        $fake = new class {
            /** @return array<string, mixed> */
            public function getOptionalToolsSessionOutcomes(): array
            {
                return [
                    'phpstan' => [
                        'status' => 'skipped',
                        'reason' => 'user_decline',
                    ],
                    'phpunit' => [
                        'status' => 'failed',
                        'reason' => 'deadbeefcafebabe0123456789abcdef',
                    ],
                    'pest' => [
                        'status' => 'completed',
                        'reason' => 'unknown_lowercase_secretish',
                    ],
                ];
            }
        };
        $harness->captureToolsPublic($fake);
        $outcomes = $harness->getOptionalOperationOutcomes();
        $this->assertSame('user_decline', $outcomes['optional_tools.phpstan']['reason']);
        $this->assertSame('details_omitted', $outcomes['optional_tools.phpunit']['reason']);
        $this->assertSame('details_omitted', $outcomes['optional_tools.pest']['reason']);
        $this->assertSame('partial', $outcomes['optional_tools']['status']);
        $this->assertSame('aggregated_from_tools', $outcomes['optional_tools']['reason']);

        $summary = $harness->renderSummary();
        $this->assertStringContainsString('mandatory installation succeeded', $summary);
        $this->assertStringContainsString('user_decline', $summary);
        $this->assertStringContainsString('details_omitted', $summary);
        $this->assertStringNotContainsString('deadbeef', $summary);
        $this->assertStringNotContainsString('unknown_lowercase_secretish', $summary);
    }

    public function testThrowingOptionalToolsGetterDoesNotFailMandatoryPath(): void
    {
        $harness = $this->makeHarness();
        $fake = new class {
            public function getOptionalToolsSessionOutcomes(): array
            {
                throw new \RuntimeException('boom');
            }
        };
        ob_start();
        $harness->captureToolsPublic($fake);
        $out = (string) ob_get_clean();
        $outcomes = $harness->getOptionalOperationOutcomes();
        $this->assertSame('unconfirmed', $outcomes['optional_tools']['status']);
        $this->assertSame('outcome_api_threw', $outcomes['optional_tools']['reason']);
        $this->assertStringContainsString('outcome reporting failed', $out);
    }

    /**
     * @return object&AbstractInit&object{
     *   aggregatePublic: callable,
     *   captureToolsPublic: callable,
     *   renderSummary: callable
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
                $this->resetOptionalOperationOutcomes();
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
             * @param array<string, string> $perTool
             */
            public function aggregatePublic(array $perTool): string
            {
                $method = new \ReflectionMethod($this, 'aggregateOptionalToolStatuses');

                return $method->invoke($this, $perTool);
            }

            public function captureToolsPublic(object $installer): void
            {
                $method = new \ReflectionMethod($this, 'captureOptionalToolsOutcomes');
                $method->invoke($this, $installer);
            }

            public function renderSummary(): string
            {
                ob_start();
                $this->displaySuccessGraphic();

                return (string) ob_get_clean();
            }
        };
    }

    /**
     * @return object&AbstractInit&object{
     *   injectComposeReady: callable,
     *   runOfferDocker: callable,
     *   automationReadyPublic: callable,
     *   renderSummary: callable
     * }
     */
    private function makeDockerOfferHarness(): object
    {
        $project = $this->project;

        return new class($project) extends AbstractInit {
            private ?DockerComposeInit $readyCompose = null;

            public function __construct(string $basePath)
            {
                $this->basePath = $basePath;
                $this->packagePath = dirname(__DIR__, 3);
                $this->nonInteractive = false;
                $this->databaseDriver = 'mysql';
                $this->envCreatedThisRun = true;
                $this->resetOptionalOperationOutcomes();
            }

            protected function getWebserverType(): string
            {
                return 'apache';
            }

            protected function getDefaultPort(): int
            {
                return 80;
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
                return 'apachectl start';
            }

            public function injectComposeReady(DockerComposeInit $compose): void
            {
                $this->readyCompose = $compose;
            }

            public function runOfferDocker(): void
            {
                // Reproduce offerDockerServices tail after Compose is already ready.
                $dockerInit = $this->readyCompose;
                if ($dockerInit === null || !$dockerInit->isConfigurationReady()) {
                    throw new \RuntimeException('compose not ready');
                }
                $containerBuilder = new DockerContainerBuilder(
                    $this->basePath,
                    $this->nonInteractive,
                    $this->getDefaultPort(),
                    $this->getWebserverType()
                );
                $containerBuilder->requireAutomationReady(true);
                $containerBuilder->setValidatedSnapshot($dockerInit->getReadinessSnapshot());
                $containerBuilder->setInitialServerPort();
                if (!$containerBuilder->isServerPortConfigReady()) {
                    $this->warning('Docker automation incomplete: APP_ENV_* reconciliation failed.');
                    $this->dockerAutomationReady = false;
                    $this->dockerContainerBuilder = null;
                    $this->recordOptionalOperation('docker_config', [
                        'status' => 'partial',
                        'reason' => 'server_port_reconciliation_failed',
                    ]);
                    $this->recordOptionalOperation('docker_build', [
                        'status' => 'skipped',
                        'reason' => 'server_port_not_ready',
                    ]);

                    return;
                }
                $this->dockerContainerBuilder = $containerBuilder;
                $this->dockerAutomationReady = true;
                $this->recordOptionalOperation('docker_config', [
                    'status' => 'completed',
                    'reason' => 'compose_and_port_ready',
                ]);
            }

            public function automationReadyPublic(): bool
            {
                return $this->dockerAutomationReady;
            }

            public function renderSummary(): string
            {
                ob_start();
                $this->displaySuccessGraphic();

                return (string) ob_get_clean();
            }
        };
    }

    private function writeFakeComposer(): string
    {
        $path = $this->project . '/fake-composer';
        file_put_contents($path, "#!/usr/bin/env php\n<?php\n"
            . "if (in_array('--version', \$argv, true)) { echo \"Composer fake\\n\"; exit(0); }\n"
            . "exit(0);\n");
        chmod($path, 0755);

        return $path;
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
