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
// DockerComposeInit selectable keys are redis/db/phpmyadmin/pgadmin — not "webserver".
// "webserver" is accepted as a synonym for redis so callers keep a readable profile label,
// but empty intersection after setSelectedServices must still fail closed.
$normalized = [];
foreach ($services as $s) {
    $normalized[] = ($s === 'webserver') ? 'redis' : $s;
}
$services = array_values(array_unique($normalized));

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

$selected = $ref->hasMethod('getSelectedServices')
    ? $init->getSelectedServices()
    : $ref->getProperty('selectedServices')->getValue($init);
if (!is_array($selected) || $selected === []) {
    fwrite(STDERR, "SELECTED_SERVICES_EMPTY after normalize keys=" . implode(',', $services) . "\n");
    exit(5);
}
echo 'SELECTED_SERVICES=' . implode(',', $selected) . "\n";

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
