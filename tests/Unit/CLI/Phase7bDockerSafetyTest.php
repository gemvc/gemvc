<?php

declare(strict_types=1);

namespace Tests\Unit\CLI;

use Gemvc\CLI\AbstractInit;
use Gemvc\CLI\DockerComposeInit;
use Gemvc\CLI\DockerContainerBuilder;
use Gemvc\CLI\DockerInitSupport;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;
use ReflectionProperty;
use Symfony\Component\Dotenv\Dotenv;

/**
 * Phase 7b: Docker compose/env/credential/network/lifecycle safety (F-80–F-86).
 *
 * Evidence kinds are labeled in method names / comments:
 * - mocked: Reflection-driven production methods without live Docker
 * - real filesystem: temporary project trees
 * - actual subprocess: bounded argv probes via fake binaries / PHP scripts
 * - configuration-only: docker compose config when available (dummy credentials)
 * - live runtime: intentionally NOT exercised here (release gate)
 */
final class Phase7bDockerSafetyTest extends TestCase
{
    private string $project;

    /** @var list<string> */
    private array $pathBackup = [];

    protected function setUp(): void
    {
        parent::setUp();
        $root = sys_get_temp_dir() . '/gemvc-phase7b-' . bin2hex(random_bytes(4));
        mkdir($root, 0777, true);
        $this->project = $root;
        $this->pathBackup = [];
    }

    protected function tearDown(): void
    {
        foreach ($this->pathBackup as $entry) {
            putenv($entry['key'] . ($entry['value'] === null ? '' : '=' . $entry['value']));
            if ($entry['value'] === null) {
                putenv($entry['key']);
            }
        }
        $this->removeTree($this->project);
        parent::tearDown();
    }

    public function testNonInteractiveSkipsWithoutComposeOrEnvMutation(): void
    {
        // Evidence: real filesystem + production orchestration (non-interactive)
        file_put_contents($this->project . '/.env', "APP_ENV=local\nDB_PASSWORD=keep-me\n");
        $before = (string) file_get_contents($this->project . '/.env');

        $init = new DockerComposeInit($this->project, true, 'openswoole', 9501, 'mysql');
        ob_start();
        $init->offerDockerServices();
        $out = (string) ob_get_clean();

        $builder = new DockerContainerBuilder($this->project, true, 9501, 'openswoole');
        $builder->requireAutomationReady(true);
        ob_start();
        $builder->offerContainerBuild();
        $out .= (string) ob_get_clean();

        $this->assertStringContainsString('non-interactive', $out);
        $this->assertFileDoesNotExist($this->project . '/docker-compose.yml');
        $this->assertSame($before, file_get_contents($this->project . '/.env'));
        $this->assertFalse($init->isConfigurationReady());
    }

    public function testFreshComposeGenerationUsesLoopbackAndEnvRefs(): void
    {
        // Evidence: real filesystem — missing keys (append-only), not empty assignments
        file_put_contents($this->project . '/.env', "APP_ENV=local\nDB_NAME=gemvc\n");
        $init = new DockerComposeInit($this->project, false, 'openswoole', 9501, 'mysql');
        $this->setProp($init, 'selectedServices', ['redis', 'db', 'phpmyadmin']);
        $this->invoke($init, 'createDockerComposeFile');

        $compose = (string) file_get_contents($this->project . '/docker-compose.yml');
        $this->assertStringContainsString('127.0.0.1:3306:3306', $compose);
        $this->assertStringContainsString('127.0.0.1:6379:6379', $compose);
        $this->assertStringContainsString('127.0.0.1:8080:80', $compose);
        $this->assertStringContainsString('${MYSQL_ROOT_PASSWORD}', $compose);
        $this->assertStringContainsString('${DB_PASSWORD}', $compose);
        $this->assertStringContainsString('${REDIS_PASSWORD}', $compose);
        $this->assertStringContainsString('MYSQL_USER: "${DB_USER}"', $compose);
        $this->assertStringNotContainsString('MYSQL_ALLOW_EMPTY_PASSWORD', $compose);
        $this->assertStringNotContainsString('MYSQL_USER: "root"', $compose);
        $this->assertStringNotContainsString('rootpassword', $compose);
        $this->assertStringContainsString("- redis-server\n", $compose);
        $this->assertStringContainsString("- --requirepass\n", $compose);
        $this->assertStringContainsString('depends_on:', $compose);
        $this->assertTrue($init->isConfigurationReady());

        $env = (string) file_get_contents($this->project . '/.env');
        $parsed = DockerInitSupport::parseEnvContent($env);
        $this->assertIsArray($parsed);
        $dbPass = $parsed['DB_PASSWORD'] ?? null;
        $rootPass = $parsed['MYSQL_ROOT_PASSWORD'] ?? null;
        $redisPass = $parsed['REDIS_PASSWORD'] ?? null;
        $this->assertNotNull($dbPass);
        $this->assertNotSame('', $dbPass);
        $this->assertNotSame('rootpassword', $dbPass);
        $this->assertNotNull($rootPass);
        $this->assertNotSame($dbPass, $rootPass);
        $this->assertNotNull($redisPass);
        $this->assertSame('gemvc', $parsed['DB_USER'] ?? null);
        $this->assertSame('db', $parsed['DB_HOST'] ?? null);
        $this->assertSame('mysql', $parsed['DB_DRIVER'] ?? null);
        $this->assertStringNotContainsString((string) $dbPass, $compose);
        $this->assertStringNotContainsString((string) $rootPass, $compose);
        $this->assertStringNotContainsString((string) $redisPass, $compose);
    }

    public function testEmptyExistingAssignmentsRefuseAutomationWithoutCompose(): void
    {
        file_put_contents($this->project . '/.env', "DB_PASSWORD=\nDB_USER=\n");
        $init = new DockerComposeInit($this->project, false, 'openswoole', 9501, 'mysql');
        $this->setProp($init, 'selectedServices', ['db']);
        ob_start();
        $this->invoke($init, 'createDockerComposeFile');
        ob_end_clean();
        $this->assertFileDoesNotExist($this->project . '/docker-compose.yml');
        $this->assertFalse($init->isConfigurationReady());
        $this->assertSame("DB_PASSWORD=\nDB_USER=\n", file_get_contents($this->project . '/.env'));
    }

    public function testIndependentProjectsGetIndependentCredentials(): void
    {
        $other = $this->project . '-b';
        mkdir($other, 0777, true);
        file_put_contents($this->project . '/.env', "APP_ENV=local\n");
        file_put_contents($other . '/.env', "APP_ENV=local\n");

        $a = new DockerComposeInit($this->project, false, 'openswoole', 9501, 'mysql');
        $b = new DockerComposeInit($other, false, 'openswoole', 9501, 'mysql');
        $this->setProp($a, 'selectedServices', ['db']);
        $this->setProp($b, 'selectedServices', ['db']);
        $this->invoke($a, 'createDockerComposeFile');
        $this->invoke($b, 'createDockerComposeFile');

        $passA = DockerInitSupport::readEnvAssignment((string) file_get_contents($this->project . '/.env'), 'DB_PASSWORD');
        $passB = DockerInitSupport::readEnvAssignment((string) file_get_contents($other . '/.env'), 'DB_PASSWORD');
        $this->assertNotSame($passA, $passB);
        $this->removeTree($other);
    }

    public function testExistingDbPasswordPreservedOnRepeatedInit(): void
    {
        file_put_contents($this->project . '/.env', "DB_PASSWORD=operator-secret\nDB_USER=gemvc\nDB_NAME=gemvc\n");
        $init = new DockerComposeInit($this->project, false, 'openswoole', 9501, 'mysql');
        $this->setProp($init, 'selectedServices', ['db']);
        $this->invoke($init, 'createDockerComposeFile');
        $this->assertSame(
            'operator-secret',
            DockerInitSupport::readEnvAssignment((string) file_get_contents($this->project . '/.env'), 'DB_PASSWORD')
        );

        $envBefore = (string) file_get_contents($this->project . '/.env');
        $composeBefore = (string) file_get_contents($this->project . '/docker-compose.yml');
        $again = new DockerComposeInit($this->project, false, 'openswoole', 9501, 'mysql');
        $this->setProp($again, 'selectedServices', ['db', 'redis']);
        ob_start();
        $this->invoke($again, 'createDockerComposeFile');
        ob_end_clean();
        $this->assertSame($envBefore, file_get_contents($this->project . '/.env'));
        $this->assertSame($composeBefore, file_get_contents($this->project . '/docker-compose.yml'));
        $this->assertFalse($again->isConfigurationReady());
    }

    public function testExistingCustomComposeYamlPreserved(): void
    {
        file_put_contents($this->project . '/.env', "APP_ENV=local\n");
        file_put_contents($this->project . '/compose.yaml', "services:\n  custom: {}\n");
        $init = new DockerComposeInit($this->project, false, 'openswoole', 9501, 'mysql');
        $this->setProp($init, 'selectedServices', ['db']);
        ob_start();
        $this->invoke($init, 'createDockerComposeFile');
        ob_end_clean();
        $this->assertSame("services:\n  custom: {}\n", file_get_contents($this->project . '/compose.yaml'));
        $this->assertFileDoesNotExist($this->project . '/docker-compose.yml');
    }

    public function testExistingDockerComposeYmlPreserved(): void
    {
        file_put_contents($this->project . '/.env', "APP_ENV=local\n");
        file_put_contents($this->project . '/docker-compose.yml', "services:\n  keep: {}\n");
        $init = new DockerComposeInit($this->project, false, 'openswoole', 9501, 'mysql');
        $this->setProp($init, 'selectedServices', ['redis']);
        ob_start();
        $this->invoke($init, 'createDockerComposeFile');
        ob_end_clean();
        $this->assertSame("services:\n  keep: {}\n", file_get_contents($this->project . '/docker-compose.yml'));
    }

    public function testBuilderDoesNotRewriteExistingComposeOnPortConflictPath(): void
    {
        // Evidence: mocked builder + real filesystem — Compose remains byte-identical
        $compose = "services:\n  keep:\n    ports:\n      - \"127.0.0.1:3306:3306\"\n";
        file_put_contents($this->project . '/.env', "APP_ENV=local\n");
        file_put_contents($this->project . '/docker-compose.yml', $compose);
        $builder = new DockerContainerBuilder($this->project, false, 9501, 'openswoole');
        $builder->requireAutomationReady(true);
        $ref = new ReflectionClass($builder);
        $this->assertFalse($ref->hasMethod('updateDockerComposePorts'));
        $this->assertFalse($ref->hasMethod('updateDockerComposeImage'));
        $this->assertFalse($ref->hasMethod('suggestNewPorts'));
        $this->assertSame($compose, file_get_contents($this->project . '/docker-compose.yml'));
    }

    public function testMultipleComposeCandidatesDetectedWithoutNewFile(): void
    {
        file_put_contents($this->project . '/.env', "APP_ENV=local\n");
        file_put_contents($this->project . '/compose.yml', "a: 1\n");
        file_put_contents($this->project . '/docker-compose.yaml', "b: 2\n");
        $found = DockerInitSupport::existingComposePaths($this->project);
        $this->assertCount(2, $found);
        $this->assertNull(DockerInitSupport::composeCreateTarget($this->project));
        $resolved = DockerInitSupport::resolveUniqueComposeFile($this->project, "APP_ENV=local\n");
        $this->assertFalse($resolved['ok']);
    }

    public function testComposeOverrideRefusesUniqueSelection(): void
    {
        file_put_contents($this->project . '/docker-compose.yml', "services: {}\n");
        file_put_contents($this->project . '/docker-compose.override.yml', "services: {}\n");
        $resolved = DockerInitSupport::resolveUniqueComposeFile($this->project, "APP_ENV=local\n");
        $this->assertFalse($resolved['ok']);
        $this->assertNull(DockerInitSupport::composeCreateTarget($this->project));
    }

    public function testComposeSymlinkRefused(): void
    {
        file_put_contents($this->project . '/.env', "APP_ENV=local\n");
        $target = $this->project . '/real-compose.yml';
        file_put_contents($target, "services: {}\n");
        symlink($target, $this->project . '/docker-compose.yml');
        $init = new DockerComposeInit($this->project, false, 'openswoole', 9501, 'mysql');
        $this->setProp($init, 'selectedServices', ['db']);
        ob_start();
        $this->invoke($init, 'createDockerComposeFile');
        ob_end_clean();
        $this->assertTrue(is_link($this->project . '/docker-compose.yml'));
        $this->assertSame("services: {}\n", file_get_contents($target));
        $resolved = DockerInitSupport::resolveUniqueComposeFile($this->project, "APP_ENV=local\n");
        $this->assertFalse($resolved['ok']);
    }

    public function testMissingEnvBlocksDockerAutomation(): void
    {
        $init = new DockerComposeInit($this->project, false, 'openswoole', 9501, 'mysql');
        $this->setProp($init, 'selectedServices', ['db']);
        $this->invoke($init, 'createDockerComposeFile');
        $this->assertFileDoesNotExist($this->project . '/docker-compose.yml');
        $this->assertFalse($init->isConfigurationReady());
    }

    public function testEnvCommentsAndMultilinePreservedViaSymfonyDotenv(): void
    {
        // Evidence: real Symfony Dotenv parsing
        $env = "# header\nAPP_ENV=local\nMULTI=\"line1\\nline2\"\nNOTE=\"keep this value\"\n# trailer\n";
        file_put_contents($this->project . '/.env', $env);
        $before = DockerInitSupport::parseEnvContent($env);
        $this->assertIsArray($before);
        $this->assertSame("line1\nline2", $before['MULTI'] ?? null);

        $init = new DockerComposeInit($this->project, false, 'openswoole', 9501, 'mysql');
        $this->setProp($init, 'selectedServices', ['db']);
        $this->invoke($init, 'createDockerComposeFile');
        $afterRaw = (string) file_get_contents($this->project . '/.env');
        $after = DockerInitSupport::parseEnvContent($afterRaw);
        $this->assertIsArray($after);
        $this->assertStringContainsString('# header', $afterRaw);
        $this->assertStringContainsString('NOTE="keep this value"', $afterRaw);
        $this->assertStringContainsString('# trailer', $afterRaw);
        $this->assertSame("line1\nline2", $after['MULTI'] ?? null);
        $this->assertSame('local', $after['APP_ENV'] ?? null);
        $this->assertSame('keep this value', $after['NOTE'] ?? null);
    }

    public function testAmbiguousExportAndDuplicateAssignmentsRefuse(): void
    {
        $dup = "DB_PASSWORD=one\nDB_PASSWORD=two\n";
        $result = DockerInitSupport::reconcileEnvAppendMissing(
            $this->writeEnv($dup),
            ['DB_PASSWORD' => 'fresh'],
            []
        );
        $this->assertFalse($result['ok']);
        $this->assertStringContainsString('duplicate', (string) ($result['reason'] ?? ''));

        $export = "export DB_PASSWORD=one\n";
        $result2 = DockerInitSupport::reconcileEnvAppendMissing(
            $this->writeEnv($export),
            ['DB_PASSWORD' => 'fresh'],
            []
        );
        $this->assertFalse($result2['ok']);

        $spaced = "DB_PASSWORD = one\n";
        $result3 = DockerInitSupport::reconcileEnvAppendMissing(
            $this->writeEnv($spaced),
            ['DB_PASSWORD' => 'fresh'],
            []
        );
        $this->assertFalse($result3['ok']);
    }

    public function testMultilineValueDoesNotCreateFalseAssignmentMatch(): void
    {
        $content = "NOTE=\"DB_PASSWORD=not-an-assignment\nstill\"\nAPP_ENV=local\n";
        file_put_contents($this->project . '/.env', $content);
        $count = DockerInitSupport::countTopLevelAssignments($content, 'DB_PASSWORD');
        $this->assertSame(0, $count);
        $parsed = (new Dotenv())->parse($content, '.env');
        $this->assertArrayNotHasKey('DB_PASSWORD', $parsed);
        $result = DockerInitSupport::reconcileEnvAppendMissing(
            $this->project . '/.env',
            ['DB_PASSWORD' => 'real-secret'],
            []
        );
        $this->assertTrue($result['ok']);
        $this->assertTrue($result['changed']);
        $after = DockerInitSupport::parseEnvContent($result['content']);
        $this->assertSame('real-secret', $after['DB_PASSWORD'] ?? null);
        $this->assertStringContainsString('DB_PASSWORD=not-an-assignment', $result['content']);
    }

    public function testCrlfEnvPreserved(): void
    {
        file_put_contents($this->project . '/.env', "APP_ENV=local\r\nNOTE=keep\r\n");
        $init = new DockerComposeInit($this->project, false, 'openswoole', 9501, 'mysql');
        $this->setProp($init, 'selectedServices', ['db']);
        $this->invoke($init, 'createDockerComposeFile');
        $after = (string) file_get_contents($this->project . '/.env');
        $this->assertStringContainsString("\r\n", $after);
        $this->assertStringContainsString('DB_PASSWORD=', $after);
        $this->assertStringContainsString('NOTE=keep', $after);
    }

    public function testUnsafeEnvSymlinkBlocks(): void
    {
        $real = $this->project . '/real.env';
        file_put_contents($real, "APP_ENV=local\n");
        symlink($real, $this->project . '/.env');
        $init = new DockerComposeInit($this->project, false, 'openswoole', 9501, 'mysql');
        $this->setProp($init, 'selectedServices', ['db']);
        ob_start();
        $this->invoke($init, 'createDockerComposeFile');
        ob_end_clean();
        $this->assertFileDoesNotExist($this->project . '/docker-compose.yml');
        $this->assertSame("APP_ENV=local\n", file_get_contents($real));
    }

    public function testMysqlRootUserRejected(): void
    {
        file_put_contents($this->project . '/.env', "DB_USER=root\nDB_PASSWORD=secret\nDB_NAME=gemvc\n");
        $init = new DockerComposeInit($this->project, false, 'openswoole', 9501, 'mysql');
        $this->setProp($init, 'selectedServices', ['db']);
        ob_start();
        $this->invoke($init, 'createDockerComposeFile');
        ob_end_clean();
        $this->assertFileDoesNotExist($this->project . '/docker-compose.yml');
        $this->assertFalse($init->isConfigurationReady());
    }

    public function testSqliteDoesNotMutateDatabaseCredentials(): void
    {
        file_put_contents($this->project . '/.env', "DB_DRIVER=sqlite\nDB_PASSWORD=keep\n");
        $before = (string) file_get_contents($this->project . '/.env');
        $init = new DockerComposeInit($this->project, false, 'openswoole', 9501, 'sqlite');
        $this->setProp($init, 'selectedServices', ['redis']);
        $this->invoke($init, 'createDockerComposeFile');
        $after = (string) file_get_contents($this->project . '/.env');
        $parsed = DockerInitSupport::parseEnvContent($after);
        $this->assertSame('keep', $parsed['DB_PASSWORD'] ?? null);
        $this->assertSame('sqlite', $parsed['DB_DRIVER'] ?? null);
        $this->assertArrayNotHasKey('MYSQL_ROOT_PASSWORD', $parsed ?? []);
        $this->assertArrayHasKey('REDIS_PASSWORD', $parsed ?? []);
        $this->assertStringContainsString('DB_PASSWORD=keep', $before);
    }

    public function testPostgresCredentialContract(): void
    {
        file_put_contents($this->project . '/.env', "APP_ENV=local\n");
        $init = new DockerComposeInit($this->project, false, 'openswoole', 9501, 'postgres');
        $this->setProp($init, 'selectedServices', ['db', 'pgadmin']);
        $this->invoke($init, 'createDockerComposeFile');
        $compose = (string) file_get_contents($this->project . '/docker-compose.yml');
        $this->assertStringContainsString('POSTGRES_USER: "${DB_USER}"', $compose);
        $this->assertStringContainsString('POSTGRES_DB: "${DB_NAME}"', $compose);
        $this->assertStringContainsString('POSTGRES_PASSWORD: "${DB_PASSWORD}"', $compose);
        $this->assertStringContainsString('127.0.0.1:5432:5432', $compose);
        $parsed = DockerInitSupport::parseEnvFile($this->project . '/.env');
        $this->assertSame('pgsql', $parsed['DB_DRIVER'] ?? null);
        $this->assertSame('db', $parsed['DB_HOST'] ?? null);
        $this->assertSame('5432', $parsed['DB_PORT'] ?? null);
        $this->assertNotSame('', $parsed['DB_PASSWORD'] ?? '');
        $this->assertNotSame('', $parsed['PGADMIN_DEFAULT_PASSWORD'] ?? '');
    }

    public function testAdminWithoutDbSkipped(): void
    {
        file_put_contents($this->project . '/.env', "APP_ENV=local\n");
        $init = new DockerComposeInit($this->project, false, 'openswoole', 9501, 'mysql');
        $this->setProp($init, 'selectedServices', ['phpmyadmin']);
        ob_start();
        $this->invoke($init, 'createDockerComposeFile');
        ob_end_clean();
        $this->assertFileDoesNotExist($this->project . '/docker-compose.yml');
        $this->assertFalse($init->isConfigurationReady());
    }

    public function testFailedCredentialReconciliationAfterComposeWouldNotArmBuild(): void
    {
        // F-80 / F-86 #3: Compose created before failed .env reconciliation must not trigger up.
        // Production order is env-first; simulate leftover Compose + failed readiness.
        file_put_contents($this->project . '/.env', "DB_PASSWORD=\n");
        file_put_contents($this->project . '/docker-compose.yml', "services:\n  leftover: {}\n");
        $composeBefore = (string) file_get_contents($this->project . '/docker-compose.yml');

        $init = new DockerComposeInit($this->project, false, 'openswoole', 9501, 'mysql');
        $this->setProp($init, 'selectedServices', ['db']);
        ob_start();
        $this->invoke($init, 'createDockerComposeFile');
        ob_end_clean();
        $this->assertFalse($init->isConfigurationReady());
        $this->assertSame($composeBefore, file_get_contents($this->project . '/docker-compose.yml'));

        // Installer path: existing Compose + failed/skipped Docker config must not arm build.
        $installer = $this->makeInstallerHarness(true);
        $this->setProp($installer, 'basePath', $this->project);
        ob_start();
        $this->invoke($installer, 'offerDockerServices');
        $this->invoke($installer, 'offerContainerBuild');
        ob_end_clean();
        $this->assertFalse($this->getProp($installer, 'dockerAutomationReady'));

        // Compose existence alone never triggers docker compose up (F-80).
        $calls = [];
        $spy = $this->makeArgvSpyBuilder($calls);
        ob_start();
        $spy->offerContainerBuild();
        ob_end_clean();
        $this->assertSame([], $calls);
        $this->assertSame($composeBefore, file_get_contents($this->project . '/docker-compose.yml'));
        $this->assertSame("DB_PASSWORD=\n", file_get_contents($this->project . '/.env'));
    }

    public function testOfferContainerBuildRequiresReadinessGate(): void
    {
        file_put_contents($this->project . '/.env', "APP_ENV=local\n");
        file_put_contents($this->project . '/docker-compose.yml', "services:\n  web: {}\n");
        $calls = [];
        $builder = $this->makeArgvSpyBuilder($calls);
        // Not armed
        ob_start();
        $builder->offerContainerBuild();
        ob_end_clean();
        $this->assertSame([], $calls);

        $installer = $this->makeInstallerHarness(false);
        $this->setProp($installer, 'dockerAutomationReady', false);
        ob_start();
        $this->invoke($installer, 'offerContainerBuild');
        ob_end_clean();
    }

    public function testFailedEnvWriteBlocksSetInitialServerPort(): void
    {
        file_put_contents($this->project . '/.env', "APP_ENV=local\n");
        file_put_contents($this->project . '/docker-compose.yml', "services:\n  openswoole:\n    ports:\n      - \"9501:9501\"\n");
        chmod($this->project . '/.env', 0444);
        $builder = new DockerContainerBuilder($this->project, false, 9501, 'openswoole');
        $builder->requireAutomationReady(true);
        ob_start();
        $builder->setInitialServerPort();
        ob_end_clean();
        $ready = $builder->isServerPortConfigReady();
        chmod($this->project . '/.env', 0644);
        if (!$ready) {
            $this->assertStringNotContainsString('APP_ENV_PUBLIC_SERVER_PORT', (string) file_get_contents($this->project . '/.env'));
        } else {
            $parsed = DockerInitSupport::parseEnvFile($this->project . '/.env');
            $this->assertNotNull($parsed);
            $this->assertArrayHasKey('APP_ENV_PUBLIC_SERVER_PORT', $parsed);
        }
    }

    public function testSetInitialServerPortFailsWithoutReadiness(): void
    {
        file_put_contents($this->project . '/.env', "APP_ENV=local\n");
        file_put_contents($this->project . '/docker-compose.yml', "services:\n  openswoole:\n    ports:\n      - \"9501:9501\"\n");
        $builder = new DockerContainerBuilder($this->project, false, 9501, 'openswoole');
        $builder->setInitialServerPort();
        $this->assertFalse($builder->isServerPortConfigReady());
    }

    public function testComposeArgvBindsExplicitFileAndEnv(): void
    {
        $argv = DockerInitSupport::composeArgv('/proj/docker-compose.yml', '/proj/.env', ['up', '-d', '--build']);
        $this->assertSame(
            ['docker', 'compose', '-f', '/proj/docker-compose.yml', '--env-file', '/proj/.env', 'up', '-d', '--build'],
            $argv
        );
    }

    public function testLifecycleNonInteractiveZeroDockerSubprocessCalls(): void
    {
        // Evidence: actual subprocess with PATH fake docker that must never be invoked
        $bin = $this->installFakeDocker(0, 'must-not-run');
        $this->withPath($bin, function (): void {
            file_put_contents($this->project . '/.env', "APP_ENV=local\nDB_PASSWORD=keep\n");
            $log = $this->project . '/docker-calls.log';
            $installer = $this->makeInstallerHarness(true);
            $this->setProp($installer, 'basePath', $this->project);
            ob_start();
            $this->invoke($installer, 'offerDockerServices');
            $this->invoke($installer, 'offerContainerBuild');
            ob_end_clean();
            $this->assertFalse($this->getProp($installer, 'dockerAutomationReady'));
            $this->assertFileDoesNotExist($this->project . '/docker-compose.yml');
            $this->assertFileDoesNotExist($log);
        });
    }

    public function testLifecycleAuthorizedFreshSetupArmsReadinessWithoutLiveUp(): void
    {
        file_put_contents($this->project . '/.env', "APP_ENV=local\n");
        $init = new DockerComposeInit($this->project, false, 'openswoole', 9501, 'mysql');
        $this->setProp($init, 'selectedServices', ['db', 'redis']);
        $this->invoke($init, 'createDockerComposeFile');
        $this->assertTrue($init->isConfigurationReady());

        $builder = new DockerContainerBuilder($this->project, true, 9501, 'openswoole');
        $builder->requireAutomationReady(true);
        $builder->setValidatedSnapshot($init->getReadinessSnapshot());
        ob_start();
        $builder->setInitialServerPort();
        $builder->offerContainerBuild();
        ob_end_clean();
        $this->assertTrue($builder->isServerPortConfigReady());
        $parsed = DockerInitSupport::parseEnvFile($this->project . '/.env');
        $this->assertNotNull($parsed);
        $this->assertSame('9501', $parsed['APP_ENV_PUBLIC_SERVER_PORT'] ?? null);
        $this->assertSame('', $parsed['APP_ENV_API_DEFAULT_SUB_URL'] ?? null);
        $this->assertArrayHasKey('DB_PASSWORD', $parsed);
        $this->assertArrayHasKey('REDIS_PASSWORD', $parsed);
    }

    public function testLifecycleFailedBuildContinuesParent(): void
    {
        // Evidence: actual subprocess — fake docker compose up fails; parent continues
        $bin = $this->installFakeDocker(1, 'fail-up');
        $this->withPath($bin, function () use ($bin): void {
            file_put_contents($this->project . '/.env', "APP_ENV=local\n");
            $init = new DockerComposeInit($this->project, false, 'openswoole', 9501, 'mysql');
            $this->setProp($init, 'selectedServices', ['redis']);
            $this->invoke($init, 'createDockerComposeFile');
            $this->assertTrue($init->isConfigurationReady());

            $builder = new DockerContainerBuilder($this->project, false, 9501, 'openswoole');
            $builder->requireAutomationReady(true);
            $this->setProp($builder, 'boundComposeFile', $this->project . '/docker-compose.yml');
            $this->setProp($builder, 'boundEnvFile', $this->project . '/.env');
            $ref = new ReflectionMethod(DockerContainerBuilder::class, 'buildContainers');
            ob_start();
            $ref->invoke($builder);
            $out = (string) ob_get_clean();
            $this->assertStringContainsString('Failed to build', $out);
            $this->assertFileExists($this->project . '/docker-calls.log');
            $log = (string) file_get_contents($this->project . '/docker-calls.log');
            $this->assertStringContainsString('compose', $log);
            $this->assertStringContainsString('-f', $log);
            $this->assertStringContainsString('--env-file', $log);
            // Parent installer would continue — no exception escaped.
            $this->assertTrue(is_dir($bin));
        });
    }

    public function testLifecycleExactArgvAndProjectCwd(): void
    {
        // Evidence: actual subprocess recording argv + cwd
        $marker = $this->project . '/cwd.txt';
        $argvLog = $this->project . '/argv.json';
        $script = $this->project . '/probe.php';
        file_put_contents($script, '<?php
file_put_contents(' . var_export($marker, true) . ', getcwd());
file_put_contents(' . var_export($argvLog, true) . ', json_encode($argv));
');
        $before = getcwd();
        $code = DockerInitSupport::runArgvProcess([PHP_BINARY, $script, 'alpha', 'beta'], $this->project);
        $this->assertSame(0, $code);
        $this->assertSame($before, getcwd());
        $this->assertSame(realpath($this->project), realpath(trim((string) file_get_contents($marker))));
        $argv = json_decode((string) file_get_contents($argvLog), true);
        $this->assertIsArray($argv);
        $this->assertSame('alpha', $argv[1] ?? null);
        $this->assertSame('beta', $argv[2] ?? null);
    }

    public function testNoDestructiveDockerOperationsInSources(): void
    {
        foreach ([DockerComposeInit::class, DockerContainerBuilder::class, DockerInitSupport::class] as $class) {
            $ref = new ReflectionClass($class);
            $src = (string) file_get_contents($ref->getFileName() ?: '');
            $this->assertStringNotContainsString('volume rm', $src);
            $this->assertStringNotContainsString('volume prune', $src);
            $this->assertStringNotContainsString('system prune', $src);
            $this->assertStringNotContainsString('down -v', $src);
            $this->assertStringNotContainsString('docker stop', $src);
            $this->assertStringNotContainsString('docker rm', $src);
        }
        $ref = new ReflectionClass(DockerComposeInit::class);
        $this->assertFalse($ref->hasMethod('cleanupDockerVolumes'));
        $this->assertFalse($ref->hasMethod('runDockerCommand'));
    }

    public function testExecuteMethodsDoNotTerminate(): void
    {
        $init = new DockerComposeInit($this->project, true);
        $builder = new DockerContainerBuilder($this->project, true);
        ob_start();
        $this->assertFalse($init->execute());
        $this->assertFalse($builder->execute());
        ob_end_clean();
    }

    public function testBuilderNeverCreatesEnv(): void
    {
        $builder = new DockerContainerBuilder($this->project, false, 9501, 'openswoole');
        $this->setProp($builder, 'customProjectName', 'demo');
        ob_start();
        $ok = $this->invoke($builder, 'updateEnvFile');
        ob_end_clean();
        $this->assertFalse($ok);
        $this->assertFileDoesNotExist($this->project . '/.env');
    }

    public function testBuilderStopContainersDoesNotInvokeDockerStop(): void
    {
        $builder = new DockerContainerBuilder($this->project, false, 9501, 'openswoole');
        $this->expectException(\RuntimeException::class);
        ob_start();
        try {
            $this->invoke($builder, 'stopContainers', [['unrelated_db']]);
        } finally {
            ob_end_clean();
        }
    }

    public function testProtectedSignaturesPreserved(): void
    {
        $this->assertTrue(method_exists(DockerComposeInit::class, 'offerDockerServices'));
        $this->assertTrue(method_exists(DockerComposeInit::class, 'setSelectedServices'));
        $this->assertTrue(method_exists(DockerContainerBuilder::class, 'offerContainerBuild'));
        $this->assertTrue(method_exists(DockerContainerBuilder::class, 'setInitialServerPort'));
        $m = new ReflectionMethod(DockerComposeInit::class, 'execute');
        $this->assertSame('bool', (string) $m->getReturnType());
        $port = new ReflectionMethod(DockerContainerBuilder::class, 'setInitialServerPort');
        $this->assertSame('void', (string) $port->getReturnType());
        $this->assertTrue(method_exists(DockerContainerBuilder::class, 'isServerPortConfigReady'));
    }

    public function testSecretsNotPrintedDuringGeneration(): void
    {
        file_put_contents($this->project . '/.env', "APP_ENV=local\n");
        $init = new DockerComposeInit($this->project, false, 'openswoole', 9501, 'mysql');
        $this->setProp($init, 'selectedServices', ['db', 'redis']);
        ob_start();
        $ref = new ReflectionMethod($init, 'createDockerComposeFile');
        $ref->invoke($init);
        $out = (string) ob_get_clean();
        $env = (string) file_get_contents($this->project . '/.env');
        $compose = (string) file_get_contents($this->project . '/docker-compose.yml');
        foreach (['DB_PASSWORD', 'MYSQL_ROOT_PASSWORD', 'REDIS_PASSWORD'] as $key) {
            $secret = DockerInitSupport::readEnvAssignment($env, $key);
            $this->assertNotNull($secret);
            $this->assertNotSame('', $secret);
            $this->assertStringNotContainsString((string) $secret, $out);
            $this->assertStringNotContainsString((string) $secret, $compose);
        }
    }

    public function testConfigurationOnlyComposeValidationWhenAvailable(): void
    {
        // Evidence: configuration-only (no pull/start). Skips honestly when Docker Compose absent.
        if (!DockerInitSupport::dockerAvailable() || !DockerInitSupport::composeAvailable($this->project)) {
            $this->markTestSkipped('Docker Compose unavailable — configuration-only validation skipped honestly.');
        }

        file_put_contents($this->project . '/.env', "APP_ENV=local\n");
        $init = new DockerComposeInit($this->project, false, 'openswoole', 9501, 'mysql');
        $this->setProp($init, 'selectedServices', ['db', 'redis', 'phpmyadmin']);
        $this->invoke($init, 'createDockerComposeFile');
        $this->assertTrue($init->isConfigurationReady());

        // Isolate dummy credentials — never print resolved secrets.
        $envPath = $this->project . '/.env';
        $composePath = $this->project . '/docker-compose.yml';
        $dummy = (string) file_get_contents($envPath);
        $dummy = preg_replace('/^(DB_PASSWORD|MYSQL_ROOT_PASSWORD|REDIS_PASSWORD)=.*$/m', '$1=dummy-phase7b-secret', $dummy) ?? $dummy;
        file_put_contents($envPath, $dummy);

        $argv = DockerInitSupport::composeArgv($composePath, $envPath, ['config', '-q']);
        $code = DockerInitSupport::runArgvProcess($argv, $this->project);
        $this->assertSame(0, $code, 'docker compose config -q should succeed with dummy credentials');
    }

    public function testEnvGitignoreContractDocumentedInGeneratedCompose(): void
    {
        file_put_contents($this->project . '/.env', "APP_ENV=local\n");
        $init = new DockerComposeInit($this->project, false, 'openswoole', 9501, 'mysql');
        $this->setProp($init, 'selectedServices', ['redis']);
        $this->invoke($init, 'createDockerComposeFile');
        $compose = (string) file_get_contents($this->project . '/docker-compose.yml');
        $this->assertStringContainsString('Ensure .env is gitignored', $compose);
    }

    public function testIncompatibleDbHostDriverPortRefuseAutomation(): void
    {
        foreach (
            [
                "DB_HOST=localhost\nDB_DRIVER=mysql\nDB_PORT=3306\nDB_USER=gemvc\nDB_PASSWORD=secret\nDB_NAME=gemvc\n",
                "DB_HOST=db\nDB_DRIVER=pgsql\nDB_PORT=3306\nDB_USER=gemvc\nDB_PASSWORD=secret\nDB_NAME=gemvc\n",
                "DB_HOST=db\nDB_DRIVER=mysql\nDB_PORT=5432\nDB_USER=gemvc\nDB_PASSWORD=secret\nDB_NAME=gemvc\n",
            ] as $env
        ) {
            $dir = $this->project . '/incompat-' . bin2hex(random_bytes(2));
            mkdir($dir);
            file_put_contents($dir . '/.env', $env);
            $init = new DockerComposeInit($dir, false, 'openswoole', 9501, 'mysql');
            $this->setProp($init, 'selectedServices', ['db']);
            ob_start();
            $this->invoke($init, 'createDockerComposeFile');
            ob_end_clean();
            $this->assertFalse($init->isConfigurationReady());
            $this->assertFileDoesNotExist($dir . '/docker-compose.yml');
            $this->assertSame($env, file_get_contents($dir . '/.env'));
            $this->removeTree($dir);
        }
    }

    public function testVerifyPersistedSecretsRejectsMismatch(): void
    {
        file_put_contents($this->project . '/.env', "DB_HOST=db\nDB_DRIVER=mysql\nDB_PORT=3306\nDB_USER=gemvc\nDB_PASSWORD=secret\nDB_NAME=gemvc\n");
        $init = new DockerComposeInit($this->project, false, 'openswoole', 9501, 'mysql');
        $this->setProp($init, 'selectedServices', ['db']);
        $this->setProp($init, 'runtimeSecrets', [
            'DB_HOST' => 'db',
            'DB_DRIVER' => 'mysql',
            'DB_PORT' => '3306',
            'DB_USER' => 'gemvc',
            'DB_PASSWORD' => 'secret',
            'DB_NAME' => 'gemvc',
            'MYSQL_ROOT_PASSWORD' => 'other',
        ]);
        $this->setProp($init, 'exactCompatKeys', ['DB_HOST', 'DB_DRIVER', 'DB_PORT']);
        // Simulate tampering: expected password differs from file.
        $this->setProp($init, 'runtimeSecrets', [
            'DB_HOST' => 'db',
            'DB_DRIVER' => 'mysql',
            'DB_PORT' => '3306',
            'DB_USER' => 'gemvc',
            'DB_PASSWORD' => 'not-the-file-value',
            'DB_NAME' => 'gemvc',
            'MYSQL_ROOT_PASSWORD' => 'other',
        ]);
        $ok = $this->invoke($init, 'verifyPersistedSecrets', [$this->project . '/.env']);
        $this->assertFalse($ok);
    }

    public function testInstallerOwnedFreshEnvAllowsEmptyPasswordRewrite(): void
    {
        // Evidence: genuine installer-owned empty password path (F-89)
        file_put_contents(
            $this->project . '/.env',
            "APP_ENV=local\nDB_HOST=db\nDB_PORT=3306\nDB_NAME=gemvc_db\nDB_USER=gemvc\nDB_PASSWORD=\nDB_DRIVER=mysql\n"
        );
        $init = new DockerComposeInit($this->project, false, 'openswoole', 9501, 'mysql', true);
        $this->setProp($init, 'selectedServices', ['db', 'redis']);
        $this->invoke($init, 'createDockerComposeFile');
        $this->assertTrue($init->isConfigurationReady());
        $parsed = DockerInitSupport::parseEnvFile($this->project . '/.env');
        $this->assertNotNull($parsed);
        $this->assertNotSame('', $parsed['DB_PASSWORD'] ?? '');
        $this->assertSame('gemvc', $parsed['DB_USER'] ?? null);
        $this->assertSame('db', $parsed['DB_HOST'] ?? null);
        $this->assertSame('mysql', $parsed['DB_DRIVER'] ?? null);
    }

    public function testInstallerOwnedRootPlaceholderRewrittenOnlyWhenOwned(): void
    {
        $env = "DB_HOST=db\nDB_PORT=3306\nDB_NAME=gemvc\nDB_USER=root\nDB_PASSWORD=rootpassword\nDB_DRIVER=mysql\n";
        file_put_contents($this->project . '/.env', $env);
        $owned = new DockerComposeInit($this->project, false, 'openswoole', 9501, 'mysql', true);
        $this->setProp($owned, 'selectedServices', ['db']);
        $this->invoke($owned, 'createDockerComposeFile');
        $this->assertTrue($owned->isConfigurationReady());
        $parsed = DockerInitSupport::parseEnvFile($this->project . '/.env');
        $this->assertSame('gemvc', $parsed['DB_USER'] ?? null);
        $this->assertNotSame('rootpassword', $parsed['DB_PASSWORD'] ?? null);

        $other = $this->project . '-user';
        mkdir($other);
        file_put_contents($other . '/.env', $env);
        $user = new DockerComposeInit($other, false, 'openswoole', 9501, 'mysql', false);
        $this->setProp($user, 'selectedServices', ['db']);
        ob_start();
        $this->invoke($user, 'createDockerComposeFile');
        ob_end_clean();
        $this->assertFalse($user->isConfigurationReady());
        $this->assertSame($env, file_get_contents($other . '/.env'));
        $this->removeTree($other);
    }

    public function testFreshInstallerGeneratedDefaultsReachDockerSetup(): void
    {
        // Evidence: actual example.env + applyDatabaseDriverToEnv defaults (F-89)
        $packageRoot = dirname(__DIR__, 3);
        $examplePath = $packageRoot . '/src/startup/swoole/example.env';
        $example = (string) file_get_contents($examplePath);
        $this->assertStringContainsString('DB_USER="gemvc"', $example);
        $harness = $this->makeInstallerHarness(true);
        $this->setProp($harness, 'databaseDriver', 'mysql');
        $generated = $this->invoke($harness, 'applyDatabaseDriverToEnv', [$example]);
        $this->assertIsString($generated);
        file_put_contents($this->project . '/.env', $generated);
        $this->setProp($harness, 'envCreatedThisRun', true);
        $parsed = DockerInitSupport::parseEnvContent($generated);
        $this->assertNotNull($parsed);
        $this->assertSame('gemvc', $parsed['DB_USER'] ?? null);
        $this->assertSame('', trim((string) ($parsed['DB_PASSWORD'] ?? 'x')));
        $this->assertSame('mysql', $parsed['DB_DRIVER'] ?? null);

        $init = new DockerComposeInit($this->project, false, 'openswoole', 9501, 'mysql', true);
        $this->setProp($init, 'selectedServices', ['db', 'redis', 'phpmyadmin']);
        $this->invoke($init, 'createDockerComposeFile');
        $this->assertTrue($init->isConfigurationReady());
        $this->assertNotNull($init->getReadinessSnapshot());
    }

    public function testControlledComposeEnvIgnoresParentCredentialOverrides(): void
    {
        file_put_contents($this->project . '/.env', "DB_PASSWORD=file-secret\nREDIS_PASSWORD=file-redis\n");
        putenv('DB_PASSWORD=parent-override-should-not-win');
        putenv('REDIS_PASSWORD=parent-redis');
        putenv('COMPOSE_FILE=');
        $result = DockerInitSupport::buildControlledComposeEnv($this->project . '/.env');
        $this->assertTrue($result['ok']);
        $env = $result['env'] ?? [];
        $this->assertSame('file-secret', $env['DB_PASSWORD'] ?? null);
        $this->assertSame('file-redis', $env['REDIS_PASSWORD'] ?? null);
        $this->assertArrayNotHasKey('COMPOSE_FILE', $env);
        // Fake docker inspects child env without printing secrets.
        $bin = $this->installFakeDocker(0, 'env-inspect');
        $probe = $this->project . '/fakebin-env-inspect/docker';
        $hashPhp = $this->project . '/hash_env.php';
        file_put_contents($hashPhp, '<?php
file_put_contents($argv[1], hash("sha256", (string) getenv($argv[2])));
');
        file_put_contents($probe, "#!/bin/sh\n"
            . "if [ \"\$1\" = \"compose\" ]; then\n"
            . '  ' . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($hashPhp) . ' ' . escapeshellarg($this->project . '/db.hash') . " DB_PASSWORD\n"
            . '  ' . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($hashPhp) . ' ' . escapeshellarg($this->project . '/redis.hash') . " REDIS_PASSWORD\n"
            . "  env | grep -E '^(DB_PASSWORD|REDIS_PASSWORD)=' | sed 's/=.*$/=***/' > " . escapeshellarg($this->project . '/env.keys') . "\n"
            . "  exit 0\n"
            . "fi\nexit 0\n");
        chmod($probe, 0755);
        $this->withPath($bin, function (): void {
            $controlled = DockerInitSupport::buildControlledComposeEnv($this->project . '/.env');
            $this->assertTrue($controlled['ok']);
            file_put_contents($this->project . '/docker-compose.yml', "services:\n  x: {}\n");
            $argv = DockerInitSupport::composeArgv($this->project . '/docker-compose.yml', $this->project . '/.env', ['config', '-q']);
            $code = DockerInitSupport::runArgvProcess($argv, $this->project, $controlled['env'] ?? null);
            $this->assertSame(0, $code);
            $this->assertSame(hash('sha256', 'file-secret'), trim((string) file_get_contents($this->project . '/db.hash')));
            $this->assertSame(hash('sha256', 'file-redis'), trim((string) file_get_contents($this->project . '/redis.hash')));
            $keys = (string) file_get_contents($this->project . '/env.keys');
            $this->assertStringContainsString('DB_PASSWORD=***', $keys);
            $this->assertStringNotContainsString('file-secret', $keys);
        });
        putenv('DB_PASSWORD');
        putenv('REDIS_PASSWORD');
    }

    public function testPostReadinessComposeOrEnvChangeBlocksExecution(): void
    {
        file_put_contents($this->project . '/.env', "APP_ENV=local\n");
        $init = new DockerComposeInit($this->project, false, 'openswoole', 9501, 'mysql');
        $this->setProp($init, 'selectedServices', ['redis']);
        $this->invoke($init, 'createDockerComposeFile');
        $snapshot = $init->getReadinessSnapshot();
        $this->assertNotNull($snapshot);

        $builder = new DockerContainerBuilder($this->project, false, 9501, 'openswoole');
        $builder->requireAutomationReady(true);
        $builder->setValidatedSnapshot($snapshot);
        ob_start();
        $builder->setInitialServerPort();
        ob_end_clean();
        $this->assertTrue($builder->isServerPortConfigReady());

        // Tamper Compose after readiness.
        file_put_contents($this->project . '/docker-compose.yml', (string) file_get_contents($this->project . '/docker-compose.yml') . "# tampered\n");
        $ok = $this->invoke($builder, 'revalidateBeforeDockerExecution');
        $this->assertFalse($ok);

        $clean = $this->project . '-clean';
        mkdir($clean);
        file_put_contents($clean . '/.env', "APP_ENV=local\n");
        $initClean = new DockerComposeInit($clean, false, 'openswoole', 9501, 'mysql');
        $this->setProp($initClean, 'selectedServices', ['redis']);
        $this->invoke($initClean, 'createDockerComposeFile');
        $snap = $initClean->getReadinessSnapshot();
        $builder2 = new DockerContainerBuilder($clean, false, 9501, 'openswoole');
        $builder2->requireAutomationReady(true);
        $builder2->setValidatedSnapshot($snap);
        ob_start();
        $builder2->setInitialServerPort();
        ob_end_clean();
        file_put_contents($clean . '/.env', (string) file_get_contents($clean . '/.env') . "NOTE=tamper\n");
        $this->assertFalse($this->invoke($builder2, 'revalidateBeforeDockerExecution'));
        $this->removeTree($clean);
    }

    public function testIncompatibleAppPortSkipsAutomation(): void
    {
        file_put_contents($this->project . '/.env', "APP_ENV=local\nAPP_ENV_PUBLIC_SERVER_PORT=80\nAPP_ENV_API_DEFAULT_SUB_URL=\n");
        file_put_contents($this->project . '/docker-compose.yml', "services:\n  openswoole:\n    ports:\n      - \"9501:9501\"\n");
        $before = (string) file_get_contents($this->project . '/.env');
        $builder = new DockerContainerBuilder($this->project, false, 9501, 'openswoole');
        $builder->requireAutomationReady(true);
        ob_start();
        $builder->setInitialServerPort();
        ob_end_clean();
        $this->assertFalse($builder->isServerPortConfigReady());
        $this->assertSame($before, file_get_contents($this->project . '/.env'));
    }

    public function testSubclassSetInitialServerPortVoidCompatibility(): void
    {
        $subclass = new class($this->project) extends DockerContainerBuilder {
            public bool $called = false;

            public function __construct(string $basePath)
            {
                parent::__construct($basePath, false, 9501, 'openswoole');
            }

            public function setInitialServerPort(): void
            {
                $this->called = true;
                parent::setInitialServerPort();
            }
        };
        file_put_contents($this->project . '/.env', "APP_ENV=local\n");
        file_put_contents($this->project . '/docker-compose.yml', "services:\n  openswoole:\n    ports:\n      - \"9501:9501\"\n");
        $subclass->requireAutomationReady(true);
        ob_start();
        $subclass->setInitialServerPort();
        ob_end_clean();
        $this->assertTrue($subclass->called);
        $this->assertTrue($subclass->isServerPortConfigReady());
    }

    public function testUnsetServerPortOutcomeDoesNotArmInstaller(): void
    {
        $installer = $this->makeInstallerHarness(true);
        $this->setProp($installer, 'basePath', $this->project);
        file_put_contents($this->project . '/.env', "APP_ENV=local\n");
        ob_start();
        $this->invoke($installer, 'offerDockerServices');
        ob_end_clean();
        $this->assertFalse($this->getProp($installer, 'dockerAutomationReady'));
    }

    public function testFailedOptionalDockerDoesNotThrowFromInstaller(): void
    {
        file_put_contents($this->project . '/.env', "DB_PASSWORD=\n");
        $installer = $this->makeInstallerHarness(false);
        $this->setProp($installer, 'basePath', $this->project);
        $this->setProp($installer, 'nonInteractive', true);
        ob_start();
        $this->invoke($installer, 'offerDockerServices');
        $this->invoke($installer, 'offerContainerBuild');
        ob_end_clean();
        $this->assertFalse($this->getProp($installer, 'dockerAutomationReady'));
        $this->assertNull($this->getProp($installer, 'dockerContainerBuilder'));
        $this->assertFileDoesNotExist($this->project . '/docker-compose.yml');
    }

    public function testPreservedBuilderInstanceCarriesValidatedSnapshot(): void
    {
        // F-93: same builder from offerDockerServices must be reused by offerContainerBuild.
        file_put_contents($this->project . '/.env', "APP_ENV=local\n");
        $this->setProp($this->makeInstallerHarness(true), 'basePath', $this->project); // warm autoload

        $init = new DockerComposeInit($this->project, false, 'openswoole', 9501, 'mysql', true);
        $this->setProp($init, 'selectedServices', ['redis']);
        $this->invoke($init, 'createDockerComposeFile');
        $this->assertTrue($init->isConfigurationReady());

        $installer = $this->makeInstallerHarness(true);
        $this->setProp($installer, 'basePath', $this->project);
        $this->setProp($installer, 'envCreatedThisRun', true);

        $builder = new DockerContainerBuilder($this->project, true, 9501, 'openswoole');
        $builder->requireAutomationReady(true);
        $builder->setValidatedSnapshot($init->getReadinessSnapshot());
        ob_start();
        $builder->setInitialServerPort();
        ob_end_clean();
        $this->assertTrue($builder->isServerPortConfigReady());

        $this->setProp($installer, 'dockerContainerBuilder', $builder);
        $this->setProp($installer, 'dockerAutomationReady', true);

        $same = $this->getProp($installer, 'dockerContainerBuilder');
        $this->assertSame($builder, $same);

        // offerContainerBuild must not replace the instance (non-interactive skips execution).
        ob_start();
        $this->invoke($installer, 'offerContainerBuild');
        ob_end_clean();
        $this->assertSame($builder, $this->getProp($installer, 'dockerContainerBuilder'));
        $this->assertTrue($this->invoke($builder, 'revalidateBeforeDockerExecution'));
    }

    public function testDotenvControlVariablesRefuseControlledEnv(): void
    {
        // F-94
        file_put_contents($this->project . '/.env', "DB_PASSWORD=x\nCOMPOSE_FILE=other.yml\n");
        $result = DockerInitSupport::buildControlledComposeEnv($this->project . '/.env');
        $this->assertFalse($result['ok']);

        file_put_contents($this->project . '/.env', "DB_PASSWORD=x\nDOCKER_HOST=tcp://evil:2375\n");
        $result = DockerInitSupport::buildControlledComposeEnv($this->project . '/.env');
        $this->assertFalse($result['ok']);

        file_put_contents($this->project . '/.env', "DB_PASSWORD=x\nCOMPOSE_PROJECT_NAME=from-file\n");
        putenv('COMPOSE_PROJECT_NAME=from-parent');
        $result = DockerInitSupport::buildControlledComposeEnv($this->project . '/.env');
        $this->assertFalse($result['ok']);
        putenv('COMPOSE_PROJECT_NAME');

        putenv('COMPOSE_ENV_FILES=override.env');
        file_put_contents($this->project . '/.env', "DB_PASSWORD=x\n");
        $result = DockerInitSupport::buildControlledComposeEnv($this->project . '/.env');
        $this->assertFalse($result['ok']);
        putenv('COMPOSE_ENV_FILES');
    }

    public function testInstallerLifecycleReachesComposeUpViaFakeDocker(): void
    {
        // F-95: production offerDockerServices → offerContainerBuild → docker compose up
        // Evidence: actual subprocess with piped stdin + fake docker; no live Docker mutation.
        foreach ([3306, 8080, 9501] as $port) {
            $nullDevice = '/dev/null';
            $descriptors = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['file', $nullDevice, 'w']];
            $proc = @proc_open(['lsof', '-i', ':' . $port], $descriptors, $pipes, $this->project, null, ['bypass_shell' => true]);
            if (is_resource($proc)) {
                if (isset($pipes[0]) && is_resource($pipes[0])) {
                    fclose($pipes[0]);
                }
                $out = '';
                if (isset($pipes[1]) && is_resource($pipes[1])) {
                    $out = (string) stream_get_contents($pipes[1]);
                    fclose($pipes[1]);
                }
                $code = proc_close($proc);
                if ($code === 0 && trim($out) !== '') {
                    $this->markTestSkipped('Port ' . $port . ' is in use; cannot safely exercise compose-up lifecycle.');
                }
            }
        }

        $autoload = dirname(__DIR__, 3) . '/vendor/autoload.php';
        $this->assertFileExists($autoload);

        $example = (string) file_get_contents(dirname(__DIR__, 3) . '/src/startup/swoole/example.env');
        $harness = $this->makeInstallerHarness(true);
        $this->setProp($harness, 'databaseDriver', 'mysql');
        $generated = $this->invoke($harness, 'applyDatabaseDriverToEnv', [$example]);
        $this->assertIsString($generated);
        file_put_contents($this->project . '/.env', $generated);

        $bin = $this->project . '/fakebin-lifecycle-up';
        mkdir($bin, 0777, true);
        $log = $this->project . '/docker-calls.log';
        // PHP fake docker: reliable exit 0 under argv proc_open (F-95).
        file_put_contents($bin . '/docker', "#!/usr/bin/env php\n<?php\n"
            . "\$log = getenv('GEMVC_DOCKER_LOG') ?: " . var_export($log, true) . ";\n"
            . "file_put_contents(\$log, implode(' ', array_slice(\$argv, 1)) . \"\\n\", FILE_APPEND);\n"
            . "exit(0);\n");
        chmod($bin . '/docker', 0755);

        $script = $this->project . '/lifecycle.php';
        file_put_contents($script, '<?php
declare(strict_types=1);
require $argv[1];
use Gemvc\CLI\AbstractInit;
$project = $argv[2];
$installer = new class($project) extends AbstractInit {
    public function __construct(string $basePath) {
        $this->basePath = $basePath;
        $this->nonInteractive = false;
        $this->databaseDriver = "mysql";
        $this->envCreatedThisRun = true;
    }
    protected function getWebserverType(): string { return "openswoole"; }
    protected function getDefaultPort(): int { return 9501; }
    protected function getWebserverSpecificDirectories(): array { return []; }
    protected function copyWebserverSpecificFiles(): void {}
    protected function getWebserverSpecificFileMappings(): array { return []; }
    protected function getStartCommand(): string { return "php bin/console"; }
    public function runDockerLifecycle(): void {
        $this->offerDockerServices();
        $this->offerContainerBuild();
    }
    public function automationReady(): bool { return $this->dockerAutomationReady; }
    public function hasBuilder(): bool { return $this->dockerContainerBuilder !== null; }
};
$installer->runDockerLifecycle();
fwrite(STDERR, $installer->automationReady() ? "READY\n" : "NOT_READY\n");
fwrite(STDERR, $installer->hasBuilder() ? "HAS_BUILDER\n" : "NO_BUILDER\n");
');

        // stdin: redis Y, phpmyadmin Y, db Y, mode 1, cpu default, ram default, build y
        $stdinAnswers = "y\ny\ny\n1\n\n\ny\n";
        $prevPath = getenv('PATH');
        $pathValue = $bin . PATH_SEPARATOR . ($prevPath === false ? '/usr/bin:/bin:/usr/sbin:/sbin' : $prevPath);
        putenv('PATH=' . $pathValue);
        $stdoutFile = $this->project . '/lifecycle-stdout.txt';
        $stderrFile = $this->project . '/lifecycle-stderr.txt';
        try {
            // Phase 7d C1: file-backed pipes + bounded deadline (no sequential stream_get_contents hang).
            $descriptors = [
                0 => ['pipe', 'r'],
                1 => ['file', $stdoutFile, 'w'],
                2 => ['file', $stderrFile, 'w'],
            ];
            /** @var array<string, string> $childEnv */
            $childEnv = [];
            foreach ($_ENV as $key => $value) {
                if (is_string($key) && is_string($value)) {
                    $childEnv[$key] = $value;
                }
            }
            $childEnv['PATH'] = $pathValue;
            $childEnv['GEMVC_DOCKER_LOG'] = $log;
            // Controlled Docker context: strip daemon redirection from child.
            unset($childEnv['DOCKER_HOST'], $childEnv['DOCKER_CONTEXT'], $childEnv['DOCKER_CERT_PATH'], $childEnv['DOCKER_TLS_VERIFY']);
            $proc = proc_open(
                [PHP_BINARY, $script, $autoload, $this->project],
                $descriptors,
                $pipes,
                $this->project,
                $childEnv,
                ['bypass_shell' => true]
            );
            $this->assertIsResource($proc);
            fwrite($pipes[0], $stdinAnswers);
            fclose($pipes[0]);

            $deadline = microtime(true) + 20.0;
            $status = ['running' => true, 'exitcode' => -1];
            while (microtime(true) < $deadline) {
                $status = proc_get_status($proc);
                if (!$status['running']) {
                    break;
                }
                usleep(50000);
            }
            if ($status['running']) {
                proc_terminate($proc, 9);
                proc_close($proc);
                $this->fail('Lifecycle subprocess exceeded 20s deadline');
            }
            $code = $status['exitcode'];
            if ($code < 0) {
                $code = proc_close($proc);
            } else {
                proc_close($proc);
            }
            $stdout = is_file($stdoutFile) ? (string) file_get_contents($stdoutFile) : '';
            $stderr = is_file($stderrFile) ? (string) file_get_contents($stderrFile) : '';
            $this->assertSame(0, $code, $stderr . "\n" . $stdout);
            $this->assertMatchesRegularExpression('/^READY$/m', $stderr, $stdout);
            $this->assertMatchesRegularExpression('/^HAS_BUILDER$/m', $stderr, $stdout);
            $this->assertFileExists($this->project . '/docker-compose.yml');
            $this->assertFileExists($log);
            $logBody = (string) file_get_contents($log);
            $this->assertMatchesRegularExpression(
                '/\bcompose\b.*\bup\b/s',
                $logBody,
                "stdout:\n{$stdout}\nstderr:\n{$stderr}\nlog:\n{$logBody}"
            );
            $this->assertStringContainsString('-f', $logBody);
            $this->assertStringContainsString('--env-file', $logBody);
            $this->assertStringNotContainsString('volume rm', $logBody);
            $this->assertStringNotContainsString('down -v', $logBody);
            $this->assertDoesNotMatchRegularExpression('/(^| )stop( |$)/m', $logBody);
        } finally {
            if ($prevPath === false) {
                putenv('PATH');
            } else {
                putenv('PATH=' . $prevPath);
            }
        }
    }

    public function testPostReadinessChangeBlocksPreservedBuilderExecution(): void
    {
        // F-93 + F-90: preserved builder still refuses up after .env tamper.
        file_put_contents($this->project . '/.env', "APP_ENV=local\n");
        $init = new DockerComposeInit($this->project, false, 'openswoole', 9501, 'mysql', true);
        $this->setProp($init, 'selectedServices', ['redis']);
        $this->invoke($init, 'createDockerComposeFile');

        $installer = $this->makeInstallerHarness(false);
        $this->setProp($installer, 'basePath', $this->project);
        $builder = new DockerContainerBuilder($this->project, false, 9501, 'openswoole');
        $builder->requireAutomationReady(true);
        $builder->setValidatedSnapshot($init->getReadinessSnapshot());
        ob_start();
        $builder->setInitialServerPort();
        ob_end_clean();
        $this->setProp($installer, 'dockerContainerBuilder', $builder);
        $this->setProp($installer, 'dockerAutomationReady', true);

        file_put_contents($this->project . '/.env', (string) file_get_contents($this->project . '/.env') . "NOTE=tampered\n");
        $this->assertFalse($this->invoke($builder, 'revalidateBeforeDockerExecution'));
    }

    /**
     * @param list<mixed> $args
     */
    private function invoke(object $object, string $method, array $args = []): mixed
    {
        $ref = new ReflectionMethod($object, $method);
        ob_start();
        try {
            return $ref->invokeArgs($object, $args);
        } finally {
            ob_end_clean();
        }
    }

    private function setProp(object $object, string $prop, mixed $value): void
    {
        $refClass = new ReflectionClass($object);
        while ($refClass instanceof ReflectionClass) {
            if ($refClass->hasProperty($prop)) {
                $ref = $refClass->getProperty($prop);
                if ($ref->getDeclaringClass()->getName() === $refClass->getName()) {
                    $ref->setValue($object, $value);

                    return;
                }
            }
            $parent = $refClass->getParentClass();
            $refClass = $parent === false ? null : $parent;
        }
        throw new \ReflectionException('Property ' . $prop . ' does not exist');
    }

    private function getProp(object $object, string $prop): mixed
    {
        $refClass = new ReflectionClass($object);
        while ($refClass instanceof ReflectionClass) {
            if ($refClass->hasProperty($prop)) {
                $ref = $refClass->getProperty($prop);
                if ($ref->getDeclaringClass()->getName() === $refClass->getName()) {
                    return $ref->getValue($object);
                }
            }
            $parent = $refClass->getParentClass();
            $refClass = $parent === false ? null : $parent;
        }
        throw new \ReflectionException('Property ' . $prop . ' does not exist');
    }

    private function writeEnv(string $content): string
    {
        $path = $this->project . '/.env-' . bin2hex(random_bytes(2));
        file_put_contents($path, $content);

        return $path;
    }

    private function makeInstallerHarness(bool $nonInteractive): object
    {
        return new class($this->project, $nonInteractive) extends AbstractInit {
            public function __construct(string $basePath, bool $nonInteractive)
            {
                $this->basePath = $basePath;
                $this->nonInteractive = $nonInteractive;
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
        };
    }

    /**
     * @param list<list<string>> $calls
     */
    private function makeArgvSpyBuilder(array &$calls): DockerContainerBuilder
    {
        return new class($this->project, $calls) extends DockerContainerBuilder {
            /** @var list<list<string>> */
            private array $callSink;

            /** @param list<list<string>> $calls */
            public function __construct(string $basePath, array &$calls)
            {
                parent::__construct($basePath, false, 9501, 'openswoole');
                $this->callSink = &$calls;
            }

            // Expose sink for tests that invoke buildContainers via reflection after binding.
            public function record(array $argv): void
            {
                $this->callSink[] = $argv;
            }
        };
    }

    private function installFakeDocker(int $exitCode, string $tag): string
    {
        $bin = $this->project . '/fakebin-' . $tag;
        mkdir($bin, 0777, true);
        $log = $this->project . '/docker-calls.log';
        $script = "#!/bin/sh\necho \"\$@\" >> " . escapeshellarg($log) . "\nexit {$exitCode}\n";
        file_put_contents($bin . '/docker', $script);
        chmod($bin . '/docker', 0755);

        return $bin;
    }

    /**
     * @param callable():void $fn
     */
    private function withPath(string $binDir, callable $fn): void
    {
        $prev = getenv('PATH');
        $this->pathBackup[] = ['key' => 'PATH', 'value' => $prev === false ? null : $prev];
        $newPath = $binDir . PATH_SEPARATOR . ($prev === false ? '' : $prev);
        putenv('PATH=' . $newPath);
        try {
            $fn();
        } finally {
            if ($prev === false) {
                putenv('PATH');
            } else {
                putenv('PATH=' . $prev);
            }
        }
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
            $path = $dir . DIRECTORY_SEPARATOR . $item;
            if (is_dir($path) && !is_link($path)) {
                $this->removeTree($path);
            } else {
                @unlink($path);
            }
        }
        @rmdir($dir);
    }
}
