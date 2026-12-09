#!/bin/sh
# check-nodev-smoke-fails.sh: does the nodev-smoke component still fail a
# bin command that fatals after composer install --no-dev (a class that
# only arrives through require-dev), and pass one whose class is in
# require?
#
# The fault this guards against shipped real: ADVISOR 0.4.1 and 1.0.0 used
# symfony/event-dispatcher, which only arrived through require-dev. Every
# CI job installs dev dependencies, so every pipeline was green while
# `composer require waynestate/advisor` users got a fatal error. This
# script checks that the template keeps the job honest (no allow_failure,
# no --no-scripts on the install, the install line exact, the ok and FATAL
# lines present, the exit-255 rule kept), then renders the template's own
# script lines (its $[[ inputs ]] filled in per case) and runs them with
# sh -e, the way the runner does, on copies of the fixtures in a temp dir:
#
#   tests/nodev-smoke-fails         default commands   non-zero, names the FATAL line with Psr\Log\NullLogger
#   tests/nodev-smoke-fixtures/clean default commands  exit 0, "nodev-smoke: bin/demo ok"
#   tests/nodev-smoke-fixtures/clean commands: bin/demo exit 0, the commands input reaches the loop
#
# The fixtures pin psr/log 3.0.2, a tiny dependency-free package of
# interfaces and one concrete logger. In the must-fail fixture it sits in
# require-dev, so the --no-dev install never has it and bin/demo fatals;
# in the clean twin it sits in require, so the same install has it and the
# command runs.
#
# It needs the network for the live proof: the install downloads the locked
# packages, so the CI job (must-fail-nodev-smoke in .gitlab-ci.yml) needs
# outbound HTTPS to packagist.org, the same as the component itself. A run
# without it fails the clean case, and the must-fail case matches the class
# name, so an unreachable Packagist never passes as "failed as expected".
# One result line per case goes to stdout; a case's output is printed only
# when it went wrong.
#
# The template-line checks need nothing but grep and awk, so the script also
# runs in Preflight's contract job, in the mikefarah/yq image, which has no
# composer and no php. There it checks the template lines and the fixtures,
# then skips the live proof with a line that names must-fail-nodev-smoke as
# its carrier.
#
# The live proof runs inside the template's image (composer:2.11.1, pinned
# by digest in templates/nodev-smoke/template.yml). Run it with
#
#   docker run --rm -v "$(pwd):/app:ro" -w /app \
#     composer:2.11.1@sha256:8de2184c6de224f4689e8f80ed5f5edaf0030b6b8b7839a22a2bcb6722ac87d0 \
#     sh tests/check-nodev-smoke-fails.sh
#
# Its twin, check-nodev-smoke-fails.ps1, does the same on Windows.

set -u

ROOT=$(CDPATH= cd -- "$(dirname -- "$0")/.." && pwd)

TPL="$ROOT/templates/nodev-smoke/template.yml"

status=0
fail() {
  echo "check-nodev-smoke-fails: $1" >&2
  status=1
}

[ -f "$TPL" ] || fail "template missing: templates/nodev-smoke/template.yml"
for f in tests/nodev-smoke-fails/composer.json \
  tests/nodev-smoke-fails/composer.lock \
  tests/nodev-smoke-fails/bin/demo \
  tests/nodev-smoke-fixtures/clean/composer.json \
  tests/nodev-smoke-fixtures/clean/composer.lock \
  tests/nodev-smoke-fixtures/clean/bin/demo
do
  [ -f "$ROOT/$f" ] || fail "fixture missing: $f"
done
[ "$status" -eq 0 ] || exit 1

# The jobs document is everything after the last `---` line.
sep=$(grep -nE '^---[[:blank:]]*$' "$TPL" | tail -n 1 | cut -d: -f1)
[ -n "$sep" ] || { fail "no '---' separator between the spec and jobs documents"; exit 1; }
jobs=$(sed -n "$((sep + 1)),\$p" "$TPL")

# (a) the job lets the smoke's verdict be the result: no allow_failure, no
# flag that skips a package's own scripts (they are part of what users
# run), the install line exact, and the verdict lines and the exit-255
# rule kept.
printf '%s\n' "$jobs" | grep -Eq '^  allow_failure:' \
  && fail "the nodev-smoke job has allow_failure; a fatal must fail"
printf '%s\n' "$jobs" | grep -Fq -- '--no-scripts' \
  && fail "the nodev-smoke job passes --no-scripts; a package's own post-install scripts are part of what users run"
printf '%s\n' "$jobs" | grep -Fxq -- '      composer install --no-dev --no-interaction --no-progress --prefer-dist' \
  || fail 'the job lost its install line: expected "composer install --no-dev --no-interaction --no-progress --prefer-dist"'
printf '%s\n' "$jobs" | grep -Fxq -- '        if [ "$status" -eq 255 ] || [ -n "$fatal_line" ]; then' \
  || fail 'the job lost its fatal rule: exit 255 or a PHP Fatal error / Uncaught Error: Class line'
printf '%s\n' "$jobs" | grep -Fxq -- '          echo "nodev-smoke: $bin FATAL after composer install --no-dev: a class it needs is only in require-dev? $fatal_line"' \
  || fail 'the job lost its FATAL line: "nodev-smoke: <bin> FATAL after composer install --no-dev: a class it needs is only in require-dev? <first fatal line>"'
printf '%s\n' "$jobs" | grep -Fxq -- '          echo "nodev-smoke: $bin ok"' \
  || fail 'the job lost its ok line: "nodev-smoke: <bin> ok"'
printf '%s\n' "$jobs" | grep -Fxq -- '        echo "nodev-smoke: no bin entries in composer.json and no commands input, nothing to smoke."' \
  || fail 'the job lost its no-bins line: "nodev-smoke: no bin entries in composer.json and no commands input, nothing to smoke."'
[ "$status" -eq 0 ] || exit 1

# The live proof needs composer and php, which the mikefarah/yq image of
# the contract job does not have. There the template-line checks above are
# the whole run; the proof itself lives in must-fail-nodev-smoke, in the
# template's own image.
if ! command -v composer >/dev/null 2>&1 || ! command -v php >/dev/null 2>&1; then
  echo "check-nodev-smoke-fails: composer or php is not on PATH (the contract job's yq image); the template lines were checked, the live fixture proof is skipped here. It runs in must-fail-nodev-smoke, in the template's own image."
  exit 0
fi

# (b) the job's script lines, in order, without the "    - " item markers.
# A block scalar item (`    - |`) is unindented by six spaces.
script=$(printf '%s\n' "$jobs" | awk '
  /^  script:[ \t]*$/ { inblock = 1; next }
  inblock && /^  [A-Za-z_"]/ { exit }
  inblock && /^    - [|>][-+]?[ \t]*$/ { blk = 1; next }
  inblock && /^    - / { blk = 0; line = $0; sub(/^    - /, "", line); print line; next }
  inblock && blk { line = $0; sub(/^      /, "", line); print line }
')
[ -n "$script" ] || { fail "no script lines extracted from the template"; exit 1; }

tmp=$(mktemp -d)
trap 'rm -rf "${tmp:?}"' EXIT

# A fresh Composer home and cache, so no global config or cached answer
# from an earlier run can change a verdict.
export COMPOSER_HOME="$tmp/composer-home"
export COMPOSER_CACHE_DIR="$tmp/composer-cache"
mkdir -p "$COMPOSER_HOME" "$COMPOSER_CACHE_DIR"

# run <name> <dir> <commands>: copy the fixture to a temp dir, render the
# template's script with the case's inputs (the component.* values are
# stand-ins: they only feed the banner echo), run it with sh -e from the
# temp dir (working_dir points at the copy), keep the log and exit code.
# Empty commands means the template reads composer.json bin, like a
# consumer would.
run() {
  name=$1
  dir=$2
  cmds=$3
  work="$tmp/$name"
  cp -R "$ROOT/$dir" "$work"
  printf '%s\n' "$script" | sed \
    -e 's|\$\[\[ inputs\.working_dir ]]|'"$name"'|g' \
    -e 's|\$\[\[ inputs\.commands ]]|'"$cmds"'|g' \
    -e 's|\$\[\[ inputs\.args ]]|--help|g' \
    -e 's|\$\[\[ component\.[a-z]* ]]|check|g' > "$tmp/$name.sh"
  if grep -Fq -- '$[[' "$tmp/$name.sh"; then
    echo "the rendered script still holds an interpolation the check does not fill: $(grep -F -- '$[[' "$tmp/$name.sh" | head -n 1)" > "$tmp/$name.log"
    echo 99
    return
  fi
  (cd "$tmp" && sh -e "$tmp/$name.sh") > "$tmp/$name.log" 2>&1
  echo $?
}

# expect <name> <dir> <commands> <zero|nonzero> [pattern...]: one case.
# Every pattern (an extended regex) must be in the output, so a network
# error never passes for a finding.
expect() {
  name=$1
  dir=$2
  cmds=$3
  want=$4
  shift 4
  label="nodev-smoke $name (commands=${cmds:-<bin from composer.json>})"
  code=$(run "$name" "$dir" "$cmds")
  ok=1
  if [ "$want" = zero ]; then
    [ "$code" -eq 0 ] || { fail "$label: exit $code, expected 0"; ok=0; }
  else
    [ "$code" -ne 0 ] || { fail "$label: exit 0, expected non-zero"; ok=0; }
  fi
  for pattern in "$@"; do
    if ! grep -Eq -- "$pattern" "$tmp/$name.log"; then
      fail "$label: the output does not carry $pattern"
      ok=0
    fi
  done
  if [ "$ok" -eq 1 ]; then
    echo "$label: exit $code (expected)"
  else
    sed 's/^/  | /' "$tmp/$name.log" >&2
  fi
}

# must-fail: psr/log sits in require-dev, so the --no-dev install never
# has NullLogger and bin/demo fatals, naming the missing class.
expect bad tests/nodev-smoke-fails '' nonzero \
  'nodev-smoke: bin/demo FATAL after composer install --no-dev: a class it needs is only in require-dev\?' \
  'Psr\\Log\\NullLogger.*not found'

# clean: the twin has psr/log in require, so the same install has the
# class and the command really ran.
expect clean tests/nodev-smoke-fixtures/clean '' zero \
  'nodev-smoke: bin/demo ok' \
  'demo ok'

# the commands input reaches the loop: the same clean fixture, named
# explicitly instead of read from composer.json bin.
expect clean-explicit tests/nodev-smoke-fixtures/clean 'bin/demo' zero \
  'nodev-smoke: bin/demo ok' \
  'demo ok'

if [ "$status" -eq 0 ]; then
  echo "check-nodev-smoke-fails: ok"
fi
exit "$status"
