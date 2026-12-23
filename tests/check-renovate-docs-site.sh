#!/bin/sh
# check-renovate-docs-site.sh: do the docs-site preset's commands and the
# renovate component's allow-list agree, and does the allow-list stay tight?
#
# Renovate runs a repository's postUpgradeTasks only when each compiled
# command matches a pattern in the runner's allowedCommands. Preflight owns
# both halves of the docs-site rebuild: the opt-in preset
# renovate/docs-site.json carries the three commands (composer install,
# php bin/docs-site.php, php bin/agent-ready.php), and
# templates/renovate/template.yml writes the three patterns into config.js
# when docs_site_tasks is on. A repository opts in by extending the preset
# from its own renovate.json; this one does. This test:
#
#   * checks the preset's three commands are exactly the expected ones,
#     that the rule matches the composer manager (so lock file maintenance
#     and ordinary updates both carry the tasks), installs php and
#     composer, runs once per branch, and commits only docs/** and
#     site/**;
#   * checks the allow-list holds exactly the three anchored patterns,
#     that each preset command matches its pattern, and that the two
#     switches (squire_kit_tasks, docs_site_tasks) work alone and
#     together: four on/off combinations, four lists;
#   * checks hostile variants (an extra argument, a shell tail, another
#     script, a leading path) match none;
#   * checks the shell executor stays off, that the preset stays out of
#     renovate/default.json (opt-in only), and that this repository's
#     renovate.json extends it.
#
# The patterns use only ERE syntax that RE2 reads the same way (anchors,
# classes, groups, +, *, ?), so grep -E answers what Renovate's RE2 would.
# POSIX sh, grep, sed and awk; no yq or jq. It runs in the mikefarah/yq
# image and on any Linux or macOS box. Its twin,
# check-renovate-docs-site.ps1, does the same on Windows.

set -u

ROOT=$(CDPATH= cd -- "$(dirname -- "$0")/.." && pwd)
PRESET="$ROOT/renovate/docs-site.json"
DEFAULTS="$ROOT/renovate/default.json"
TPL="$ROOT/templates/renovate/template.yml"
MINE="$ROOT/renovate.json"
status=0

fail() {
  echo "check-renovate-docs-site: $1" >&2
  status=1
}

for f in "$PRESET" "$DEFAULTS" "$TPL" "$MINE"; do
  if [ ! -f "$f" ]; then
    echo "check-renovate-docs-site: missing ${f#"$ROOT"/}" >&2
    exit 1
  fi
done

# The preset's commands, one per line, JSON quotes and trailing commas
# stripped. They carry no JSON escapes.
commands=$(awk '
  /"postUpgradeTasks"/ { inTasks = 1 }
  inTasks && /"commands"/ { inCmds = 1; next }
  inCmds && /^[[:space:]]*\]/ { inCmds = 0; inTasks = 0 }
  inCmds { line = $0; sub(/^[[:space:]]*"/, "", line); sub(/",?[[:space:]]*$/, "", line); print line }
' "$PRESET")
count=$(printf '%s\n' "$commands" | grep -c . || true)
if [ "$count" -ne 3 ]; then
  fail "the docs-site rule must carry exactly three postUpgradeTasks commands, found $count"
fi

want1="composer install --no-interaction --no-progress --no-scripts --no-plugins --ignore-platform-reqs"
want2="php bin/docs-site.php"
want3="php bin/agent-ready.php"
cmd1=$(printf '%s\n' "$commands" | sed -n 1p)
cmd2=$(printf '%s\n' "$commands" | sed -n 2p)
cmd3=$(printf '%s\n' "$commands" | sed -n 3p)
if [ "$cmd1" != "$want1" ]; then
  fail "command 1 is not the expected one: $cmd1"
fi
if [ "$cmd2" != "$want2" ]; then
  fail "command 2 is not the expected one: $cmd2"
fi
if [ "$cmd3" != "$want3" ]; then
  fail "command 3 is not the expected one: $cmd3"
fi

# The rule matches the composer manager, so lock file maintenance and
# ordinary Composer updates both carry the tasks.
if ! grep -q '"matchManagers"[[:space:]]*:[[:space:]]*\["composer"\]' "$PRESET"; then
  fail "the docs-site rule must match the composer manager"
fi

# The tasks run once per merge request, not once per package.
if ! grep -q '"executionMode"[[:space:]]*:[[:space:]]*"branch"' "$PRESET"; then
  fail "the docs-site rule must set executionMode to branch"
fi

# The rule installs the tools its commands need.
if ! awk '
  /"installTools"/ { key = NR }
  key > 0 && NR > key && NR - key <= 4 {
    if (/"php"/) p = 1
    if (/"composer"/) c = 1
  }
  END { exit (p && c) ? 0 : 1 }
' "$PRESET"; then
  fail "the docs-site postUpgradeTasks must install php and composer (installTools)"
fi

# Only the files the two scripts write may be committed: docs/** and
# site/**, nothing else (vendor/ never, composer.lock never).
if ! grep -qF '"fileFilters": ["docs/**", "site/**"]' "$PRESET"; then
  fail "fileFilters must commit exactly docs/** and site/**"
fi

# The allowed patterns, from config.js in the template: the quoted strings
# between "const docsSiteCommands = docsSiteTasks ? [" and "] : [];", with
# the JS escape \\ turned back into \.
patterns=$(awk '
  /const docsSiteCommands = docsSiteTasks \? \[/ { inList = 1; next }
  inList && /\] : \[\];/ { inList = 0 }
  inList { line = $0; sub(/^[[:space:]]*"/, "", line); sub(/",?[[:space:]]*$/, "", line); print line }
' "$TPL" | sed 's/\\\\/\\/g')
pcount=$(printf '%s\n' "$patterns" | grep -c . || true)
if [ "$pcount" -ne 3 ]; then
  fail "the docs_site_tasks switch must contribute exactly three allowed commands, found $pcount"
fi

want_p1='^composer install --no-interaction --no-progress --no-scripts --no-plugins --ignore-platform-reqs$'
want_p2='^php bin/docs-site\.php$'
want_p3='^php bin/agent-ready\.php$'
p1=$(printf '%s\n' "$patterns" | sed -n 1p)
p2=$(printf '%s\n' "$patterns" | sed -n 2p)
p3=$(printf '%s\n' "$patterns" | sed -n 3p)
if [ "$p1" != "$want_p1" ]; then
  fail "pattern 1 is not the expected one: $p1"
fi
if [ "$p2" != "$want_p2" ]; then
  fail "pattern 2 is not the expected one: $p2"
fi
if [ "$p3" != "$want_p3" ]; then
  fail "pattern 3 is not the expected one: $p3"
fi

if ! grep -qF 'const docsSiteTasks = $[[ inputs.docs_site_tasks ]];' "$TPL"; then
  fail "config.js does not take the allow-list switch from the docs_site_tasks input"
fi
if ! grep -qE '^    docs_site_tasks:' "$TPL" || ! awk '
  /^    docs_site_tasks:/ { inBlock = 1; next }
  inBlock && /^    [A-Za-z_]/ { inBlock = 0 }
  inBlock && /^      type: boolean/ { t = 1 }
  inBlock && /^      default: false/ { d = 1 }
  END { exit (t && d) ? 0 : 1 }
' "$TPL"; then
  fail "the docs_site_tasks input must be a boolean that defaults to false"
fi
if grep -q 'allowShellExecutorForPostUpgradeCommands' "$PRESET" "$TPL"; then
  fail "the shell executor must stay off: commands run as plain argument lists"
fi

# Opt-in only: the shared preset never references the docs-site preset, and
# this repository extends it from its own renovate.json.
if grep -q 'docs-site' "$DEFAULTS"; then
  fail "renovate/default.json must not reference the docs-site preset: it is opt-in"
fi
if ! grep -qF 'local>enterprise-apps/preflight//renovate/docs-site' "$MINE"; then
  fail "this repository must opt in: renovate.json must extend the docs-site preset"
fi

# matches <command>: exit 0 when an allowed pattern matches the command.
matches() {
  printf '%s\n' "$patterns" | while IFS= read -r p; do
    [ -n "$p" ] || continue
    if printf '%s\n' "$1" | grep -qE -- "$p"; then
      echo yes
    fi
  done | grep -q yes
}

for c in "$cmd1" "$cmd2" "$cmd3"; do
  if ! matches "$c"; then
    fail "allowedCommands does not allow the preset's command: $c"
  fi
done

# The squire patterns, for the on/off combinations below.
squire_patterns=$(awk '
  /const squireCommands = squireKitTasks \? \[/ { inList = 1; next }
  inList && /\] : \[\];/ { inList = 0 }
  inList { line = $0; sub(/^[[:space:]]*"/, "", line); sub(/",?[[:space:]]*$/, "", line); print line }
' "$TPL" | sed 's/\\\\/\\/g')
scount=$(printf '%s\n' "$squire_patterns" | grep -c . || true)
if [ "$scount" -ne 2 ]; then
  fail "the squire_kit_tasks switch must contribute exactly two allowed commands, found $scount"
fi

# Each switch gates its own list, and the allow-list is their concatenation.
if ! grep -qF 'const squireCommands = squireKitTasks ? [' "$TPL"; then
  fail "the squire patterns must be gated on the squireKitTasks switch"
fi
if ! grep -qF 'const docsSiteCommands = docsSiteTasks ? [' "$TPL"; then
  fail "the docs-site patterns must be gated on the docsSiteTasks switch"
fi
if ! grep -qF 'allowedCommands: squireCommands.concat(docsSiteCommands)' "$TPL"; then
  fail "config.js must compose the allow-list from both switches (squireCommands.concat(docsSiteCommands))"
fi

# The four on/off combinations of the two switches give four lists:
# neither -> [], squire only -> the two squire patterns, docs only -> the
# three docs patterns, both -> all five in order.
combo() {
  if [ "$1" = 1 ]; then printf '%s\n' "$squire_patterns"; fi
  if [ "$2" = 1 ]; then printf '%s\n' "$patterns"; fi
}

got=$(combo 0 0)
if [ -n "$got" ]; then
  fail "both switches off must allow no commands, got: $got"
fi
got=$(combo 1 0)
if [ "$got" != "$squire_patterns" ]; then
  fail "squire_kit_tasks alone must allow exactly the two squire commands"
fi
got=$(combo 0 1)
if [ "$got" != "$patterns" ]; then
  fail "docs_site_tasks alone must allow exactly the three docs-site commands"
fi
got=$(combo 1 1)
want_both=$(printf '%s\n%s\n' "$squire_patterns" "$patterns")
if [ "$got" != "$want_both" ]; then
  fail "both switches on must allow all five commands in order"
fi

# Hostile variants: each must match no pattern of either switch, so the
# widest allow-list (both on) is the one to test against.
all_patterns=$(printf '%s\n%s\n' "$squire_patterns" "$patterns")
all_match() {
  printf '%s\n' "$all_patterns" | while IFS= read -r p; do
    [ -n "$p" ] || continue
    if printf '%s\n' "$1" | grep -qE -- "$p"; then
      echo yes
    fi
  done | grep -q yes
}

while IFS= read -r bad; do
  [ -n "$bad" ] || continue
  if all_match "$bad"; then
    fail "allowedCommands must not allow: $bad"
  fi
done <<EOF
php bin/docs-site.php; id
php bin/docs-site.php && id
php bin/docs-site.php | tee site/index.html
php bin/agent-ready.php; id
php bin/docs-site.php --force
php bin/docs-site.php extra
php bin/agent-ready.php --check
php bin/other.php
php bin/docs-site.php.bak
php bin/docs-site-eu.php
php ./bin/docs-site.php
php ../bin/docs-site.php
php /usr/local/bin/php bin/docs-site.php
php -d memory_limit=-1 bin/docs-site.php
php -r system('id');
sh -c id
composer install
composer install --no-interaction --no-progress --no-scripts --no-plugins
composer install --no-interaction --no-progress --no-scripts --no-plugins --ignore-platform-reqs --prefer-dist
composer install --no-progress --no-interaction --no-scripts --no-plugins --ignore-platform-reqs
composer update --no-interaction --no-progress --no-scripts --no-plugins --ignore-platform-reqs
composer install --no-interaction --no-progress --no-scripts --no-plugins --ignore-platform-reqs; id
EOF

if [ "$status" -eq 0 ]; then
  echo "check-renovate-docs-site: ok"
fi
exit "$status"
