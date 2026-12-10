#!/usr/bin/env bash
# Verify checked-out candidate SHAs and tree identities before qualification installs.
set -euo pipefail
label="${1:?label}"
path="${2:?path}"
expect_commit="${3:?expect_commit}"
expect_tree="${4:?expect_tree}"

cd "$path"
actual_commit="$(git rev-parse HEAD)"
actual_tree="$(git rev-parse 'HEAD^{tree}')"
echo "${label}_commit=${actual_commit}"
echo "${label}_tree=${actual_tree}"
test "$actual_commit" = "$expect_commit"
test "$actual_tree" = "$expect_tree"
echo "${label}_checkout_ok=1"
