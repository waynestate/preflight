#!/bin/sh
# check-renovate-a11y.sh: do the a11y runner pins wait without freezing the week?
#
# The a11y runner pins under tools/a11y/ (playwright, @axe-core/playwright
# and axe-core) move with the Preflight a11y tag, not individual Renovate
# updates. The shared preset holds their routine updates on the Dependency
# Dashboard in their own group, so the weekly non-major merge request never
# waits on them, and it keeps the rule switched on, because enabled: false
# would also hold back security updates for the same dependencies. It also
# keeps the preset's OSV switch on (osvVulnerabilityAlerts: true), because
# the rule's promise that security updates are not held back only matters
# while security merge requests exist. The script checks these with plain
# text matching, so it needs no yq and runs in the mikefarah/yq image and on
# any Linux or macOS box.

set -u

ROOT=$(CDPATH= cd -- "$(dirname -- "$0")/.." && pwd)

RENOVATE="$ROOT/renovate/default.json"

status=0

fail() {
  echo "check-renovate-a11y: $1" >&2
  status=1
}

if [ ! -f "$RENOVATE" ]; then
  fail "renovate/default.json is missing"
  exit "$status"
fi

# No yq in the logic, so "parses as JSON" is checked the cheap way: the
# document opens with { on its first line and closes with } on its last.
if [ "$(head -n 1 "$RENOVATE")" != "{" ]; then
  fail "renovate/default.json does not open with {"
fi
if [ "$(tail -n 1 "$RENOVATE")" != "}" ]; then
  fail "renovate/default.json does not close with }"
fi

# The preset turns OSV vulnerability alerts on, so security updates for
# direct dependencies arrive from osv.dev as their own merge requests,
# outside the schedule and the groups below.
if ! grep -q '"osvVulnerabilityAlerts"[[:space:]]*:[[:space:]]*true' "$RENOVATE"; then
  fail "the preset does not turn osvVulnerabilityAlerts on"
fi

# The a11y runner rule: the object around the matchFileNames line that
# lists tools/a11y/**. One key per line and inline arrays keep the brace
# walk honest.
RULE=$(awk '
  { lines[NR] = $0 }
  /"matchFileNames".*"tools\/a11y\/\*\*/ { hit = NR }
  END {
    if (hit == 0) exit 1
    start = hit
    while (start > 1 && lines[start] !~ /^[[:space:]]*\{[[:space:]]*$/) start--
    stop = hit
    while (stop < NR && lines[stop] !~ /^[[:space:]]*\},?[[:space:]]*$/) stop++
    for (i = start; i <= stop; i++) print lines[i]
  }
' "$RENOVATE") || RULE=""

if [ -z "$RULE" ]; then
  fail "the a11y runner rule (matchFileNames tools/a11y/**) is missing"
  exit "$status"
fi

# It must stay switched on: enabled: false would also hold back security
# updates for the same dependencies.
if printf '%s\n' "$RULE" | grep -q '"enabled"[[:space:]]*:[[:space:]]*false'; then
  fail "the a11y runner rule must stay on: enabled: false would also hold back security updates"
fi

# Routine updates wait on the Dependency Dashboard.
if ! printf '%s\n' "$RULE" | grep -q '"dependencyDashboardApproval"[[:space:]]*:[[:space:]]*true'; then
  fail "the a11y runner rule does not hold routine updates on the Dependency Dashboard (dependencyDashboardApproval: true)"
fi

# It carries its own group, so the approval never waits up the weekly
# non-major merge request.
if ! printf '%s\n' "$RULE" | grep -q '"groupName"'; then
  fail "the a11y runner rule does not carry its own groupName"
fi

# It still matches the three runner packages.
for pkg in playwright '@axe-core/playwright' axe-core; do
  if ! printf '%s\n' "$RULE" | grep -q "\"$pkg\""; then
    fail "the a11y runner rule no longer matches $pkg"
  fi
done

# It sits after the D-176 weekly group rule, so its group and approval win
# the merge for these files.
A11Y_LINE=$(grep -n '"matchFileNames".*"tools/a11y/\*\*' "$RENOVATE" | head -n 1 | cut -d: -f1)
D176_LINE=$(grep -n '"groupSlug"[[:space:]]*:[[:space:]]*"all-non-major"' "$RENOVATE" | head -n 1 | cut -d: -f1)
if [ -z "$D176_LINE" ]; then
  fail "the D-176 weekly group rule (groupSlug all-non-major) is missing"
elif [ "$A11Y_LINE" -lt "$D176_LINE" ]; then
  fail "the a11y runner rule sits before the D-176 weekly group rule"
fi

if [ "$status" -eq 0 ]; then
  echo "check-renovate-a11y: ok"
fi
exit "$status"
