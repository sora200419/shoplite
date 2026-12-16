# Plan: current slice

## Slice
M0 walking skeleton: the whole stack starts with one command; nothing user-facing yet.

## Phase 1: infrastructure and backend
- [x] `docker/php/Dockerfile` (PHP-FPM 8.4.28 + pdo_mysql, redis, pcntl, opcache, intl, zip, bcmath, composer)
- [x] `docker/nginx/default.conf` (API on :8080 → php-fpm)
- [x] `docker-compose.yml`: nginx, app, mysql, redis, s3 (SeaweedFS), mailpit, frontend; exact image tags; ports bound to 127.0.0.1
- [x] `backend/` Laravel 13 created via composer inside the app container; `.env.example` points at the compose services
- [x] Pest 4, Larastan 3 (level 6), Pint installed and passing; tests run on MySQL `shoplite_test` (`docker/mysql/init/`)

## Phase 2: frontend and CI
- [x] `frontend/` Vue 3 + Vite 8 + TS + Pinia + Router (create-vue), Tailwind 4, dev proxy for `/api`, `/sanctum`, `/up`
- [x] `.github/workflows/ci.yml` runs the same compose services and image tags

## Verification gate
- [x] `curl http://localhost:8080/up` → 200
- [x] http://localhost:5173 loads and shows "API: up" (checked in a browser)
- [x] `php artisan test` (3 passed), phpstan (no errors), pint --test: all exit 0
- [x] frontend check:lint / type-check / test (3 passed) / build: all exit 0
- [x] CI workflow replayed locally on a clean copy of the repo files: PASS
- [x] CI green on GitHub (run 49732037853 on 3f097e3, 2026-12-16: backend and frontend jobs pass; versions match local)
- [x] `harness-review` passed (round 2, 2026-12-16; CI replayed locally as uid 1000 and 1001 in parallel)
