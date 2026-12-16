# Plan: current slice

## Slice
M1 auth: register, log in, log out and "who am I" with Sanctum SPA cookie sessions; `customer` and `admin` roles; login rate limit; one API error envelope; login and register pages in the SPA.
Branch `feat/m1-auth`, one commit, merged through a PR.

## Phase 1: data and backend
- [x] Dependency: `laravel/sanctum:^4.5` only (no `install:api`, no token table); lockfile checked for other changes
- [x] Migration `add_role_to_users_table` (`role` string, default `customer`); `App\Enums\Role`; `User` casts `role`, `isAdmin()`, `role` not fillable; factory `admin()` state
- [x] Routes in `routes/api.php`: `POST /api/register` (201), `POST /api/login` (200, `throttle:login`), `POST /api/logout` (204), `GET /api/user` (200); `statefulApi()` in `bootstrap/app.php`
- [x] Error envelope `{ error: { code, message, fields? } }` for every `/api/*` exception (`App\Support\ApiError`), codes in `App\Support\ErrorCode`
- [x] `AuthController`: session renewed on login and register, invalidated on logout; user only from the session; 400 `SESSION_REQUIRED` without a session; concurrent duplicate email → 422, never 500
- [x] Form Requests: email trimmed and lower-cased, password min 8 (max 72) and confirmed, unique email
- [x] `RateLimiter::for('login')`: 5 per minute per lower-case email + IP; `Gate::define('admin')`
- [x] `php artisan shoplite:make-admin {email}` (non-zero exit for an unknown email)
- [x] `SANCTUM_STATEFUL_DOMAINS` in `docker-compose.yml` and `phpunit.xml`
- [x] Pest tests in `tests/Feature/Auth/` (register, login, rate limit, session, role, make-admin)

## Phase 2: frontend, smoke test, CI, docs
- [x] `src/types/api.ts`, `src/api/http.ts` (fetch, CSRF cookie, one retry on 419, timeout, error parsing), Pinia `src/stores/auth.ts`
- [x] `LoginView` (field errors, disabled while sending, 429 countdown), `RegisterView`, `AccountView`; route guards (`requiresAuth`, `guestOnly`, safe `?redirect=`); nav with name, role badge and log out
- [x] Vitest: http wrapper, auth store, LoginView, redirect
- [x] `scripts/smoke-auth.sh` on the real stack: no origin → 400, no CSRF token → 419, full flow, 6 logins → 429 on Redis, 10 registrations of one email sent at once → one 201
- [x] CI and `scripts/ci-replay.sh`: migrate, then `scripts/smoke-auth.sh`
- [x] `docs/SECURITY.md`, `README.md`, `CLAUDE.md` updated

## Verification gate
- [ ] Pest, phpstan, pint: all exit 0
- [ ] Frontend check:lint / type-check / test / build: all exit 0
- [ ] Each guard removed alone makes its named test fail, then restored from a backup: `throttle:login`, `role` kept out of fillable, the `admin` Gate, `session()->regenerate()` on login, the unique-violation catch
- [ ] `scripts/smoke-auth.sh` passes on the dev stack
- [ ] Browser walkthrough: register → name in nav → log out → log in → wrong password → 429 countdown → `make-admin` → admin badge
- [ ] `scripts/ci-replay.sh 1000:1000` and `1001:1001` pass in parallel
- [ ] `harness-review` passed
- [ ] CI green on the PR; merged by the owner
