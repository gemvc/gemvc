#!/usr/bin/env bash
# Isolated MySQL 8.4 + PostgreSQL 16 live smoke for approved library+cli-dev sources.
# connectAsRoot()/connect() use DB_USER + DB_PASSWORD + DB_HOST_CLI_DEV (not MYSQL_ROOT_PASSWORD / DB_HOST).
set -euo pipefail
: "${RUN_ID:?}"
: "${BASE:?}"
ROOT_LIB="${ROOT_LIB:-/Users/ali/projects/gemvc}"
ROOT_DEV="${ROOT_DEV:-/Users/ali/projects/cli-dev}"
source "$BASE/scripts/smoke-common.sh"
EV="$BASE/evidence/db"
mkdir -p "$EV" "$BASE/compose"

ROOT_PASS="$(gen_secret)"
APP_PASS="$(gen_secret)"
PG_ADMIN_PASS="$(gen_secret)"
PG_APP_PASS="$(gen_secret)"
umask 077
printf '%s\n' "$ROOT_PASS" > "$BASE/compose/mysql_root.secret"
printf '%s\n' "$APP_PASS" > "$BASE/compose/mysql_app.secret"
printf '%s\n' "$PG_ADMIN_PASS" > "$BASE/compose/pg_admin.secret"
printf '%s\n' "$PG_APP_PASS" > "$BASE/compose/pg_app.secret"
umask 022

PROJ="$(echo "${RUN_ID}-dbs" | tr '[:upper:]' '[:lower:]')"
NET="${RUN_ID}-net"
MYSQL_C="${RUN_ID}-mysql"
PG_C="${RUN_ID}-postgres"
VOL_MYSQL="${RUN_ID}-mysql-vol"
VOL_PG="${RUN_ID}-pg-vol"

# Conflict check
for r in "$MYSQL_C" "$PG_C" "$NET" "$VOL_MYSQL" "$VOL_PG"; do
  if docker ps -a --format '{{.Names}}' | grep -qx "$r" \
    || docker network ls --format '{{.Name}}' | grep -qx "$r" \
    || docker volume ls --format '{{.Name}}' | grep -qx "$r"; then
    echo "RESOURCE_CONFLICT name=$r" >&2
    exit 9
  fi
done

cat > "$BASE/compose/docker-compose.yml" <<YAML
name: ${PROJ}
services:
  mysql:
    image: mysql:8.4
    container_name: ${MYSQL_C}
    environment:
      MYSQL_ROOT_PASSWORD: ${ROOT_PASS}
      # No MYSQL_DATABASE / MYSQL_USER — application DB must be created by db:init.
    volumes:
      - ${VOL_MYSQL}:/var/lib/mysql
    networks: [${NET}]
    healthcheck:
      test: ["CMD", "mysqladmin", "ping", "-h", "127.0.0.1", "-uroot", "-p${ROOT_PASS}"]
      interval: 5s
      timeout: 5s
      retries: 30
  postgres:
    image: postgres:16
    container_name: ${PG_C}
    environment:
      POSTGRES_USER: gemvc_admin
      POSTGRES_PASSWORD: ${PG_ADMIN_PASS}
      POSTGRES_DB: postgres
    volumes:
      - ${VOL_PG}:/var/lib/postgresql/data
    networks: [${NET}]
    healthcheck:
      test: ["CMD-SHELL", "pg_isready -U gemvc_admin -d postgres"]
      interval: 5s
      timeout: 5s
      retries: 30
networks:
  ${NET}:
    name: ${NET}
volumes:
  ${VOL_MYSQL}:
    name: ${VOL_MYSQL}
  ${VOL_PG}:
    name: ${VOL_PG}
YAML

ledger "CREATE_COMPOSE project=$PROJ network=$NET volumes=$VOL_MYSQL,$VOL_PG containers=$MYSQL_C,$PG_C"
(cd "$BASE/compose" && docker compose -p "$PROJ" up -d) 2>&1 | redact | tee "$EV/compose-up.log"
ledger "COMPOSE_UP_DONE project=$PROJ"

for i in $(seq 1 60); do
  ms=$(docker inspect -f '{{.State.Health.Status}}' "$MYSQL_C" 2>/dev/null || echo starting)
  ps=$(docker inspect -f '{{.State.Health.Status}}' "$PG_C" 2>/dev/null || echo starting)
  echo "health mysql=$ms postgres=$ps" | tee -a "$EV/health.log"
  [[ "$ms" == healthy && "$ps" == healthy ]] && break
  sleep 3
done
ms=$(docker inspect -f '{{.State.Health.Status}}' "$MYSQL_C" 2>/dev/null || echo missing)
ps=$(docker inspect -f '{{.State.Health.Status}}' "$PG_C" 2>/dev/null || echo missing)
if [[ "$ms" != healthy || "$ps" != healthy ]]; then
  echo "DB_HEALTH_TIMEOUT mysql=$ms postgres=$ps" | tee "$EV/health-fail.txt"
  (cd "$BASE/compose" && docker compose -p "$PROJ" down -v) || true
  exit 8
fi

write_env() {
  local work="$1"
  shift
  local envfile="$work/.env.rq-patch"
  : > "$envfile"
  local kv
  for kv in "$@"; do
    printf '%s\n' "$kv" >> "$envfile"
  done
  docker run --rm --network "$NET" -v "$work:/app" -v "$envfile:/patch.env:ro" php:8.4-cli bash -lc '
    set -e
    cd /app
    php <<'"'"'PHP'"'"'
<?php
$env = file_exists(".env") ? file_get_contents(".env") : "";
foreach (file("/patch.env", FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
  [$k, $v] = array_pad(explode("=", $line, 2), 2, "");
  if ($k === "") continue;
  if (preg_match("/^{$k}=.*/m", $env)) {
    $env = preg_replace("/^{$k}=.*/m", $k . "=\"" . $v . "\"", $env);
  } else {
    $env .= $k . "=\"" . $v . "\"\n";
  }
}
file_put_contents(".env", $env);
echo "env_patched_keys=" . count(file("/patch.env", FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES)) . "\n";
// prove host keys
foreach (["DB_HOST_CLI_DEV","DB_USER","DB_NAME","DB_DRIVER","DB_PORT"] as $k) {
  if (preg_match("/^{$k}=\"?([^\n\"]+)/m", $env, $m)) echo "$k=".$m[1]."\n";
  else echo "$k=MISSING\n";
}
PHP
  '
}

smoke_engine() {
  local engine="$1" # mysql|pgsql
  local work="$BASE/work/db-${engine}"
  rm -rf "$work" && mkdir -p "$work"
  ledger "CREATE_CONSUMER engine=$engine work=$work"

  cat > "$work/composer.json" <<JSON
{
  "name": "tmp/gemvc-rq-${engine}",
  "require": {
    "php": "^8.2",
    "gemvc/library": "5.22.0-dev",
    "gemvc/cli-dev": "2.0.0-dev"
  },
  "minimum-stability": "dev",
  "prefer-stable": true,
  "repositories": [
    {"type":"path","url":"/ro/library","options":{"symlink":false,"versions":{"gemvc/library":"5.22.0-dev"}}},
    {"type":"path","url":"/ro/clidev","options":{"symlink":false,"versions":{"gemvc/cli-dev":"2.0.0-dev"}}}
  ]
}
JSON

  docker run --rm --name "${RUN_ID}-php-${engine}" \
    --network "$NET" \
    -v "$work:/app:rw" \
    -v "$ROOT_LIB:/ro/library:ro" \
    -v "$ROOT_DEV:/ro/clidev:ro" \
    -w /app \
    php:8.4-cli bash -lc '
      set -e
      export DEBIAN_FRONTEND=noninteractive
      apt-get update -qq
      apt-get install -y -qq git unzip curl $PHPIZE_DEPS libsqlite3-dev libpq-dev default-libmysqlclient-dev >/dev/null
      docker-php-ext-install pdo_sqlite pdo_mysql pdo_pgsql bcmath >/dev/null
      curl -sS https://getcomposer.org/installer | php -- --install-dir=/usr/local/bin --filename=composer >/dev/null
      composer update --no-interaction --prefer-dist
      php -r '\''require "vendor/autoload.php";
        echo "library=".Composer\InstalledVersions::getPrettyVersion("gemvc/library")." ref=".Composer\InstalledVersions::getReference("gemvc/library")."\n";
        echo "clidev=".Composer\InstalledVersions::getPrettyVersion("gemvc/cli-dev")." ref=".Composer\InstalledVersions::getReference("gemvc/cli-dev")."\n";
        echo "DbMigrate=".(new ReflectionClass("Gemvc\\CLI\\Commands\\DbMigrate"))->getFileName()."\n";
        echo "DbInit=".(new ReflectionClass("Gemvc\\CLI\\Commands\\DbInit"))->getFileName()."\n";
      '\''
      php vendor/bin/gemvc init --frankenphp --db='"${engine}"' --non-interactive
    ' 2>&1 | redact | tee "$EV/${engine}-bootstrap.log"

  if [[ "$engine" == mysql ]]; then
    # Ensure DB absent so db:init is meaningful; app user created but without DB yet.
    docker exec "$MYSQL_C" mysql -uroot -p"$ROOT_PASS" -e "DROP DATABASE IF EXISTS gemvc_rq_app; CREATE USER IF NOT EXISTS 'gemvc_app'@'%' IDENTIFIED BY '${APP_PASS}'; FLUSH PRIVILEGES;" 2>&1 | redact | tee "$EV/mysql-admin.log"
    # Admin credentials for connectAsRoot (DB_USER/DB_PASSWORD + DB_HOST_CLI_DEV)
    write_env "$work" \
      "DB_DRIVER=mysql" \
      "DB_HOST=${MYSQL_C}" \
      "DB_HOST_CLI_DEV=${MYSQL_C}" \
      "DB_PORT=3306" \
      "DB_NAME=gemvc_rq_app" \
      "DB_USER=root" \
      "DB_PASSWORD=${ROOT_PASS}"
  else
    docker exec -e PGPASSWORD="$PG_ADMIN_PASS" "$PG_C" psql -U gemvc_admin -d postgres -c "DROP DATABASE IF EXISTS gemvc_rq_app;" 2>&1 | redact | tee "$EV/pg-admin.log"
    docker exec -e PGPASSWORD="$PG_ADMIN_PASS" "$PG_C" psql -U gemvc_admin -d postgres -c "DO \$\$ BEGIN CREATE ROLE gemvc_app LOGIN PASSWORD '${PG_APP_PASS}'; EXCEPTION WHEN duplicate_object THEN NULL; END \$\$;" 2>&1 | redact | tee -a "$EV/pg-admin.log"
    write_env "$work" \
      "DB_DRIVER=pgsql" \
      "DB_HOST=${PG_C}" \
      "DB_HOST_CLI_DEV=${PG_C}" \
      "DB_PORT=5432" \
      "DB_NAME=gemvc_rq_app" \
      "DB_USER=gemvc_admin" \
      "DB_PASSWORD=${PG_ADMIN_PASS}"
  fi

  docker run --rm --name "${RUN_ID}-php-${engine}-ops" \
    --network "$NET" \
    -v "$work:/app:rw" \
    -w /app \
    php:8.4-cli bash -lc '
      set -e
      export DEBIAN_FRONTEND=noninteractive
      apt-get update -qq
      apt-get install -y -qq git unzip curl $PHPIZE_DEPS libsqlite3-dev libpq-dev default-libmysqlclient-dev >/dev/null
      docker-php-ext-install pdo_sqlite pdo_mysql pdo_pgsql bcmath >/dev/null
      echo "=== DB:INIT ==="
      php vendor/bin/gemvc db:init; ec_init=$?
      echo "db_init_exit=$ec_init"
      test "$ec_init" -eq 0
      echo "=== MIGRATE ==="
      php vendor/bin/gemvc db:migrate --all; ec_mig=$?
      echo "db_migrate_exit=$ec_mig"
      test "$ec_mig" -eq 0
      echo "=== PDO ADMIN VERIFY ==="
      php <<'"'"'PHP'"'"'
<?php
require "vendor/autoload.php";
$env = file_get_contents(".env");
$get = function(string $k) use ($env): string {
  if (!preg_match("/^{$k}=\"?([^\n\"]+)/m", $env, $m)) throw new RuntimeException("missing $k");
  return $m[1];
};
$driver = $get("DB_DRIVER");
$host = $get("DB_HOST_CLI_DEV");
$port = $get("DB_PORT");
$name = $get("DB_NAME");
$user = $get("DB_USER");
$pass = $get("DB_PASSWORD");
if ($driver === "mysql") {
  $pdo = new PDO("mysql:host={$host};port={$port};dbname={$name}", $user, $pass, [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
  $tables = $pdo->query("SHOW TABLES")->fetchAll(PDO::FETCH_COLUMN);
  $constraints = $pdo->query("SELECT CONSTRAINT_NAME, TABLE_NAME FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA=".$pdo->quote($name)." AND CONSTRAINT_TYPE='\''PRIMARY KEY'\''")->fetchAll(PDO::FETCH_ASSOC);
} else {
  $pdo = new PDO("pgsql:host={$host};port={$port};dbname={$name}", $user, $pass, [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
  $tables = $pdo->query("SELECT tablename FROM pg_tables WHERE schemaname='\''public'\''")->fetchAll(PDO::FETCH_COLUMN);
  $constraints = $pdo->query("SELECT conname, conrelid::regclass::text AS table_name FROM pg_constraint WHERE contype='\''p'\''")->fetchAll(PDO::FETCH_ASSOC);
}
echo "tables=".json_encode($tables)."\n";
echo "pk_constraints=".json_encode($constraints)."\n";
if (count($tables) < 1) { fwrite(STDERR, "NO_TABLES\n"); exit(2); }
echo "PDO_VERIFY_OK\n";
PHP
    ' 2>&1 | redact | tee "$EV/${engine}-ops.log"
  ops_ec=${PIPESTATUS[0]}
  echo "ops_docker_exit=$ops_ec" | tee -a "$EV/${engine}-ops.log"
  test "$ops_ec" -eq 0
  rg -q 'PDO_VERIFY_OK' "$EV/${engine}-ops.log"

  # Grant app user + verify distinct app credentials
  if [[ "$engine" == mysql ]]; then
    docker exec "$MYSQL_C" mysql -uroot -p"$ROOT_PASS" -e "GRANT ALL ON gemvc_rq_app.* TO 'gemvc_app'@'%'; FLUSH PRIVILEGES;" 2>&1 | redact | tee -a "$EV/mysql-admin.log"
    write_env "$work" "DB_USER=gemvc_app" "DB_PASSWORD=${APP_PASS}"
  else
    docker exec -e PGPASSWORD="$PG_ADMIN_PASS" "$PG_C" psql -U gemvc_admin -d postgres -c "GRANT ALL PRIVILEGES ON DATABASE gemvc_rq_app TO gemvc_app;" 2>&1 | redact | tee -a "$EV/pg-admin.log"
    docker exec -e PGPASSWORD="$PG_ADMIN_PASS" "$PG_C" psql -U gemvc_admin -d gemvc_rq_app -c "GRANT ALL ON SCHEMA public TO gemvc_app; GRANT ALL ON ALL TABLES IN SCHEMA public TO gemvc_app;" 2>&1 | redact | tee -a "$EV/pg-admin.log"
    write_env "$work" "DB_USER=gemvc_app" "DB_PASSWORD=${PG_APP_PASS}"
  fi

  docker run --rm --network "$NET" -v "$work:/app" php:8.4-cli bash -lc '
    set -e
    apt-get update -qq >/dev/null
    apt-get install -y -qq $PHPIZE_DEPS default-libmysqlclient-dev libpq-dev >/dev/null
    docker-php-ext-install pdo_mysql pdo_pgsql >/dev/null
    cd /app
    php <<'"'"'PHP'"'"'
<?php
$env=file_get_contents(".env");
$get=function($k)use($env){if(!preg_match("/^{$k}=\"?([^\n\"]+)/m",$env,$m)) throw new RuntimeException($k); return $m[1];};
$d=$get("DB_DRIVER"); $h=$get("DB_HOST_CLI_DEV"); $p=$get("DB_PORT"); $n=$get("DB_NAME"); $u=$get("DB_USER"); $pw=$get("DB_PASSWORD");
if($u==="root"||$u==="gemvc_admin"){fwrite(STDERR,"APP_USER_NOT_SWITCHED\n"); exit(3);}
$pdo=$d==="mysql"
  ? new PDO("mysql:host=$h;port=$p;dbname=$n",$u,$pw,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION])
  : new PDO("pgsql:host=$h;port=$p;dbname=$n",$u,$pw,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$tables=$d==="mysql"?$pdo->query("SHOW TABLES")->fetchAll(PDO::FETCH_COLUMN):$pdo->query("SELECT tablename FROM pg_tables WHERE schemaname='\''public'\''")->fetchAll(PDO::FETCH_COLUMN);
echo "app_user=".$u." app_tables=".json_encode($tables)."\nAPP_USER_OK\n";
PHP
  ' 2>&1 | redact | tee "$EV/${engine}-appuser.log"

  # Nested SetAdmin fail then success (non-interactive harness; SetAdmin has no CLI flags)
  if [[ "$engine" == mysql ]]; then
    write_env "$work" "DB_USER=root" "DB_PASSWORD=${ROOT_PASS}"
  else
    write_env "$work" "DB_USER=gemvc_admin" "DB_PASSWORD=${PG_ADMIN_PASS}"
  fi

  docker run --rm --network "$NET" -v "$work:/app" php:8.4-cli bash -lc '
    set -e
    export DEBIAN_FRONTEND=noninteractive
    apt-get update -qq >/dev/null
    apt-get install -y -qq $PHPIZE_DEPS default-libmysqlclient-dev libpq-dev >/dev/null
    docker-php-ext-install pdo_mysql pdo_pgsql >/dev/null
    cd /app
    echo "=== SETADMIN FAIL (broken DB_HOST_CLI_DEV) ==="
    cp .env .env.bak
    php -r '\''$e=file_get_contents(".env"); $e=preg_replace("/^DB_HOST_CLI_DEV=.*/m","DB_HOST_CLI_DEV=\"203.0.113.1\"",$e); file_put_contents(".env",$e);'\''
    set +e
    php <<'"'"'PHP'"'"'
<?php
require "vendor/autoload.php";
final class RqSetAdminFail extends Gemvc\CLI\Commands\SetAdmin {
  protected function promptAdminDetails(): ?array {
    return ["name"=>"FailAdmin","email"=>"fail-rq@example.com","password"=>"TestPass123!"];
  }
}
$ok = (new RqSetAdminFail())->execute();
echo "setadmin_fail_execute=".($ok?"1":"0")."\n";
exit($ok ? 0 : 1);
PHP
    ec=$?
    set -e
    echo "setadmin_fail_exit=$ec"
    mv .env.bak .env
    php <<'"'"'PHP'"'"'
<?php
$env=file_get_contents(".env");
$get=function($k)use($env){preg_match("/^{$k}=\"?([^\n\"]+)/m",$env,$m);return $m[1]??"";};
$d=$get("DB_DRIVER");
$pdo=$d==="mysql"
  ? new PDO("mysql:host=".$get("DB_HOST_CLI_DEV").";port=".$get("DB_PORT").";dbname=".$get("DB_NAME"),$get("DB_USER"),$get("DB_PASSWORD"),[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION])
  : new PDO("pgsql:host=".$get("DB_HOST_CLI_DEV").";port=".$get("DB_PORT").";dbname=".$get("DB_NAME"),$get("DB_USER"),$get("DB_PASSWORD"),[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$tables=$d==="mysql"?$pdo->query("SHOW TABLES")->fetchAll(PDO::FETCH_COLUMN):$pdo->query("SELECT tablename FROM pg_tables WHERE schemaname='\''public'\''")->fetchAll(PDO::FETCH_COLUMN);
foreach(["users","user"] as $tb){
  if(in_array($tb,$tables,true)){
    $n=(int)$pdo->query("SELECT COUNT(*) FROM {$tb}")->fetchColumn();
    echo "user_rows_after_fail=$n table=$tb\n";
    if($n>0){fwrite(STDERR,"ADMIN_CREATED_AFTER_FAIL\n"); exit(4);}
    echo "NO_ADMIN_AFTER_FAIL=1\n";
    exit(0);
  }
}
echo "user_table_absent_or_empty_ok=1\n";
PHP
    echo "=== SETADMIN SUCCESS ==="
    php <<'"'"'PHP'"'"'
<?php
require "vendor/autoload.php";
final class RqSetAdminOk extends Gemvc\CLI\Commands\SetAdmin {
  protected function promptAdminDetails(): ?array {
    return ["name"=>"AdminRQ","email"=>"admin-rq@example.com","password"=>"TestPass123!"];
  }
}
$ok = (new RqSetAdminOk())->execute();
echo "setadmin_ok_execute=".($ok?"1":"0")."\n";
if(!$ok) exit(1);
$env=file_get_contents(".env");
$get=function($k)use($env){preg_match("/^{$k}=\"?([^\n\"]+)/m",$env,$m);return $m[1]??"";};
$d=$get("DB_DRIVER");
$pdo=$d==="mysql"
  ? new PDO("mysql:host=".$get("DB_HOST_CLI_DEV").";port=".$get("DB_PORT").";dbname=".$get("DB_NAME"),$get("DB_USER"),$get("DB_PASSWORD"),[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION])
  : new PDO("pgsql:host=".$get("DB_HOST_CLI_DEV").";port=".$get("DB_PORT").";dbname=".$get("DB_NAME"),$get("DB_USER"),$get("DB_PASSWORD"),[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$n=(int)$pdo->query("SELECT COUNT(*) FROM users")->fetchColumn();
echo "user_rows_after_ok=$n\n";
if($n<1){fwrite(STDERR,"NO_ADMIN_AFTER_OK\n"); exit(5);}
echo "SETADMIN_OK\n";
PHP
  ' 2>&1 | redact | tee "$EV/${engine}-setadmin.log"
  sa_ec=${PIPESTATUS[0]}
  echo "setadmin_docker_exit=$sa_ec" | tee -a "$EV/${engine}-setadmin.log"
  test "$sa_ec" -eq 0
  rg -q 'SETADMIN_OK' "$EV/${engine}-setadmin.log"
  rg -q 'NO_ADMIN_AFTER_FAIL|user_table_absent_or_empty_ok|user_rows_after_fail=0' "$EV/${engine}-setadmin.log"

  echo "${engine}_SMOKE_SECTION_DONE" | tee -a "$EV/${engine}-ops.log"
}

set +e
smoke_engine mysql
mysql_ec=$?
smoke_engine pgsql
pg_ec=$?
set -e

# Cleanup owned resources only
(cd "$BASE/compose" && docker compose -p "$PROJ" down -v) 2>&1 | tee "$EV/compose-down.log" || true
ledger "DESTROY_COMPOSE project=$PROJ volumes=$VOL_MYSQL,$VOL_PG"

echo "mysql_exit=$mysql_ec pg_exit=$pg_ec" | tee "$EV/db.status"
if [[ "$mysql_ec" -eq 0 && "$pg_ec" -eq 0 ]]; then
  echo "DB_LIVE_PASS" | tee "$EV/db.result"
  exit 0
fi
echo "DB_LIVE_FAIL" | tee "$EV/db.result"
exit 1
