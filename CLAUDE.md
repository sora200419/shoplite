# ShopLite

## Mode
MVP / personal work (learning + GitHub portfolio; judged by recruiters, no hard deadline).
Workflow: follow `~/.claude/skills/new-project/SOP.md` for this mode. Goal, scope and milestones: `docs/BRIEF.md`. Entities and invariants: `docs/DATA_MODEL.md`. UI direction and screens: `docs/DESIGN.md`. Permissions, threats and privacy claims: `docs/SECURITY.md`. Current slice: `PLAN.md`.

- MVP: keep it simple (KISS). Write the most direct code that works. The Redis cache, rate limits, queues and S3 storage are in scope only because BRIEF lists them as the showcase; add nothing beyond them for "future scale".
- Money-like paths (stock, orders, payment state) still get concurrency tests and `harness-review` even in MVP mode.

## Stack
- Backend: Laravel (version pinned in `backend/composer.lock`), PHP-FPM (version pinned in `docker/php/Dockerfile`), MySQL 8, Redis, Horizon, Sanctum (SPA cookie auth)
- Frontend: Vue 3 + Vite + TypeScript + Pinia + Vue Router + Tailwind (versions in `frontend/package-lock.json`)
- Storage: SeaweedFS (S3 API; MinIO no longer publishes public images) with access keys from `.env`, public-read bucket `shoplite`, alone on the `storage` network with the app (its filer and master ports have no auth); images go browser → S3 with a signed POST form (S3 POST policy), never through PHP; mail: Mailpit (dev only)
- Everything runs in Docker Compose; the host needs only Docker.
- Hosting: none yet (local Docker Compose only). TODO: decide if a public demo is wanted.

## Common Commands
Run from the repo root inside WSL (`/home/sora/shoplite`).
- Install backend deps: `docker compose run --rm --no-deps app composer install`
- Install frontend deps: `docker compose run --rm --no-deps frontend npm ci`
- Start: `docker compose up -d --build`
- Test (backend, on MySQL `shoplite_test` + Redis): `docker compose exec app php artisan test`
- Static analysis: `docker compose exec app vendor/bin/phpstan analyse --memory-limit=512M`
- Lint (backend): `docker compose exec app vendor/bin/pint --test`
- Frontend checks: `docker compose run --rm --no-deps frontend npm run check:lint` (also `type-check`, `test`, `build`)
- Migrate: `docker compose exec app php artisan migrate`
- Demo data (12 products with images, a customer, an admin, three orders; needs `storage-setup` first; `APP_ENV` local or testing only; safe to repeat, each run prints new random passwords): `docker compose exec app php artisan shoplite:demo` (`db:seed` runs the same)
- Make an admin (the only way apart from the demo admin of `shoplite:demo`; the user must have registered): `docker compose exec app php artisan shoplite:make-admin {email}`
- Create the image bucket (safe to repeat; after a fresh s3 volume): `docker compose exec app php artisan shoplite:storage-setup`
- Auth smoke test on the running, migrated stack (CSRF 419, full flow, 429 on Redis, 10 registrations of one email sent at once): `scripts/smoke-auth.sh` (`API_BASE=http://localhost:PORT` for another port)
- Products smoke test after `storage-setup` (anonymous storage writes 403, signed upload and S3's own limits, Redis cache, 10 stock changes at once): `scripts/smoke-products.sh` (`API_BASE`, `S3_BASE` for other ports). It leaves a throwaway admin `smoke-admin-*` on that database.
- Orders smoke test with the `scheduler` service running (20 orders at once for stock 1, same-key and same-cart races, 2 cancels per order and 2 expiry scans in 5 rounds of 2 orders, all blocked behind a held product row lock until MySQL shows their 6 lock waits, scheduler cancels an expired order, other user's order 404, 11th order 429): `scripts/smoke-orders.sh` (`API_BASE` for another port). It leaves throwaway accounts `smoke-order-*` (one admin), their products and orders.
- Payment smoke test with the `scheduler` and `horizon` services running (one payment key 10 times at once → one payment and one email; a payment and a cancel per order held at a row lock in rounds of 2 orders, because PHP-FPM runs only 5 requests at once; payments and scans held while the orders expire; Horizon stopped → no email, started → the email; other user 404, key reuse 422, 11th payment 429, `/horizon` admin only): `scripts/smoke-payment.sh` (`API_BASE`, `MAILPIT_BASE` for other ports). It leaves throwaway accounts `smoke-pay-*` (one admin), their products, orders and emails.
- Queue worker and dashboard: the `horizon` service runs `php artisan horizon` (stopped with SIGTERM, which lets the job in hand finish); dashboard http://localhost:8080/horizon for admins, after logging in through the SPA. Its workers keep the code they loaded at start: after changing backend code that a job runs (mails, their views' helpers), `docker compose restart horizon` before testing it, or those jobs fail with the old classes.
- Cancel expired orders now (the `scheduler` service runs it every minute): `docker compose exec app php artisan shoplite:cancel-expired-orders`
- Replay CI locally: `scripts/ci-replay.sh 1000:1000` and `scripts/ci-replay.sh 1001:1001` (the GitHub runner's ids, read from the first CI run's `id` output). It runs the CI steps on a clean copy of `git ls-files -co --exclude-standard`, since empty folders and ignored files do not exist in a clone. Run it from a script file, never piped into `bash -s`: `docker compose run` reads stdin and swallows the rest of the script.

## Environments
| | Local | Staging | Production |
| --- | --- | --- | --- |
| URL | API http://localhost:8080, SPA http://localhost:5173 | none | none |
| Secrets from | `.env` and `backend/.env` (ignored) | — | — |

- CI: `.github/workflows/ci.yml` builds and runs the same Docker Compose services (backend: pint, phpstan, pest on MySQL + Redis, nginx `/up` smoke check, `scripts/lint-smoke.sh` (status codes one per line, F-008; the word `wait` only as `wait "$pid"`, F-019; every `burst` job and the background jobs in a `for` loop that its line-based check follows its own cookie jar, F-020), migrate + `scripts/smoke-auth.sh`, `shoplite:storage-setup` twice + `scripts/smoke-products.sh`, `scheduler` up + `scripts/smoke-orders.sh`, `horizon` up + `scripts/smoke-payment.sh`; frontend: check:lint, type-check, test, build). Runtime versions are pinned exactly in `docker-compose.yml` and `docker/php/Dockerfile`: PHP 8.4.28, phpredis 6.3.0, Composer 2.11.3, extension installer 2.13.4, Node 24.24.0, MySQL 8.4.13, Redis 7.4.12, Nginx 1.28.3, SeaweedFS 4.57, Mailpit 1.27.11. Not pinned: Debian `git`/`unzip` (used only by Composer to download packages). CI prints the versions it ran with; compare them with local after Dockerfile changes.
- CI runs as uid 1001 (GitHub runner), local as 1000: replay with both uids (see "Replay CI locally") after changing Docker or CI files.

## Conventions
- API errors: `{ "error": { "code": "SNAKE_CASE", "message": "...", "fields"?: { "field": ["..."] } } }`, rendered for every exception under `/api` (any letter case) by `backend/app/Support/ApiError.php`; every code is listed in `backend/app/Support/ErrorCode.php` and mirrored in `frontend/src/types/api.ts`.
- Auth: Sanctum SPA cookie sessions; the SPA calls the API only through `frontend/src/api/http.ts` (CSRF cookie, timeout, error parsing). Admin routes use `can:admin`.
- Validation: Laravel Form Requests on the server; the frontend shows the server's field errors.
- Money: integer minor units (cents) in `*_cents` columns, never float.
- Demo data and demo accounts come from `shoplite:demo` (images in `backend/database/seeders/images/`), test data from the factories; never paste passwords in chat.
- Tests use `travel()` / `Carbon::setTestNow`, never the real date.
- Logs never contain secrets, tokens, cookies or personal data.
- Every external call (S3 storage, mail) has a timeout and an error message that names the cause.

## Git
- Branches: `feat/…`, `fix/…`, `chore/…`.
- Conventional Commits (`feat(scope): …`); one slice per commit.
- Never commit `.env*` (except `.env.example`), keys or build output.

## Project Structure
- `backend/` Laravel API · `frontend/` Vue SPA · `docker/` images and nginx config · `docs/` brief, data model, design, security.

## Red Lines
- Stock, orders, payment state, identity and roles: Plan first, test concurrency / replay / expiry / reordering, then `harness-review`.
- Take the current user from the session, never from the request body; prices are read from the database, never from the client.
- Secrets only in `.env` (ignored); `.env.example` keeps placeholders.
- Database changes only through migrations.

# Mishaps and Prevention Rules
<!-- Project-specific lessons from harness-postmortem. One rule, at most 2 sentences, with date and source. -->
- **[2026-12-14] Searches skip secrets files**: When searching this repo with grep, rg or find → exclude `.env*` in the command itself (`--exclude='.env*'`); never search first and filter the printed output. (F-001)
- **[2026-12-14] Test env overrides set $_SERVER too**: When `backend/phpunit.xml` overrides a setting (DB, Redis, cache) → add both `<env force="true">` and `<server force="true">`, because Laravel's env() reads `$_SERVER` first, and keep `HealthTest` asserting the effective values. (F-003)
- **[2026-12-14] MySQL init scripts work sourced or executed**: When editing `docker/mysql/init/*.sh` → keep all work inside a `( … )` subshell and prove it on a fresh volume at mode 644 and 755, plus one broken-SQL run that must exit non-zero. (F-004)
- **[2026-12-16] Guard checks remove every layer**: When a guard check removes a protection and its test stays green → find every layer that gives the same protection (grep `vendor/` for the framework's own call, e.g. `SessionGuard::updateSession`) and remove them together, restoring each from a backup. (F-007)
- **[2026-12-17] Reset guards between auth requests in one test**: When a Pest test signs a user in, switches user, or logs out and then sends a request that must see the new state → use `signIn($user)` from `tests/Pest.php` (or `forgetGuards()` after logout), never a bare `actingAs($user)`, because the `sanctum` guard and default guard keep the earlier request's state. (F-009)
- **[2026-12-16] Error flags from a one-shot load must clear**: When a store keeps an error from a one-time load (e.g. `loadError` from `/api/user`) → clear it on every later success that proves recovery, retry the load while it is set, and test "fails, then succeeds". (F-010)
- **[2026-12-17] Change directory before backgrounding jobs**: When a shell line starts jobs with `&` → run `cd <dir> || exit` as its own statement first (never `cd <dir> && (A) & (B)`, where `&&` binds the `cd` to A's job only), and print each job's own exit code. (F-011)
- **[2026-12-17] Prove storage limits with a real request**: When a plan or doc relies on storage refusing something (size, type, key, auth) → send the request that must be refused to the real SeaweedFS before writing it down, and keep that request in `scripts/smoke-products.sh`. (F-012)
- **[2026-12-17] Read Redis db and prefix from config**: When a script or test inspects Redis keys written by Laravel → read the connection's database and prefix from config (`database.redis.cache.database`, cache prefix), never assume db 0. (F-013)
- **[2026-12-17] Deltas and after-commit hooks never invite a repeat**: When a client sends a non-idempotent change (stock delta, create) and gets no answer or a 5xx → show "outcome unknown", reload the real state and clear the input; when an `afterCommit` step fails → log it and keep the success answer. (F-014)
- **[2026-12-17] Bound numeric route ids**: When a route takes a numeric id → constrain it to `[0-9]{1,18}` and test a 20-digit id answers 404. (F-015)
- **[2026-12-17] Isolate services with keyless ports**: When adding a compose service that opens any port without auth → put it on its own network with only its clients, and add a smoke check from another container that must fail to reach it. (F-015)
- **[2026-12-18] Every concurrent request gets its own cookie jar**: When a smoke script sends requests at the same time (burst, `&`, `xargs -P`) → give each one its own copy of the jar named by its job number (`jar_copies`), also inside helpers the lint cannot follow, because the runner's curl truncates a jar before rewriting it and a request reading it then gets 419. (F-020)
- **[2026-12-21] Worker services set their stop signal**: When a compose service runs something other than php-fpm on the php image (Horizon, a queue worker) → set its `stop_signal` to the signal that process stops gracefully on (SIGTERM for Horizon; the image's SIGQUIT is php-fpm's) and prove `docker compose stop` exits 0 within the grace period. (F-023)
- **[2026-12-21] Smoke checks count only their own rows**: When a smoke check asserts on a count the app reports or the database holds (orders a scan found, rows, lock waits) → count only the rows this run created (by id, product or connection), or assert a lower bound, because the dev database keeps earlier runs' orders that expire and get swept meanwhile. (F-025)
- **[2026-12-17] Local git runs in WSL, one step at a time**: When running git on this repo → use WSL git for everything except push/fetch with credentials, and chain dependent steps with `&&` (bash) or `if ($?)` (PowerShell), never `;`. (F-016)
- **[2026-12-23] Repeatable commands recognise rows by something nobody can edit**: When a command must be safe to run again → recognise what it created by a marker users and admins cannot change (not a name, image or price), and test a run after editing each editable field. (F-027)
- **[2026-12-23] Late answers never navigate**: When a view changes the route by itself after loading data (not after a form the user submitted) → invalidate the request on unmount, and test an answer that arrives after the user has moved to another page. (F-027)
- **[2026-12-23] Open script-rendered pages in a browser**: When changing a page that a client script renders (`/docs/api`) → open it in a real browser and read its content before calling it done; a 200 and the right tags prove nothing. (F-028)
