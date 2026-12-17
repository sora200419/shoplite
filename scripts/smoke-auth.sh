#!/usr/bin/env bash
# Auth checks against the real running stack (Nginx + PHP-FPM + MySQL + Redis). They cover what
# the Pest tests cannot: Laravel skips the CSRF check in tests, and the tests' rate limiter uses
# an in-memory array cache instead of Redis.
#
#   scripts/smoke-auth.sh                                   API at http://localhost:${API_PORT:-8080}
#   API_BASE=http://localhost:18001 scripts/smoke-auth.sh   another port (scripts/ci-replay.sh)
#
# Needs: the stack up and migrated, curl, and docker compose (to read the app's cache store).
# Every run uses new random emails, so it can run any number of times on the dev database.
# It leaves a few throwaway customer accounts (flow-*, race-*) with the password below; they are
# for local and CI stacks only and must never be promoted with shoplite:make-admin.
# Exits 0 only if every check passes.
set -uo pipefail

api=${API_BASE:-http://localhost:${API_PORT:-8080}}
origin=${SPA_ORIGIN:-http://localhost:5173}
repo=$(cd "$(dirname "$0")/.." && pwd)
password='Smoke-test-2026' # only for the throwaway accounts this script creates
run="$(date +%s)-$$-$RANDOM"
work=$(mktemp -d)
trap 'rm -rf "$work"' EXIT
fail=0

ok() { echo "PASS  $*"; }
bad() {
  echo "FAIL  $*"
  fail=1
}

# xsrf JAR: the XSRF-TOKEN cookie in a curl cookie jar, URL-decoded (empty if none).
xsrf() {
  local v
  v=$(awk '$6 == "XSRF-TOKEN" { v = $7 } END { print v }' "$1" 2>/dev/null)
  printf '%b' "${v//%/\\x}"
}

# csrf JAR: starts a session in JAR and gets its XSRF-TOKEN cookie, like the SPA does first.
csrf() {
  curl -sS --max-time 10 -o /dev/null -c "$1" -b "$1" \
    -H "Origin: $origin" -H 'Accept: application/json' "$api/sanctum/csrf-cookie"
}

# call JAR METHOD PATH [JSON]: a request from the SPA origin carrying the jar's CSRF token.
# Prints the status code (000 if no answer). Body and headers go to $BODY and $HEADERS.
call() {
  local jar=$1 method=$2 path=$3 data=${4:-} token
  token=$(xsrf "$jar")
  local args=(-sS --max-time 15 -o "${BODY:-$work/body}" -D "${HEADERS:-$work/headers}" -w '%{http_code}'
    -c "$jar" -b "$jar" -X "$method" -H "Origin: $origin" -H 'Accept: application/json')
  [ -n "$token" ] && args+=(-H "X-XSRF-TOKEN: $token")
  [ -n "$data" ] && args+=(-H 'Content-Type: application/json' --data "$data")
  curl "${args[@]}" "$api$path"
}

registration() {
  printf '{"name":"Smoke Test","email":"%s","password":"%s","password_confirmation":"%s"}' "$1" "$password" "$password"
}
credentials() { printf '{"email":"%s","password":"%s"}' "$1" "$2"; }
body_has() { grep -q -- "$1" "${BODY:-$work/body}"; }

echo "smoke-auth against $api (Origin $origin)"
curl -fsS --max-time 10 -o /dev/null "$api/up" || {
  echo "FAIL  API not reachable at $api/up"
  exit 2
}

# 1. Without the SPA origin there is no session, so login refuses instead of failing.
code=$(curl -sS --max-time 10 -o "$work/body" -w '%{http_code}' -X POST \
  -H 'Accept: application/json' -H 'Content-Type: application/json' \
  --data "$(credentials "nobody-$run@example.test" "$password")" "$api/api/login")
if [ "$code" = 400 ] && body_has '"SESSION_REQUIRED"'; then
  ok "login without the SPA origin -> 400 SESSION_REQUIRED"
else bad "login without the SPA origin -> $code (want 400 SESSION_REQUIRED): $(head -c 300 "$work/body")"; fi

# 2. CSRF: a session cookie but no X-XSRF-TOKEN header is refused before anything runs.
csrf "$work/nocsrf"
code=$(curl -sS --max-time 10 -o "$work/body" -w '%{http_code}' -c "$work/nocsrf" -b "$work/nocsrf" -X POST \
  -H "Origin: $origin" -H 'Accept: application/json' -H 'Content-Type: application/json' \
  --data "$(registration "csrf-$run@example.test")" "$api/api/register")
if [ "$code" = 419 ] && body_has '"CSRF_TOKEN_MISMATCH"'; then
  ok "register without X-XSRF-TOKEN -> 419 CSRF_TOKEN_MISMATCH"
else bad "register without X-XSRF-TOKEN -> $code (want 419 CSRF_TOKEN_MISMATCH): $(head -c 300 "$work/body")"; fi

# 3. The whole flow in one browser-like session.
email="flow-$run@example.test"
jar="$work/flow"
csrf "$jar"
steps=""
code=$(call "$jar" POST /api/register "$(registration "$email")")
steps+=" register=$code"
[ "$code" = 201 ] && body_has '"role":"customer"' || steps+="(want 201 customer)"
code=$(call "$jar" GET /api/user)
steps+=" user=$code"
[ "$code" = 200 ] && body_has "\"$email\"" || steps+="(want 200)"
code=$(call "$jar" POST /api/logout)
steps+=" logout=$code"
[ "$code" = 204 ] || steps+="(want 204)"
code=$(call "$jar" GET /api/user)
steps+=" user=$code"
[ "$code" = 401 ] && body_has '"UNAUTHENTICATED"' || steps+="(want 401)"
code=$(call "$jar" POST /api/login "$(credentials "$email" "$password")")
steps+=" login=$code"
[ "$code" = 200 ] || steps+="(want 200)"
code=$(call "$jar" GET /api/user)
steps+=" user=$code"
[ "$code" = 200 ] || steps+="(want 200)"
if [[ "$steps" == *want* ]]; then bad "flow:$steps"; else ok "flow:$steps"; fi

# 4. Login rate limit: 6 wrong attempts for one email, each from a new session (so the counter
#    cannot live in the session), served by whichever PHP-FPM worker is free.
email="limit-$run@example.test"
codes=""
for i in 1 2 3 4 5 6; do
  csrf "$work/limit$i"
  codes+=" $(call "$work/limit$i" POST /api/login "$(credentials "$email" wrong-password)")"
done
if [ "$codes" = " 401 401 401 401 401 429" ] && body_has '"TOO_MANY_ATTEMPTS"' && grep -qi '^retry-after: [1-9]' "$work/headers"; then
  ok "6 wrong logins ->$codes, Retry-After $(grep -i '^retry-after:' "$work/headers" | tr -d '\r' | cut -d' ' -f2)s"
else bad "6 wrong logins ->$codes (want 401 x5 then 429 with Retry-After)"; fi

store=$(cd "$repo" && docker compose exec -T app php artisan tinker --execute 'echo config("cache.default");' </dev/null 2>&1 | tail -n 1)
if [ "$store" = redis ]; then
  ok "the rate-limit counter is in the app's cache store: redis"
else bad "the app's cache store is '$store' (want redis)"; fi

# 5. 10 registrations of one email sent at the same moment: exactly one wins, the rest get 422,
#    no 5xx. PHP-FPM runs at most 5 of them in parallel (pm.max_children), and this cannot show
#    which ones lost at the unique index rather than at the unique rule; Pest RegisterTest forces
#    the unique-index path itself.
email="race-$run@example.test"
for i in $(seq 1 10); do csrf "$work/race$i"; done
pids=()
for i in $(seq 1 10); do
  (
    while [ ! -e "$work/go" ]; do sleep 0.01; done # start line: all 10 fire together
    # curl -w prints the code without a newline; add one so the files can be counted by line.
    code=$(BODY="$work/race$i.body" HEADERS="$work/race$i.headers" \
      call "$work/race$i" POST /api/register "$(registration "$email")")
    echo "$code" >"$work/race$i.code"
  ) &
  pids+=("$!")
done
sleep 0.5
touch "$work/go"
for p in "${pids[@]}"; do wait "$p"; done # by pid, never a bare wait (F-019)
created=$(cat "$work"/race*.code | grep -c '^201$')
summary=$(cat "$work"/race*.code | sort | uniq -c | awk '{ printf " %sx%s", $1, $2 }')
duplicates=$(grep -l '"VALIDATION_FAILED"' "$work"/race*.body | xargs -r grep -l '"fields":{"email"' | wc -l)
if [ "$created" = 1 ] && [ "$duplicates" = 9 ]; then
  ok "10 registrations of one email sent at once ->$summary"
else bad "10 registrations of one email sent at once ->$summary (want 1x201 and 9x422 email taken, no 5xx)"; fi

echo "smoke-auth: $([ $fail -eq 0 ] && echo PASS || echo FAIL)"
exit $fail
