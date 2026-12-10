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
  CLIDEV_ROOT="${CLIDEV_ROOT:-${GITHUB_WORKSPACE}/cli-dev}"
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
  local url="$1" needle="${2:-}"
  local code body
  code="$(rq_http_code "$url")"
  body="$(cat /tmp/rq-http-body.$$ 2>/dev/null || true)"
  echo "public_http_code=${code}"
  if [[ "$code" == "000" ]]; then
    echo "PUBLIC_CONNECTION_FAILURE" >&2
    return 1
  fi
  if [[ "$code" != "200" && "$code" != "301" && "$code" != "302" ]]; then
    echo "PUBLIC_UNEXPECTED_CODE=${code}" >&2
    return 1
  fi
  if [[ -n "$needle" ]] && ! grep -Fq "$needle" <<<"$body"; then
    echo "PUBLIC_MISSING_NEEDLE=${needle}" >&2
    return 1
  fi
  echo "PUBLIC_OK=1"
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
