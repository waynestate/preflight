#!/bin/sh
# check-renovate-advisor-pin.sh: does the preset find the ADVISOR pin?
#
# Every stack member's stack-parts CI job installs one exact ADVISOR release
# with a `composer create-project waynestate/advisor ../advisor X.Y.Z` line.
# The custom manager in renovate/default.json reads X.Y.Z from that line so a
# new ADVISOR becomes one merge request per repository. This script pulls the
# manager's regex out of the preset and runs it, with sed, against the line
# as creed and helmet carry it and as this repo's own .gitlab-ci.yml carries
# it: it must yield the version. Lines that only look alike must yield nothing.
# It also checks the rule that keeps those merge requests in their own group,
# waiting for review, with the regenerate-the-table note.
#
# The regex uses only \s, \S, [0-9], classes and one group, so translating
# \s and \S to POSIX classes gives the same answer as Renovate's RE2. Plain
# text matching; no yq, no Node and no Docker.

set -u

ROOT=$(CDPATH= cd -- "$(dirname -- "$0")/.." && pwd)
RENOVATE="$ROOT/renovate/default.json"
CI="$ROOT/.gitlab-ci.yml"

status=0

fail() {
  echo "check-renovate-advisor-pin: $1" >&2
  status=1
}

if [ ! -f "$RENOVATE" ]; then
  echo "check-renovate-advisor-pin: renovate/default.json is missing" >&2
  exit 1
fi

# The JSON string holding the regex, minus its quotes, comma and JSON escaping.
RE=$(grep -F 'create-project\\s+waynestate/advisor' "$RENOVATE" | head -n 1 |
  sed -e 's/^[[:space:]]*"//' -e 's/",\{0,1\}[[:space:]]*$//' -e 's/\\\\/\\/g')
if [ -z "$RE" ]; then
  fail "no matchStrings entry for composer create-project waynestate/advisor"
  exit "$status"
fi
case "$RE" in
  *'(?<currentValue>'*) ;;
  *) fail "the ADVISOR regex has no currentValue group"; exit "$status" ;;
esac

ERE=$(printf '%s' "$RE" | sed -e 's/(?<currentValue>/(/' -e 's/\\s/[[:space:]]/g' -e 's/\\S/[^[:space:]]/g')

# extract LINE: print the version the regex finds in LINE, or nothing.
extract() {
  printf '%s\n' "$1" | sed -n -E "s#.*${ERE}.*#\\1#p"
}

expect() {
  want=$1
  line=$2
  got=$(extract "$line")
  if [ "$got" != "$want" ]; then
    fail "expected '$want' from: $line (got '$got')"
  fi
}

# The line as creed and helmet carry it, indented as in their jobs.
expect "1.0.3" '    - composer create-project waynestate/advisor ../advisor 1.0.3 --no-dev --no-scripts --no-interaction --no-progress --prefer-dist'
# A version at the end of the line, and a newer one.
expect "1.2.10" '    - composer create-project waynestate/advisor ../advisor 1.2.10'

# This repo's own pipeline carries the real line.
if [ -f "$CI" ]; then
  own=$(grep -F 'composer create-project waynestate/advisor' "$CI" | head -n 1)
  if [ -z "$own" ]; then
    fail ".gitlab-ci.yml has no composer create-project waynestate/advisor line"
  else
    got=$(extract "$own")
    if [ -z "$got" ]; then
      fail "the regex finds no version in .gitlab-ci.yml: $own"
    fi
  fi
fi

# Sibling members, when this checkout sits beside them: the same line each.
for member in creed helmet; do
  f="$ROOT/../$member/.gitlab-ci.yml"
  if [ -f "$f" ]; then
    l=$(grep -F 'composer create-project waynestate/advisor' "$f" | head -n 1)
    if [ -n "$l" ] && [ -z "$(extract "$l")" ]; then
      fail "the regex finds no version in $member/.gitlab-ci.yml: $l"
    fi
  fi
done

# Lines that must not match.
expect "" '    - composer create-project waynestate/squire /tmp/squire 1.2.3'
expect "" '    - composer create-project laravel/laravel app 11.0.0'
expect "" '    - composer create-project waynestate/advisor ../advisor'
expect "" '    - composer create-project waynestate/advisor ../advisor dev-main'
expect "" '    - composer create-project waynestate/advisor ../advisor ^1.0'
expect "" '    - composer stack-parts:check'
expect "" '    - composer require waynestate/advisor 1.0.3'
expect "" '# ADVISOR is pinned to one release, like every other tool here: 1.0.3'

# The rule: own group, never auto-merged, labeled, with the regenerate note.
if ! awk '
  /"matchDepNames".*"waynestate\/advisor"/ { key = NR }
  key > 0 && NR >= key && NR - key <= 10 {
    if (/"groupName"/) g = 1
    if (/"automerge":[[:space:]]*false/) a = 1
    if (/"needs-review"/) l = 1
    if (/Regenerate the parts table/) n = 1
  }
  END { exit (g && a && l && n) ? 0 : 1 }
' "$RENOVATE"; then
  fail "the waynestate/advisor rule needs a groupName, automerge off, the needs-review label and the regenerate-the-table note"
fi

if [ "$status" -eq 0 ]; then
  echo "check-renovate-advisor-pin: ok"
fi
exit "$status"
