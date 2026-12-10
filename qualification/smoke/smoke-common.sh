#!/usr/bin/env bash
set -euo pipefail
: "${RUN_ID:?}" "${BASE:?}"

redact() {
  sed -E \
    -e 's/(PASSWORD|PASS|SECRET|TOKEN|MYSQL_PWD|PGPASSWORD)=[^[:space:]]+/\1=***REDACTED***/gI' \
    -e 's/([Pp]assword["'\'']?\s*[:=]\s*)[^[:space:],}]+/\1***REDACTED***/g'
}

ledger() {
  echo "$(date -u +%Y-%m-%dT%H:%M:%SZ) $*" | tee -a "$BASE/evidence/resource-ledger.txt"
}

gen_secret() { openssl rand -hex 16; }
