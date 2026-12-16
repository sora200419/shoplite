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
