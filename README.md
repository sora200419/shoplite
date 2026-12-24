# ShopLite

A small shop, from catalogue to paid order, built with a Laravel 13 API and a Vue 3 single-page app. It runs on Nginx + PHP-FPM, MySQL, Redis and S3-compatible storage in one Docker Compose stack.

![Product list](docs/images/products.png)

| Paying an order | Managing products |
| --- | --- |
| ![An order waiting for payment, with a countdown](docs/images/order.png) | ![The admin page with the product form and stock changes](docs/images/admin.png) |

| API documentation | On a phone |
| --- | --- |
| ![The generated API docs page](docs/images/api-docs.png) | <img src="docs/images/phone.png" alt="The product list at phone width" width="260"> |

## Architecture

```mermaid
flowchart LR
    browser([Browser])

    subgraph compose[Docker Compose]
        frontend["frontend<br/>Vite dev server, Vue SPA"]
        nginx["nginx"]
        app["app<br/>PHP-FPM, Laravel API"]
        scheduler["scheduler<br/>cancels expired orders"]
        horizon["horizon<br/>queue workers"]
        mysql[("mysql")]
        redis[("redis<br/>cache, rate limits, queue")]
        s3[("s3<br/>SeaweedFS")]
        mailpit["mailpit<br/>catches emails"]
    end

    browser -->|SPA, /api, /sanctum| frontend
    browser -.->|API docs, Horizon| nginx
    browser -.->|reads caught emails| mailpit
    frontend -->|proxies API calls| nginx
    nginx -->|FastCGI| app
    app --> mysql
    app --> redis
    app -->|checks uploads| s3
    browser ==>|"uploads images (signed form), reads them"| s3
    scheduler --> mysql
    scheduler --> redis
    horizon --> redis
    horizon --> mysql
    horizon -->|SMTP| mailpit
```

The SPA and the API share one origin through the Vite proxy, so login uses an HTTP-only session cookie with CSRF protection instead of tokens in the browser. Only `app` can reach the storage service inside the network; the browser reaches its S3 port.

## Designs worth reading

- **No overselling.** Stock only moves through conditional updates that never take it below 0, inside the transaction that creates the order. Twenty customers ordering the last unit at once give exactly one order and stock 0.
  Code: [`OrderPlacement`](backend/app/Support/OrderPlacement.php), [`ProductCatalog::adjustStock`](backend/app/Support/ProductCatalog.php). Tests: [`PlaceOrderTest`](backend/tests/Feature/Orders/PlaceOrderTest.php), and 20 real parallel requests in [`smoke-orders.sh`](scripts/smoke-orders.sh).
- **Safe to send twice.** Placing and paying carry an `Idempotency-Key`, backed by a unique index. A repeat, even at the same moment, gets the same order back. If the answer is lost, the page says the outcome is unknown and "Check again" sends the same key.
  Code: [`OrderPlacement`](backend/app/Support/OrderPlacement.php), [`OrderPayment`](backend/app/Support/OrderPayment.php), [`CartView`](frontend/src/views/CartView.vue). Tests: [`PlaceOrderTest`](backend/tests/Feature/Orders/PlaceOrderTest.php), [`PayOrderTest`](backend/tests/Feature/Orders/PayOrderTest.php).
- **Pay against cancel.** An unpaid order expires after 15 minutes. Paying, cancelling and the expiry scan all lock the order row and read its status again, so exactly one of them wins and the stock comes back at most once.
  Code: [`OrderPayment`](backend/app/Support/OrderPayment.php), [`OrderCancellation`](backend/app/Support/OrderCancellation.php). Tests: [`PayOrderTest`](backend/tests/Feature/Orders/PayOrderTest.php), and requests queued behind a held row lock in [`smoke-payment.sh`](scripts/smoke-payment.sh).
- **Uploads that skip PHP.** The API signs a form for one key, one image type and at most 2 MB; the browser posts the file straight to storage, which enforces those limits. The API checks the stored object before a product may use it.
  Code: [`ProductImages`](backend/app/Support/ProductImages.php). Tests: [`UploadTest`](backend/tests/Feature/Products/UploadTest.php), [`ProductImageTest`](backend/tests/Feature/Products/ProductImageTest.php), and real uploads in [`smoke-products.sh`](scripts/smoke-products.sh).

## Features

| Area | What it does |
| --- | --- |
| Accounts | Register, log in and out with Sanctum cookie sessions; customers and admins; 5 login attempts per minute per email and IP |
| Catalogue | Search, sorting and pages, cached in Redis and refreshed when an admin changes something |
| Cart and orders | Server-side cart, orders with prices copied from the database, cancelling, automatic expiry |
| Payment | A mock payment (no card data, no money), then a confirmation email sent by a queue worker with retries |
| Admin | Create, edit and delete products, upload images, change stock; the queue dashboard at `/horizon` |
| API | One error format, documented with [Scramble](https://scramble.dedoc.co) from the code; tests compare the document with the routes and with real responses |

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
docker compose exec app php artisan shoplite:demo            # demo products, accounts and orders; safe to run again
```

The last command prints the passwords of `demo@shoplite.test` (a customer with an order waiting for payment) and `demo-admin@shoplite.test`. They are random, stored nowhere in plain text, and new on every run.

| What | URL |
| --- | --- |
| Shop | http://localhost:5173 |
| API | http://localhost:8080 (health: `/up`) |
| API docs | http://localhost:8080/docs/api (local only; needs internet, because the viewer comes from a CDN) |
| OpenAPI document | http://localhost:8080/docs/api.json (local only; works offline) |
| Mailpit (caught emails) | http://localhost:8025 |
| Horizon (queue dashboard, admins only, log in through the shop first) | http://localhost:8080/horizon |
| S3 API (SeaweedFS) | http://localhost:8333 |

If a port is taken, change it in `.env`. To make a registered account an admin:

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

The Pest tests use a real MySQL database, not SQLite. The smoke scripts send requests that really overlap, which a test in one process cannot. [CI](.github/workflows/ci.yml) builds the same images and runs all of this; `scripts/ci-replay.sh` runs the same steps locally on a clean copy.

## Configuration
- `.env` (repo root): ports and local database and storage credentials for Docker Compose.
- `backend/.env`: Laravel settings; already points at the compose services.

Neither file is committed; both `.env.example` files hold placeholders only.

## More documentation
[Data model and invariants](docs/DATA_MODEL.md) · [Permissions and threats](docs/SECURITY.md) · [Design](docs/DESIGN.md) · [Goal and scope](docs/BRIEF.md) · [Mistakes made and what they changed](FAILURES.md)

## Known limitations
- Payments are simulated; no real money moves.
- Email goes to Mailpit (local), never to real inboxes.
- Local development only; there is no hosted demo.
- Product images are never deleted from storage (see `docs/SECURITY.md`, known limits).
