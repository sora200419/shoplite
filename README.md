# ShopLite

A small shop built with Laravel (API) and Vue 3 (SPA), running on Nginx + PHP-FPM, MySQL, Redis and S3-compatible storage (SeaweedFS) in Docker Compose. Work in progress.

## What works now
- Walking skeleton (M0): one `docker compose` stack with Nginx, PHP-FPM 8.4 (Laravel 13), MySQL 8.4, Redis 7.4, SeaweedFS, Mailpit and a Vite dev server.
- `GET /up` health check; the Vue home page calls it through the Vite proxy and shows whether the API is up.
- Accounts (M1): register, log in, log out and "who am I" (`/api/register`, `/api/login`, `/api/logout`, `/api/user`) with Laravel Sanctum cookie sessions and CSRF protection. Logins are limited to 5 attempts per minute per email and IP (counter in Redis). Every API error has one shape: `{ "error": { "code", "message", "fields"? } }`.
- Roles: everyone who registers is a customer; an existing user becomes an admin only through `php artisan shoplite:make-admin {email}`.
- Vue pages for logging in, registering and the own account, with the server's field errors, a countdown after too many attempts, and route guards.
- Backend tests (Pest) run against a real MySQL test database, not SQLite. `scripts/smoke-auth.sh` checks CSRF, the full login flow, the rate limit on real Redis and 10 registrations of one email sent at once against the running stack.
- CI (GitHub Actions) builds the same images and runs Pint, Larastan, Pest, an Nginx smoke check, the auth smoke test, and the frontend lint, type-check, tests and build.

## Run it
Needs Docker with Compose v2. On Windows, clone inside WSL (not under `/mnt/c`) for fast file access.

```bash
cp .env.example .env                    # replace every replace-me value; set UID/GID to `id -u` / `id -g`
cp backend/.env.example backend/.env    # nothing to edit: DB credentials come from .env via docker-compose
docker compose run --rm --no-deps app composer install
docker compose run --rm --no-deps app php artisan key:generate
docker compose run --rm --no-deps frontend npm ci
docker compose up -d --build
docker compose exec app php artisan migrate
```

| What | URL |
| --- | --- |
| SPA | http://localhost:5173 |
| API | http://localhost:8080 (health: `/up`) |
| Mailpit (caught emails) | http://localhost:8025 |
| S3 API (SeaweedFS) | http://localhost:8333 |

To get an admin, register in the SPA first, then promote that account:

```bash
docker compose exec app php artisan shoplite:make-admin you@example.com
```

## Checks
```bash
docker compose exec app php artisan test
docker compose exec app vendor/bin/phpstan analyse --memory-limit=512M
docker compose exec app vendor/bin/pint --test
docker compose run --rm --no-deps frontend sh -c "npm run check:lint && npm run type-check && npm test && npm run build"
scripts/smoke-auth.sh    # against the running, migrated stack
```

## Configuration
- `.env` (repo root): ports and local database credentials for Docker Compose.
- `backend/.env`: Laravel settings; already points at the compose services.
Neither file is committed; both `.env.example` files hold placeholders only.

## Known limitations
- Payments are simulated; no real money moves.
- Email goes to Mailpit (local), never to real inboxes.
- Local development only; there is no hosted demo.
