<?php

declare(strict_types=1);

namespace Tests\Integration;

use PHPUnit\Framework\TestCase;

/**
 * Phase 1b local cross-package source checks vs portable library assertions.
 *
 * Portable (always runs): workspace library DbMigrate.php uses non-terminating success().
 *
 * Local-only: when sibling ../cli-dev (or GEMVC_CLI_DEV_PATH) exists, read that checkout’s
 * DbInit.php. This file does not call Composer’s ClassLoader and does not establish
 * autoload precedence. selectSiblingValidationFile() only chooses a path for these
 * assertions. Identical sibling and vendor bytes are valid. The check is which path is read.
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

        $siblingReal = realpath($siblingInit);
        $vendorReal = realpath($vendorInit);
        $this->assertNotFalse($siblingReal);
        $this->assertNotFalse($vendorReal);
        $this->assertNotSame($siblingReal, $vendorReal, 'Local validation must use the Git checkout, not vendor/gemvc/cli-dev');
        $this->assertSame($siblingReal, $this->selectSiblingValidationFile($siblingInit, $vendorInit));
    }

    public function testSiblingSelectionKeepsSiblingPathWhenContentsMatch(): void
    {
        [$sibling, $vendor, $dir] = $this->temporaryDbInitPair("<?php\nclass DbInit {}\n", "<?php\nclass DbInit {}\n");
        try {
            $this->assertSame(md5_file($sibling), md5_file($vendor));
            $this->assertSame(realpath($sibling), $this->selectSiblingValidationFile($sibling, $vendor));
        } finally {
            $this->removeTree($dir);
        }
    }

    public function testSiblingSelectionKeepsSiblingPathWhenContentsDiffer(): void
    {
        [$sibling, $vendor, $dir] = $this->temporaryDbInitPair(
            "<?php\nclass DbInit { public const SOURCE = 'sibling'; }\n",
            "<?php\nclass DbInit { public const SOURCE = 'vendor'; }\n"
        );
        try {
            $selected = $this->selectSiblingValidationFile($sibling, $vendor);
            $this->assertSame(realpath($sibling), $selected);
            $this->assertNotSame((string) file_get_contents($sibling), (string) file_get_contents($vendor));
            $this->assertSame((string) file_get_contents($sibling), (string) file_get_contents((string) $selected));
        } finally {
            $this->removeTree($dir);
        }
    }

    public function testVendorPathIsRejectedAsSiblingSelection(): void
    {
        [$sibling, $vendor, $dir] = $this->temporaryDbInitPair(
            "<?php\nclass DbInit { public const SOURCE = 'sibling'; }\n",
            "<?php\nclass DbInit { public const SOURCE = 'vendor'; }\n"
        );
        try {
            $this->assertFalse($this->isAcceptedSiblingSelection((string) realpath($vendor), $sibling, $vendor));
            $this->assertTrue($this->isAcceptedSiblingSelection((string) realpath($sibling), $sibling, $vendor));
        } finally {
            $this->removeTree($dir);
        }
    }

    public function testMissingSiblingOrVendorIsNotSelected(): void
    {
        $dir = sys_get_temp_dir() . '/gemvc_phase1b_' . uniqid('', true);
        mkdir($dir . '/sibling', 0777, true);
        $sibling = $dir . '/sibling/DbInit.php';
        file_put_contents($sibling, "<?php\nclass DbInit {}\n");
        try {
            $this->assertNull($this->selectSiblingValidationFile($dir . '/missing.php', $dir . '/also-missing.php'));
            $this->assertNull($this->selectSiblingValidationFile($sibling, $dir . '/missing-vendor.php'));
            $this->assertNull($this->selectSiblingValidationFile($dir . '/missing-sibling.php', $sibling));
        } finally {
            $this->removeTree($dir);
        }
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

    /**
     * Test helper only. It returns the sibling realpath when both files exist and differ
     * as paths. It does not load a class and it does not describe Composer autoload order.
     */
    private function selectSiblingValidationFile(string $siblingFile, string $vendorFile): ?string
    {
        if (!is_file($siblingFile) || !is_file($vendorFile)) {
            return null;
        }
        $siblingReal = realpath($siblingFile);
        $vendorReal = realpath($vendorFile);
        if ($siblingReal === false || $vendorReal === false || $siblingReal === $vendorReal) {
            return null;
        }

        return $siblingReal;
    }

    private function isAcceptedSiblingSelection(string $selected, string $siblingFile, string $vendorFile): bool
    {
        $expected = $this->selectSiblingValidationFile($siblingFile, $vendorFile);

        return $expected !== null && $selected === $expected;
    }

    /**
     * @return array{0: string, 1: string, 2: string}
     */
    private function temporaryDbInitPair(string $siblingSource, string $vendorSource): array
    {
        $dir = sys_get_temp_dir() . '/gemvc_phase1b_' . uniqid('', true);
        mkdir($dir . '/sibling', 0777, true);
        mkdir($dir . '/vendor', 0777, true);
        $sibling = $dir . '/sibling/DbInit.php';
        $vendor = $dir . '/vendor/DbInit.php';
        file_put_contents($sibling, $siblingSource);
        file_put_contents($vendor, $vendorSource);

        return [$sibling, $vendor, $dir];
    }

    private function removeTree(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($iterator as $file) {
            $path = $file->getPathname();
            $file->isDir() ? @rmdir($path) : @unlink($path);
        }
        @rmdir($dir);
    }
}
