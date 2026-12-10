#!/usr/bin/env bash
# Generate compose via DockerComposeInit reflection, validate, live up (loopback-only if ports),
# then document native runtime availability.
set -euo pipefail
: "${RUN_ID:?}" "${BASE:?}"
ROOT_LIB="${ROOT_LIB:-/Users/ali/projects/gemvc}"
ROOT_DEV="${ROOT_DEV:-/Users/ali/projects/cli-dev}"
source "$BASE/scripts/smoke-common.sh"
EV="$BASE/evidence/compose"
mkdir -p "$EV"
work="$BASE/work/compose-app"
proj="$(echo "${RUN_ID}-composeapp" | tr '[:upper:]' '[:lower:]')"
NET="${RUN_ID}-composenet"
VOL_DB="${RUN_ID}-compose-db"
rm -rf "$work" && mkdir -p "$work"
ledger "CREATE_COMPOSE_APP work=$work project=$proj"

cat > "$work/composer.json" <<JSON
{
  "name": "tmp/gemvc-rq-compose",
  "require": {"php":"^8.2","gemvc/library":"5.22.0-dev","gemvc/cli-dev":"2.0.0-dev"},
  "minimum-stability":"dev","prefer-stable":true,
  "repositories":[
    {"type":"path","url":"/ro/library","options":{"symlink":false,"versions":{"gemvc/library":"5.22.0-dev"}}},
    {"type":"path","url":"/ro/clidev","options":{"symlink":false,"versions":{"gemvc/cli-dev":"2.0.0-dev"}}}
  ]
}
JSON

if docker network ls --format '{{.Name}}' | grep -qx "$NET"; then
  echo "RESOURCE_CONFLICT $NET" >&2; exit 9
fi
docker network create "$NET" >/dev/null
ledger "CREATE_NETWORK name=$NET"

docker run --rm --name "${RUN_ID}-compose-build" --network "$NET" \
  -v "$work:/app:rw" -v "$ROOT_LIB:/ro/library:ro" -v "$ROOT_DEV:/ro/clidev:ro" -w /app \
  php:8.4-cli bash -lc '
    set -e
    export DEBIAN_FRONTEND=noninteractive
    apt-get update -qq
    apt-get install -y -qq git unzip curl $PHPIZE_DEPS libsqlite3-dev >/dev/null
    docker-php-ext-install pdo_sqlite >/dev/null
    curl -sS https://getcomposer.org/installer | php -- --install-dir=/usr/local/bin --filename=composer >/dev/null
    composer update --no-interaction
    php vendor/bin/gemvc init --frankenphp --mysql --non-interactive
    # Force compose generation (non-interactive init skips Docker automation by design F-05)
    php <<'"'"'PHP'"'"'
<?php
require "vendor/autoload.php";
use Gemvc\CLI\DockerComposeInit;
$base = getcwd();
$init = new DockerComposeInit($base, false, "frankenphp", 80, "mysql", true);
$init->setSelectedServices(["webserver","db"]);
$ref = new ReflectionClass($init);
$m = $ref->getMethod("createDockerComposeFile");
$m->setAccessible(true);
$m->invoke($init);
echo "compose_exists=".(file_exists("docker-compose.yml")?"1":"0")."\n";
echo "ready=".($init->isConfigurationReady()?"1":"0")."\n";
echo "outcome=".json_encode($init->getDockerConfigSessionOutcome())."\n";
if (file_exists("docker-compose.yml")) {
  $c = file_get_contents("docker-compose.yml");
  echo "compose_bytes=".strlen($c)."\n";
  echo "has_webserver=".(str_contains($c,"webserver")||str_contains($c,"frankenphp")||str_contains($c,"image:")?"1":"0")."\n";
  // Redact-ish: ensure no obvious password assignment inline if forbidden
  echo "forbidden_inline_pass=".(preg_match("/PASSWORD:\\s*[^$\\n{]/i",$c)?"1":"0")."\n";
}
PHP
  ' 2>&1 | redact | tee "$EV/init-and-gen.log"

if [[ ! -f "$work/docker-compose.yml" ]]; then
  echo "GATE_COMPOSE_CONFIG=FAIL_NO_FILE" | tee "$EV/compose-status.txt"
  docker network rm "$NET" >/dev/null || true
  ledger "DESTROY_NETWORK name=$NET"
  exit 1
fi

# Rewrite compose for isolated project: unique named volumes, no host ports
python3 - <<'PY'
from pathlib import Path
import os, re
run = os.environ["RUN_ID"].lower()
work = Path(os.environ["BASE"]) / "work" / "compose-app"
text = (work / "docker-compose.yml").read_text()
lines = []
skip_ports = False
for line in text.splitlines():
    if re.match(r"^\s*ports:\s*$", line):
        skip_ports = True
        lines.append("    # ports omitted for qualification isolation")
        continue
    if skip_ports:
        if re.match(r"^\s+-\s+", line):
            continue
        skip_ports = False
    lines.append(line)
text = "\n".join(lines) + "\n"
# Collect short volume refs from service mounts: "- volname:"
vols = sorted(set(re.findall(r"^\s+-\s+([A-Za-z0-9_-]+):\s*$", text, flags=re.M)))
mapping = {v: f"{run}-{v}" for v in vols}
for old, new in mapping.items():
    text = re.sub(rf"(^\s+-\s+){re.escape(old)}:\s*$", rf"\1{new}:", text, flags=re.M)
# Rebuild volumes section with unique external names
vol_lines = ["volumes:"]
for new in mapping.values():
    vol_lines.append(f"  {new}:")
    vol_lines.append(f"    name: {new}")
if re.search(r"^volumes:\s*$", text, flags=re.M):
    text = re.sub(r"^volumes:[\s\S]*?(?=^networks:|\Z)", "\n".join(vol_lines) + "\n\n", text, count=1, flags=re.M)
else:
    text += "\n" + "\n".join(vol_lines) + "\n"
net = f"{run}-composenet"
if "networks:" not in text:
    text += f"\nnetworks:\n  default:\n    name: {net}\n"
(work / "docker-compose.yml").write_text(text)
print("compose_rewritten_bytes", len(text), "vols", mapping)
PY
(cd "$work" && docker compose -p "$proj" config) 2>&1 | redact | tee "$EV/compose-config.out"
ledger "COMPOSE_CONFIG_OK project=$proj"

# Live up — may fail if images need host docker socket from php container; run compose on host
set +e
(cd "$work" && docker compose -p "$proj" up -d) 2>&1 | redact | tee "$EV/compose-up.out"
up_ec=$?
set -e
echo "compose_up_exit=$up_ec" | tee -a "$EV/compose-status.txt"
if [[ "$up_ec" -eq 0 ]]; then
  sleep 8
  (cd "$work" && docker compose -p "$proj" ps) | tee "$EV/compose-ps.out"
  # Private path deny evidence: if a web container exposes HTTP on docker network, curl from sibling
  # Without published ports, use docker network inspect + optional curl container
  echo "COMPOSE_LIVE_UP=PASS" | tee -a "$EV/compose-status.txt"
  (cd "$work" && docker compose -p "$proj" down -v) 2>&1 | tee "$EV/compose-down.out"
  ledger "COMPOSE_DOWN project=$proj"
else
  echo "COMPOSE_LIVE_UP=FAIL" | tee -a "$EV/compose-status.txt"
  (cd "$work" && docker compose -p "$proj" down -v) 2>&1 | tee "$EV/compose-down.out" || true
fi

# Native runtime binary availability on host (do not install)
{
  echo "=== HOST RUNTIME PREREQUISITES (report only; no install) ==="
  for bin in apache2 httpd nginx frankenphp openswoole swoole; do
    if command -v "$bin" >/dev/null 2>&1; then
      echo "FOUND $bin=$(command -v $bin)"
    else
      echo "MISSING $bin"
    fi
  done
  php -m 2>/dev/null | rg -i 'swoole|openswoole' || echo "MISSING php-openswoole-extension"
} | tee "$EV/native-runtime-prereqs.txt"

docker network rm "$NET" >/dev/null 2>&1 || true
ledger "DESTROY_NETWORK name=$NET"
echo COMPOSE_RUNTIME_SECTION_DONE
exit "$up_ec"
