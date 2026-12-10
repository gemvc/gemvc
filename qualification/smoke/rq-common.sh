#!/usr/bin/env bash
# Shared helpers for GEMVC release qualification smoke scripts.
# shellcheck disable=SC2034
set -euo pipefail

rq_require_hex() {
  local name="$1" value="$2"
  if [[ ! "$value" =~ ^[0-9a-fA-F]{40}$ ]]; then
    echo "INVALID_${name}=${value}" >&2
    return 1
  fi
}

rq_resolve_roots() {
  : "${GITHUB_WORKSPACE:?GITHUB_WORKSPACE required}"
  INFRA_ROOT="${INFRA_ROOT:-${GITHUB_WORKSPACE}/infra}"
  LIBRARY_ROOT="${LIBRARY_ROOT:-${GITHUB_WORKSPACE}/library}"
  # path-clidev avoids ../cli-dev sibling discovery that enables monorepo-only PHPUnit gates
  CLIDEV_ROOT="${CLIDEV_ROOT:-${GITHUB_WORKSPACE}/path-clidev}"
  RUN_ID="${RQ_RUN_ID:-${GITHUB_RUN_ID:-local}-$(date +%s)}"
  WORK_ROOT="${RUNNER_TEMP:-/tmp}/gemvc-rq-${RUN_ID}"
  mkdir -p "$WORK_ROOT"
  export INFRA_ROOT LIBRARY_ROOT CLIDEV_ROOT RUN_ID WORK_ROOT
}

rq_path_composer_project() {
  local dest="$1"
  mkdir -p "$dest"
  cat > "${dest}/composer.json" <<JSON
{
  "name": "tmp/rq-${RUN_ID}",
  "require": {
    "php": "^8.2",
    "gemvc/library": "5.22.0-dev",
    "gemvc/cli-dev": "2.0.0-dev"
  },
  "minimum-stability": "dev",
  "prefer-stable": true,
  "repositories": [
    {"type":"path","url":"${LIBRARY_ROOT}","options":{"symlink":false,"versions":{"gemvc/library":"5.22.0-dev"}}},
    {"type":"path","url":"${CLIDEV_ROOT}","options":{"symlink":false,"versions":{"gemvc/cli-dev":"2.0.0-dev"}}}
  ]
}
JSON
}

rq_http_code() {
  local url="$1"
  curl -sS -o /tmp/rq-http-body.$$ -w '%{http_code}' --max-time 5 "$url" || echo "000"
}

rq_poll_ready() {
  local url="$1" expect_code="${2:-200}" attempts="${3:-30}" sleep_s="${4:-1}"
  local i code
  for ((i=1; i<=attempts; i++)); do
    code="$(rq_http_code "$url")"
    echo "ready_poll attempt=${i} code=${code} url=${url}"
    if [[ "$code" == "$expect_code" ]]; then
      return 0
    fi
    if [[ "$code" == "000" ]]; then
      sleep "$sleep_s"
      continue
    fi
    sleep "$sleep_s"
  done
  echo "READY_TIMEOUT url=${url} last_code=${code:-none}" >&2
  return 1
}

rq_assert_public_ok() {
  # F-140: mandatory public success is HTTP 200 with a non-fatal body.
  # HTTP 200 + PHP Fatal/TypeError HTML is a false success (observed on Apache/Franken classic).
  local url="$1" needle="${2:-}"
  local code body
  code="$(rq_http_code "$url")"
  body="$(cat /tmp/rq-http-body.$$ 2>/dev/null || true)"
  echo "public_http_code=${code}"
  if [[ "$code" == "000" ]]; then
    echo "PUBLIC_CONNECTION_FAILURE" >&2
    return 1
  fi
  if [[ "$code" != "200" ]]; then
    echo "PUBLIC_UNEXPECTED_CODE=${code}" >&2
    echo "PUBLIC_BODY_HEAD=$(printf '%s' "$body" | head -c 240)" >&2
    return 1
  fi
  if grep -Eiq 'Fatal error|Uncaught TypeError|Cannot assign string to property' <<<"$body"; then
    echo "PUBLIC_BODY_CONTAINS_PHP_FATAL" >&2
    echo "PUBLIC_BODY_HEAD=$(printf '%s' "$body" | head -c 240)" >&2
    return 1
  fi
  if grep -Eiq '"response_code"\s*:\s*500' <<<"$body"; then
    echo "PUBLIC_JSON_RESPONSE_CODE_500" >&2
    echo "PUBLIC_BODY_HEAD=$(printf '%s' "$body" | head -c 240)" >&2
    return 1
  fi
  if [[ -n "$needle" ]] && ! grep -Fq "$needle" <<<"$body"; then
    echo "PUBLIC_MISSING_NEEDLE=${needle}" >&2
    return 1
  fi
  echo "PUBLIC_OK=1"
}

rq_require_docker_running() {
  # F-141: container must be in running state before HTTP polls count.
  local name="$1" attempts="${2:-30}" sleep_s="${3:-1}"
  local i st
  for ((i=1; i<=attempts; i++)); do
    st="$(docker inspect -f '{{.State.Running}}' "$name" 2>/dev/null || echo false)"
    echo "container_running_poll name=${name} attempt=${i} running=${st}"
    if [[ "$st" == "true" ]]; then
      return 0
    fi
    sleep "$sleep_s"
  done
  echo "CONTAINER_NOT_RUNNING name=${name}" >&2
  return 1
}

rq_require_compose_service_running() {
  # F-139: at least one service must be running for the compose project.
  local project="$1"
  local lines
  lines="$(docker compose -p "$project" ps --status running --format json 2>/dev/null | wc -l | tr -d ' ')"
  echo "compose_running_lines=${lines}"
  if [[ "${lines}" -lt 1 ]]; then
    echo "COMPOSE_NO_RUNNING_SERVICES project=${project}" >&2
    docker compose -p "$project" ps || true
    return 1
  fi
}

rq_assert_denied() {
  local url="$1" secret_needle="${2:-}"
  local code body
  code="$(rq_http_code "$url")"
  body="$(cat /tmp/rq-http-body.$$ 2>/dev/null || true)"
  echo "deny_http_code=${code} url=${url}"
  if [[ "$code" == "000" ]]; then
    echo "DENY_CONNECTION_FAILURE_NOT_SUCCESS" >&2
    return 1
  fi
  if [[ "$code" != "403" && "$code" != "404" && "$code" != "401" ]]; then
    echo "DENY_UNEXPECTED_CODE=${code}" >&2
    return 1
  fi
  if [[ -n "$secret_needle" ]] && grep -Fq "$secret_needle" <<<"$body"; then
    echo "DENY_CONTENT_LEAK" >&2
    return 1
  fi
  echo "DENY_OK=1"
}

rq_cleanup_compose() {
  local project="$1"
  docker compose -p "$project" down --remove-orphans >/dev/null 2>&1 || true
}
