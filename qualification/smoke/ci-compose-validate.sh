#!/usr/bin/env bash
# Gate: original generated Compose validation (no live start; no qualification rewrite as evidence).
set -euo pipefail
SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
# shellcheck source=rq-common.sh
source "${SCRIPT_DIR}/rq-common.sh"
rq_resolve_roots

work="${WORK_ROOT}/compose-validate"
rm -rf "$work" && mkdir -p "$work" && cd "$work"
rq_path_composer_project "$work"
composer update --no-interaction --prefer-dist
php "${SCRIPT_DIR}/verify-clidev-origin.php" "$work" "$CLIDEV_ROOT"
php vendor/bin/gemvc init --frankenphp --mysql --non-interactive

php <<'PHP'
<?php
require "vendor/autoload.php";
use Gemvc\CLI\DockerComposeInit;
@unlink("docker-compose.yml");
$init = new DockerComposeInit(getcwd(), false, "frankenphp", 80, "mysql", true);
$init->setSelectedServices(["webserver", "db"]);
$m = (new ReflectionClass($init))->getMethod("createDockerComposeFile");
$m->setAccessible(true);
$m->invoke($init);
if (!is_file("docker-compose.yml")) {
    fwrite(STDERR, "NO_COMPOSE\n");
    exit(2);
}
$c = (string) file_get_contents("docker-compose.yml");
file_put_contents("docker-compose.generated.yml", $c);
echo "GENERATED_COMPOSE_BYTES=" . strlen($c) . "\n";

$fail = 0;
if (str_contains($c, "0.0.0.0:")) {
    fwrite(STDERR, "FAIL PUBLIC_BIND_0.0.0.0_IN_GENERATED_COMPOSE\n");
    $fail = 1;
}

# Database / admin service host ports must not be public binds.
if (preg_match('/^\s*ports:\s*$/m', $c)) {
    // Inspect db service block heuristically
    if (preg_match('/\bdb:\b[\s\S]*?ports:\s*\n(?:\s*-\s*"?([^"\n]+)"?\n)+/m', $c, $m)) {
        $portsBlock = $m[0];
        if (str_contains($portsBlock, "0.0.0.0:") || preg_match('/-\s*"?\d+:\d+/', $portsBlock) && !str_contains($portsBlock, "127.0.0.1:")) {
            fwrite(STDERR, "FAIL_DB_PORT_NOT_LOOPBACK\n");
            $fail = 1;
        } else {
            echo "DB_BIND_OK=1\n";
        }
    } else {
        echo "DB_PORTS_ABSENT_OR_UNPARSED=1\n";
    }
}

# Unsafe host port without loopback is FAIL for admin/db; webserver may intentionally publish.
if (preg_match_all('/^\s*-\s*"?([^"\n]+)"?\s*$/m', $c, $all)) {
    foreach ($all[1] as $p) {
        if (str_starts_with($p, "0.0.0.0:")) {
            fwrite(STDERR, "FAIL_PORT={$p}\n");
            $fail = 1;
        }
    }
}

if ($fail !== 0) {
    echo "COMPOSE_VALIDATE_VERDICT=FAIL\n";
    exit(1);
}
echo "ASSERTED_GENERATED_COMPOSE=1\n";
echo "COMPOSE_VALIDATE_VERDICT=PASS\n";
PHP

docker compose -f docker-compose.generated.yml config >/tmp/compose-validate.out
echo COMPOSE_CONFIG_SYNTAX_OK=1
