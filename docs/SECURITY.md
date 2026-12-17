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
| Unrestricted upload | `POST /api/admin/uploads`, then the browser POSTs the file straight to S3 | Admin only (`can:admin`). The API signs an S3 POST policy valid 5 minutes for one server-chosen key `products/{uuid}.{ext}`, one content type (JPEG, PNG or WebP) and 1 byte to 2 MB (`content-length-range`), so storage itself refuses another key, another type, a larger file, an unsigned or altered form and an expired one (form fields outside the policy, such as `Content-Disposition`, are still accepted). On save, create or update, the API checks the object again (exists, allowed type, at most 2 MB) before storing its key | Pest `UploadTest` (policy conditions, server key, bad type or size → 422), `ProductImageTest` (create and update: not uploaded, other prefix, not an image, over 2 MB → 422, nothing changed), `AdminProductTest` (guest 401, customer 403); `scripts/smoke-products.sh` on real SeaweedFS: 2 MB + 1 byte → 400 `EntityTooLarge`, Content-Type changed → 403, unsigned form → 4xx, key changed → 403, forged policy → 403 (nothing stored), customer → 403 |
| Writes to storage without keys | SeaweedFS: the S3 API (port 8333, the only port published on the host) and its unauthenticated filer, master and volume ports | On the S3 API every write needs the access keys from `.env` (`S3_ACCESS_KEY`, `S3_SECRET_KEY`, turned into SeaweedFS identities at container start by `docker/seaweedfs/entrypoint.sh`); requests without keys may only read the `shoplite` bucket. The other SeaweedFS ports need no keys, so the s3 service is alone on the `storage` network with the app (which holds the S3 keys anyway): no other container, including the frontend with its npm packages, can reach it | `scripts/smoke-products.sh`: anonymous PUT object, create bucket and list buckets → 403 each; anonymous image GET → 200; from the nginx container a filer write and the master fail with "bad address" |
| Lost or negative stock under concurrent changes | `POST /api/admin/products/{id}/stock` (orders in M3 change the same column) | Stock is never set to a value: one atomic conditional `UPDATE … SET stock = stock - n WHERE stock >= n` (or `+ n WHERE stock <= max - n`); 0 rows changed → 409 `INSUFFICIENT_STOCK`. `PATCH` refuses `stock`. A change whose answer is lost (timeout, no connection, 5xx) may have been applied, so the admin page says the outcome is unknown, reloads the real stock and clears the change instead of offering to send it again | Pest `StockTest` (below 0 → 409 and unchanged, overflow → 409, stale model), `AdminProductTest` (PATCH with stock → 422); Vitest `AdminProductsView.spec.ts` (timeout, lost connection, 502 → stock reloaded, no second request); `scripts/smoke-products.sh`: 10 × −1 sent at once on stock 5 → 5 × 200, 5 × 409, stock 0; 10 × +1 → stock + 10 |
| Stale product data from the cache | `GET /api/products`, `GET /api/products/{id}` (Redis) | Cache keys carry a version number that every product write raises after its transaction commits, so a reader that loaded old data can only fill a key nobody reads again; entries expire after 5 minutes. If Redis fails while raising the version, the committed write still succeeds (a retry would apply it twice) and a warning is logged; answers may then be stale for up to 5 minutes | Pest `ProductCacheTest` (each kind of write visible at once, slow-reader race, no bump on rollback, failing bump → stock change 200 applied once, create 201 one row); `scripts/smoke-products.sh`: new search cached in Redis, a rename visible at once |
| Mass assignment of `stock` or `image_key` | Product create and update | Neither is fillable; `stock` is set once on create, `image_key` only after the storage check | Pest `AdminProductTest` (`Product::create` ignores both) |
| LIKE wildcards in search | `GET /api/products?q=` | `%`, `_` and `\` escaped, query bindings | Pest `CatalogTest` (`%` and `_` match literally) |
| Mass assignment of `role` | Register | Controller passes only name, email, password; `role` not fillable | Pest `RegisterTest` (`role=admin` → customer), `RoleTest` (`User::create` ignores `role`) |
| Privilege escalation to admin | Admin routes | `can:admin` Gate; role changed only by the `shoplite:make-admin` command | Pest `RoleTest`: customer → 403 `FORBIDDEN`, guest → 401, admin → 200 |
| Two registrations of one email at once | `POST /api/register` | Unique index on `users.email`; the losing insert becomes the same 422 as a normal duplicate, never a 500 | Pest `RegisterTest` (race recreated by inserting between validation and insert: this is the check for the unique-index path); `scripts/smoke-auth.sh`: 10 requests sent at once (PHP-FPM runs up to 5 in parallel) → exactly one 201, nine 422, no 5xx |
| Open redirect after login | SPA `/login?redirect=` | Only paths inside the app; anything else goes to `/` | Vitest `redirect.spec.ts` |

Known limits (accepted for the MVP):
- Locally every request reaches PHP through a proxy (Vite, then Nginx), so PHP sees the same client IP for everyone and the login limit is in practice per email. Someone can lock an email out of logging in for a minute with 5 wrong attempts. A real deployment would need the proxy's client-IP header trusted (Laravel `trustProxies`).
- Registration tells whether an email is already registered ("The email has already been taken."). Registration is not rate limited yet.
- Images are never deleted: an upload that was not saved with a product, a replaced image and the image of a deleted product all stay in the bucket. Anyone who knows an image's key can read it (keys are random UUIDs).
- A signed upload form can be used more than once within its 5 minutes. It only ever writes its own key with the signed type and size, so the worst case is the same admin replacing that one image.
- `GET /api/products` has no rate limit, and every different search is cached for 5 minutes, so someone sending many different searches can fill Redis with short-lived entries.
- Creating a product is not idempotent: if its answer is lost, saving again can create a second copy (stock changes handle a lost answer, see above).
- Storage and the API check the declared content type, not the file's bytes: a file declared as `image/png` need not be a real PNG. Only admins can upload, and images are served with the declared image type.

## Privacy claims, per party
| Party | Already knows | Can infer from public data | Our claim |
| --- | --- | --- | --- |
| Our server (admin) | Email, name, orders | — | Stored in plain text in MySQL except passwords (bcrypt/argon hash). No other claim. |
| Other users | Nothing | Product stock levels | Cannot read another user's profile, cart or orders. |

## External services
| Service / SDK | Version | Network | Timeout | Rate limit | On failure |
| --- | --- | --- | --- | --- | --- |
| SeaweedFS (S3 API) | 4.57 (compose) | local; the browser uses `S3_PUBLIC_URL` (localhost:8333) | API → S3: connect 2 s, request 5 s, 2 retries (`config/filesystems.php`); browser upload 60 s | — | API: 503 `STORAGE_UNAVAILABLE` naming the storage endpoint, product not saved. SPA: the upload error is shown, product not saved. `shoplite:storage-setup` retries after 1, 2, 4, 8 s, then exits non-zero with the endpoint and cause |
| Mailpit (SMTP) | pinned in compose | local | TODO | — | Mail job retries with backoff, then failed_jobs |
