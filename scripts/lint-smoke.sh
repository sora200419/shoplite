#!/usr/bin/env bash
# Fails if a smoke script writes a status-code file (*.code) any other way than
# `echo "$code" >file`. `curl -w '%{http_code}'` prints no newline, so codes written straight from
# curl run together into one line and every count comes out wrong (FAILURES.md F-008, recurred).
#
#   scripts/lint-smoke.sh              checks scripts/smoke-*.sh
#   scripts/lint-smoke.sh FILE...      checks the given files
set -uo pipefail
cd "$(dirname "$0")/.." || exit 9
[ $# -eq 0 ] && set -- scripts/smoke-*.sh

found=$(grep -nHE '>[[:space:]]*"?\$work/[^[:space:]]*\.code' "$@" | grep -vE '^[^:]+:[0-9]+:[[:space:]]*echo "\$code" >')
if [ -n "$found" ]; then
  echo "FAIL  status codes written without echo \"\$code\" >file (F-008):"
  echo "$found"
  exit 1
fi
echo "PASS  every status-code file in $# script(s) is written with echo \"\$code\" >file"
