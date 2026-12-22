#!/usr/bin/env bash
# Payment checks against the real running stack (Nginx + PHP-FPM + MySQL + Redis + Horizon +
# Mailpit). They cover what the Pest tests cannot: payments, cancels and expiry scans that really
# run at the same time in separate PHP processes and MySQL transactions, and the confirmation
# email going through the Redis queue, Horizon's worker and SMTP into Mailpit.
#
#   scripts/smoke-payment.sh                     API at http://localhost:${API_PORT:-8080},
#                                                Mailpit at http://localhost:${MAILPIT_UI_PORT:-8025}
#   API_BASE=http://localhost:18001 MAILPIT_BASE=http://localhost:18201 scripts/smoke-payment.sh
#
# Needs: the stack up and migrated with the `horizon` service running, curl, python3, and docker
# compose (to promote the admin, hold row locks, count lock waits as MySQL root inside the mysql
# container, move expiry times, and stop and start Horizon). Every run uses new random emails and
# product names, so it can run any number of times on the dev database. It leaves throwaway
# accounts (smoke-pay-*) with the password below, one of them an admin: they are for local and CI
# stacks only. It also leaves its products, orders and emails.
# Exits 0 only if every check passes.
set -uo pipefail

api=${API_BASE:-http://localhost:${API_PORT:-8080}}
mailpit=${MAILPIT_BASE:-http://localhost:${MAILPIT_UI_PORT:-8025}}
origin=${SPA_ORIGIN:-http://localhost:5173}
repo=$(cd "$(dirname "$0")/.." && pwd)
password='Smoke-test-2026' # only for the throwaway accounts this script creates
run="$(date +%s)-$$-$RANDOM"
work=$(mktemp -d)
# Check 4 stops the horizon service of the stack it runs against (often the dev stack). If the
# script ends before check 4 starts it again (timeout, Ctrl-C, an error), it is started on exit.
horizon_stopped=0
cleanup() {
  if [ "$horizon_stopped" = 1 ]; then
    echo "smoke-payment: starting the horizon service again (this script stopped it)" >&2
    (cd "$repo" && docker compose start horizon </dev/null >/dev/null 2>&1) ||
      echo "FAIL  could not start horizon again: run docker compose start horizon" >&2
  fi
  rm -rf "$work"
}
trap cleanup EXIT
trap 'exit 143' TERM
trap 'exit 130' INT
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

csrf() {
  curl -sS --max-time 10 -o /dev/null -c "$1" -b "$1" \
    -H "Origin: $origin" -H 'Accept: application/json' "$api/sanctum/csrf-cookie"
}

# call JAR METHOD PATH [JSON]: an SPA request with the jar's CSRF token. Prints the status code;
# the body goes to $BODY (default $work/body). $IDEM, if set, is sent as the Idempotency-Key.
call() {
  local jar=$1 method=$2 path=$3 data=${4:-} token
  token=$(xsrf "$jar")
  local args=(-sS --max-time 60 -o "${BODY:-$work/body}" -w '%{http_code}'
    -c "$jar" -b "$jar" -X "$method" -H "Origin: $origin" -H 'Accept: application/json')
  [ -n "$token" ] && args+=(-H "X-XSRF-TOKEN: $token")
  [ -n "${IDEM:-}" ] && args+=(-H "Idempotency-Key: $IDEM")
  [ -n "$data" ] && args+=(-H 'Content-Type: application/json' --data "$data")
  curl "${args[@]}" "$api$path"
}

# jget FILE PATH: one value from a JSON file, e.g. jget body data.id (empty if missing).
jget() {
  python3 -c '
import json, sys
value = json.load(open(sys.argv[1]))
for part in sys.argv[2].split("."):
    value = value[int(part)] if isinstance(value, list) else (value or {}).get(part)
print("" if value is None else value)
' "$1" "$2" 2>/dev/null
}

register() { # register JAR EMAIL: prints the status code
  csrf "$1"
  call "$1" POST /api/register \
    "$(printf '{"name":"Smoke","email":"%s","password":"%s","password_confirmation":"%s"}' "$2" "$password" "$password")"
}

# artisan_php CODE: runs PHP in the app (tinker) and prints its last output line.
artisan_php() {
  (cd "$repo" && docker compose exec -T app php artisan tinker --execute "$1" </dev/null 2>&1 | tail -n 1)
}

email_of() { echo "smoke-pay-$1-$run@example.test"; }

# customer NAME: registers a new customer and prints the cookie jar. Each check uses its own
# customers, because payments are limited to 10 per minute per user.
customer() {
  register "$work/$1" "$(email_of "$1")" >/dev/null
  echo "$work/$1"
}

new_product() { # new_product NAME STOCK: creates it as the admin, prints its id
  BODY="$work/product.json" call "$admin" POST /api/admin/products \
    "$(printf '{"name":"%s","description":"smoke test","price_cents":500,"stock":%s}' "$1" "$2")" >/dev/null
  jget "$work/product.json" data.id
}

stock_of() { # stock_of ID
  BODY="$work/stock.json" call "$admin" GET "/api/products/$1" >/dev/null
  jget "$work/stock.json" data.stock
}

# order_for JAR PRODUCT: puts 1 of PRODUCT in the cart, places an order, prints its id.
order_for() {
  call "$1" PUT "/api/cart/items/$2" '{"quantity":1}' >/dev/null
  BODY="$work/placed.json" IDEM="order-$run-$RANDOM$RANDOM" call "$1" POST /api/orders >/dev/null
  jget "$work/placed.json" data.id
}

# mails_to EMAIL: how many emails Mailpit holds for EMAIL (empty if Mailpit cannot be asked).
mails_to() {
  curl -sS --max-time 10 -o "$work/mailpit.json" --get --data-urlencode "query=to:\"$1\"" \
    "$mailpit/api/v1/search" 2>/dev/null && jget "$work/mailpit.json" messages_count
}

# mails_total EMAIL...: the sum of mails_to over the addresses.
mails_total() {
  local e n sum=0
  for e in "$@"; do
    n=$(mails_to "$e")
    sum=$((sum + ${n:-0}))
  done
  echo "$sum"
}

# await_mails WANT SECONDS EMAIL...: polls until the addresses together hold WANT emails (or the
# time is up), then 5 more seconds, and prints the count then: a late duplicate shows as more.
await_mails() {
  local want=$1 limit=$2 waited=0
  shift 2
  while [ "$waited" -lt "$limit" ] && [ "$(mails_total "$@")" -lt "$want" ]; do
    sleep 1
    waited=$((waited + 1))
  done
  sleep 5
  mails_total "$@"
}

# lock_waits ROWS: "OURS OTHERS", the transactions queued right now for a lock on one of ROWS
# ("table:id ...", primary keys in the app's database $app_db, e.g. "products:7 orders:12"),
# counted by MySQL root inside the mysql container (the app's own user may not read
# performance_schema). OURS come from the app container ($app_host: PHP-FPM and docker compose
# exec app), OTHERS from anywhere else, such as the scheduler container's minute scan: it can
# queue on the same rows, and counted with ours it could stand in for a racer that has not
# arrived yet. Waits on any other row are not counted at all.
lock_waits() {
  local r rows=''
  for r in $1; do rows="$rows${rows:+ OR }(l.OBJECT_NAME = '${r%%:*}' AND l.LOCK_DATA = '${r##*:}')"; done
  (cd "$repo" && docker compose exec -T -e H="$app_host" -e D="$app_db" -e R="${rows:-FALSE}" mysql sh -c \
    'mysql -uroot -p"$MYSQL_ROOT_PASSWORD" -N -B -e "SELECT COUNT(DISTINCT IF(p.PROCESSLIST_HOST = '\''$H'\'', w.REQUESTING_ENGINE_TRANSACTION_ID, NULL)), COUNT(DISTINCT IF(p.PROCESSLIST_HOST = '\''$H'\'', NULL, w.REQUESTING_ENGINE_TRANSACTION_ID)) FROM performance_schema.data_lock_waits w JOIN performance_schema.data_locks l ON l.ENGINE_LOCK_ID = w.REQUESTING_ENGINE_LOCK_ID LEFT JOIN performance_schema.threads p ON p.THREAD_ID = w.REQUESTING_THREAD_ID WHERE l.OBJECT_SCHEMA = '\''$D'\'' AND l.INDEX_NAME = '\''PRIMARY'\'' AND ($R)" 2>/dev/null' \
    </dev/null 2>/dev/null)
}

# hold_locks NAME IDS: in the background, an app process locks the order rows IDS (comma list) in
# one transaction, writes storage/app/smoke-NAME-locked, and keeps the locks until
# storage/app/smoke-NAME-release exists (at most 45 s, under MySQL's 50 s lock wait timeout).
# Prints "released" or "timeout" into $work/NAME.hold. Sets hold_pid. The app process deletes both
# files itself: they belong to the container's user, which is not always the user running this
# script (scripts/ci-replay.sh 1001:1001 from a uid 1000 shell).
hold_locks() {
  local name=$1 ids=$2
  (cd "$repo" && docker compose exec -T app php artisan tinker --execute \
    "\$m = storage_path('app/smoke-$name-locked'); \$r = storage_path('app/smoke-$name-release'); DB::transaction(function () use (\$m, \$r) { App\\Models\\Order::whereIn('id', [$ids])->lockForUpdate()->get(); file_put_contents(\$m, 'locked'); \$until = microtime(true) + 45; while (! file_exists(\$r) && microtime(true) < \$until) { usleep(50000); } }); echo file_exists(\$r) ? 'released' : 'timeout'; @unlink(\$m); @unlink(\$r);" \
    </dev/null 2>&1 | tail -n 1 >"$work/$name.hold") &
  hold_pid=$!
  local tries=0
  while [ ! -e "$repo/backend/storage/app/smoke-$name-locked" ] && [ "$tries" -lt 300 ]; do
    sleep 0.1
    tries=$((tries + 1))
  done
}

# release_when NAME WANT ROWS [NOT_BEFORE]: polls (at most 40 s) until WANT transactions from the
# app container are queued for a lock on ROWS (see lock_waits) and the clock is past NOT_BEFORE
# (epoch seconds), then releases hold_locks NAME. Prints "SEEN OTHERS": the most of our lock
# waits it saw, proof that the requests really queued on the lock together (F-017), and the most
# lock waits from other containers it saw (not counted towards WANT).
release_when() {
  local name=$1 want=$2 rows=$3 not_before=${4:-0} seen=0 others=0 n m start
  start=$(date +%s)
  while [ $(($(date +%s) - start)) -lt 40 ]; do
    read -r n m <<<"$(lock_waits "$rows")"
    case "$n" in '' | *[!0-9]*) n=0 ;; esac
    case "$m" in '' | *[!0-9]*) m=0 ;; esac
    [ "$n" -gt "$seen" ] && seen=$n
    [ "$m" -gt "$others" ] && others=$m
    [ "$n" -ge "$want" ] && [ "$(date +%s)" -gt "$not_before" ] && break
    sleep 0.2
  done
  (cd "$repo" && docker compose exec -T app touch "storage/app/smoke-$name-release" </dev/null)
  echo "$seen $others"
}

# burst LABEL N FUNC: runs FUNC 1..N in N background jobs that hold at a start line, then all go
# at once. FUNC i prints a status code; each is saved with echo, one per line (curl -w prints no
# newline, CLAUDE.md F-008), in $work/LABEL.i.code. Prints a summary like " 1x200 9x409".
# It collects its own jobs by pid, never with a bare `wait` (FAILURES.md F-019).
burst() {
  local label=$1 n=$2 func=$3 i p
  local pids=()
  rm -f "$work/go"
  for i in $(seq 1 "$n"); do
    (
      while [ ! -e "$work/go" ]; do sleep 0.01; done
      code=$("$func" "$i")
      echo "$code" >"$work/$label.$i.code"
    ) &
    pids+=("$!")
  done
  sleep 0.5
  touch "$work/go"
  for p in "${pids[@]}"; do wait "$p"; done
  cat "$work/$label".*.code | sort | uniq -c | awk '{ printf " %sx%s", $1, $2 }'
}

# jar_copies JAR LABEL N: copies JAR to $work/LABEL.1.jar ... $work/LABEL.N.jar. Every request in
# a burst gets its own copy, never a shared jar: the runner's curl rewrites a jar non-atomically,
# and a request reading it meanwhile is refused with 419 (FAILURES.md F-020).
jar_copies() {
  local i
  for i in $(seq 1 "$3"); do cp "$1" "$work/$2.$i.jar"; done
}

echo "smoke-payment against $api (Origin $origin), Mailpit $mailpit"
curl -fsS --max-time 10 -o /dev/null "$api/up" || {
  echo "FAIL  API not reachable at $api/up"
  exit 2
}
# The host MySQL sees for connections from the app container, and the app's database (lock_waits
# counts only waits from that host on that database's rows).
read -r app_host app_db <<<"$(artisan_php "echo substr(strrchr(DB::selectOne('select user() as u')->u, '@'), 1).' '.DB::getDatabaseName();")"
case "$app_host $app_db" in
  ' '* | *' ' | *[!A-Za-z0-9._\ -]*)
    echo "FAIL  cannot tell the app container's MySQL host and database (got '$app_host' '$app_db')"
    exit 2
    ;;
esac
curl -fsS --max-time 10 -o /dev/null "$mailpit/api/v1/messages?limit=1" || {
  echo "FAIL  Mailpit not reachable at $mailpit"
  exit 2
}
horizon_up=$(cd "$repo" && docker compose ps --status running --services </dev/null 2>/dev/null | grep -c '^horizon$')
[ "$horizon_up" = 1 ] || {
  echo "FAIL  the horizon service is not running (docker compose up -d horizon)"
  exit 2
}

admin="$work/admin"
code=$(register "$admin" "$(email_of admin)")
if [ "$code" = 201 ] && (cd "$repo" && docker compose exec -T app php artisan shoplite:make-admin \
  "$(email_of admin)" </dev/null >"$work/make-admin" 2>&1); then
  ok "throwaway admin $(email_of admin) registered and promoted"
else
  bad "admin: register $code, make-admin $(tail -n 3 "$work/make-admin" 2>/dev/null)"
  echo "smoke-payment: FAIL"
  exit 1
fi
product=$(new_product "smoke-pay-$run" 100)

# 1. One payment key sent 10 times at once: the order is paid once, every answer is 200 with the
#    same paid_at, and Horizon delivers exactly one email to Mailpit.
c=$(customer happy)
oid=$(order_for "$c" "$product")
jar_copies "$c" same 10
same_key() { BODY="$work/same.$1.body" IDEM="pay-$run" call "$work/same.$1.jar" POST "/api/orders/$oid/pay"; }
summary=$(burst same 10 same_key)
paid_ats=$(for i in $(seq 1 10); do jget "$work/same.$i.body" data.paid_at; done | sort -u | tr '\n' ' ')
mails=$(await_mails 1 30 "$(email_of happy)")
if [ "$summary" = " 10x200" ] && [ "$(echo "$paid_ats" | wc -w)" = 1 ] && [ "$mails" = 1 ]; then
  ok "one payment key 10 times at once ->$summary, one paid_at ($paid_ats), exactly 1 email in Mailpit"
else bad "same key: codes$summary (want 10x200), paid_at '$paid_ats' (want one), emails $mails (want 1)"; fi

# 2. Pay and cancel racing on 10 orders: each order is paid or cancelled, never both. The overlap
#    is forced: another transaction holds the order rows while a payment and a cancel per order
#    start, and lets go only once MySQL shows them all queued on those locks. It runs in 5 rounds
#    of 2 orders (4 requests): PHP-FPM has 5 workers (the image's default pm.max_children), so more
#    requests at once would wait in FPM's own queue, never reach the lock, and run into nginx's
#    30 s timeout (504) while the holder waits for them.
ids=()
emails=()
for i in $(seq 1 10); do
  jar=$(customer "pc$i")
  ids+=("$(order_for "$jar" "$product")")
  emails+=("$(email_of "pc$i")")
done
id_list=$(
  IFS=,
  echo "${ids[*]}"
)
# In round r, job 1 pays and job 3 cancels order 2r-1; job 2 pays and job 4 cancels order 2r.
# Each job has its own copy of its customer's jar.
round=0
pay_or_cancel() {
  local i=$1
  local k=$((2 * round - 2 + (i - 1) % 2))
  if [ "$i" -le 2 ]; then
    BODY="$work/pc$round.$i.body" IDEM="race-$run-$k" call "$work/pc$round.$i.jar" POST "/api/orders/${ids[$k]}/pay"
  else
    BODY="$work/pc$round.$i.body" call "$work/pc$round.$i.jar" POST "/api/orders/${ids[$k]}/cancel"
  fi
}
stock_before=$(stock_of "$product")
seen_min=99
others_max=0
held_all=released
summary=''
one_each=0
for round in 1 2 3 4 5; do
  for i in 1 2 3 4; do cp "$work/pc$((2 * round - 1 + (i - 1) % 2))" "$work/pc$round.$i.jar"; done
  hold_locks "pc$round-$run" "${ids[$((2 * round - 2))]},${ids[$((2 * round - 1))]}"
  release_when "pc$round-$run" 4 "orders:${ids[$((2 * round - 2))]} orders:${ids[$((2 * round - 1))]}" >"$work/pc$round.seen" &
  watch_pid=$!
  summary="$summary$(burst "pc$round" 4 pay_or_cancel) |"
  wait "$watch_pid"
  wait "$hold_pid"
  read -r seen others <"$work/pc$round.seen"
  case "$seen" in '' | *[!0-9]*) seen=0 ;; esac
  case "$others" in '' | *[!0-9]*) others=0 ;; esac
  [ "$seen" -lt "$seen_min" ] && seen_min=$seen
  [ "$others" -gt "$others_max" ] && others_max=$others
  [ "$(cat "$work/pc$round-$run.hold")" = released ] || held_all=no
  for i in 1 2; do
    pair="$(cat "$work/pc$round.$i.code")/$(cat "$work/pc$round.$((i + 2)).code")"
    if [ "$pair" = 200/409 ] || [ "$pair" = 409/200 ]; then one_each=$((one_each + 1)); fi
  done
done
counts=$(artisan_php "echo App\\Models\\Order::whereIn('id', [$id_list])->where('status', 'paid')->count().'/'.App\\Models\\Order::whereIn('id', [$id_list])->where('status', 'cancelled')->count();")
paid=${counts%%/*}
cancelled=${counts##*/}
stock_after=$(stock_of "$product")
mails=$(await_mails "${paid:-0}" 30 "${emails[@]}")
if [ "$held_all" = released ] && [ "$seen_min" -ge 4 ] && [ "$one_each" = 10 ] && [ "$((paid + cancelled))" = 10 ] &&
  [ "$stock_after" = "$((stock_before + cancelled))" ] && [ "$mails" = "$paid" ]; then
  ok "10 orders, a payment and a cancel each, all 4 of a round queued at held row locks (fewest of our lock waits in a round $seen_min, others not counted at most $others_max) then released ->$summary one outcome per order ($paid paid, $cancelled cancelled), stock +$cancelled, $mails emails"
else bad "pay vs cancel: locks released $held_all, fewest lock waits in a round $seen_min (want >= 4), orders with exactly one success $one_each (want 10), codes per round$summary paid/cancelled $counts (want sum 10), stock $stock_before -> $stock_after (want +cancelled), emails $mails (want $paid)"; fi

# 3. Pay racing expiry: 4 payments queue on held row locks; the orders expire meanwhile; 2 expiry
#    scans start and queue too; then the locks are released. Whichever gets each row first, no
#    order is paid, every order ends cancelled, its stock comes back once, and no email is sent.
eids=()
eemails=()
for i in $(seq 1 4); do
  jar=$(customer "ex$i")
  eids+=("$(order_for "$jar" "$product")")
  eemails+=("$(email_of "ex$i")")
done
eid_list=$(
  IFS=,
  echo "${eids[*]}"
)
for i in $(seq 1 4); do cp "$work/ex$i" "$work/ex.$i.jar"; done
expires=$(artisan_php "\$t = now()->addSeconds(12); App\\Models\\Order::whereIn('id', [$eid_list])->update(['expires_at' => \$t]); echo \$t->timestamp;")
pay_or_scan() {
  local i=$1
  if [ "$i" -le 4 ]; then
    BODY="$work/ex.$i.body" IDEM="expire-$run-$i" call "$work/ex.$i.jar" POST "/api/orders/${eids[$((i - 1))]}/pay"
  else
    # The scans start once the orders have expired, while the payments are still queued.
    while [ "$(date +%s)" -le "$expires" ]; do sleep 0.2; done
    if (cd "$repo" && docker compose exec -T app php artisan shoplite:cancel-expired-orders </dev/null >"$work/scan.$i.log" 2>&1); then
      echo scan-ok
    else echo scan-failed; fi
  fi
}
stock_before=$(stock_of "$product")
hold_locks "ex-$run" "$eid_list"
release_when "ex-$run" 6 "$(printf 'orders:%s ' "${eids[@]}")" "$((expires + 1))" >"$work/ex.seen" &
watch_pid=$!
summary=$(burst ex 6 pay_or_scan)
wait "$watch_pid"
wait "$hold_pid"
read -r seen others <"$work/ex.seen"
case "$seen" in '' | *[!0-9]*) seen=0 ;; esac
case "$others" in '' | *[!0-9]*) others=0 ;; esac
held=$(cat "$work/ex-$run.hold")
# Both scans read their list before the release, so between them they reach every order; one
# more scan settles any order left behind before counting.
artisan_php "Artisan::call('shoplite:cancel-expired-orders'); echo 'scan';" >/dev/null
counts=$(artisan_php "echo App\\Models\\Order::whereIn('id', [$eid_list])->where('status', 'cancelled')->where('cancel_reason', 'expired')->count().'/'.App\\Models\\Order::whereIn('id', [$eid_list])->whereNotNull('paid_at')->count();")
stock_after=$(stock_of "$product")
mails=$(await_mails 1 8 "${eemails[@]}")
if [ "$held" = released ] && [ "$seen" -ge 6 ] && [ "$summary" = " 4x409 2xscan-ok" ] && [ "$counts" = 4/0 ] &&
  [ "$stock_after" = "$((stock_before + 4))" ] && [ "$mails" = 0 ]; then
  ok "4 payments and 2 scans queued at held row locks ($seen lock waits; others not counted $others) while the orders expired ->$summary: all cancelled (expired), none paid, stock +4, no email"
else bad "pay vs expiry: lock $held, lock waits seen $seen (want >= 6), results$summary (want 4x409 2xscan-ok), cancelled-expired/paid $counts (want 4/0), stock $stock_before -> $stock_after (want +4), emails $mails (want 0)"; fi

# 4. Horizon stopped: the payment still succeeds and its email stays in the Redis queue; Horizon
#    stops cleanly (container exit 0, not killed), and once started again it delivers the email.
c=$(customer queued)
oid=$(order_for "$c" "$product")
horizon_stopped=1
(cd "$repo" && docker compose stop horizon </dev/null >"$work/stop.log" 2>&1)
stop_rc=$?
exit_code=$(cd "$repo" && docker compose ps -a --format '{{.ExitCode}}' horizon </dev/null 2>/dev/null)
code=$(IDEM="queued-$run" call "$c" POST "/api/orders/$oid/pay")
sleep 5
while_down=$(mails_to "$(email_of queued)")
(cd "$repo" && docker compose start horizon </dev/null >"$work/start.log" 2>&1)
start_rc=$?
[ "$start_rc" = 0 ] && horizon_stopped=0
mails=$(await_mails 1 30 "$(email_of queued)")
if [ "$stop_rc" = 0 ] && [ "$exit_code" = 0 ] && [ "$code" = 200 ] && [ "$while_down" = 0 ] && [ "$start_rc" = 0 ] && [ "$mails" = 1 ]; then
  ok "Horizon stopped (exit 0): payment 200, no email while down; started again -> 1 email within 30 s"
else bad "horizon down: stop rc $stop_rc container exit '$exit_code' (want 0 0), pay $code (want 200), emails while down '$while_down' (want 0), start rc $start_rc, emails after $mails (want 1)"; fi

# 5. Access, key reuse, rate limit and the Horizon dashboard.
owner=$(customer owner)
intruder=$(customer intruder)
first=$(order_for "$owner" "$product")
second=$(order_for "$owner" "$product")
g1=$(IDEM="x-$run" call "$intruder" POST "/api/orders/$first/pay")
g2=$(curl -sS --max-time 10 -o /dev/null -w '%{http_code}' -X POST -H 'Accept: application/json' \
  -H "Idempotency-Key: g-$run" "$api/api/orders/$first/pay")
r1=$(IDEM="shared-$run" call "$owner" POST "/api/orders/$first/pay")
r2=$(BODY="$work/reuse.json" IDEM="shared-$run" call "$owner" POST "/api/orders/$second/pay")
reuse_code=$(jget "$work/reuse.json" error.code)
if [ "$g1" = 404 ] && [ "$g2" = 401 ] && [ "$r1" = 200 ] && [ "$r2" = 422 ] && [ "$reuse_code" = IDEMPOTENCY_KEY_REUSED ]; then
  ok "another customer's order 404, guest 401; one key on a second order -> 422 IDEMPOTENCY_KEY_REUSED"
else bad "access: intruder $g1 (want 404), guest $g2 (want 401), first pay $r1 (want 200), same key on another order $r2 $reuse_code (want 422 IDEMPOTENCY_KEY_REUSED)"; fi
limiter=$(customer limiter)
lid=$(order_for "$limiter" "$product")
for i in $(seq 1 11); do
  code=$(IDEM="limit-$run" call "$limiter" POST "/api/orders/$lid/pay")
  echo "$code" >"$work/limit.$i.code"
done
summary=$(cat "$work"/limit.*.code | sort | uniq -c | awk '{ printf " %sx%s", $1, $2 }')
last=$(cat "$work/limit.11.code")
if [ "$summary" = " 10x200 1x429" ] && [ "$last" = 429 ]; then
  ok "11 payments in a minute ->$summary, the 11th refused"
else bad "payment rate limit:$summary, 11th $last (want 10x200 1x429, 11th 429)"; fi
h1=$(curl -sS --max-time 10 -o /dev/null -w '%{http_code}' "$api/horizon")
h2=$(call "$intruder" GET /horizon)
h3=$(call "$admin" GET /horizon)
if [ "$h1" = 403 ] && [ "$h2" = 403 ] && [ "$h3" = 200 ]; then
  ok "/horizon: guest 403, customer 403, admin 200"
else bad "/horizon: guest $h1, customer $h2 (want 403 each), admin $h3 (want 200)"; fi

echo "smoke-payment: $([ $fail -eq 0 ] && echo PASS || echo FAIL)"
exit $fail
