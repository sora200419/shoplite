# Plan: current slice

## Slice
M4 payment: a mock payment `POST /api/orders/{id}/pay` with its own `Idempotency-Key` marks a pending, unexpired order paid under the same row lock that cancelling and the expiry scan take; the confirmation email is queued on Redis after the payment commits and sent to Mailpit by a new `horizon` service; the Horizon dashboard is for admins only; "Pay now (test payment)" on the order page.
Branch `feat/m4-payment`, cut from main after CI run 50248759850 (9fdca88) passed; the BRIEF "CI green" tick is its own first commit. New dependency `laravel/horizon ^5.52` (approved; installs laravel/horizon v5.52.0, laravel/sentinel v1.1.0, symfony/polyfill-php83 v1.44.1; nothing updated or removed).

Changes from the approved plan:
- The `horizon` service sets `stop_signal: SIGTERM`: the php-fpm image's SIGQUIT is ignored by Horizon, so `docker compose stop` killed it after the grace period (F-023).
- The `app` service gets `MAIL_MAILER: smtp`: a queued mail keeps the mailer name of the process that queued it, so the worker alone having it was not enough.
- `pay` checks that the order is the user's own (404) before it checks the key (400), so a missing key does not tell whether someone else's order exists.
- `scripts/smoke-payment.sh` holds its races in rounds of at most 4 HTTP requests: PHP-FPM runs 5 at once, and more requests at once never reached the lock and got 504 from Nginx (F-022).

## Phase 1: backend
- [x] Migration: `orders.paid_at`, `orders.payment_key`, unique `(user_id, payment_key)`
- [x] `App\Support\OrderPayment`: other-order key lookup (422 `IDEMPOTENCY_KEY_REUSED`), row lock and re-read, same key on the paid order → replay, other key / cancelled / at or past `expires_at` → 409 `ORDER_NOT_PENDING`; unique-index race → 422; email queued in `DB::afterCommit`, a queueing failure logged and the payment still 200
- [x] `IdempotencyKey::from` shared by placing and paying; `POST /api/orders/{order}/pay` with `throttle:payments` (10 per minute per user); `paid_at` in `OrderResource`
- [x] `OrderPaidMail` (Markdown, 3 tries, backoff 10 s / 60 s, 30 s per attempt; product names escaped, `|` as `&#124;`), SMTP timeout 5 s, `config('shoplite.spa_url')` for the order link
- [x] Horizon installed; `HorizonServiceProvider` lets only admins in, in every environment; `horizon:snapshot` every 5 minutes
- [x] Pest: `PayOrderTest`, `OrderPaidMailTest`, `HorizonAccessTest`, `HealthTest` (queue `sync` and mailer `array` in tests)

## Phase 2: services, frontend, smoke test, CI, docs
- [x] `horizon` service in `docker-compose.yml` (Redis queue, Mailpit SMTP, 40 s grace period, SIGTERM); `app` and `scheduler` use the Redis queue
- [x] `payOrder` in `api/orders.ts`, `lib/pendingPayment.ts` (key per user and order in sessionStorage until a clear answer), `OrderDetailView`: "Pay now (test payment)" while pending and not expired, unknown outcome → "Check again" with the same key, refusals clear the key and reload, a final order clears a stale key, paid time and "confirmation email queued"
- [x] Vitest: `pendingPayment.spec.ts`, `OrderDetailView.spec.ts` (paying cases)
- [x] `scripts/smoke-payment.sh`: one key × 10 at once, pay vs cancel and pay vs expiry held at row locks, Horizon stopped and started, access and limits, `/horizon` access; in CI and `scripts/ci-replay.sh` after `horizon` is started
- [x] `docs/SECURITY.md`, `docs/DATA_MODEL.md`, `docs/BRIEF.md`, `README.md`, `CLAUDE.md`; F-022, F-023 in `FAILURES.md`

## Verification gate
- [x] Pest (195 passed, run twice), phpstan, pint: all exit 0
- [x] Frontend check:lint / type-check / test (124 passed) / build: all exit 0
- [x] `scripts/lint-smoke.sh`, then `smoke-auth`, `smoke-products`, `smoke-orders`, `smoke-payment` pass on the dev stack (`smoke-payment` again after the review fixes)
- [x] Each guard removed alone makes its named test fail, then restored from a backup (sha256 equal), in 18 Pest/Vitest guard runs:re-read under lock, expiry boundary, same-key replay, replay checked before expiry, `afterCommit`, try/catch around queueing, unique-index catch, ownership before key, `throttle:payments`, Horizon admin gate, product name as literal text in the mail; SPA: same key on "Check again", refusal matched by status and code, 429/401/419 keep an open key, a final order clears a stale key, a failed reload told with the payment message. The other-order key lookup alone stays green (the unique-index catch answers the same 422: defence in depth); removed together with the catch, its test fails. Smoke: without `lockForUpdate` in the payment, `smoke-payment.sh` fails checks 1–3 (3 emails for one key, 3–4 orders both paid and cancelled per round, expired orders paid); without its exit trap, a SIGTERM during check 4 leaves `horizon` stopped, with it `horizon` runs again
- [x] `scripts/ci-replay.sh 1000:1000` and `1001:1001` pass in parallel (again after the review fixes)
- [x] Browser walkthrough (dev SPA on port 5173): place an order, "Pay now (test payment)" → paid time and "email queued", buttons gone; the email in Mailpit links to `/orders/{id}` on the SPA; `/horizon` with the SPA's session: 403 as customer, dashboard as admin (after `shoplite:make-admin`); order page at 375 px without horizontal scroll
- [x] `harness-review` round 1: R1 (blocking) Markdown in a product name became a link and a remote image in the email: names now written as literal text, test with 7 names fails without the fix; R2 guard evidence recorded above; R3 `smoke-payment.sh` now starts `horizon` again on exit if it stopped it (kill test above); suggestions S2 (replay after the deadline) and S5 (failed reload told with the payment message) taken with tests; S1 (the "email queued" note shows also when queueing failed, a logged known limit), S3 (keys compared case-insensitively) and S6 (Redis without timeouts) recorded in `docs/SECURITY.md` known limits or left (S1, S4)
- [x] While proving R3, Horizon's workers still ran the code from before the R1 fix and failed 2 email jobs (`OrderPaidMail::literal does not exist`): `CLAUDE.md` now says to restart `horizon` after changing code a job runs

## Follow-ups (each its own PR)
- [ ] Run the smoke scripts in CI and in `scripts/ci-replay.sh` inside one pinned container image (bash, curl, python3 at fixed versions), so the replay runs them with the runner's tools instead of the host's (F-019, F-020: both were runner-only tool behaviour the replay could not show; review R4 of the F-020 PR)
- [ ] `scripts/smoke-orders.sh` check 4: hold the lock until MySQL shows the waits, in rounds that fit PHP-FPM's 5 workers, like `smoke-payment.sh` (F-022)
