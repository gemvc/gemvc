#!/usr/bin/env bash
# F-136: MySQL + PostgreSQL live assertions with unique owned DB names (no invalidating pre-create).
set -euo pipefail
SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
# shellcheck source=rq-common.sh
source "${SCRIPT_DIR}/rq-common.sh"
rq_resolve_roots

MYSQL_HOST="${MYSQL_HOST:-127.0.0.1}"
MYSQL_PORT="${MYSQL_PORT:-13306}"
PG_HOST="${PG_HOST:-127.0.0.1}"
PG_PORT="${PG_PORT:-15432}"
: "${MYSQL_ROOT_PASSWORD:?}"
: "${MYSQL_APP_PASSWORD:?}"
: "${PG_ADMIN_PASSWORD:?}"
: "${PG_APP_PASSWORD:?}"

DB_SUFFIX="$(echo "${RUN_ID}" | tr -cd 'a-zA-Z0-9' | cut -c1-12)"
MYSQL_DB="gemvc_rq_${DB_SUFFIX}"
PG_DB="gemvc_rq_${DB_SUFFIX}"
MYSQL_APP_USER="gemvc_u_${DB_SUFFIX}"
PG_APP_USER="gemvc_u_${DB_SUFFIX}"

smoke() {
  local engine="$1"
  local work="${WORK_ROOT}/db-${engine}"
  local db_name user_name
  rm -rf "$work" && mkdir -p "$work" && cd "$work"
  rq_path_composer_project "$work"
  composer update --no-interaction --prefer-dist
  php "${SCRIPT_DIR}/verify-clidev-origin.php" "$work" "$CLIDEV_ROOT"
  php vendor/bin/gemvc init --frankenphp --db="$engine" --non-interactive

  if [[ "$engine" == mysql ]]; then
    db_name="$MYSQL_DB"
    user_name="$MYSQL_APP_USER"
    # Create app user only — do NOT create target database (db:init must create it).
    mysql --host="$MYSQL_HOST" --port="$MYSQL_PORT" -uroot -p"$MYSQL_ROOT_PASSWORD" -e \
      "CREATE USER IF NOT EXISTS '${user_name}'@'%' IDENTIFIED BY '${MYSQL_APP_PASSWORD}'; FLUSH PRIVILEGES;"
    php -r '
      $e=file_get_contents(".env");
      $map=[
        "DB_DRIVER"=>"mysql","DB_HOST"=>getenv("MYSQL_HOST"),"DB_HOST_CLI_DEV"=>getenv("MYSQL_HOST"),
        "DB_PORT"=>getenv("MYSQL_PORT"),"DB_NAME"=>getenv("MYSQL_DB"),
        "DB_USER"=>"root","DB_PASSWORD"=>getenv("MYSQL_ROOT_PASSWORD")
      ];
      foreach ($map as $k=>$v) {
        $e = preg_match("/^{$k}=.*/m",$e) ? preg_replace("/^{$k}=.*/m","{$k}=\"{$v}\"",$e) : $e."{$k}=\"{$v}\"\n";
      }
      file_put_contents(".env",$e);
    '
  else
    db_name="$PG_DB"
    user_name="$PG_APP_USER"
    PGPASSWORD="$PG_ADMIN_PASSWORD" psql -h "$PG_HOST" -p "$PG_PORT" -U gemvc_admin -d postgres -c \
      "DO \$\$ BEGIN CREATE ROLE ${user_name} LOGIN PASSWORD '${PG_APP_PASSWORD}'; EXCEPTION WHEN duplicate_object THEN NULL; END \$\$;"
    php -r '
      $e=file_get_contents(".env");
      $map=[
        "DB_DRIVER"=>"pgsql","DB_HOST"=>getenv("PG_HOST"),"DB_HOST_CLI_DEV"=>getenv("PG_HOST"),
        "DB_PORT"=>getenv("PG_PORT"),"DB_NAME"=>getenv("PG_DB"),
        "DB_USER"=>"gemvc_admin","DB_PASSWORD"=>getenv("PG_ADMIN_PASSWORD")
      ];
      foreach ($map as $k=>$v) {
        $e = preg_match("/^{$k}=.*/m",$e) ? preg_replace("/^{$k}=.*/m","{$k}=\"{$v}\"",$e) : $e."{$k}=\"{$v}\"\n";
      }
      file_put_contents(".env",$e);
    '
  fi

  export MYSQL_HOST MYSQL_PORT MYSQL_DB PG_HOST PG_PORT PG_DB
  php vendor/bin/gemvc db:init
  php vendor/bin/gemvc db:migrate --all

  # Schema assertions from production UserTable defineSchema: PK id, unique email
  php <<'PHP'
<?php
$env = file_get_contents(".env");
$get = static function (string $k) use ($env): string {
    return preg_match("/^{$k}=\"?([^\n\"]+)/m", $env, $m) ? ($m[1] ?? '') : '';
};
$d = $get('DB_DRIVER');
$pdo = $d === 'mysql'
    ? new PDO(
        'mysql:host=' . $get('DB_HOST_CLI_DEV') . ';port=' . $get('DB_PORT') . ';dbname=' . $get('DB_NAME'),
        $get('DB_USER'),
        $get('DB_PASSWORD'),
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
    )
    : new PDO(
        'pgsql:host=' . $get('DB_HOST_CLI_DEV') . ';port=' . $get('DB_PORT') . ';dbname=' . $get('DB_NAME'),
        $get('DB_USER'),
        $get('DB_PASSWORD'),
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
    );
$tables = $pdo->query(
    $d === 'mysql' ? 'SHOW TABLES' : "SELECT tablename FROM pg_tables WHERE schemaname='public'"
)->fetchAll(PDO::FETCH_COLUMN);
echo 'tables=' . json_encode(array_values($tables)) . "\n";
if (!in_array('users', $tables, true)) {
    fwrite(STDERR, "MISSING_USERS_TABLE\n");
    exit(20);
}
if ($d === 'mysql') {
    $pk = $pdo->query("SHOW INDEX FROM users WHERE Key_name='PRIMARY'")->fetchAll(PDO::FETCH_ASSOC);
    if (!$pk) {
        fwrite(STDERR, "MISSING_PK\n");
        exit(21);
    }
    $uq = $pdo->query("SHOW INDEX FROM users WHERE Non_unique=0 AND Column_name='email'")->fetchAll(PDO::FETCH_ASSOC);
    if (!$uq) {
        fwrite(STDERR, "MISSING_UNIQUE_EMAIL\n");
        exit(22);
    }
    echo "mysql_pk_unique_ok=1\n";
} else {
    $pk = $pdo->query(
        "SELECT 1 FROM information_schema.table_constraints WHERE table_name='users' AND constraint_type='PRIMARY KEY'"
    )->fetchColumn();
    if (!$pk) {
        fwrite(STDERR, "MISSING_PK\n");
        exit(21);
    }
    $uq = $pdo->query(
        "SELECT 1 FROM information_schema.table_constraints WHERE table_name='users' AND constraint_type='UNIQUE'"
    )->fetchColumn();
    if (!$uq) {
        fwrite(STDERR, "MISSING_UNIQUE\n");
        exit(22);
    }
    echo "pgsql_pk_unique_ok=1\n";
}
PHP

  # Failed SetAdmin (closed port) — non-zero, no admin row
  cp .env .env.bak
  php -r '$e=file_get_contents(".env"); $e=preg_replace("/^DB_HOST_CLI_DEV=.*/m","DB_HOST_CLI_DEV=\"127.0.0.1\"",$e); $e=preg_replace("/^DB_PORT=.*/m","DB_PORT=\"1\"",$e); file_put_contents(".env",$e);'
  set +e
  php <<'PHP'
<?php
require "vendor/autoload.php";
final class RqFail extends Gemvc\CLI\Commands\SetAdmin {
  protected function promptAdminDetails(): ?array {
    return ["name"=>"FailAdmin","email"=>"fail@example.com","password"=>"TestPass123!"];
  }
}
exit((new RqFail())->execute() ? 0 : 1);
PHP
  fail_ec=$?
  set -e
  echo "setadmin_fail_exit=$fail_ec"
  test "$fail_ec" -ne 0
  mv .env.bak .env
  php <<'PHP'
<?php
$env=file_get_contents(".env");
$get=function($k)use($env){preg_match("/^{$k}=\"?([^\n\"]+)/m",$env,$m);return $m[1]??"";};
$d=$get("DB_DRIVER");
$pdo=$d==="mysql"
  ? new PDO("mysql:host=".$get("DB_HOST_CLI_DEV").";port=".$get("DB_PORT").";dbname=".$get("DB_NAME"),$get("DB_USER"),$get("DB_PASSWORD"),[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION])
  : new PDO("pgsql:host=".$get("DB_HOST_CLI_DEV").";port=".$get("DB_PORT").";dbname=".$get("DB_NAME"),$get("DB_USER"),$get("DB_PASSWORD"),[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$n=(int)$pdo->query("SELECT COUNT(*) FROM users")->fetchColumn();
echo "user_rows_after_fail=$n\n";
if ($n>0) { fwrite(STDERR,"ADMIN_CREATED_AFTER_FAIL\n"); exit(4); }
echo "NO_ADMIN_AFTER_FAIL=1\n";
PHP

  php <<'PHP'
<?php
require "vendor/autoload.php";
final class RqOk extends Gemvc\CLI\Commands\SetAdmin {
  protected function promptAdminDetails(): ?array {
    return ["name"=>"AdminRQ","email"=>"admin-rq@example.com","password"=>"TestPass123!"];
  }
}
if (!(new RqOk())->execute()) exit(1);
$env=file_get_contents(".env");
$get=function($k)use($env){preg_match("/^{$k}=\"?([^\n\"]+)/m",$env,$m);return $m[1]??"";};
$d=$get("DB_DRIVER");
$pdo=$d==="mysql"
  ? new PDO("mysql:host=".$get("DB_HOST_CLI_DEV").";port=".$get("DB_PORT").";dbname=".$get("DB_NAME"),$get("DB_USER"),$get("DB_PASSWORD"),[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION])
  : new PDO("pgsql:host=".$get("DB_HOST_CLI_DEV").";port=".$get("DB_PORT").";dbname=".$get("DB_NAME"),$get("DB_USER"),$get("DB_PASSWORD"),[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$row=$pdo->query("SELECT email,name FROM users WHERE email='admin-rq@example.com'")->fetch(PDO::FETCH_ASSOC);
if (!$row) { fwrite(STDERR,"NO_ADMIN_AFTER_OK\n"); exit(5); }
echo "SETADMIN_OK email=".$row["email"]."\n";
PHP

  if [[ "$engine" == mysql ]]; then
    mysql --host="$MYSQL_HOST" --port="$MYSQL_PORT" -uroot -p"$MYSQL_ROOT_PASSWORD" -e \
      "GRANT SELECT,INSERT,UPDATE,DELETE ON ${db_name}.* TO '${user_name}'@'%'; FLUSH PRIVILEGES;"
    export MYSQL_APP_USER="$user_name"
    php -r '
      $e=file_get_contents(".env");
      $e=preg_replace("/^DB_USER=.*/m","DB_USER=\"".getenv("MYSQL_APP_USER")."\"",$e);
      $e=preg_replace("/^DB_PASSWORD=.*/m","DB_PASSWORD=\"".getenv("MYSQL_APP_PASSWORD")."\"",$e);
      file_put_contents(".env",$e);
    '
  else
    PGPASSWORD="$PG_ADMIN_PASSWORD" psql -h "$PG_HOST" -p "$PG_PORT" -U gemvc_admin -d "$db_name" -c \
      "GRANT USAGE ON SCHEMA public TO ${user_name}; GRANT SELECT,INSERT,UPDATE,DELETE ON ALL TABLES IN SCHEMA public TO ${user_name};"
    export PG_APP_USER="$user_name"
    php -r '
      $e=file_get_contents(".env");
      $e=preg_replace("/^DB_USER=.*/m","DB_USER=\"".getenv("PG_APP_USER")."\"",$e);
      $e=preg_replace("/^DB_PASSWORD=.*/m","DB_PASSWORD=\"".getenv("PG_APP_PASSWORD")."\"",$e);
      file_put_contents(".env",$e);
    '
  fi

  php <<'PHP'
<?php
$env=file_get_contents(".env");
$get=function($k)use($env){preg_match("/^{$k}=\"?([^\n\"]+)/m",$env,$m);return $m[1]??"";};
if (in_array($get("DB_USER"),["root","gemvc_admin"],true)) { fwrite(STDERR,"APP_USER_NOT_SWITCHED\n"); exit(3); }
$d=$get("DB_DRIVER");
$pdo=$d==="mysql"
  ? new PDO("mysql:host=".$get("DB_HOST_CLI_DEV").";port=".$get("DB_PORT").";dbname=".$get("DB_NAME"),$get("DB_USER"),$get("DB_PASSWORD"),[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION])
  : new PDO("pgsql:host=".$get("DB_HOST_CLI_DEV").";port=".$get("DB_PORT").";dbname=".$get("DB_NAME"),$get("DB_USER"),$get("DB_PASSWORD"),[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$n=(int)$pdo->query("SELECT COUNT(*) FROM users")->fetchColumn();
echo "APP_USER_SELECT_OK n={$n} user=".$get("DB_USER")."\n";
# Privilege boundary: DROP TABLE should fail for app user
try {
  $pdo->exec("DROP TABLE users");
  fwrite(STDERR,"APP_USER_DROP_SHOULD_FAIL\n");
  exit(6);
} catch (Throwable $e) {
  echo "APP_USER_DROP_DENIED=1\n";
}
PHP
  echo "${engine}_DB_SMOKE_PASS"
}

export MYSQL_HOST MYSQL_PORT MYSQL_DB MYSQL_APP_USER MYSQL_APP_PASSWORD
export PG_HOST PG_PORT PG_DB PG_APP_USER PG_APP_PASSWORD
smoke mysql
smoke pgsql
echo DB_SERVICES_VERDICT=PASS
