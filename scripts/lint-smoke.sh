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
# - lets concurrent requests share a cookie jar (F-020). The CI runner's curl rewrites a jar
#   non-atomically, so a request starting meanwhile can read it with no XSRF-TOKEN and get 419
#   (the local curl never showed it). Give each job its own copy, e.g. `jar_copies "$c" LABEL N`
#   and `call "$work/LABEL.$1.jar" ...`. A jar here is the first argument of `call`, or the value
#   of curl's --cookie/--cookie-jar or -b/-c (also glued, -b"$c", or last in a cluster, -sb "$c").
#   The check reads the script line by line and follows only these shapes:
#   * every definition of a function run by `burst LABEL N FUNC` (FUNC quoted or not; bash runs
#     the last definition, so all are checked): each jar must be named by the job number, `$1` or
#     a variable set from it (`i=$1`);
#   * inside a `for VAR` loop, every job run in the background with `&`: a subshell from a line
#     that is only `(` to its matching line starting `)` (a line ending in `(` or `$(` opens one
#     more level), when that line is `)`, optional redirections, then `&`; and any other line run
#     in the background, together with the lines it continues with a backslash, checked as a
#     whole (`( ... ) >/dev/null &`, `x=$(call ...) &`): each jar must name `$VAR` (inside a
#     while/until loop the job number is unknown, so any jar there is refused);
#   * a jar built with `$(( ))` is refused (`$(( $1 % 2 ))` gives two jobs one jar).
#   A jar must be written in place: one held in a variable (`call "$j"`) is refused even if it
#   is per job. Any other shape passes unchecked, for example: requests made inside a function
#   or helper that a job calls (`g "$i" &`); a `{ ... } &` group, or `x=$(` ... `) &` over
#   several lines; a subshell closed by `) | cmd &` or `) && cmd &`; a multi-line subshell whose
#   first line is not only `(` (`(cd x && ...`); one background job outside any loop sharing a
#   jar with the main shell; `xargs -P` and `parallel`. Loops are found only as `for VAR in`,
#   `for ((`, `while` and `until` in command position, so `for VAR; do`, `select` or a here-doc
#   line that is only `done` can hide a loop. `${c:-$1}` counts as named by the job number, and
#   so does `$i` after `i=$1` even if `i` is changed later. A function body is found as one line
#   `f() { ...; }` or from `f() {` to the next line that is only `}` at column 1.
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
# Per file: the jars of every burst job and every background job in a loop.
read -r -d '' find_shared_jar <<'PERL'
# Per file (-0777): cookie jars of concurrent jobs (F-020); what it covers is in the header.
# One pass over the file: $code has comments removed, $bare also has every quoted character
# blanked (quote marks and newlines kept), so both keep the same positions.
my ($code, $bare, $sq, $dq, $cm, $prev) = ('', '', 0, 0, 0, "\n");
my @ch = split //, $_;
for (my $k = 0; $k < @ch; $k++) {
  my $c = $ch[$k];
  if ($cm) {
    if ($c eq "\n") { $cm = 0; $code .= $c; $bare .= $c; $prev = $c }
    next;
  }
  if (!$sq && $c eq '\\' && $k + 1 < @ch) { # an escaped character, kept as it is
    my $two = $c . $ch[++$k];
    $code .= $two;
    $bare .= $dq ? ($ch[$k] eq "\n" ? " \n" : '  ') : $two;
    $prev = $ch[$k];
    next;
  }
  my $mark = 0;
  if ($sq) { if ($c eq "'") { $sq = 0; $mark = 1 } }
  elsif ($dq) { if ($c eq '"') { $dq = 0; $mark = 1 } }
  elsif ($c eq "'") { $sq = 1; $mark = 1 }
  elsif ($c eq '"') { $dq = 1; $mark = 1 }
  elsif ($c eq '#' && $prev =~ /\s/) { $cm = 1; next }
  $code .= $c;
  $bare .= ($mark || $c eq "\n" || !($sq || $dq)) ? $c : ' ';
  $prev = $c;
}
if ($sq || $dq) { print "CANNOT $ARGV: a quote is never closed\n"; next LINE }

my $line_of = sub { 1 + (substr($code, 0, $_[0]) =~ tr/\n//) };
# A piece of code with its quoted characters blanked (quote marks kept, same length), to find
# operators such as | ; & that are not inside quotes.
my $blank = sub {
  my ($t, $q, $out) = ($_[0], '', '');
  for (my $k = 0; $k < length $t; $k++) {
    my $c = substr($t, $k, 1);
    if ($c eq '\\' && $q ne "'" && $k + 1 < length $t) { $out .= $q ? '  ' : substr($t, $k, 2); $k++; next }
    if ($q eq '') { $q = $c if $c eq '"' || $c eq "'"; $out .= $c; next }
    if ($c eq $q) { $q = ''; $out .= $c; next }
    $out .= $c eq "\n" ? "\n" : ' ';
  }
  return $out;
};
my $bg_amp = qr/(?<![>&|<])&(?![>&])/; # a background &, not && &> >& |&
my $tok = qr/("[^"]*"|'[^']*'|[^\s;)|&]+)/;
# Every jar a piece of code hands to curl: the first argument of `call`, and the value of curl's
# --cookie/--cookie-jar and of -b/-c, also glued (-b"$c") or last in a cluster (-sb "$c").
# Backslash-continued lines are joined; curl's arguments end at | ; && || a background & or the
# end of the line.
my $jars = sub {
  my $text = $_[0];
  $text =~ s/\\\n/ /g;
  my $b = $blank->($text);
  my @found;
  push @found, $1 while $text =~ /\bcall\s+$tok/g;
  while ($b =~ /\bcurl\b/g) {
    my $from = pos($b);
    my $rest = substr($b, $from);
    my $len = $rest =~ /[|;\n]|$bg_amp/ ? $-[0] : length $rest;
    my $args = substr($text, $from, $len);
    push @found, $1 while $args =~ /(?:^|\s)--cookie(?:-jar)?(?:\s+|=)$tok/g;
    while ($args =~ /(?:^|\s)-[A-Za-z]*?[bc](?:("[^"]*"|'[^']*'|[^\s;)|&"']+)|\s+$tok)/g) {
      push @found, defined $1 ? $1 : $2;
    }
  }
  my %once;
  return grep { !$once{$_}++ } @found;
};
# Empty when the jar is the job's own: it names a job-number variable and has no $(( )).
my $why_shared = sub {
  my ($jar, @vars) = @_;
  return 'jar built with $(( )), which jobs can share' if $jar =~ /\$\(\(/;
  for my $v (@vars) { return '' if $jar =~ /\$\{?\Q$v\E\}?(?!\w)/ }
  return 'shared jar';
};
my $no_number = 'jar, but its job number is unknown in a while/until loop (use for VAR)';

# 1. Every definition of every function run by `burst LABEL N FUNC` (bash runs the last one).
my %seen;
while ($code =~ /\bburst[ \t]+[^\s;)|&]+[ \t]+[^\s;)|&]+[ \t]+("[^"]*"|'[^']*'|[^\s;)|&]+)/g) {
  my ($arg, $at) = ($1, $-[0]);
  my $pos = pos($code);
  (my $f = $arg) =~ s/^(["'])(.*)\1$/$2/;
  if ($f !~ /^[A-Za-z_]\w*$/) {
    print "$ARGV:" . $line_of->($at) . ": burst runs $arg, which this check cannot follow; name the function\n";
    next;
  }
  next if $seen{$f}++;
  my $head = qr/^[ \t]*(?:function[ \t]+\Q$f\E[ \t]*(?:\(\))?|\Q$f\E[ \t]*\(\))[ \t]*\{/m;
  my @defs; # searched from the start of the file (a /g match starts where the last one ended)
  pos($code) = 0;
  while ($code =~ /$head([^\n]*)\}[ \t]*$/mg) { push @defs, [$1, $-[0]] }
  pos($code) = 0;
  while ($code =~ /$head[ \t]*\n(.*?)^\}[ \t]*$/msg) { push @defs, [$1, $-[0]] }
  pos($code) = $pos;
  if (!@defs) {
    print "$ARGV: burst runs $f, but its definition was not found\n";
    next;
  }
  for my $d (sort { $a->[1] <=> $b->[1] } @defs) {
    my ($body, $start) = @$d;
    my @vars = ('1');
    push @vars, $1 while $body =~ /\b([A-Za-z_]\w*)=\$\{?1\}?(?!\w)/g;
    for my $jar ($jars->($body)) {
      my $why = $why_shared->($jar, @vars) or next;
      print "$ARGV:" . $line_of->($start) . ": $f (run by burst) gives curl a $why: $jar\n";
    }
  }
}

# 2. Background jobs inside a `for VAR` loop, whose job number is $VAR: a subshell from a line
#    that is only `(` to its closing line `)` followed by `&` (redirections may come between), and
#    any other line run in the background with `&` (`( ... ) &`, `x=$(call ...) &`, `call ... &`),
#    checked as a whole. Loop words count only in command position (line start, after ; & | ( {
#    do then else), found on $bare, so words in strings, `echo done` and `done=1` do not count.
my @blines = split /\n/, $bare, -1;
my @clines = split /\n/, $code, -1;
my $redirs = qr/(?:[ \t]*[0-9]*(?:>>?|<)&?[ \t]*(?:"[^"]*"|'[^']*'|[^\s;&|]+))*/;
my $kw = qr/(?:^|[;&|({]|\b(?:do|then|else)\b)[ \t]*(?:for[ \t]+([A-Za-z_]\w*)[ \t]+in\b|for[ \t]*\(\([ \t]*([A-Za-z_]\w*)|(while|until)\b|(done)(?![\w=]))/;
my %said;
my $report = sub { # report LINE LOOPVAR CODE
  my ($line, $var, $text) = @_;
  for my $jar ($jars->($text)) {
    my $why = $var eq '' ? $no_number : $why_shared->($jar, $var) or next;
    my $msg = "$ARGV:$line: a background job gives curl a $why: $jar\n";
    print $msg unless $said{$msg}++;
  }
};
my @loops; # innermost last: a for-variable, or '' for while/until
my ($open, $depth); # [first line index, loop variable] of an open subshell, and its ( ) depth
for my $n (0 .. $#blines) {
  my $b = $blines[$n];
  my $closing = 0;
  if ($open) {
    if ($b =~ /\([ \t]*$/) { $depth++ } # a line ending in ( or $( opens one more level
    elsif ($b =~ /^[ \t]*\)/ && --$depth == 0) {
      my ($first, $var) = @$open;
      undef $open;
      $closing = 1;
      $report->($first + 1, $var, join "\n", @clines[$first + 1 .. $n - 1]) if $b =~ /^[ \t]*\)$redirs[ \t]*$bg_amp/;
    }
  }
  my $amp = !$closing && $b =~ $bg_amp ? $-[0] : -1;
  my $at_amp;
  while ($b =~ /$kw/g) {
    $at_amp = [@loops] if $amp >= 0 && $-[0] >= $amp && !$at_amp;
    if (defined $4) { pop @loops }
    else { push @loops, defined $1 ? $1 : defined $2 ? $2 : '' }
  }
  if (!$open && @loops && $b =~ /^[ \t]*\([ \t]*$/) { ($open, $depth) = ([$n, $loops[-1]], 1); next }
  next if $amp < 0;
  $at_amp ||= [@loops];
  next unless @$at_amp; # one background job outside any loop: not checked (see the header)
  my $from = $n; # with the lines it continues (each ending in a backslash)
  $from-- while $from > 0 && $clines[$from - 1] =~ /\\$/;
  $report->($from + 1, $at_amp->[-1], join "\n", @clines[$from .. $n]);
}
print "CANNOT $ARGV: the subshell from line " . ($open->[0] + 1) . " is never closed\n" if $open;
PERL
shared=$(perl -0777 -ne "$find_shared_jar" "$@")
rc=$?
[ "$rc" = 0 ] || cannot "perl exited $rc"
unparsed=$(printf '%s\n' "$shared" | grep '^CANNOT ' | cut -c8-)
[ -z "$unparsed" ] || cannot "$unparsed"
if [ -n "$shared" ]; then
  echo "FAIL  every concurrent job must use its own cookie jar copy (F-020):"
  echo "$shared"
  failed=1
fi
[ "$failed" = 0 ] || exit 1
echo "PASS  in $# script(s): every status-code file is written with echo \"\$code\" >file, every wait is wait \"\$pid\", every burst job and every background job in a for loop has its own jar"
