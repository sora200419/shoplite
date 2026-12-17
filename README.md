# ShopLite

A small shop built with Laravel (API) and Vue 3 (SPA), running on Nginx + PHP-FPM, MySQL, Redis and S3-compatible storage (SeaweedFS) in Docker Compose. Work in progress.

## What works now
- Walking skeleton (M0): one `docker compose` stack with Nginx, PHP-FPM 8.4 (Laravel 13), MySQL 8.4, Redis 7.4, SeaweedFS, Mailpit and a Vite dev server.
- `GET /up` health check (used by CI and the smoke tests).
- Accounts (M1): register, log in, log out and "who am I" (`/api/register`, `/api/login`, `/api/logout`, `/api/user`) with Laravel Sanctum cookie sessions and CSRF protection. Logins are limited to 5 attempts per minute per email and IP (counter in Redis). Every API error has one shape: `{ "error": { "code", "message", "fields"? } }`.
- Roles: everyone who registers is a customer; an existing user becomes an admin only through `php artisan shoplite:make-admin {email}`.
- Vue pages for logging in, registering and the own account, with the server's field errors, a countdown after too many attempts, and route guards.
- Products (M2): a public catalogue with search, sorting and pages (`/api/products`), cached in Redis and up to date the moment an admin changes something. Admins create, edit and delete products and change stock (`/api/admin/products`); stock only moves by atomic conditional updates, so it never goes below 0 even when changes race.
- Product images go from the browser straight to S3 storage (SeaweedFS) with a form the API signs for one key, one image type and at most 2 MB; PHP never handles the file. Writes through the S3 API need access keys and anyone may read the images; SeaweedFS's other, keyless ports are reachable only from the app container (and the Docker host itself).
- Vue pages: the product list (home), product details, and `/admin/products` for admins (create and edit with image upload, stock changes, delete).
- Backend tests (Pest) run against a real MySQL test database, not SQLite. Against the running stack, `scripts/smoke-auth.sh` checks CSRF, the full login flow, the rate limit on real Redis and 10 registrations of one email sent at once, and `scripts/smoke-products.sh` checks the storage access rules, the signed upload, the Redis cache and 10 stock changes sent at once.
- CI (GitHub Actions) builds the same images and runs Pint, Larastan, Pest, an Nginx smoke check, both smoke tests, and the frontend lint, type-check, tests and build.

## Run it
Needs Docker with Compose v2. On Windows, clone inside WSL (not under `/mnt/c`) for fast file access.

```bash
cp .env.example .env                    # replace every replace-me value (S3 keys: openssl rand -hex 16 / 32); set UID/GID to `id -u` / `id -g`
cp backend/.env.example backend/.env    # nothing to edit: DB credentials come from .env via docker-compose
docker compose run --rm --no-deps app composer install
docker compose run --rm --no-deps app php artisan key:generate
docker compose run --rm --no-deps frontend npm ci
docker compose up -d --build
docker compose exec app php artisan migrate
docker compose exec app php artisan shoplite:storage-setup   # creates the image bucket; safe to run again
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
scripts/smoke-auth.sh        # against the running, migrated stack
scripts/smoke-products.sh    # same, after storage-setup
```

## Configuration
- `.env` (repo root): ports and local database credentials for Docker Compose.
- `backend/.env`: Laravel settings; already points at the compose services.
Neither file is committed; both `.env.example` files hold placeholders only.

## Known limitations
- Payments are simulated; no real money moves.
- Email goes to Mailpit (local), never to real inboxes.
- Local development only; there is no hosted demo.
- Product images are never deleted from storage (see `docs/SECURITY.md`, known limits).
