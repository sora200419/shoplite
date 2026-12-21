#!/usr/bin/env bash
# Order checks against the real running stack (Nginx + PHP-FPM + MySQL + Redis + scheduler).
# They cover what the Pest tests cannot: requests that really run at the same time in parallel
# PHP-FPM workers and MySQL transactions, and the scheduler container cancelling expired orders.
#
#   scripts/smoke-orders.sh                               API at http://localhost:${API_PORT:-8080}
#   API_BASE=http://localhost:18001 scripts/smoke-orders.sh
#
# Needs: the stack up and migrated with the `scheduler` service running, curl, python3, and
# docker compose (to promote the admin, read the database, move expiry times into the past, hold a
# row lock and count lock waits as MySQL root inside the mysql container).
# Every run uses new random emails and product names, so it can run any number of times on the
# dev database. It leaves throwaway accounts (smoke-order-*) with the password below, one of them
# an admin: they are for local and CI stacks only. It also leaves its products and orders.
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

csrf() {
  curl -sS --max-time 10 -o /dev/null -c "$1" -b "$1" \
    -H "Origin: $origin" -H 'Accept: application/json' "$api/sanctum/csrf-cookie"
}

# call JAR METHOD PATH [JSON]: an SPA request with the jar's CSRF token. Prints the status code;
# the body goes to $BODY (default $work/body). $IDEM, if set, is sent as the Idempotency-Key.
call() {
  local jar=$1 method=$2 path=$3 data=${4:-} token
  token=$(xsrf "$jar")
  local args=(-sS --max-time 30 -o "${BODY:-$work/body}" -w '%{http_code}'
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

# customer NAME: registers a new customer and prints the cookie jar. Each step uses its own
# customers, because placing and cancelling share a limit of 10 per minute per user.
customer() {
  register "$work/$1" "smoke-order-$1-$run@example.test" >/dev/null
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

# lock_waits: transactions waiting for a row lock right now, counted by MySQL root inside the
# mysql container (the app's own user may not read INNODB_TRX).
lock_waits() {
  (cd "$repo" && docker compose exec -T mysql sh -c \
    'mysql -uroot -p"$MYSQL_ROOT_PASSWORD" -N -B -e "SELECT COUNT(*) FROM information_schema.INNODB_TRX WHERE trx_state = '\''LOCK WAIT'\''" 2>/dev/null' \
    </dev/null 2>/dev/null)
}

# hold_locks NAME PRODUCT_ID: in the background, an app process locks the product row in one
# transaction, writes storage/app/smoke-NAME-locked, and keeps the lock until
# storage/app/smoke-NAME-release exists (at most 45 s, under MySQL's 50 s lock wait timeout).
# Prints "released" or "timeout" into $work/NAME.hold. Sets hold_pid. The app process deletes both
# files itself: they belong to the container's user, which is not always the user running this
# script (scripts/ci-replay.sh 1001:1001 from a uid 1000 shell).
hold_locks() {
  local name=$1 product=$2
  (cd "$repo" && docker compose exec -T app php artisan tinker --execute \
    "\$m = storage_path('app/smoke-$name-locked'); \$r = storage_path('app/smoke-$name-release'); DB::transaction(function () use (\$m, \$r) { App\\Models\\Product::whereKey($product)->lockForUpdate()->first(); file_put_contents(\$m, 'locked'); \$until = microtime(true) + 45; while (! file_exists(\$r) && microtime(true) < \$until) { usleep(50000); } }); echo file_exists(\$r) ? 'released' : 'timeout'; @unlink(\$m); @unlink(\$r);" \
    </dev/null 2>&1 | tail -n 1 >"$work/$name.hold") &
  hold_pid=$!
  local tries=0
  while [ ! -e "$repo/backend/storage/app/smoke-$name-locked" ] && [ "$tries" -lt 300 ]; do
    sleep 0.1
    tries=$((tries + 1))
  done
}

# release_when NAME WANT: polls (at most 40 s) until WANT transactions are queued on a row lock,
# then releases hold_locks NAME. Prints the most lock waits it saw: proof that the requests really
# queued on the lock together (F-017, F-022).
release_when() {
  local name=$1 want=$2 seen=0 n start
  start=$(date +%s)
  while [ $(($(date +%s) - start)) -lt 40 ]; do
    n=$(lock_waits)
    n=${n:-0}
    [ "$n" -gt "$seen" ] && seen=$n
    [ "$n" -ge "$want" ] && break
    sleep 0.2
  done
  (cd "$repo" && docker compose exec -T app touch "storage/app/smoke-$name-release" </dev/null)
  echo "$seen"
}

# burst LABEL N FUNC: runs FUNC 1..N in N background jobs that wait at a start line, then all go
# at once. FUNC i prints a status code; each is saved with echo, one per line (curl -w prints no
# newline, CLAUDE.md F-008), in $work/LABEL.i.code.
# Prints a summary like " 1x201 19x409".
# It waits for its own jobs by pid, never with a bare `wait`: burst runs inside $( ), and check 4
# has the lock holder running in the background of the main shell. On the CI runner a bare `wait`
# there looped forever on "pid ... is not a child of this shell" until the job was cancelled.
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
# a burst gets its own copy, never a shared jar: curl writes the jar back when its request ends,
# not atomically in the curl of the runner's image (Ubuntu 26.04, curl 8.18; 24.04's 8.5 too), so
# a request starting meanwhile can read a jar with no XSRF-TOKEN line and is refused with 419
# (FAILURES.md F-020). The local curl 7.81 never showed it, so local runs and CI replays cannot
# catch a shared jar.
jar_copies() {
  local i
  for i in $(seq 1 "$3"); do cp "$1" "$work/$2.$i.jar"; done
}

echo "smoke-orders against $api (Origin $origin)"
curl -fsS --max-time 10 -o /dev/null "$api/up" || {
  echo "FAIL  API not reachable at $api/up"
  exit 2
}

admin="$work/admin"
code=$(register "$admin" "smoke-order-admin-$run@example.test")
if [ "$code" = 201 ] && (cd "$repo" && docker compose exec -T app php artisan shoplite:make-admin \
  "smoke-order-admin-$run@example.test" </dev/null >"$work/make-admin" 2>&1); then
  ok "throwaway admin smoke-order-admin-$run@example.test registered and promoted"
else
  bad "admin: register $code, make-admin $(tail -n 3 "$work/make-admin" 2>/dev/null)"
  echo "smoke-orders: FAIL"
  exit 1
fi

# 1. No overselling: 20 customers order the last unit at the same moment.
p1=$(new_product "smoke-order-last-$run" 1)
for i in $(seq 1 20); do
  register "$work/c$i" "smoke-order-c$i-$run@example.test" >/dev/null
  code=$(call "$work/c$i" PUT "/api/cart/items/$p1" '{"quantity":1}')
  echo "$code" >"$work/cart.$i.code"
done
carts=$(cat "$work"/cart.*.code | sort | uniq -c | awk '{ printf " %sx%s", $1, $2 }')
order_last() { BODY="$work/last.$1.body" IDEM="last-$run-$1" call "$work/c$1" POST /api/orders; }
summary=$(burst last 20 order_last)
stock=$(stock_of "$p1")
orders=$(artisan_php "echo App\\Models\\OrderItem::where('product_id', $p1)->count();")
if [ "$carts" = " 20x200" ] && [ "$summary" = " 1x201 19x409" ] && [ "$stock" = 0 ] && [ "$orders" = 1 ]; then
  ok "20 orders at once for the last unit ->$summary, stock 0, 1 order"
else bad "last unit: carts$carts, orders$summary (want 1x201 19x409), stock $stock (want 0), order lines $orders (want 1)"; fi

# 2. One key sent 10 times at once: one order, stock taken once.
p2=$(new_product "smoke-order-key-$run" 5)
c=$(customer key)
call "$c" PUT "/api/cart/items/$p2" '{"quantity":1}' >/dev/null
jar_copies "$c" key 10
same_key() { BODY="$work/key.$1.body" IDEM="same-$run" call "$work/key.$1.jar" POST /api/orders; }
summary=$(burst key 10 same_key)
ids=$(for i in $(seq 1 10); do jget "$work/key.$i.body" data.id; done | sort -u | tr '\n' ' ')
stock=$(stock_of "$p2")
if [ "$summary" = " 9x200 1x201" ] && [ "$(echo "$ids" | wc -w)" = 1 ] && [ "$stock" = 4 ]; then
  ok "one Idempotency-Key 10 times at once ->$summary, one order id ($ids), stock 5 -> 4"
else bad "same key: codes$summary (want 9x200 1x201), order ids '$ids' (want one), stock $stock (want 4)"; fi

# 3. One cart, 10 different keys at once: the cart lock lets only one become an order.
p3=$(new_product "smoke-order-cart-$run" 50)
c=$(customer onecart)
call "$c" PUT "/api/cart/items/$p3" '{"quantity":1}' >/dev/null
jar_copies "$c" cart3 10
other_keys() { BODY="$work/cart3.$1.body" IDEM="cart-$run-$1" call "$work/cart3.$1.jar" POST /api/orders; }
summary=$(burst cart3 10 other_keys)
stock=$(stock_of "$p3")
if [ "$summary" = " 1x201 9x422" ] && [ "$stock" = 49 ]; then
  ok "one cart, 10 different keys at once ->$summary (CART_EMPTY), stock 50 -> 49"
else bad "one cart, many keys: codes$summary (want 1x201 9x422), stock $stock (want 49)"; fi

# 4. Customer cancels racing the expiry scan, on 10 expired orders: each cancelled exactly once.
#    The overlap is forced and counted (F-017, F-022): in 5 rounds of 2 orders, another transaction
#    holds the product row lock, the round's 2 orders expire, then 2 cancels per order (4 HTTP
#    requests: PHP-FPM runs 5 at once) and 2 scans (docker compose exec, not PHP-FPM) start. The
#    lock is let go only once MySQL shows all 6 of them queued: each order's first canceller holds
#    the order row and is queued at the product row, every other one is queued at the order row.
#    So each of them read the round's orders as pending before any could return stock (each scan
#    reports "2 found"), and only the order row lock and the status re-read in OrderCancellation
#    keep stock at +1 per order. Only the round's orders are expired, so a scan cannot cancel a
#    later round's orders outside the race.
p4=$(new_product "smoke-order-race-$run" 10)
ids=()
for i in $(seq 1 10); do
  jar="$work/r$i"
  register "$jar" "smoke-order-r$i-$run@example.test" >/dev/null
  call "$jar" PUT "/api/cart/items/$p4" '{"quantity":1}' >/dev/null
  BODY="$work/r$i.order" IDEM="race-$run-$i" call "$jar" POST /api/orders >/dev/null
  ids+=("$(jget "$work/r$i.order" data.id)")
done
id_list=$(
  IFS=,
  echo "${ids[*]}"
)
# In round r, jobs 1 and 3 cancel order 2r-1, jobs 2 and 4 cancel order 2r, each with its own
# copy of its customer's jar; jobs 5 and 6 run a scan.
round=0
cancel_or_scan() {
  local i=$1
  local k=$((2 * round - 2 + (i - 1) % 2))
  if [ "$i" -le 4 ]; then
    BODY="$work/rc$round.$i.body" call "$work/rc$round.$i.jar" POST "/api/orders/${ids[$k]}/cancel"
  else
    if (cd "$repo" && docker compose exec -T app php artisan shoplite:cancel-expired-orders </dev/null >"$work/scan$round.$i.log" 2>&1); then
      echo scan-ok
    else echo scan-failed; fi
  fi
}
before=$(stock_of "$p4")
moved=0
seen_min=99
held_all=released
found_all=yes
summary=''
for round in 1 2 3 4 5; do
  for i in 1 2 3 4; do cp "$work/r$((2 * round - 1 + (i - 1) % 2))" "$work/rc$round.$i.jar"; done
  pair="${ids[$((2 * round - 2))]},${ids[$((2 * round - 1))]}"
  hold_locks "rc$round-$run" "$p4"
  n=$(artisan_php "echo App\\Models\\Order::whereIn('id', [$pair])->update(['expires_at' => now()->subMinute()]);")
  moved=$((moved + ${n:-0}))
  release_when "rc$round-$run" 6 >"$work/rc$round.seen" &
  watch_pid=$!
  summary="$summary$(burst "rc$round" 6 cancel_or_scan) |"
  wait "$watch_pid"
  wait "$hold_pid"
  seen=$(cat "$work/rc$round.seen")
  [ "${seen:-0}" -lt "$seen_min" ] && seen_min=${seen:-0}
  [ "$(cat "$work/rc$round-$run.hold")" = released ] || held_all=no
  for i in 5 6; do grep -q 'Expired orders: 2 found' "$work/scan$round.$i.log" || found_all=no; done
done
stock=$(stock_of "$p4")
states=$(artisan_php "echo App\\Models\\Order::whereIn('id', [$id_list])->where('status', 'cancelled')->count();")
if [ "$before" = 0 ] && [ "$moved" = 10 ] && [ "$held_all" = released ] && [ "$seen_min" -ge 6 ] && [ "$found_all" = yes ] &&
  [ "$summary" = "$(printf ' 4x200 2xscan-ok |%.0s' 1 2 3 4 5)" ] && [ "$stock" = 10 ] && [ "$states" = 10 ]; then
  ok "10 expired orders in 5 rounds, each round 2 cancels per order and 2 scans all queued at a held product row lock (fewest lock waits in a round: $seen_min) then released ->$summary all cancelled once, stock 0 -> 10"
else bad "cancel race: stock before $before (want 0), expired $moved (want 10), locks released $held_all, fewest lock waits in a round $seen_min (want >= 6), every scan found the round's 2 orders $found_all, results per round$summary (want 4x200 2xscan-ok each), stock after $stock (want 10), cancelled $states (want 10)"; fi

# 5. The scheduler container cancels an expired order by itself (it runs every minute).
running=$(cd "$repo" && docker compose ps --status running --services </dev/null 2>/dev/null | grep -c '^scheduler$')
p5=$(new_product "smoke-order-expiry-$run" 3)
c=$(customer expiry)
call "$c" PUT "/api/cart/items/$p5" '{"quantity":2}' >/dev/null
BODY="$work/exp.order" IDEM="expiry-$run" call "$c" POST /api/orders >/dev/null
eid=$(jget "$work/exp.order" data.id)
artisan_php "echo App\\Models\\Order::whereKey($eid)->update(['expires_at' => now()->subMinute()]);" >/dev/null
status='' reason='' waited=0
while [ "$waited" -le 90 ]; do
  BODY="$work/exp.now" call "$c" GET "/api/orders/$eid" >/dev/null
  status=$(jget "$work/exp.now" data.status)
  reason=$(jget "$work/exp.now" data.cancel_reason)
  [ "$status" = cancelled ] && break
  sleep 5
  waited=$((waited + 5))
done
stock=$(stock_of "$p5")
if [ "$running" = 1 ] && [ "$status" = cancelled ] && [ "$reason" = expired ] && [ "$stock" = 3 ]; then
  ok "the scheduler container cancelled an expired order within ${waited}s (reason expired), stock back to 3"
else bad "scheduler: service running $running (want 1), status '$status' reason '$reason' after ${waited}s (want cancelled/expired), stock $stock (want 3)"; fi

# 6. Another customer's order is 404; the 11th order in a minute is 429; guests are 401.
p6=$(new_product "smoke-order-limit-$run" 100)
owner=$(customer owner)
intruder=$(customer intruder)
call "$owner" PUT "/api/cart/items/$p6" '{"quantity":1}' >/dev/null
BODY="$work/own.order" IDEM="own-$run" call "$owner" POST /api/orders >/dev/null
oid=$(jget "$work/own.order" data.id)
g1=$(call "$intruder" GET "/api/orders/$oid")
g2=$(call "$intruder" POST "/api/orders/$oid/cancel")
g3=$(curl -sS --max-time 10 -o /dev/null -w '%{http_code}' -H 'Accept: application/json' "$api/api/orders")
if [ "$g1" = 404 ] && [ "$g2" = 404 ] && [ "$g3" = 401 ]; then
  ok "another customer's order: GET 404, cancel 404; guest list 401"
else bad "access: GET $g1, cancel $g2 (want 404 each), guest $g3 (want 401)"; fi
limiter=$(customer limiter)
for i in $(seq 1 11); do
  call "$limiter" PUT "/api/cart/items/$p6" '{"quantity":1}' >/dev/null
  code=$(IDEM="limit-$run-$i" call "$limiter" POST /api/orders)
  echo "$code" >"$work/limit.$i.code"
done
summary=$(cat "$work"/limit.*.code | sort | uniq -c | awk '{ printf " %sx%s", $1, $2 }')
last=$(cat "$work/limit.11.code")
if [ "$summary" = " 10x201 1x429" ] && [ "$last" = 429 ]; then
  ok "11 orders in a minute ->$summary, the 11th refused"
else bad "order rate limit:$summary, 11th $last (want 10x201 1x429, 11th 429)"; fi

echo "smoke-orders: $([ $fail -eq 0 ] && echo PASS || echo FAIL)"
exit $fail
