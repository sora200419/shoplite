#!/usr/bin/env bash
# Product checks against the real running stack (Nginx + PHP-FPM + MySQL + Redis + SeaweedFS).
# They cover what the Pest tests cannot: real S3 access rules and the signed upload form,
# the cache in Redis, and stock changes racing each other in parallel PHP-FPM workers.
#
#   scripts/smoke-products.sh                                     API at http://localhost:${API_PORT:-8080}
#   API_BASE=http://localhost:18001 S3_BASE=http://localhost:18101 scripts/smoke-products.sh
#
# Needs: the stack up and migrated, `php artisan shoplite:storage-setup` run, curl, python3, and
# docker compose (to promote the admin and read Redis). Every run uses new random emails and
# product names, so it can run any number of times on the dev database. It leaves throwaway
# accounts (smoke-admin-*, smoke-customer-*) with the password below, one of them an admin: they
# are for local and CI stacks only. It also leaves its products and images (smoke-*).
# Exits 0 only if every check passes.
set -uo pipefail

api=${API_BASE:-http://localhost:${API_PORT:-8080}}
s3=${S3_BASE:-http://localhost:${S3_PORT:-8333}}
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
# the body goes to $BODY (default $work/body).
call() {
  local jar=$1 method=$2 path=$3 data=${4:-} token
  token=$(xsrf "$jar")
  local args=(-sS --max-time 15 -o "${BODY:-$work/body}" -w '%{http_code}'
    -c "$jar" -b "$jar" -X "$method" -H "Origin: $origin" -H 'Accept: application/json')
  [ -n "$token" ] && args+=(-H "X-XSRF-TOKEN: $token")
  [ -n "$data" ] && args+=(-H 'Content-Type: application/json' --data "$data")
  curl "${args[@]}" "$api$path"
}

# jget FILE PATH: one value from a JSON file, e.g. jget body data.image_url (empty if missing).
jget() {
  python3 -c '
import json, sys
value = json.load(open(sys.argv[1]))
for part in sys.argv[2].split("."):
    value = value[int(part)] if isinstance(value, list) else (value or {}).get(part)
print("" if value is None else value)
' "$1" "$2" 2>/dev/null
}

# form_args FILE: the signed form fields of an upload answer, "name=value" one per line, in the
# order the server sent them.
form_args() {
  python3 -c '
import json, sys
for name, value in json.load(open(sys.argv[1]))["fields"].items():
    print(f"{name}={value}")
' "$1"
}

# upload FORM_JSON FILE TYPE [NAME=VALUE...]: POSTs the signed form plus the file (last) to
# storage, as the browser does; each NAME=VALUE replaces that signed field's value (tampering).
# Prints the status code; the body goes to $work/s3body.
upload() {
  local form=$1 file=$2 type=$3 url args=() line override
  shift 3
  url=$(jget "$form" url)
  while IFS= read -r line; do
    for override in "$@"; do
      if [ "${override%%=*}" = "${line%%=*}" ]; then line=$override; fi
    done
    args+=(--form-string "$line")
  done < <(form_args "$form")
  curl -sS --max-time 30 -o "$work/s3body" -w '%{http_code}' "${args[@]}" \
    -F "file=@$file;type=$type" "$url"
}

register() { # register JAR EMAIL
  csrf "$1"
  call "$1" POST /api/register \
    "$(printf '{"name":"Smoke","email":"%s","password":"%s","password_confirmation":"%s"}' "$2" "$password" "$password")"
}

product_json() { # product_json NAME STOCK [IMAGE_KEY]
  if [ -n "${3:-}" ]; then
    printf '{"name":"%s","description":"smoke test","price_cents":1250,"stock":%s,"image_key":"%s"}' "$1" "$2" "$3"
  else
    printf '{"name":"%s","description":"smoke test","price_cents":1250,"stock":%s}' "$1" "$2"
  fi
}

echo "smoke-products against $api (storage $s3, Origin $origin)"
curl -fsS --max-time 10 -o /dev/null "$api/up" || {
  echo "FAIL  API not reachable at $api/up"
  exit 2
}

# A 1x1 PNG, and a file one byte over the 2 MB limit.
printf '%s' 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==' |
  base64 -d >"$work/pixel.png"
head -c $((2 * 1024 * 1024 + 1)) /dev/zero >"$work/big.png"

# --- accounts: one customer, one admin (promoted with the artisan command, as a real admin is)
customer="$work/customer"
code=$(register "$customer" "smoke-customer-$run@example.test")
[ "$code" = 201 ] || bad "register customer -> $code"
admin="$work/admin"
code=$(register "$admin" "smoke-admin-$run@example.test")
[ "$code" = 201 ] || bad "register admin -> $code"
if (cd "$repo" && docker compose exec -T app php artisan shoplite:make-admin "smoke-admin-$run@example.test" </dev/null >"$work/make-admin" 2>&1); then
  ok "throwaway admin smoke-admin-$run@example.test promoted"
else
  bad "make-admin failed: $(tail -n 3 "$work/make-admin")"
  echo "smoke-products: FAIL"
  exit 1
fi

# 1. Storage access without keys: reading the bucket only.
code=$(curl -sS --max-time 10 -o "$work/s3body" -w '%{http_code}' -X PUT --data 'x' "$s3/shoplite/anon-$run.txt")
c2=$(curl -sS --max-time 10 -o /dev/null -w '%{http_code}' -X PUT "$s3/anon-bucket-$run")
c3=$(curl -sS --max-time 10 -o /dev/null -w '%{http_code}' "$s3/")
if [ "$code" = 403 ] && [ "$c2" = 403 ] && [ "$c3" = 403 ]; then
  ok "anonymous storage: PUT object 403, create bucket 403, list buckets 403"
else bad "anonymous storage: PUT object $code, create bucket $c2, list buckets $c3 (want 403 each)"; fi

# SeaweedFS's filer (8888) and master (9333) need no keys, so no container but the app may reach
# the s3 service at all (it sits on the `storage` network). Checked from the nginx container.
ctl=$(cd "$repo" && docker compose exec -T nginx wget -q -T 3 -O /dev/null http://127.0.0.1/up </dev/null 2>&1; echo "rc=$?")
filer=$(cd "$repo" && docker compose exec -T nginx wget -q -T 3 -O /dev/null --post-data=x \
  "http://s3:8888/buckets/shoplite/products/net-probe-$run.txt" </dev/null 2>&1; echo "rc=$?")
master=$(cd "$repo" && docker compose exec -T nginx wget -q -T 3 -O /dev/null http://s3:9333/cluster/status </dev/null 2>&1; echo "rc=$?")
if [[ "$ctl" == *rc=0 ]] && [[ "$filer" == *"bad address"* ]] && [[ "$master" == *"bad address"* ]]; then
  ok "from another container (nginx): filer write and master both fail, s3 is unknown there"
else bad "other container -> control '$ctl', filer write '$filer', master '$master' (want rc=0, then bad address twice)"; fi

# 2. Only admins get an upload form.
code=$(call "$customer" POST /api/admin/uploads '{"content_type":"image/png","size":70}')
if [ "$code" = 403 ]; then ok "customer asks for an upload form -> 403"; else bad "customer upload form -> $code (want 403)"; fi

# 3. The browser flow: signed form -> file straight to storage -> product with the key -> image public.
code=$(BODY="$work/form1" call "$admin" POST /api/admin/uploads '{"content_type":"image/png","size":70}')
key=$(jget "$work/form1" key)
s3code=$(upload "$work/form1" "$work/pixel.png" image/png)
name="smoke-$run"
pcode=$(call "$admin" POST /api/admin/products "$(product_json "$name" 3 "$key")")
id=$(jget "$work/body" data.id)
image_url=$(jget "$work/body" data.image_url)
icode=$(curl -sS --max-time 10 -o "$work/image" -D "$work/image-headers" -w '%{http_code}' "$image_url")
if [ "$code" = 201 ] && [ "$s3code" = 204 ] && [ "$pcode" = 201 ] && [ "$icode" = 200 ] &&
  cmp -s "$work/image" "$work/pixel.png" && grep -qi '^content-type: image/png' "$work/image-headers"; then
  ok "upload form 201 -> storage POST 204 -> product 201 -> anonymous GET $image_url 200 image/png"
else bad "upload flow: form $code, storage $s3code $(head -c 200 "$work/s3body"), product $pcode, image $icode ($image_url)"; fi

# 4. Storage itself enforces what the form was signed for.
code=$(BODY="$work/form2" call "$admin" POST /api/admin/uploads '{"content_type":"image/png","size":2097152}')
s3code=$(upload "$work/form2" "$work/big.png" image/png)
if [ "$code" = 201 ] && [ "$s3code" = 400 ] && grep -q 'EntityTooLarge' "$work/s3body"; then
  ok "a file 1 byte over 2 MB -> storage 400 EntityTooLarge"
else bad "oversize upload: form $code, storage $s3code $(head -c 200 "$work/s3body") (want 400 EntityTooLarge)"; fi
s3code=$(upload "$work/form2" "$work/pixel.png" text/html Content-Type=text/html)
if [ "$s3code" = 403 ]; then
  ok "the same form with Content-Type changed to text/html -> storage 403"
else bad "changed Content-Type -> $s3code $(head -c 200 "$work/s3body") (want 403)"; fi

# Forms that were not signed, or were changed after signing, store nothing.
code=$(BODY="$work/form3" call "$admin" POST /api/admin/uploads '{"content_type":"image/png","size":70}')
key3=$(jget "$work/form3" key)
other_key="products/00000000-0000-4000-8000-$(printf '%012d' "$RANDOM").png"
c1=$(curl -sS --max-time 10 -o /dev/null -w '%{http_code}' --form-string "key=$key3" \
  --form-string 'Content-Type=image/png' -F "file=@$work/pixel.png;type=image/png" "$(jget "$work/form3" url)")
c2=$(upload "$work/form3" "$work/pixel.png" image/png "key=$other_key")
forged=$(printf '{"expiration":"2099-01-01T00:00:00Z","conditions":[]}' | base64 | tr -d '\n')
c3=$(upload "$work/form3" "$work/pixel.png" image/png "Policy=$forged")
g1=$(curl -sS --max-time 10 -o /dev/null -w '%{http_code}' "$s3/shoplite/$key3")
g2=$(curl -sS --max-time 10 -o /dev/null -w '%{http_code}' "$s3/shoplite/$other_key")
if [ "$code" = 201 ] && [[ "$c1" == 4* ]] && [ "$c2" = 403 ] && [ "$c3" = 403 ] && [ "$g1" != 200 ] && [ "$g2" != 200 ]; then
  ok "unsigned form -> $c1, key changed -> 403, forged policy -> 403; neither key exists afterwards"
else bad "tampered forms: unsigned $c1 (want 4xx), key changed $c2, forged policy $c3 (want 403); GET $g1 / $g2 (want not 200)"; fi

# 5. A key that was never uploaded is refused by the API.
code=$(call "$admin" POST /api/admin/products "$(product_json "smoke-missing-$run" 1 "products/00000000-0000-4000-8000-000000000000.png")")
if [ "$code" = 422 ] && grep -q '"image_key"' "$work/body"; then
  ok "product with a key that is not in storage -> 422 fields.image_key"
else bad "missing image key -> $code $(head -c 200 "$work/body") (want 422)"; fi

# 6. CORS on storage: the SPA origin may POST, another origin gets no CORS header.
curl -sS --max-time 10 -o /dev/null -D "$work/cors" -X OPTIONS -H "Origin: $origin" \
  -H 'Access-Control-Request-Method: POST' "$s3/shoplite"
curl -sS --max-time 10 -o /dev/null -D "$work/cors-evil" -X OPTIONS -H 'Origin: http://evil.example' \
  -H 'Access-Control-Request-Method: POST' "$s3/shoplite"
allow=$(grep -i '^access-control-allow-origin:' "$work/cors" | tr -d '\r' | cut -d' ' -f2)
evil=$(grep -i '^access-control-allow-origin:' "$work/cors-evil" | tr -d '\r' | cut -d' ' -f2)
if [ "$allow" = "$origin" ] && [ -z "$evil" ]; then
  ok "storage CORS preflight: $origin allowed, http://evil.example not"
else bad "storage CORS: allow-origin for $origin is '$allow', for http://evil.example '$evil'"; fi

# 7. Cache in Redis, and a change is visible at once.
# The cache lives in its own Redis database (config database.redis.cache.database), not db 0.
cache_db=$(cd "$repo" && docker compose exec -T app php artisan tinker \
  --execute 'echo config("cache.default") === "redis" ? config("database.redis.cache.database") : "not-redis";' </dev/null 2>&1 | tail -n 1)
list_keys() { (cd "$repo" && docker compose exec -T redis redis-cli -n "$cache_db" --scan --pattern '*products:v*:list:*' </dev/null | wc -l); }
before=$(list_keys)
code=$(call "$admin" GET "/api/products?q=$name") # a search nobody made before: a new cache entry
keys=$(($(list_keys) - before))
call "$admin" PATCH "/api/admin/products/$id" "{\"name\":\"$name-renamed\"}" >/dev/null
c2=$(call "$admin" GET "/api/products?q=$name")
listed=$(jget "$work/body" data.0.name)
c3=$(call "$customer" GET "/api/products/$id")
shown=$(jget "$work/body" data.name)
if [ "$code" = 200 ] && [ "$keys" = 1 ] && [ "$c2" = 200 ] && [ "$listed" = "$name-renamed" ] && [ "$shown" = "$name-renamed" ]; then
  ok "the new search added 1 list entry in Redis db $cache_db; after a rename the list and the product show the new name"
else bad "cache: list $code, new list keys in redis db '$cache_db': $keys (want 1), after rename list $c2 '$listed', show $c3 '$shown'"; fi

# 8. Stock changes racing: 10 x -1 on stock 5 at the same moment, then 10 x +1.
call "$admin" POST /api/admin/products "$(product_json "smoke-stock-$run" 5)" >/dev/null
stock_id=$(jget "$work/body" data.id)
race() { # race DELTA LABEL: 10 parallel stock changes; prints a summary like " 5x200 5x409"
  local delta=$1 label=$2 i p
  local pids=()
  rm -f "$work/go"
  for i in $(seq 1 10); do
    cp "$admin" "$work/$label$i.jar"
    (
      while [ ! -e "$work/go" ]; do sleep 0.01; done # start line: all 10 fire together
      code=$(BODY="$work/$label$i.body" call "$work/$label$i.jar" POST "/api/admin/products/$stock_id/stock" "{\"delta\":$delta}")
      echo "$code" >"$work/$label$i.code"
    ) &
    pids+=("$!")
  done
  sleep 0.5
  touch "$work/go"
  for p in "${pids[@]}"; do wait "$p"; done # by pid, never a bare wait (F-019)
  cat "$work/$label"*.code | sort | uniq -c | awk '{ printf " %sx%s", $1, $2 }'
}
summary=$(race -1 down)
call "$customer" GET "/api/products/$stock_id" >/dev/null
stock=$(jget "$work/body" data.stock)
if [ "$summary" = " 5x200 5x409" ] && [ "$stock" = 0 ]; then
  ok "10 x (-1) at once on stock 5 ->$summary, stock now 0"
else bad "10 x (-1) on stock 5 ->$summary, stock $stock (want 5x200 5x409, stock 0)"; fi
summary=$(race 1 up)
call "$customer" GET "/api/products/$stock_id" >/dev/null
stock=$(jget "$work/body" data.stock)
if [ "$summary" = " 10x200" ] && [ "$stock" = 10 ]; then
  ok "10 x (+1) at once ->$summary, stock now 10"
else bad "10 x (+1) ->$summary, stock $stock (want 10x200, stock 10)"; fi

echo "smoke-products: $([ $fail -eq 0 ] && echo PASS || echo FAIL)"
exit $fail
