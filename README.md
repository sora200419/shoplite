# ShopLite

A small shop built with Laravel (API) and Vue 3 (SPA), running on Nginx + PHP-FPM, MySQL, Redis and S3-compatible storage (SeaweedFS) in Docker Compose. Work in progress.

## What works now
- Walking skeleton (M0): one `docker compose` stack with Nginx, PHP-FPM 8.4 (Laravel 13), MySQL 8.4, Redis 7.4, SeaweedFS, Mailpit and a Vite dev server.
- `GET /up` health check; the Vue home page calls it through the Vite proxy and shows whether the API is up.
- Backend tests (Pest) run against a real MySQL test database, not SQLite.
- CI (GitHub Actions) builds the same images and runs Pint, Larastan, Pest, an Nginx smoke check, and the frontend lint, type-check, tests and build.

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

## Checks
```bash
docker compose exec app php artisan test
docker compose exec app vendor/bin/phpstan analyse --memory-limit=512M
docker compose exec app vendor/bin/pint --test
docker compose run --rm --no-deps frontend sh -c "npm run check:lint && npm run type-check && npm test && npm run build"
```

## Configuration
- `.env` (repo root): ports and local database credentials for Docker Compose.
- `backend/.env`: Laravel settings; already points at the compose services.
Neither file is committed; both `.env.example` files hold placeholders only.

## Known limitations
- Payments are simulated; no real money moves.
- Email goes to Mailpit (local), never to real inboxes.
- Local development only; there is no hosted demo.
