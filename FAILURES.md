# Failures

Mishaps that forced rework, with the rule each one produced. Newest at the bottom.

### F-001 · 2026-12-14 · Repo-wide grep printed .env contents
- **What happened**: While replacing MinIO with SeaweedFS, `grep -rni minio` over the repo root matched the root `.env` and printed its stale MinIO user and password into the transcript. They were unused (MinIO was gone) and the MySQL passwords were not printed.
- **Root cause**: not verified. I wrote the search without excluding secrets files, although `.env` was known to exist and is denied for reading in `.claude/settings.json`; a recursive grep bypasses that rule.
- **Fix**: removed the stale `MINIO_*` lines from `.env` (checked that no other line changed, no values printed); every later search uses `--exclude='.env*'`.
- **Rule destination**: project ledger, "Searches skip secrets files" (global ledger is full: 30/30, promote after harness-prune).
- **Recurrences**: none.

### F-002 · 2026-12-14 · docker compose run swallowed the replay script's stdin
- **What happened**: The first CI replays fed the script with `bash -s < script`. The first `docker compose run` read the rest of the script from stdin, so the remaining steps never ran and the replay exited 0.
- **Root cause**: wrong assumption. I assumed a container command started from a script does not read the script's own input.
- **Fix**: the replay is a file (`scripts/ci-replay.sh`) run with `< /dev/null`, and every container call uses `-T`.
- **Rule destination**: already covered by the replay line in CLAUDE.md "Common Commands" (never pipe it into `bash -s`); global candidate once the global ledger has room.
- **Recurrences**: none.

### F-003 · 2026-12-14 · Tests silently used the dev database
- **What happened**: After DB credentials moved to the compose environment (review R7), `php artisan test` connected to the dev database `shoplite`. `HealthTest` caught it: expected `shoplite_test`, got `shoplite`.
- **Root cause**: wrong assumption. phpunit.xml `<env force="true">` only sets `$_ENV`/putenv, but Laravel's `env()` reads `$_SERVER` first, where the container value was already set.
- **Fix**: matching `<server ... force="true">` entries in `backend/phpunit.xml`. Mutation check by the referee: removing only `<server name="DB_DATABASE">` makes the test fail with `-'shoplite_test' +'shoplite'`; restored → 3 passed.
- **Rule destination**: project ledger, "Test env overrides set $_SERVER too" (global candidate).
- **Recurrences**: none.

### F-004 · 2026-12-14 · Init script lost its exec bit; MySQL crashed on fresh volumes
- **What happened**: Editing `docker/mysql/init/01-test-database.sh` from Windows (Write/Edit via `\\wsl.localhost`) reset it from 755 to 644. The MySQL entrypoint sources non-executable init scripts, so the script's `set -u` leaked into the entrypoint, which exited 1 on `MYSQL_ONETIME_PASSWORD: unbound variable`. Every fresh volume (CI, a new clone) failed; the dev stack hid it because its volume was created before the edit.
- **Root cause**: wrong assumption. I assumed an editor keeps file modes; Windows-side tools replace the file with default permissions.
- **Fix**: the script's work runs in a subshell, so it works sourced or executed; mode restored to 755. Proven on fresh volumes: 644 and 755 both healthy with `shoplite_test`; broken SQL exits 1 in both modes; the old script at 644 reproduces the crash.
- **Rule destination**: project ledger, "MySQL init scripts work sourced or executed"; global ledger, merged into "CI runs exactly what runs locally".
- **Recurrences**: recurrence of the global exec-bit lesson (payday F-001, leashpay F-002), here on disk rather than in the git index.

### F-005 · 2026-12-14 · Blamed a replay failure without reading its output
- **What happened**: A uid 1001 replay's test step exited 1. I reported it as the expected dev-database issue (F-003) without reading the step's output. It was the MySQL crash (F-004); compose's `dependency failed to start` message had landed above the step header because stderr and stdout interleave.
- **Root cause**: not verified. I mapped an exit code to the cause I expected instead of reading the error lines.
- **Fix**: read the full log, reproduced the failure, fixed F-004; later replays checked for every error marker, not only the step sections.
- **Rule destination**: global ledger, merged into "Never report a pass from truncated check output".
- **Recurrences**: none.

### F-006 · 2026-12-14 · Parallel replays fought over one fixed port
- **What happened**: `scripts/ci-replay.sh` always used API_PORT 18080. The uid 1000 and 1001 replays run at the same time would both bind it; the second nginx failed silently (its `up` output was discarded) and its smoke check could hit the other project's nginx.
- **Root cause**: missing information. The global rule about fixed ports already existed and I did not apply it to my own script.
- **Fix**: port 18000 + uid % 1000, nginx start as a visible step, a per-uid `flock` (a second replay for the same uid exits 2). Proven by running uid 1000 and 1001 at the same time: both PASS, `/up` 200 on :18000 and :18001; the referee repeated it and saw the duplicate refused.
- **Rule destination**: automated as scripts/ci-replay.sh (per-uid port, nginx-up step, flock); global rule "Only stop processes you started" gets this as a recurrence source.
- **Recurrences**: recurrence of Concordium Trusted Agents F-006.

### F-007 · 2026-12-16 · Guard removal hit a redundant layer
- **What happened**: In the M1 guard checks, removing `$request->session()->regenerate()` from `AuthController::login` left LoginTest "rotates the session id and CSRF token" green. The check could not show whether the test catches a missing rotation.
- **Root cause**: missing information. I treated the controller line as the only rotation. Laravel 13's `SessionGuard::updateSession()` already calls `$this->session->regenerate(true)` on every login, so the controller line is a second layer.
- **Fix**: the controller comment now names both layers. The guard check removed both (controller line plus the vendor call, both restored from backups and hash-checked), and the test then failed.
- **Rule destination**: project ledger, "Guard checks remove every layer" (global candidate; the global ledger is full, 30/30).
- **Recurrences**: none.

### F-008 · 2026-12-16 · Smoke race count read 10 codes as one line
- **What happened**: The first real run of `scripts/smoke-auth.sh` failed its race check with `1x422422…201…`. The statuses were right (one 201, nine 422), but `curl -w '%{http_code}'` prints no newline, so `cat` of the 10 files made one line and `grep -c '^201$'` found 0.
- **Root cause**: not verified. The script was written while Docker was down, and the counting was never run until the stack was up.
- **Fix**: each code is written with `echo "$code" >file`. Two dev runs and both CI replays then showed `1x201 9x422`.
- **Rule destination**: automated as `scripts/lint-smoke.sh` (run in CI and `scripts/ci-replay.sh` before the smoke tests; fails on any `*.code` file written other than with `echo "$code" >file`, proved on a planted copy of both bad shapes). Was the project ledger rule "Count curl codes one per line".
- **Recurrences**: 2026-12-17 (M3): the first run of `scripts/smoke-orders.sh` failed because its cart and rate-limit loops wrote `call … >"$work/….code"` straight from curl, the same bug, although the ledger rule existed. Fixed with `echo "$code" >file`; the rule is now enforced by `scripts/lint-smoke.sh` instead of the ledger.

### F-009 · 2026-12-16 · Sanctum guard kept the user after logout in a test
- **What happened**: SessionTest "logs out with 204, after which /api/user answers 401" got 200 after logout, although `assertGuest('web')` passed.
- **Root cause**: wrong assumption. Every request in one Pest test runs in the same app, and the `sanctum` guard keeps the user it resolved on an earlier request. A real request starts a fresh app.
- **Fix**: `$this->app['auth']->forgetGuards()` before the request after logout. `scripts/smoke-auth.sh` checks logout → 401 on the real stack.
- **Rule destination**: project ledger, "Reset guards between auth requests in one test" (rewritten 2026-12-17 to point at the `signIn()` helper).
- **Recurrences**: 2026-12-17 (M3): order tests that switch from one user to another got 401. After the first `auth:sanctum` request the default guard is `sanctum`, so `actingAs($user)` without a guard name, even after `forgetGuards()`, did not sign the second user in. Fixed with `signIn()` in `backend/tests/Pest.php` (`forgetGuards()`, then `actingAs($user, 'web')`), used by every order test; 154 Pest tests pass.

### F-010 · 2026-12-16 · Outage banner stayed after a successful login
- **What happened**: The referee (review R1) found that the auth store set `loadError` when the first `/api/user` check failed, but `login()`/`register()` never cleared it and the router guard never retried the check. A user who logged in after an outage still saw "Could not reach the server", and a user with a valid session looked logged out until a reload.
- **Root cause**: not verified. I tested the outage and the login separately, never one after the other.
- **Fix**: login and register clear `loadError`, and the guard calls `fetchUser()` again while `loadError` is set. New Vitest cases in `stores/__tests__/auth.spec.ts` and `router/__tests__/guard.spec.ts` fail when either fix is removed.
- **Rule destination**: project ledger, "Error flags from a one-shot load must clear".
- **Recurrences**: none.

### F-011 · 2026-12-17 · A parallel replay ran from the wrong directory
- **What happened**: To run the two CI replays in parallel for the Symfony security update I wrote `cd /home/sora/shoplite && (A) & (B) & wait`. The 1001 replay printed `scripts/ci-replay.sh: No such file or directory` and exited 127; only the 1000 replay ran.
- **Root cause**: wrong assumption. `&` binds looser than `&&`, so `cd … && (A)` became one background job and the `cd` never reached `(B)`, which ran from the home directory.
- **Fix**: `cd /home/sora/shoplite || exit 9; (A) & (B) & wait`, and both replays were rerun together; both PASS. The wrong run was caught by printing each job's own exit code.
- **Rule destination**: project ledger, "Change directory before backgrounding jobs" (global candidate; the global ledger is full, 30/30).
- **Recurrences**: none.

### F-012 · 2026-12-17 · The M2 plan relied on a presigned PUT signing Content-Length
- **What happened**: The approved M2 plan said the upload URL would be a presigned PUT with Content-Type and Content-Length signed, so storage would refuse a larger file. On real SeaweedFS a PUT with a bigger body than declared was accepted: SigV4 never signs Content-Length, so the 2 MB limit did not hold.
- **Root cause**: wrong assumption. I wrote the size limit into the plan from memory of how signing works, without one real request against the storage service.
- **Fix**: switched to an S3 POST policy (`Aws\S3\PostObjectV4`) with `content-length-range`, `eq $key` and `eq $Content-Type`; proven on SeaweedFS by `scripts/smoke-products.sh` (2 MB + 1 byte → 400 `EntityTooLarge`). The deviation is recorded in PLAN.md and reported to the user.
- **Rule destination**: project ledger, "Prove storage limits with a real request" (global candidate; the global ledger is full, 30/30).
- **Recurrences**: none.

### F-013 · 2026-12-17 · The products smoke test looked for cache keys in Redis db 0
- **What happened**: The first draft of the cache check in `scripts/smoke-products.sh` counted keys in Redis db 0 and found none; Laravel's cache store uses db 1 (`database.redis.cache.database`).
- **Root cause**: wrong assumption. I assumed the default Redis database without reading the cache connection's config.
- **Fix**: the script reads the db and key prefix from the app's config (`php artisan tinker`) and counts list keys before and after its own request, so other keys do not matter.
- **Rule destination**: project ledger, "Read Redis db and prefix from config".
- **Recurrences**: none.

### F-014 · 2026-12-17 · A lost answer or a failed cache bump could apply a stock change twice
- **What happened**: Review round 1 of M2 found two ways to repeat a stock change. (R3) After a timeout, lost connection or 5xx, the admin page said "Try again" and kept the delta, so a retry could apply it twice. (R4) `Cache::increment` ran after commit and threw when Redis failed, so a committed write answered 500 and invited a retry.
- **Root cause**: missing information. Both are existing global rules ("Unknown money outcomes stay unknown", "An optional step never blocks the essential one") that I did not apply to a non-money resource and an after-commit hook.
- **Fix**: the page treats only a 4xx as a refusal; otherwise it says the outcome is unknown, reloads the stock and clears the delta (Vitest: timeout, lost connection, 502, no second POST). `raiseVersion()` catches and logs (Pest: failing increment → 200 applied once, 201 one row). Both proven by guard runs.
- **Rule destination**: project ledger, "Deltas and after-commit hooks never invite a repeat".
- **Recurrences**: recurrence of the global rules above (sources PayPal F-010, leashpay F-006, evm-tx-engine F-002) in a new form; automation candidate: a review-checklist item "every non-idempotent call: what does the client do on timeout?".

### F-015 · 2026-12-17 · Oversized ids answered 500 and SeaweedFS side ports had no auth
- **What happened**: Review round 1 of M2 found (R1) `GET /api/products/99999999999999999999` → 500, because `whereNumber` let a number above PHP_INT_MAX reach an `int` parameter; and (R2) SeaweedFS's filer (8888) and master (9333) accept writes without keys from any container, so the docs' "every write needs keys" was false.
- **Root cause**: not verified. I checked the S3 port's auth and the route's digits-only pattern, but not the edges: the largest id, and the other ports the same `weed server` opens.
- **Fix**: `Route::pattern('product', '[0-9]{1,18}')` (Pest: PHP_INT_MAX + 1 and 20 digits → 404); s3 alone on a `storage` network with the app, plus a smoke check from nginx that must get "bad address" (it failed on the old setup). Docs narrowed.
- **Rule destination**: project ledger, "Bound numeric route ids" and "Isolate services with keyless ports".
- **Recurrences**: none.

### F-016 · 2026-12-17 · A failed checkout let the next command move the wrong branch
- **What happened**: After PR #3 merged I ran `git checkout main; git merge --ff-only origin/main` from Windows PowerShell. Windows git saw the WSL scripts' exec bits as local changes and refused the checkout, and the `;` still ran the merge, which fast-forwarded `feat/m2-products` to the merge commit instead of `main`.
- **Root cause**: not verified. I chained dependent git commands with `;` and used Windows git for local work, although WSL git (which sees no changes) is the one this repo uses; Windows git is only needed to push.
- **Fix**: checked out and fast-forwarded `main` with WSL git, and pointed `feat/m2-products` back at `5e9c996` (`git branch -f`, nothing lost: the merge commit is on `main`).
- **Rule destination**: project ledger, "Local git runs in WSL, one step at a time".
- **Recurrences**: none.

### F-017 · 2026-12-17 · The cancel-vs-scan smoke check never made the race happen
- **What happened**: `scripts/smoke-orders.sh` check 4 sent one customer cancel per expired order and two `shoplite:cancel-expired-orders` scans at the same moment, and passed. Removing the order row lock and status re-read from `OrderCancellation` (guard check) still passed: the scans boot Laravel through `docker compose exec` for about a second, so the HTTP cancels had committed before the scans listed anything, and nothing ever raced. The first guard check for the conditional stock decrement was also too weak: a read-then-write mutant that writes `stock = 0` over a 0 reports 0 changed rows in MySQL, so it refused the extra orders by accident.
- **Root cause**: not verified. Starting requests "at once" was taken to mean they overlap, although the two kinds of competitor start at very different speeds; the global rule "Faults and races need a harness that produces them" already said so.
- **Fix**: check 4 now holds the product row lock in another transaction (tinker, a marker file once the lock is held, 8 s), sends 3 cancels per order and 2 scans while it is held, then lets them go together: correct code → 30 × 200, stock 0 → 10; with the re-read removed → stock 23 (caught). The decrement guard check now removes the `WHERE stock >= n` condition: 1 × 201, 19 × 500 (caught).
- **Rule destination**: global ledger, "Faults and races need a harness that produces them" (merged, source added).
- **Recurrences**: none.

### F-018 · 2026-12-17 · A 429 on "Check again" dropped an unknown order outcome
- **What happened**: Review round 1 (R1, blocking): `CartView` treated every 4xx as a clear refusal of the order. After a timed-out "Place order", pressing "Check again" until the shared `orders` limit answered 429 (or a 401/419) cleared the pending Idempotency-Key, hid the "outcome unknown" notice and offered "Place order" again, although the first attempt may have created an order.
- **Root cause**: wrong assumption: "4xx = the server refused the order". A 429, 401 or 419 is refused by middleware before the order code runs, so it refuses only that request and says nothing about an earlier attempt with the same key.
- **Fix**: only 400/409/422 count as a refusal of the order (`isOrderRefusal`); a 429/401/419 while an earlier attempt is unanswered keeps the key and the notice. Vitest cases for 429, 401 and 419 on "Check again", and for a 429 on a first attempt; each fails with the old check (guard check).
- **Rule destination**: global ledger, "Unknown money outcomes stay unknown; replays respect retention" (merged, source added).
- **Recurrences**: none.

### F-019 · 2026-12-17 · A bare `wait` hung the orders smoke test on the CI runner
- **What happened**: The first CI run of PR #4 (run 50037443628) was cancelled after 25 minutes, 5 past the job's 20-minute limit. Checks 1-3 of `scripts/smoke-orders.sh` passed; in check 4, `burst`'s bare `wait` printed "wait: pid … is not a child of this shell" in an endless loop (over 40 MB of log) until the job was cancelled. It was not reproduced: not locally (bash 5.1.16), not in bash 5.2.15 and 5.2.21 (ubuntu:24.04) containers, not in either CI replay.
- **Root cause**: not verified. Known: `burst` runs inside `$( )`, and check 4 is the only place where the main shell has a background job of its own (the lock holder) at that moment. Guess: the runner's shell walked that inherited job in the bare `wait` and looped. The replays run the scripts with the local bash, so a runner-only difference could not show there.
- **Fix**: every smoke script waits for the pids it started (`wait "$p"`), which never asks the shell about jobs it did not start; `scripts/lint-smoke.sh` refuses the word `wait` anywhere in a smoke script's code (comments removed, quotes tracked) except as `wait "$var"`, so strings that say "wait" are refused too (49 planted cases including `if wait`, `while wait -n`, backticks and `eval`; it flags the 3 bare waits of the previous commit); `scripts/ci-replay.sh` runs the script under the same `timeout 300`; CI runs the script under `timeout 300` with `timeout-minutes: 6` as a backstop, and prints the runner's bash version. Confirmed only once a CI run's orders smoke step passes.
- **Rule destination**: automated as `scripts/lint-smoke.sh`.
- **Recurrences**: none.
