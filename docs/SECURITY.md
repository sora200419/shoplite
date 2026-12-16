# Security: ShopLite

<!-- Any change to a claim here must be made in README, UI text and code comments in the same change. -->

## Assets to protect
- User accounts (password hashes, sessions), admin role.
- Stock and order state (the "money-like" data: overselling or double-cancel is a real bug even with mock payments).
- Personal data: email, name.

## Roles and permissions
| Role | Can read | Can change | Cannot |
| --- | --- | --- | --- |
| Anonymous | Product list and detail | Register, log in | Cart, orders, admin |
| Customer (own data) | Own profile, cart, orders | Own cart, place and pay own orders | Other users' carts/orders; products; Horizon |
| Admin | Everything above, all products, Horizon | Products and images | Pay or cancel other users' orders |

Everyone who registers is a customer. The only way to make an admin is `php artisan shoplite:make-admin {email}` on the server, for a user who has already registered; no admin password exists in any file. Admin routes use the `can:admin` middleware (the `admin` Gate in `AppServiceProvider`).

## Threats
| Threat | Where | Defence | Test |
| --- | --- | --- | --- |
| Accessing another user's order by id (IDOR) | `GET/POST /api/orders/{id}` | Policy: owner from session | Feature test: other user gets 404/403 |
| Replay / double submit | `POST /api/orders` | `Idempotency-Key` + unique index | Same key twice → same order; concurrent same key |
| Overselling | Place order | Row lock + conditional `stock >= qty` update | 20 concurrent orders on stock 1 |
| Pay vs timeout cancel race | Pay endpoint, cancel job | Same row lock + status re-read | Concurrent pay and cancel → one outcome |
| Client-supplied price or user id | Order, cart | Prices from DB, user from session | Request with extra `price`/`user_id` is ignored |
| Brute-force login | `POST /api/login` | 5 attempts per minute per (lower-case email, client IP), counter in Redis, then 429 with `Retry-After`; the 6th is refused even with the right password | Pest `LoginRateLimitTest` (6th → 429, other spellings and `/api/login/` share the bucket, free again after 61 s); `scripts/smoke-auth.sh`: 6 wrong logins from 6 sessions → 401 ×5, 429, on real Redis |
| CSRF on cookie auth | All state-changing routes | Sanctum SPA CSRF cookie (`X-XSRF-TOKEN`) for requests from the stateful domain (`SANCTUM_STATEFUL_DOMAINS`); register and login without that origin get no session and are refused with 400 `SESSION_REQUIRED` | `scripts/smoke-auth.sh`: POST without the token → 419 `CSRF_TOKEN_MISMATCH`; without the SPA origin → 400 (Laravel skips CSRF in Pest, so this lives in the smoke test) |
| Session fixation / login CSRF | `POST /api/login`, `POST /api/register` | New session id and new CSRF token after login; logout invalidates the session | Pest `LoginTest`: a planted session id and token both change on login |
| Unrestricted upload | Presigned URL | Admin only, content-type allow-list, size limit, short expiry, server-chosen key | Non-admin → 403; bad type rejected |
| Mass assignment of `role` | Register | Controller passes only name, email, password; `role` not fillable | Pest `RegisterTest` (`role=admin` → customer), `RoleTest` (`User::create` ignores `role`) |
| Privilege escalation to admin | Admin routes | `can:admin` Gate; role changed only by the `shoplite:make-admin` command | Pest `RoleTest`: customer → 403 `FORBIDDEN`, guest → 401, admin → 200 |
| Two registrations of one email at once | `POST /api/register` | Unique index on `users.email`; the losing insert becomes the same 422 as a normal duplicate, never a 500 | Pest `RegisterTest` (race recreated by inserting between validation and insert: this is the check for the unique-index path); `scripts/smoke-auth.sh`: 10 requests sent at once (PHP-FPM runs up to 5 in parallel) → exactly one 201, nine 422, no 5xx |
| Open redirect after login | SPA `/login?redirect=` | Only paths inside the app; anything else goes to `/` | Vitest `redirect.spec.ts` |

Known limits (accepted for the MVP):
- Locally every request reaches PHP through a proxy (Vite, then Nginx), so PHP sees the same client IP for everyone and the login limit is in practice per email. Someone can lock an email out of logging in for a minute with 5 wrong attempts. A real deployment would need the proxy's client-IP header trusted (Laravel `trustProxies`).
- Registration tells whether an email is already registered ("The email has already been taken."). Registration is not rate limited yet.

## Privacy claims, per party
| Party | Already knows | Can infer from public data | Our claim |
| --- | --- | --- | --- |
| Our server (admin) | Email, name, orders | — | Stored in plain text in MySQL except passwords (bcrypt/argon hash). No other claim. |
| Other users | Nothing | Product stock levels | Cannot read another user's profile, cart or orders. |

## External services
| Service / SDK | Version | Network | Timeout | Rate limit | On failure |
| --- | --- | --- | --- | --- | --- |
| SeaweedFS (S3 API) | pinned in compose | local | TODO | — | Upload shows error; product saves without image |
| Mailpit (SMTP) | pinned in compose | local | TODO | — | Mail job retries with backoff, then failed_jobs |
