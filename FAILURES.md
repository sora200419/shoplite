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
- **Fix**: every smoke script waits for the pids it started (`wait "$p"`), which never asks the shell about jobs it did not start; `scripts/lint-smoke.sh` refuses the word `wait` anywhere in a smoke script's code (comments removed, quotes tracked) except as `wait "$var"`, so strings that say "wait" are refused too (49 planted cases including `if wait`, `while wait -n`, backticks and `eval`; it flags the 3 bare waits of the previous commit); `scripts/ci-replay.sh` runs the script under the same `timeout 300`; CI runs the script under `timeout 300` with `timeout-minutes: 6` as a backstop, and prints the runner's bash version. Confirmed: CI run 50062743852 (PR #4, commit c23b996) passed the orders smoke step in 69 s on the runner's bash 5.3.9. The runner image is ubuntu-26.04, whose container image has the same bash, so the hang could now be tried there (not done).
- **Rule destination**: automated as `scripts/lint-smoke.sh`.
- **Recurrences**: none.

### F-020 · 2026-12-17 · Concurrent requests shared one cookie jar; the runner's curl lost the CSRF token
- **What happened**: The first CI run on main after PR #4 merged (run 50078424334, merge commit 60c20a9) failed: `scripts/smoke-orders.sh` check 3 got `1x201 1x419 8x422` (want `1x201 9x422`). The PR's own run 50062743852 had passed with the same scripts.
- **Root cause**: not verified. The runner's curl and how it writes a jar were never compared with the local curl. Checks 2 and 3 sent 10 concurrent requests that all read and wrote one cookie jar (`curl -b jar -c jar`). The curl of the runner image writes the jar back non-atomically: strace of one request shows curl 8.18.0 (`ubuntu:26.04`) and 8.5.0 (`ubuntu:24.04`) first open the jar with `O_TRUNC`, then write a temp file and rename it over the jar, so the jar is empty in between; curl 7.81.0 (`ubuntu:22.04`, as local) only writes a temp file and renames it. Measured: in `ubuntu:26.04` (the runner's image, curl 8.18.0) 105 of 1825 reads taken while jars were rewritten found no XSRF-TOKEN line (Ubuntu 24.04's curl 8.5.0: 119 of 1721), so a request that starts while another writes sends no token and gets 419. The local curl 7.81 showed 0 misses, and `scripts/ci-replay.sh` runs the smoke scripts with the host's curl, so no local run could fail. In M3, check 4 got one jar copy per request for this reason, but the same pattern in checks 2 and 3 of the same file was not changed.
- **Fix**: `jar_copies` in `scripts/smoke-orders.sh`; checks 2 and 3 give each request its own copy. Guard check on the real script, burst starts staggered 15 ms per job: with the runner image's curl (`ubuntu:26.04`) the script before the fix failed check 2 (`8x200 1x201 1x419`) and the fixed one passed twice; with `ubuntu:24.04` the old one failed with CI's exact `1x201 1x419 8x422` and the fixed one passed twice. A focused repro (10 concurrent POSTs, 20 rounds, staggered, runner image's curl): shared jar 40 × 419 of 200, own copies 0. CI's Versions step now prints curl; the replay prints the host's bash and curl. While writing the fix I first called curl 8.5 "the runner's", inferring Ubuntu 24.04 from `ubuntu-latest`; the run log says `Image: ubuntu-26.04`; corrected before commit. Confirmed only once a CI run's orders smoke step passes on the runner.
- **Rule destination**: partly automated as `scripts/lint-smoke.sh`, which reads a script line by line and follows only the shapes its header lists: every definition of a function run by `burst` (name quoted or not), and every job run in the background with `&` inside a `for VAR in` loop (a subshell from a line that is only `(` to its `) &` line, or any other backgrounded line with the lines it continues), must give `call` or curl's cookie options (also glued `-b"$c"` or clustered `-sb`) a jar named by its job number (`$1` or a variable set from it; `$VAR` of the loop); a jar built with `$(( ))` or held in a variable is refused. Checked by 61 planted cases (12 of them known gaps that must pass) and 2 mutations of the real race loops in `smoke-auth.sh` and `smoke-products.sh`, kept in a local harness outside the repo (not run by CI); it flags the script before the fix at checks 2 and 3 only. Any other shape passes unchecked; the header names examples: requests made inside a function or helper that a job calls (`g "$i" &`), `{ ... } &` groups, `x=$(` … `) &` over several lines, a subshell closed by `) | cmd &` or `) && cmd &`, a subshell whose first line is not only `(`, one background job outside any loop, `xargs -P`, and loops written `for VAR; do`, `select`, or hidden by a here-doc line `done`. For those, project rule "Every concurrent request gets its own cookie jar" in `CLAUDE.md`. Also the global ledger "CI runs exactly what runs locally" (curl and the runner image added, source added).
- **Recurrences**: recurrence of F-019's class (a tool version only the runner has, which the replay cannot show) and of the global rule "fix every copy of a changed fact".

### F-021 · 2026-12-18 · The jar lint claimed to check shapes it did not
- **What happened**: In the F-020 PR the referee found twice (review rounds 2 and 3) that `scripts/lint-smoke.sh`'s header listed shapes as checked that passed with a shared jar: a redirect before `&`, the word `done` in `echo done`, `-b"$c"` and `-sb "$c"`, a backgrounded command continued with a backslash, and a block holding a multi-line `$(`. Each time the lint and its header were rewritten.
- **Root cause**: not verified. The header's coverage list was written from how the parser was meant to work; only the reviewer's earlier bypass files and a few variants were planted, not one case per shape the header named.
- **Fix**: p1 (continued lines) and p4 (lines ending in `(` or `$(` count toward the block depth) fixed; the header, F-020 and the CLAUDE.md CI line now say the check is line-based, follow only the listed shapes, and name the shapes that pass unchecked. 61 planted cases, 12 of them known gaps that must pass; the round-3 cases were run against the lint before the fix (p1 and p4 wrong, nothing else) and after (all as expected).
- **Rule destination**: global ledger "Trace claims to code and fix every copy of a changed fact" (a coverage list needs one planted case per listed shape, run before the claim is written; source added).
- **Recurrences**: recurrence of that global rule (its "check Y covers X" part).

### F-022 · 2026-12-21 · A held race sent more requests than PHP-FPM runs at once
- **What happened**: The first run of the new `scripts/smoke-payment.sh` check 2 (a payment and a cancel on each of 10 orders, 20 requests sent at once and held at a row lock until MySQL showed 20 lock waits) got 20 × 504. The server still ran them later: 9 orders paid, 1 cancelled, 9 emails.
- **Root cause**: missing information. The PHP-FPM pool size (the image's default `pm.max_children = 5`) was not read when the race was sized: only 5 requests ever reached MySQL, lock waits peaked at 5, the lock holder let go only at its 40 s cap, and Nginx (`fastcgi_read_timeout 30s`) answered 504 to the requests still waiting. M3's check 4 in `scripts/smoke-orders.sh` (30 cancels and 2 scans against a product row lock held for a fixed 8 s) has the same cap but does not count the waits, so it passed while at most 5 cancels and the 2 scans were ever at the lock; `docs/SECURITY.md` said every one of them had read the orders as pending.
- **Fix**: check 2 runs 5 rounds of 2 orders (4 requests, released once MySQL shows 4 lock waits); check 3 sends 4 payments and 2 scans (the scans run through `docker compose exec`, not PHP-FPM). Passed: every round `2x200 2x409`, 6 lock waits in check 3. The M3 wording was corrected in `docs/SECURITY.md`, `CLAUDE.md` and the script's PASS line; then the M3 check itself was reworked the same way (`fix/smoke-orders-lock-waits`): 5 rounds of 2 orders, 2 cancels per order and 2 scans, all blocked behind a held product row lock (each order's first locker waiting at the product row, the others at order rows) and released at 6 lock waits on the round's rows counted from the app container only, so the scheduler's minute scan cannot stand in for one (`smoke-payment.sh` counts the same way since). The FPM limit is in the known limits of `docs/SECURITY.md`.
- **Rule destination**: global ledger "Faults and races need a harness that produces them" (no more racers than the server's worker pool runs at once; source added). Partly automated: `release_when` in `scripts/smoke-payment.sh` and `scripts/smoke-orders.sh` releases only when `performance_schema.data_lock_waits` shows the expected waits on the check's own rows from the app container, and the check fails otherwise.
- **Recurrences**: recurrence of F-017's class (a race check that did not overlap what it claimed).

### F-023 · 2026-12-21 · `docker compose stop` killed Horizon instead of stopping it
- **What happened**: `scripts/smoke-payment.sh` check 4 stops the `horizon` service and expects exit code 0; it got 137 after the 40 s grace period.
- **Root cause**: wrong assumption. I assumed `docker compose stop` sends SIGTERM. The php-fpm base image sets `STOPSIGNAL SIGQUIT` (php-fpm's graceful stop) and every service built from it inherits it; Horizon, running as PID 1, does not handle SIGQUIT, so Docker killed it with SIGKILL. With `init: true` it exited 131 at once (SIGQUIT passed on by the init process, not a graceful stop).
- **Fix**: `stop_signal: SIGTERM` on the `horizon` service (no `init`): exit 0 in 2 s. The `scheduler` service on the same image was checked: `schedule:work` exits 0 in 1 s on SIGQUIT, left as it is.
- **Rule destination**: project ledger "Worker services set their stop signal"; partly automated by `scripts/smoke-payment.sh` check 4 (exit code 0 required).
- **Recurrences**: none.

### F-024 · 2026-12-21 · Horizon workers ran the mail class from before a fix
- **What happened**: While proving review fix R3 with `scripts/smoke-payment.sh`, check 2 found 1 paid order whose email never arrived. Horizon had failed 2 `OrderPaidMail` jobs with `Method App\Mail\OrderPaidMail::literal does not exist`: the view (compiled again from its changed file) called the method that the R1 fix had just added, but the workers still had the class from before the fix loaded. Once check 4 restarted Horizon the next run passed (5 paid, 5 emails).
- **Root cause**: missing information. I had not taken into account that Horizon's workers are long-running processes that load PHP classes once, unlike PHP-FPM requests and `php artisan test`, which load the current code every time; Blade views are recompiled from changed files, so view and class could disagree.
- **Fix**: `docker compose restart horizon` before the next runs; the `CLAUDE.md` line on the queue worker says to restart `horizon` after changing code a job runs. The 2 failed jobs belong to throwaway smoke accounts on the dev database and were left in `failed_jobs`.
- **Rule destination**: `CLAUDE.md` "Common Commands" (queue worker line); a project ledger rule if it happens again.
- **Recurrences**: none.

### F-025 · 2026-12-21 · The lock-wait count let other waiters stand in for the racers
- **What happened**: In `fix/smoke-orders-lock-waits`, check 4 of `scripts/smoke-orders.sh` copied `lock_waits` from `scripts/smoke-payment.sh`, which counted every `LOCK WAIT` on the MySQL server. The referee (review R2) showed the `scheduler` container's minute scan queued on the round's order rows inside the count, so the lock could be released with one of the 6 racers not yet queued. While fixing it, one dev run also failed check 4's new "each scan found exactly 2 orders": the round's scan also swept 11 orders that an earlier run had left pending and that had just expired (it found 13).
- **Root cause**: wrong assumption. I assumed only the check's own racers would be waiting on the server and only the round's orders would be expired, but the stack runs a scheduler that scans the same rows every minute, and the dev database keeps every earlier run's orders.
- **Fix**: `lock_waits ROWS` in both scripts counts, through `performance_schema.data_lock_waits`, only waits for the check's own primary-key rows in the app's database, split into ours (connections from the app container, host read from `USER()`) and others; `release_when` releases at WANT of ours. A copy whose rounds started a scan in the scheduler container 3 s early showed "ours 6 others 1" in all 5 rounds. The scan check now needs at least 2 found and prints the counts.
- **Rule destination**: global ledger "Faults and races need a harness that produces them" (count only the racers' own rows and connections; source added), automated as `lock_waits` / `release_when` in `scripts/smoke-orders.sh` and `scripts/smoke-payment.sh`; project ledger "Smoke checks count only their own rows" for the shared-database count.
- **Recurrences**: recurrence of F-017's and F-022's class (a race check that did not prove the overlap it claimed).

### F-026 · 2026-12-21 · The docs described the racers' queues and the count wrongly
- **What happened**: The referee found that `docs/SECURITY.md`, `CLAUDE.md`, the check 4 PASS line and F-022 said all 6 racers "queue at a held product row lock" (only each order's first locker does; the others wait at order rows; review R1), and, after the count changed, that F-022's rule line still named `information_schema.INNODB_TRX` in `smoke-payment.sh` only (review R5).
- **Root cause**: not verified. The wording was written from the plan rather than traced through `OrderCancellation` and `CancelExpiredOrders`, and the grep after the change looked for the R1 phrasing only, not for the replaced mechanism's name.
- **Fix**: every copy reworded to "all blocked behind a held product row lock (each order's first locker at the product row, the others at order rows)"; F-022 names the new count and both scripts; `grep -rn INNODB_TRX` has no current-tense hit.
- **Rule destination**: global ledger "Trace claims to code and fix every copy of a changed fact" (source added). Not automatable by a lint: what a sentence claims about lock order needs reading; the referee caught it.
- **Recurrences**: recurrence of that global rule (F-021).

### F-027 · 2026-12-23 · Three gaps in the M6 slice that all tests passed over
- **What happened**: The referee found in `feat/m6-showcase` that (R1) `shoplite:demo` created a demo product again once an admin had changed its image, because products were recognised by `image_key`; (R2) the new "page past the end" redirect in `OrdersView` and `ProductListView` rewrote the URL of the page the user had already moved to when the answer came late; (R3) the command's error line printed a `QueryException`'s first line, which holds the bound values, here a password hash, also with `--hide-passwords`.
- **Root cause**: wrong assumptions. I took a field the admin page can edit for an identity, treated a request ticket as cancelled by leaving the page, and trusted "class and first line only" to be free of values for every error type.
- **Fix**: products and the admin account are created in one transaction and the admin account marks them as created; its row is locked before its role is read (my first fix read the role before the transaction and its comment claimed simultaneous first runs were safe; review round 2 showed 24 products, so a test now runs a whole second run in that gap; four real processes at once then showed the customer account raced as well, so both accounts are under the lock, and six repeat runs at once deadlocked on `INSERT IGNORE`'s shared lock, so the first statement now takes the exclusive one); both views invalidate their request on unmount; a `QueryException` prints its driver's message. Five test cases failed before the fix and pass after it (`DemoCommandTest`, `OrdersView.spec.ts`, `ProductListView.spec.ts`).
- **Rule destination**: project ledger "Repeatable commands recognise rows by something nobody can edit" and "Late answers never navigate"; global ledger "Never rethrow third-party errors that carry request data" (query exceptions added).
- **Recurrences**: none.

### F-028 · 2026-12-23 · The API docs page was blank although its tests passed
- **What happened**: `/docs/api` returned 200 with the right tags, and `ApiDocsTest` passed, but the page was blank in a browser: I had added `defer` to the viewer's script, so the inline script set the document on an element that was not defined yet.
- **Root cause**: not verified. The tests read the HTML; nothing had run the page's script until I opened it.
- **Fix**: `defer` removed, with a comment in `api-docs.blade.php` and an assertion in `ApiDocsTest`; the page was opened in a browser and "Place an order" read there.
- **Rule destination**: project ledger "Open script-rendered pages in a browser".
- **Recurrences**: none.
