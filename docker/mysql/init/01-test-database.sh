#!/bin/bash
# Runs once, when the MySQL volume is first created: adds the database the test suite uses.
# Tests need real MySQL because SQLite ignores row locks (SELECT ... FOR UPDATE).
# The name is fixed and must match DB_DATABASE in backend/phpunit.xml.
#
# The MySQL entrypoint executes this file when it is executable and *sources* it when it is not
# (the bit is easy to lose: editing from Windows, some checkouts). Sourced, a top-level `set -u`
# would leak into the entrypoint and crash it, so all work runs in a subshell; a failure there
# still stops initialisation, because the entrypoint runs with `set -e`.
(
  set -euo pipefail
  TEST_DB=shoplite_test
  mysql -uroot -p"${MYSQL_ROOT_PASSWORD}" <<SQL
CREATE DATABASE IF NOT EXISTS \`${TEST_DB}\`;
GRANT ALL PRIVILEGES ON \`${TEST_DB}\`.* TO '${MYSQL_USER}'@'%';
SQL
)
