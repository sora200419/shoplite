# Brief: ShopLite

## Goal
A small shop (catalogue → cart → order → mock payment → email) built with Laravel and Vue 3, to learn the standard PHP "front/back split" stack and to show it on GitHub. It deliberately uses each layer of that stack once: Nginx + PHP-FPM, MySQL, Redis (cache, rate limit, queue), Horizon, S3-compatible storage, Docker Compose, GitHub Actions.

## Who uses or judges it
Recruiters and interviewers reading the GitHub repo; the author, for learning.

## Deadline
None (no hard deadline).

## Core user path
1. Register and log in.
2. Browse and search products.
3. Add to cart and place an order (stock reserved, no overselling).
4. Pay with the mock payment within 15 minutes, or the order is cancelled and stock returned.
5. Receive a confirmation email.
6. Admin: manage products and upload images.

## Acceptance criteria
- [x] `docker compose up -d --build` plus the documented setup commands bring up the whole stack from a clean clone.
- [x] 20 concurrent orders on a product with stock 1 produce exactly one order and stock 0.
- [x] Re-sending an order with the same `Idempotency-Key` returns the same order.
- [x] An unpaid order is cancelled after 15 minutes and its stock returned; pay and cancel racing leaves exactly one outcome. (Cancelled within about a minute after 15 minutes, stock returned once even when a customer cancel races the scan; `scripts/smoke-payment.sh` races payments against cancels and against expiry with the rows held until all requests wait, and every order ends with exactly one outcome.)
- [x] Login and order endpoints are rate limited.
- [x] Image upload goes browser → S3 storage (SeaweedFS) with a presigned POST form (an S3 POST policy that also limits type and size), not through PHP.
- [x] CI green: pint, phpstan, pest, frontend lint / type-check / test / build.
- [x] README shows architecture, screenshots and how to run it.

## Out of scope (not doing)
- Real payments, real email delivery, deployment to the internet.
- Multi-currency, coupons, shipping, refunds, inventory history.
- Meilisearch / Elasticsearch, Kafka / RabbitMQ, Octane / Swoole.

## Milestones
| Date | Milestone | Done when |
| --- | --- | --- |
| — | M0 walking skeleton | Compose up, `/up` 200, SPA loads, CI green |
| — | M1 auth | Register/login/logout, roles, login rate limit |
| — | M2 products | CRUD, search, cache, presigned upload |
| — | M3 orders | Stock lock, idempotency, timeout cancel (scheduler) |
| — | M4 payment | Mock pay, queued email, Horizon |
| — | M5 frontend | All screens wired to the API |
| — | M6 showcase | OpenAPI docs, seed data, README, tag v0.1.0 |

## Deliverables
- [x] Public repository with README (architecture diagram, screenshots, run instructions)
- [x] OpenAPI docs page (`/docs/api`)
- [x] Demo seed account (`shoplite:demo`)

## Open questions
- Public demo hosting: not planned; TODO if wanted later.

## Demo / delivery script
1. `docker compose up -d --build`, run migrations and seed.
2. Open http://localhost:5173, register, add two products to the cart, place an order.
3. Pay; open Mailpit at http://localhost:8025 and show the email.
4. Place another order, leave it unpaid, show it cancelled after the timeout.
5. Log in as admin, create a product with an image.
