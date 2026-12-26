# Plan: current slice

## Slice
M6 showcase (with the rest of M5): demo data, an API docs page, a light visual pass over the SPA, a README with architecture and screenshots, and proof that a clean clone runs. No new business features.
Branch `feat/m6-showcase`, cut from main at dce5599 (CI green). New dependency `dedoc/scramble ^0.13.55` (approved; installs dedoc/scramble v0.13.55 and spatie/laravel-package-tools 1.93.3; nothing updated or removed).

## Phase 1: demo data
- [x] `php artisan shoplite:demo` (local and testing only): 12 products with the project's own drawings, a customer and an admin with a new random password on every run (printed once, `--hide-passwords` for CI), one paid, one cancelled and one payable order; safe to run again; the customer's own cart is kept
- [x] `DatabaseSeeder` only runs that command; the old `test@example.com` account with a public default password is gone
- [x] Pest `DemoCommandTest`; `docs/SECURITY.md`, `CLAUDE.md` and code comments name this exception to `shoplite:make-admin`

## Phase 2: API docs
- [x] `/docs/api` and `/docs/api.json` (Scramble, local only): own view with SRI hashes, "Try it" and developer tools off
- [x] Cookie login and CSRF, the error envelope and codes, `Idempotency-Key` and `Retry-After` described
- [x] Pest `ApiDocsTest`: routes both ways, errors, keys, auth, and real responses compared with the document

## Phase 3: frontend
- [x] Tokens in `main.css`, `docs/DESIGN.md`, one look for navigation, cards, buttons, inputs and status badges
- [x] Reproduced, tested, fixed: unknown URL shows a blank page; admin navigation at 375 px; focus after Edit; page number past the last page; same title on every page
- [x] Every page walked at desktop width and 375 px: 35 pages and states (loading, empty, error, unknown outcome, long names) at 1280 and 375 px, measured in the browser: no horizontal scroll, every enabled text at least 5.6:1. Also found and fixed: product names without spaces pushed the product page and the admin list to 560 and 458 px

## Phase 4: README, CI, evidence
- [x] README: architecture diagram, screenshots, designs worth reading, `shoplite:demo` in the setup
- [x] `ci.yml` and `scripts/ci-replay.sh`: `shoplite:demo --hide-passwords` twice, `/docs/api.json` through Nginx
- [x] Image upload watched in a real browser (Edge, in the clean clone, SPA on 25173, S3 on 28333). A 5608-byte WebP; every request with a body from opening the admin page to the saved product:
  - `POST :25173/api/admin/uploads` → 201, JSON, 41 bytes (`content_type`, `size`)
  - `POST :28333/shoplite` → 204, multipart, 7222 bytes: the only request with the file
  - `POST :25173/api/admin/products` → 201, JSON, 136 bytes, with `image_key`
  - the shop then showed the image from `:28333`
- [x] Clean clone of 68e8114 in a new folder with its own compose project, ports and `.env`; every README command in order exited 0 on the first try (only `-T` added, as there was no terminal). Screenshots taken first, then in the browser: demo customer logs in, orders, pays; Mailpit has the email; demo admin creates a product with an image

## Verification gate
- [x] Pest (234), phpstan, pint; frontend check:lint / type-check / test (141) / build: all exit 0, inside both replays below
- [x] `scripts/lint-smoke.sh`, then the four smoke scripts, on the dev stack at 788c303 (before the review fixes) and inside both replays below: all exit 0
- [x] `scripts/ci-replay.sh 1000:1000` and `1001:1001` at dbb5d89, the last code commit: both PASS. The run before it, on the same commit, failed in both frontend steps: `npm ci` had exited 0 with one optional native package missing (rolldown's in one, oxlint's in the other), most likely a failed download on a slow connection
- [x] Each guard removed alone makes its named test fail, then restored (sha256 equal): 9 backend, 7 frontend
- [x] `harness-review`: PASS in round 3 (at 8b68ffc). It found three real problems (F-027). After it, its suggestion about simultaneous repeat runs was reproduced and fixed (dbb5d89, not reviewed again): 7 of 30 runs failed before, 0 of 66 after
- [x] BRIEF items ticked only with the evidence recorded here

## Follow-ups (each its own PR)
- [x] Security advisories reported by `composer audit`: `guzzlehttp/guzzle` (high) 8.7.0 → 8.8.1, `league/commonmark` (medium) 2.10.12 → 2.11.5; `composer audit` exits 0 (branch `chore/composer-advisories`)
- [ ] Run the smoke scripts in CI and in `scripts/ci-replay.sh` inside one pinned container image (bash, curl, python3 at fixed versions), so the replay runs them with the runner's tools instead of the host's (F-019, F-020: both were runner-only tool behaviour the replay could not show; review R4 of the F-020 PR)
