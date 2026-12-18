# Plan: current slice

## Slice
M3 orders: a server-side cart; placing an order reserves stock in one transaction (no overselling); `Idempotency-Key` makes a repeated or concurrent order request return the same order; unpaid orders are cancelled after 15 minutes by Laravel's scheduler (new `scheduler` service) and their stock returned exactly once; customers can cancel their own pending orders; cart, order list and order pages in the SPA.
Branch `feat/m3-orders`, one commit, merged through a PR. The commit also carries the F-016 postmortem entries in `CLAUDE.md` and `FAILURES.md` that were left uncommitted on main.

Changes from the approved plan:
- The idempotency lookup runs before the transaction, not inside it. Safety is the same either way: the unique index and inserting the order row first decide the race. Outside, the Pest race test can insert the competing order between the lookup and the insert without it being rolled back with the request's own savepoint (Pest runs every test inside a transaction).
- The cart row lock (one cart cannot become two orders) is proved by `scripts/smoke-orders.sh` (10 keys on one cart at once), not by Pest: it needs two real concurrent transactions.
- `ProductCatalog::adjustStock` reaches soft-deleted products only when returning stock (positive delta); taking stock still never touches them.

## Phase 1: data and backend
- [x] Migrations `cart_items` (unique user + product), `orders` (unique user + idempotency_key, index status + expires_at), `order_items` (name and price copied); enums `OrderStatus`, `CancelReason`; `config/shoplite.php` (`order_ttl_minutes` 15)
- [x] `GET /api/cart`, `PUT/DELETE /api/cart/items/{product}` (max 20 lines, 1–99, ≤ stock, deleted products 404 on add, shown unavailable in the cart)
- [x] `POST /api/orders` (`OrderPlacement`: order row first, cart rows locked, stock by conditional update in product id order, prices from the database, unique-index race answered with the existing order), `GET /api/orders` (own, newest first, 10 per page), `GET /api/orders/{id}` (own, else 404)
- [x] `POST /api/orders/{id}/cancel` and `shoplite:cancel-expired-orders` through `OrderCancellation` (row lock, status re-read, stock returned once, paid → 409); scheduled every minute without overlapping; one failing order does not stop the scan
- [x] Error codes `CART_EMPTY`, `IDEMPOTENCY_KEY_REQUIRED`, `ORDER_NOT_PENDING` (`RequestRefused`); rate limits `orders` (10/min) and `cart` (60/min) per user
- [x] Pest tests in `tests/Feature/Orders/` (cart, place, access, cancel, expired)

## Phase 2: frontend, smoke test, CI, docs
- [x] `api/cart.ts`, `api/orders.ts` (Idempotency-Key header through `request`), `stores/cart.ts`, `lib/pendingOrder.ts` (key in sessionStorage until a clear answer), `lib/orderStatus.ts`
- [x] `CartView` (quantities, remove, place order, unknown outcome → "Check again" with the same key, 409 marks the short line), `OrdersView`, `OrderDetailView` (countdown from `seconds_left`, cancel; unknown cancel outcome reloads instead of sending again); "Add to cart" on the product page; nav "Orders" and "Cart (n)"
- [x] Vitest: cart store, `CartView` (key kept, reused, cleared; 409 line), `OrderDetailView` (fake-clock countdown, cancel unknown → reload, not found)
- [x] `scripts/smoke-orders.sh`: 20 customers on stock 1, same key × 10, one cart × 10 keys, 3 cancels per order and 2 scans held at a product row lock then released together, scheduler cancels by itself, other user's order 404, 11th order 429
- [x] `scheduler` service in `docker-compose.yml`; CI and `scripts/ci-replay.sh` start it and run `scripts/smoke-orders.sh`
- [x] `docs/SECURITY.md`, `docs/DATA_MODEL.md`, `docs/BRIEF.md`, `README.md`, `CLAUDE.md` updated

## Verification gate
- [x] Pest, phpstan, pint: all exit 0
- [x] Frontend check:lint / type-check / test / build: all exit 0
- [x] Each guard removed alone makes its named test fail, then restored from a backup (sha256 equal): backend 8 (order row before stock, unique-index catch, re-read under lock, `withTrashed` in cancel and in `adjustStock`, owner scope, `throttle:orders`, price from the database), frontend 2 (same key on "Check again", cancel unknown → reload), smoke 3 (cart row lock → 4 × 201; `WHERE stock >= n` removed → 19 × 500; re-read under lock removed → stock 23 instead of 10). The smoke re-read check first passed with the guard removed: its race never overlapped (F-017), now forced with a held row lock
- [x] `scripts/lint-smoke.sh` in CI and the replay: status codes written one per line (F-008 recurred, now automated); no bare `wait` (F-019)
- [x] First CI run hung in the orders smoke test (a bare `wait` inside `$( )` looped on the runner, F-019; not reproduced locally or in bash 5.1/5.2 containers): smoke scripts now wait by pid, `lint-smoke.sh` refuses the word `wait` in their code except as `wait "$var"`, the script runs under `timeout 300` in CI and the replay. Confirmed: run 50062743852 passed the orders smoke step in 69 s on the runner's bash 5.3.9
- [x] `scripts/smoke-orders.sh`, `scripts/smoke-products.sh` and `scripts/smoke-auth.sh` pass on the dev stack
- [x] Browser walkthrough (SPA on port 5180): add to cart, place order, countdown ticks, cancel returns stock (3 → 5); one user's cart ordered from two tabs → one order, the other tab refused; last unit taken by another buyer → line marked "Out of stock.", nothing ordered; cart, orders and order pages at 375 px without horizontal scroll. Found: a refusal that left the cart empty was not shown (the message sat inside the non-empty cart block); moved above the cart states, Vitest case added and proved by removing the fix
- [x] `scripts/ci-replay.sh 1000:1000` and `1001:1001` pass in parallel (again after the review fixes)
- [x] Review round 1 fixed: a 429/401/419 on "Check again" no longer drops an unknown order outcome (only a 400/409/422 with the order code's own error code refuses the order); `RequestRefused` is not reported to the log; "Add to cart" reloads the cart first and sends nothing if that fails; the open order key is stored per user; the scan's overlap lock expires after 5 minutes (was 24 h); the schedule test checks the cron expression and lock; key regex anchored with `\z`. Each fix has a test that fails without it
- [x] `harness-review` passed (round 2; its two suggestions taken: comment fixed, refusals matched by status and code)
- [x] CI green on the PR (run 50062743852); merged by the owner (60c20a9). The first run on main after the merge failed in the orders smoke test (a cookie jar shared by concurrent requests, F-020); the fix is pending in its own PR (branch `fix/smoke-orders-jar`), confirmed only once a CI run's orders smoke step passes on the runner

## Follow-ups (each its own PR)
- [ ] Run the smoke scripts in CI and in `scripts/ci-replay.sh` inside one pinned container image (bash, curl, python3 at fixed versions), so the replay runs them with the runner's tools instead of the host's (F-019, F-020: both were runner-only tool behaviour the replay could not show; review R4 of the F-020 PR)
