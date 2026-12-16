# Plan: current slice

## Slice
M2 products: public catalogue with search, sort and pages, cached in Redis; admin create, edit, delete and stock changes; product images uploaded from the browser straight to S3 storage (SeaweedFS) with a signed POST form; storage locked with access keys (closes M0 review item R9); product pages in the SPA.
Branch `feat/m2-products`, one commit, merged through a PR.

Change from the approved plan: the plan said "presigned PUT with Content-Length in the signature". SigV4 never signs Content-Length (the AWS SDK leaves it out), so a PUT URL could not limit the size. The upload is an S3 POST policy instead: `eq $key`, `eq $Content-Type`, `content-length-range 1..2 MB`, checked by SeaweedFS 4.57 itself. `POST /api/admin/uploads` returns `{key, url, fields, max_bytes, expires_in}`.

## Phase 1: storage, data and backend
- [x] SeaweedFS identities from `S3_ACCESS_KEY` / `S3_SECRET_KEY` (`docker/seaweedfs/entrypoint.sh`): keyed read/write on bucket `shoplite`, anonymous read only; health check; `app` waits for it
- [x] Dependency `league/flysystem-aws-s3-v3:^3.35` (lockfile: additions only, `composer audit` clean)
- [x] `s3` disk (connect 2 s, request 5 s, 2 retries) and signing-only `s3_public` disk; `php artisan shoplite:storage-setup` (idempotent, backoff, names endpoint and cause)
- [x] Migration `create_products_table`, `Product` (only name, description, price fillable), factory
- [x] `GET /api/products` (q, sort, page; LIKE escaped), `GET /api/products/{id}`; admin `POST /api/admin/uploads`, `POST/PATCH/DELETE /api/admin/products`, `POST /api/admin/products/{id}/stock`
- [x] Stock only by atomic conditional increment/decrement → 409 `INSUFFICIENT_STOCK`; image key checked in storage before save → 422 or 503 `STORAGE_UNAVAILABLE`
- [x] Versioned cache keys, version raised after commit
- [x] Pest tests in `tests/Feature/Products/` (catalogue, admin, stock, upload, image check, cache, storage-setup)

## Phase 2: frontend, smoke test, CI, docs
- [x] `types/api.ts`, `api/products.ts`, `uploadToStorage` in `api/http.ts` (form fields then file, no cookies, 60 s timeout, S3 errors in words), `lib/money.ts`
- [x] `ProductListView` (home: debounced search in the URL, sort, pages, skeleton, empty, retry), `ProductDetailView` (not found), `AdminProductsView` (create/edit with upload, stock change, delete); `requiresAdmin` guard; admin nav link
- [x] Vitest: money, upload, list view, admin view, admin guard
- [x] `scripts/smoke-products.sh`: anonymous storage writes 403, upload flow, S3 rejects oversize and changed type, missing key 422, storage CORS, Redis cache, 10 × −1 on stock 5 and 10 × +1 at once
- [x] CI and `scripts/ci-replay.sh` (own S3_PORT): `storage-setup` twice, then `scripts/smoke-products.sh`
- [x] `docs/SECURITY.md`, `docs/DATA_MODEL.md`, `docs/BRIEF.md`, `README.md`, `CLAUDE.md` updated

## Verification gate
- [x] Pest, phpstan, pint: all exit 0
- [x] Frontend check:lint / type-check / test / build: all exit 0
- [x] Each guard removed alone makes its named test fail, then restored from a backup: backend 12 (`can:admin`, stock condition, version bump after commit, version bump, failed bump caught, PATCH image check, id length, image exists, image type, size in the policy, fillable, LIKE escape), frontend 8 (admin guard, stale answers, upload without cookies, ambiguous price, decimal comma, unknown stock outcome ×2, save disabled), smoke 3 (stock condition, version bump, s3 network isolation)
- [x] Review round 1 fixed: oversized product id → 404 (was 500); s3 on its own network (filer/master had no auth); unknown stock outcome reloads instead of "try again"; failed cache bump no longer fails a committed write; PATCH image check tested; `12,50` read as 12.50
- [x] Fresh s3 volume (each CI replay starts with new volumes): `storage-setup` creates the bucket, then finds it; `scripts/smoke-products.sh` and `scripts/smoke-auth.sh` pass
- [x] Browser walkthrough: search, sort, pages; admin creates a product with an image; edit shows at once; stock below 0 refused; customer cannot open `/admin/products`; 375 px width
- [x] `scripts/ci-replay.sh 1000:1000` and `1001:1001` pass in parallel
- [ ] `harness-review` passed
- [ ] CI green on the PR; merged by the owner
