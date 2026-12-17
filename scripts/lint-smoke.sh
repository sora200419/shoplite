#!/usr/bin/env bash
# Fails if a smoke script
# - writes a status-code file (*.code) any other way than `echo "$code" >file`. `curl -w
#   '%{http_code}'` prints no newline, so codes written straight from curl run together into one
#   line and every count comes out wrong (FAILURES.md F-008, recurred);
# - has the word `wait` anywhere in its code (comments removed) other than as `wait "$var"` (one
#   pid it started), followed by ; & | ) or the end of the line. A bare `wait` in check 4 of
#   smoke-orders.sh looped forever on the CI runner (F-019; the cause was not reproduced, so every
#   other form is refused: `wait -n`, `if wait`, `wait 2>/dev/null`, `wait $(jobs -p)`, ...).
#   On purpose this is about the word, not the command: a string such as "please wait" is refused
#   too; reword it. Comments are found per line with quotes tracked, so a `#` inside quotes is
#   not a comment. A quoted string spanning lines, backslash-escaped quotes and a quote-split word
#   (wa''it) can confuse it.
# If a check cannot run (a file is unreadable, grep or perl fails), it exits 2, never PASS.
#
#   scripts/lint-smoke.sh              checks scripts/smoke-*.sh
#   scripts/lint-smoke.sh FILE...      checks the given files
set -uo pipefail
cd "$(dirname "$0")/.." || exit 9
[ $# -eq 0 ] && set -- scripts/smoke-*.sh

cannot() { # cannot WHAT: the check did not run, so it must not pass
  echo "FAIL  lint-smoke could not run: $1"
  exit 2
}
for f in "$@"; do [ -f "$f" ] && [ -r "$f" ] || cannot "cannot read $f"; done

failed=0
writes=$(grep -nHE '>[[:space:]]*"?\$work/[^[:space:]]*\.code' "$@")
rc=$?
[ "$rc" -le 1 ] || cannot "grep exited $rc"
found=$(printf '%s\n' "$writes" | grep -vE '^[^:]+:[0-9]+:[[:space:]]*echo "\$code" >|^$')
if [ -n "$found" ]; then
  echo "FAIL  status codes written without echo \"\$code\" >file (F-008):"
  echo "$found"
  failed=1
fi
# Per line: cut the comment (a # at the start or after a space, outside quotes), remove every
# allowed `wait "$name"`, then refuse the line if the word wait is still there.
read -r -d '' find_wait <<'PERL'
my ($code, $sq, $dq, $prev) = ('', 0, 0, ' ');
for my $ch (split //, $_) {
  if (!$sq && $ch eq '"' && $prev ne '\\') { $dq = !$dq }
  elsif (!$dq && $ch eq "'") { $sq = !$sq }
  elsif (!$sq && !$dq && $ch eq '#' && $prev =~ /\s/) { last }
  $code .= $ch;
  $prev = $ch;
}
$code =~ s/\bwait\s+"\$[A-Za-z_]\w*"(?=\s*(?:$|[;&|)]))//g;
print "$ARGV:$.:$_" if $code =~ /\bwait\b/;
close ARGV if eof;
PERL
bare=$(perl -ne "$find_wait" "$@")
rc=$?
[ "$rc" = 0 ] || cannot "perl exited $rc"
if [ -n "$bare" ]; then
  echo "FAIL  wait other than wait \"\$pid\"; wait for each pid you started (F-019):"
  echo "$bare"
  failed=1
fi
[ "$failed" = 0 ] || exit 1
echo "PASS  in $# script(s): every status-code file is written with echo \"\$code\" >file, every wait is wait \"\$pid\""
