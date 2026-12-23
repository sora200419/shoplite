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
- [ ] README: architecture diagram, screenshots, designs worth reading, `shoplite:demo` in the setup
- [ ] `ci.yml` and `scripts/ci-replay.sh`: `shoplite:demo --hide-passwords` twice, `/docs/api.json` through Nginx
- [ ] Image upload watched in a real browser: the file goes only to the S3 port
- [ ] Clean clone in a new folder, README followed line by line, screenshots taken there

## Verification gate
- [ ] Pest, phpstan, pint; frontend check:lint / type-check / test / build
- [ ] `scripts/lint-smoke.sh`, then the four smoke scripts
- [ ] `scripts/ci-replay.sh 1000:1000` and `1001:1001`
- [ ] Each guard removed alone makes its named test fail, then restored (sha256 equal)
- [ ] `harness-review`
- [ ] BRIEF items ticked only with the evidence recorded here

## Follow-ups (each its own PR)
- [ ] Security advisories reported by `composer audit`: `guzzlehttp/guzzle` (high), `league/commonmark` (medium)
- [ ] Run the smoke scripts in CI and in `scripts/ci-replay.sh` inside one pinned container image (bash, curl, python3 at fixed versions), so the replay runs them with the runner's tools instead of the host's (F-019, F-020: both were runner-only tool behaviour the replay could not show; review R4 of the F-020 PR)
