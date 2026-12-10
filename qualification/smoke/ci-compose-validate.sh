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
php "${SCRIPT_DIR}/generate-compose.php" "$work" frankenphp mysql "webserver,db"

php <<'PHP'
<?php
$c = (string) file_get_contents("docker-compose.generated.yml");
echo "GENERATED_COMPOSE_BYTES=" . strlen($c) . "\n";
$fail = 0;
if (str_contains($c, "0.0.0.0:")) {
    fwrite(STDERR, "FAIL PUBLIC_BIND_0.0.0.0_IN_GENERATED_COMPOSE\n");
    $fail = 1;
}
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
