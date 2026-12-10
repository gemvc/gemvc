<?php

declare(strict_types=1);

/**
 * Generate docker-compose.yml via production DockerComposeInit for qualification.
 * Exits non-zero if the file is not created (no silent success).
 */

$root = $argv[1] ?? getcwd();
$server = $argv[2] ?? 'frankenphp';
$db = $argv[3] ?? 'mysql';
$servicesCsv = $argv[4] ?? 'webserver,db';

require $root . '/vendor/autoload.php';

$services = array_values(array_filter(array_map('trim', explode(',', $servicesCsv))));
if ($services === []) {
    fwrite(STDERR, "NO_SERVICES\n");
    exit(2);
}

// Ensure .env exists for credential reconciliation (production path).
$envPath = $root . '/.env';
if (!is_file($envPath)) {
    $candidates = [
        $root . '/vendor/gemvc/library/src/startup/' . $server . '/example.env',
        $root . '/vendor/gemvc/library/src/startup/frankenphp/example.env',
    ];
    foreach ($candidates as $c) {
        if (is_file($c)) {
            copy($c, $envPath);
            break;
        }
    }
}
if (!is_file($envPath)) {
    fwrite(STDERR, "MISSING_ENV\n");
    exit(3);
}

@unlink($root . '/docker-compose.yml');
@unlink($root . '/compose.yml');

$init = new Gemvc\CLI\DockerComposeInit($root, false, $server, 80, $db, true);
$ref = new ReflectionClass($init);
if ($ref->hasMethod('setSelectedServices')) {
    $init->setSelectedServices($services);
} else {
    $ref->getProperty('selectedServices')->setValue($init, $services);
}

ob_start();
$ref->getMethod('createDockerComposeFile')->invoke($init);
ob_end_clean();

$compose = null;
foreach (['docker-compose.yml', 'compose.yml'] as $name) {
    if (is_file($root . '/' . $name)) {
        $compose = $root . '/' . $name;
        break;
    }
}
if ($compose === null) {
    fwrite(STDERR, "COMPOSE_NOT_GENERATED\n");
    exit(4);
}

copy($compose, $root . '/docker-compose.generated.yml');
echo 'GENERATED_COMPOSE=' . $compose . "\n";
echo 'GENERATED_COMPOSE_BYTES=' . filesize($compose) . "\n";
exit(0);
