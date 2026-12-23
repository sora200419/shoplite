#!/usr/bin/env bash
# Replays .github/workflows/ci.yml locally on a clean copy of the repository's non-ignored files.
#
#   scripts/ci-replay.sh [UID:GID]     default 1000:1000; GitHub-hosted runners are 1001:1001
#
# The copy is owned by that UID:GID (chown runs in a root container), like a runner's checkout,
# so permission problems that only appear for other users show up here too.
# Differences from CI: compose project "shoplite-ci-<uid>", API_PORT 18000 + uid % 1000,
# S3_PORT 18100 + uid % 1000 and MAILPIT_UI_PORT 18200 + uid % 1000 (18000/18100/18200 for uid
# 1000, 18001/18101/18201 for uid 1001), so neither a running dev stack (ports 8080, 8333, 8025)
# nor a parallel replay for the other uid is disturbed. Replays for the same uid share a directory and
# compose project, so a lock makes a second one for that uid stop at once.
# MUTATE_NO_NPM_HOME=1 removes the frontend HOME/npm cache settings from the copy, to prove the
# replay catches the failure they prevent.
set -uo pipefail
ids=${1:-1000:1000}
run_uid=${ids%%:*}
run_gid=${ids##*:}
src=$(cd "$(dirname "$0")/.." && pwd)
dst=/tmp/shoplite-ci-$run_uid
export COMPOSE_PROJECT_NAME=shoplite-ci-$run_uid
api_port=$((18000 + run_uid % 1000))
s3_port=$((18100 + run_uid % 1000))
mailpit_port=$((18200 + run_uid % 1000))
exec 9>"/tmp/shoplite-ci-$run_uid.lock"
flock -n 9 || { echo "another replay for uid $run_uid is running; not starting"; exit 2; }
fail=0
step() { echo "=== $1"; shift; "$@"; rc=$?; echo "--- exit=$rc"; [ $rc -eq 0 ] || fail=1; return $rc; }
hand_back() { docker run --rm -v "$dst":/w alpine:3 chown -R "$(id -u):$(id -g)" /w; }

if [ -d "$dst" ]; then (cd "$dst" && docker compose down -v >/dev/null 2>&1); hand_back; rm -r "$dst"; fi
mkdir -p "$dst"
(cd "$src" && git ls-files -co --exclude-standard -z) | (cd "$src" && xargs -0 cp --parents -t "$dst")
cd "$dst"
echo "copied $(find . -type f | wc -l) files; vendor=$([ -d backend/vendor ] && echo yes || echo no) node_modules=$([ -d frontend/node_modules ] && echo yes || echo no) .env=$([ -e .env ] && echo yes || echo no)"

# --- env, exactly as both CI jobs do it, plus the port override
cp .env.example .env
sed -i "s/^UID=.*/UID=${run_uid}/; s/^GID=.*/GID=${run_gid}/" .env
echo "API_PORT=${api_port}" >> .env
echo "S3_PORT=${s3_port}" >> .env
echo "MAILPIT_UI_PORT=${mailpit_port}" >> .env
cp backend/.env.example backend/.env
if [ "${MUTATE_NO_NPM_HOME:-0}" = 1 ]; then
  sed -i '/^      HOME: \/tmp$/d; /^      npm_config_cache: /d' docker-compose.yml
  echo "MUTATION: HOME/npm_config_cache lines removed: $(grep -c 'npm_config_cache' docker-compose.yml) left"
fi
docker run --rm -v "$dst":/w alpine:3 chown -R "$run_uid:$run_gid" /w
echo "copy owner: $(stat -c %u:%g "$dst/backend")"

# --- backend job
step build docker compose build app
step versions sh -c "docker compose run --rm --no-deps -T app sh -c 'id; php -r \"echo \\\"PHP \\\", PHP_VERSION, \\\" / phpredis \\\", phpversion(\\\"redis\\\"), PHP_EOL;\"; composer --version' && docker compose config --images"
# The smoke scripts run on this host's bash and curl, not the runner's (CI's Versions step prints those).
step host-tools sh -c 'bash --version | head -n 1; curl --version | head -n 1' # F-019, F-020
step install docker compose run --rm --no-deps -T app composer install --no-interaction --prefer-dist --no-progress -q
step key docker compose run --rm --no-deps -T app php artisan key:generate --no-interaction
step pint docker compose run --rm --no-deps -T app vendor/bin/pint --test
step phpstan docker compose run --rm --no-deps -T app vendor/bin/phpstan analyse --no-progress --memory-limit=512M
step test docker compose run --rm -T app php artisan test
step nginx-up docker compose up -d nginx
step smoke curl --fail --silent --show-error --retry 10 --retry-delay 2 --retry-all-errors --max-time 10 -o /dev/null -w "GET /up on :${api_port} -> %{http_code}\n" "http://localhost:${api_port}/up"
step migrate docker compose exec -T app php artisan migrate --force --no-interaction
step lint-smoke scripts/lint-smoke.sh
step smoke-auth env API_BASE="http://localhost:${api_port}" scripts/smoke-auth.sh
step storage-setup docker compose exec -T app php artisan shoplite:storage-setup
step storage-setup-again docker compose exec -T app php artisan shoplite:storage-setup
step demo docker compose exec -T app php artisan shoplite:demo --hide-passwords
step demo-again docker compose exec -T app php artisan shoplite:demo --hide-passwords
api_docs() {
  curl --fail --silent --show-error --max-time 30 "http://localhost:${api_port}/docs/api.json" \
    | python3 -c 'import json, sys; d = json.load(sys.stdin); assert d["paths"]; print("OpenAPI", d["openapi"], "-", len(d["paths"]), "paths")'
}
step api-docs api_docs # pipefail is set above
step smoke-products env API_BASE="http://localhost:${api_port}" S3_BASE="http://localhost:${s3_port}" scripts/smoke-products.sh
step scheduler-up docker compose up -d scheduler
step smoke-orders env API_BASE="http://localhost:${api_port}" timeout 300 scripts/smoke-orders.sh # as in CI (F-019)
step horizon-up docker compose up -d horizon
step smoke-payment env API_BASE="http://localhost:${api_port}" MAILPIT_BASE="http://localhost:${mailpit_port}" timeout 300 scripts/smoke-payment.sh

# --- frontend job
step frontend docker compose run --rm --no-deps -T frontend sh -c '
  set -e
  echo "Node $(node -v) as $(id -u):$(id -g), HOME=$HOME"
  npm ci --no-fund --no-audit >/dev/null
  npm run check:lint
  npm run type-check
  npm test
  npm run build
'

docker compose down -v --rmi local >/dev/null 2>&1
hand_back
echo "=== CI replay as $ids overall: $([ $fail -eq 0 ] && echo PASS || echo FAIL)"
exit $fail
