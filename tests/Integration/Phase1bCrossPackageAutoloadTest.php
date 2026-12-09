<?php

declare(strict_types=1);

namespace Tests\Integration;

use PHPUnit\Framework\TestCase;

/**
 * Phase 1b local cross-package source checks vs portable library assertions.
 *
 * Portable (always runs): workspace library DbMigrate.php uses non-terminating success().
 *
 * Local-only: when sibling ../cli-dev (or GEMVC_CLI_DEV_PATH) exists, verify that checkout’s
 * DbInit.php — without mutating Composer autoload, without path repositories, and without
 * Reflection against Composer-loaded / optimized classmaps (those can resolve to vendor).
 *
 * When only gemvc/library is cloned in CI, local checks skip; cli-dev package tests cover DbInit.
 */
final class Phase1bCrossPackageAutoloadTest extends TestCase
{
    public function testPortableLibraryDbMigrateSuccessCallsAreNonTerminating(): void
    {
        $path = dirname(__DIR__, 2) . '/src/CLI/commands/DbMigrate.php';
        $this->assertFileExists($path);
        $src = (string) file_get_contents($path);

        preg_match_all('/\$this->success\((.*?)\);/s', $src, $matches);
        $this->assertNotEmpty($matches[1], 'DbMigrate must call success()');
        foreach ($matches[1] as $args) {
            $this->assertStringContainsString(
                'false',
                $args,
                'Every DbMigrate success() must pass false: ' . $args
            );
        }
    }

    public function testLocalSiblingCliDevDbInitIsNonTerminatingWhenPresent(): void
    {
        $cliDevRoot = $this->resolveOptionalCliDevRoot();
        if ($cliDevRoot === null) {
            $this->markTestSkipped(
                'Sibling cli-dev checkout not found; portable DbInit coverage lives in gemvc/cli-dev tests.'
            );
        }

        $path = $cliDevRoot . '/src/Commands/DbInit.php';
        $this->assertFileExists($path);
        $src = (string) file_get_contents($path);
        $this->assertMatchesRegularExpression(
            '/\$this->success\(\s*"Database[^"]*"\s*,\s*false\s*\)/',
            $src
        );
    }

    public function testLocalSiblingSourcesAreNotVendorCopiesWhenBothPresent(): void
    {
        $cliDevRoot = $this->resolveOptionalCliDevRoot();
        if ($cliDevRoot === null) {
            $this->markTestSkipped('Sibling cli-dev checkout not found.');
        }

        $siblingInit = $cliDevRoot . '/src/Commands/DbInit.php';
        $vendorInit = dirname(__DIR__, 2) . '/vendor/gemvc/cli-dev/src/Commands/DbInit.php';
        $this->assertFileExists($siblingInit);

        if (!is_file($vendorInit)) {
            $this->markTestSkipped('Composer vendor gemvc/cli-dev not installed in this workspace.');
        }

        $this->assertNotSame(
            realpath($siblingInit),
            realpath($vendorInit),
            'Local validation must use the Git checkout, not vendor/gemvc/cli-dev'
        );
        $this->assertNotSame(
            md5_file($siblingInit),
            md5_file($vendorInit),
            'Phase 1b DbInit change must exist in sibling checkout, not only be assumed via vendor'
        );
    }

    private function resolveOptionalCliDevRoot(): ?string
    {
        $env = getenv('GEMVC_CLI_DEV_PATH');
        if (is_string($env) && $env !== '' && is_dir($env . '/src/Commands')) {
            $resolved = realpath($env);
            return $resolved !== false ? $resolved : null;
        }

        $sibling = dirname(__DIR__, 2) . '/../cli-dev';
        if (is_dir($sibling . '/src/Commands')) {
            $resolved = realpath($sibling);
            return $resolved !== false ? $resolved : null;
        }

        return null;
    }
}
