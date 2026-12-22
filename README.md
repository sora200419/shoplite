# ShopLite

A small shop built with Laravel (API) and Vue 3 (SPA), running on Nginx + PHP-FPM, MySQL, Redis and S3-compatible storage (SeaweedFS) in Docker Compose. Work in progress.

## What works now
- Walking skeleton (M0): one `docker compose` stack with Nginx, PHP-FPM 8.4 (Laravel 13), MySQL 8.4, Redis 7.4, SeaweedFS, Mailpit and a Vite dev server (and a `scheduler` container running Laravel's scheduler since M3, a `horizon` container running the queue since M4).
- `GET /up` health check (used by CI and the smoke tests).
- Accounts (M1): register, log in, log out and "who am I" (`/api/register`, `/api/login`, `/api/logout`, `/api/user`) with Laravel Sanctum cookie sessions and CSRF protection. Logins are limited to 5 attempts per minute per email and IP (counter in Redis). Every API error has one shape: `{ "error": { "code", "message", "fields"? } }`.
- Roles: everyone who registers is a customer; an existing user becomes an admin only through `php artisan shoplite:make-admin {email}`.
- Vue pages for logging in, registering and the own account, with the server's field errors, a countdown after too many attempts, and route guards.
- Products (M2): a public catalogue with search, sorting and pages (`/api/products`), cached in Redis and up to date the moment an admin changes something. Admins create, edit and delete products and change stock (`/api/admin/products`); stock only moves by atomic conditional updates, so it never goes below 0 even when changes race.
- Product images go from the browser straight to S3 storage (SeaweedFS) with a form the API signs for one key, one image type and at most 2 MB; PHP never handles the file. Writes through the S3 API need access keys and anyone may read the images; SeaweedFS's other, keyless ports are reachable only from the app container (and the Docker host itself).
- Vue pages: the product list (home), product details, and `/admin/products` for admins (create and edit with image upload, stock changes, delete).
- Cart and orders (M3): a server-side cart (`/api/cart`, up to 20 products, 1–99 of each, current prices). Placing an order (`POST /api/orders`) turns the cart into an order in one transaction, with prices copied from the database and stock taken by atomic conditional updates, so 20 customers ordering the last unit at once give exactly one order. Each order attempt carries an `Idempotency-Key`: sending it again, even at the same moment, returns the same order instead of a second one. An order must be paid within 15 minutes; otherwise the `scheduler` service cancels it within about a minute and returns its stock. Customers can cancel a pending order themselves; a cancel and the expiry scan racing return the stock exactly once. Placing and cancelling orders is limited to 10 per minute per user.
- Vue pages for the cart, the order list and the order details (countdown to the payment deadline, cancel). If the answer to "Place order" is lost, the page says the outcome is unknown and "Check again" re-sends the same key, so it can never place a second order.
- Payment (M4): a mock payment (`POST /api/orders/{id}/pay`, no card data, no money) marks a pending order paid. It carries its own `Idempotency-Key`, so a repeated or concurrent payment pays once and sends one email; an order that was cancelled or reached its deadline is refused, and paying, cancelling and the expiry scan racing leave exactly one outcome. The confirmation email is queued on Redis after the payment commits and sent to Mailpit by the `horizon` worker (retried on failure); admins see the queue at `/horizon`. The order page has "Pay now (test payment)" and, if the answer is lost, "Check again" with the same key.
- Backend tests (Pest) run against a real MySQL test database, not SQLite. Against the running stack, `scripts/smoke-auth.sh` checks CSRF, the full login flow, the rate limit on real Redis and 10 registrations of one email sent at once, `scripts/smoke-products.sh` checks the storage access rules, the signed upload, the Redis cache and 10 stock changes sent at once, `scripts/smoke-orders.sh` sends concurrent orders and cancels and checks the scheduler, and `scripts/smoke-payment.sh` races payments against each other, cancels and expiry, and checks the emails in Mailpit and a Horizon restart.
- CI (GitHub Actions) builds the same images and runs Pint, Larastan, Pest, an Nginx smoke check, the four smoke tests, and the frontend lint, type-check, tests and build.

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
| Horizon (queue dashboard, admins only, log in through the SPA first) | http://localhost:8080/horizon |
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
scripts/smoke-orders.sh      # same, with the scheduler service running
scripts/smoke-payment.sh     # same, with the horizon service running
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
