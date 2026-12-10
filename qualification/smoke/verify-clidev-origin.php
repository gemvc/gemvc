<?php

declare(strict_types=1);

/**
 * Assert installed gemvc/cli-dev originates from the path-candidate checkout (not Packagist).
 *
 * Usage: php verify-clidev-origin.php <projectRoot> <expectedCliDevCheckoutPath>
 */

$project = $argv[1] ?? '';
$expected = $argv[2] ?? '';
if ($project === '' || $expected === '' || !is_dir($project) || !is_dir($expected)) {
    fwrite(STDERR, "usage: php verify-clidev-origin.php <projectRoot> <expectedCliDevCheckoutPath>\n");
    exit(2);
}

$autoload = $project . '/vendor/autoload.php';
if (!is_file($autoload)) {
    fwrite(STDERR, "missing vendor/autoload.php\n");
    exit(3);
}
require $autoload;

if (!class_exists(\Composer\InstalledVersions::class)) {
    fwrite(STDERR, "Composer InstalledVersions unavailable\n");
    exit(4);
}

if (!\Composer\InstalledVersions::isInstalled('gemvc/cli-dev')) {
    fwrite(STDERR, "gemvc/cli-dev not installed\n");
    exit(5);
}

$version = \Composer\InstalledVersions::getVersion('gemvc/cli-dev') ?? '';
$pretty = \Composer\InstalledVersions::getPrettyVersion('gemvc/cli-dev') ?? '';
$ref = \Composer\InstalledVersions::getReference('gemvc/cli-dev') ?? '';
$installPath = \Composer\InstalledVersions::getInstallPath('gemvc/cli-dev') ?? '';

echo "clidev_version={$version}\n";
echo "clidev_pretty={$pretty}\n";
echo "clidev_reference={$ref}\n";
echo "clidev_install_path={$installPath}\n";

if ($version === '' || !str_starts_with($version, '2.')) {
    fwrite(STDERR, "expected gemvc/cli-dev 2.x candidate version, got {$version}\n");
    exit(6);
}

$expectedReal = realpath($expected);
$installReal = $installPath !== '' ? realpath($installPath) : false;
if ($expectedReal === false || $installReal === false) {
    fwrite(STDERR, "unable to resolve install/expected paths\n");
    exit(7);
}

// path repo with symlink=false copies into vendor — compare marker file content.
$markerExpected = $expectedReal . '/composer.json';
$markerInstalled = $installReal . '/composer.json';
if (!is_file($markerExpected) || !is_file($markerInstalled)) {
    fwrite(STDERR, "missing composer.json marker\n");
    exit(8);
}
$exp = json_decode((string) file_get_contents($markerExpected), true);
$got = json_decode((string) file_get_contents($markerInstalled), true);
$nameExp = $exp['name'] ?? '';
$nameGot = $got['name'] ?? '';
$aliasExp = $exp['extra']['branch-alias']['dev-main'] ?? '';
$aliasGot = $got['extra']['branch-alias']['dev-main'] ?? '';
echo "clidev_name={$nameGot}\n";
echo "clidev_branch_alias={$aliasGot}\n";
if ($nameExp !== 'gemvc/cli-dev' || $nameGot !== 'gemvc/cli-dev') {
    fwrite(STDERR, "unexpected package name\n");
    exit(9);
}
if ($aliasExp !== '2.0.x-dev' || $aliasGot !== '2.0.x-dev') {
    fwrite(STDERR, "expected branch-alias 2.0.x-dev\n");
    exit(10);
}

// Production FQCN after F-13: Gemvc\CLI\DevCommandCategories (not under Commands\).
$class = 'Gemvc\\CLI\\DevCommandCategories';
if (!class_exists($class)) {
    fwrite(STDERR, "missing {$class}\n");
    exit(11);
}
$rf = new ReflectionClass($class);
echo 'clidev_class_file=' . $rf->getFileName() . "\n";
if (!str_contains((string) $rf->getFileName(), 'cli-dev') && !str_contains((string) $rf->getFileName(), 'gemvc' . DIRECTORY_SEPARATOR . 'cli-dev')) {
    // vendor/gemvc/cli-dev is expected for path copy installs
    if (!str_contains(str_replace('\\', '/', (string) $rf->getFileName()), '/gemvc/cli-dev/')) {
        fwrite(STDERR, "class file not under gemvc/cli-dev install path\n");
        exit(12);
    }
}

echo "clidev_origin_ok=1\n";
exit(0);
