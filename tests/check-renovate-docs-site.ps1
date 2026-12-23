# check-renovate-docs-site.ps1: do the docs-site preset's commands and the
# renovate component's allow-list agree, and does the allow-list stay tight?
#
# The Windows twin of check-renovate-docs-site.sh; it checks the same
# things the same way:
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
# The patterns use only syntax that RE2 and .NET read the same way (anchors,
# classes, groups, +, *, ?), so -match answers what Renovate's RE2 would.
# Plain string matching; no modules, no yq and no Docker.

$ErrorActionPreference = "Stop"

$Root = Split-Path -Parent $PSScriptRoot

$status = 0

function Fail([string]$message) {
  [Console]::Error.WriteLine("check-renovate-docs-site: $message")
  $script:status = 1
}

$preset = Join-Path $Root "renovate\docs-site.json"
$defaults = Join-Path $Root "renovate\default.json"
$tpl = Join-Path $Root "templates\renovate\template.yml"
$mine = Join-Path $Root "renovate.json"
foreach ($f in @($preset, $defaults, $tpl, $mine)) {
  if (-not (Test-Path -LiteralPath $f)) {
    [Console]::Error.WriteLine("check-renovate-docs-site: missing $f")
    exit 1
  }
}

$presetLines = @(Get-Content -LiteralPath $preset)
$tplLines = @(Get-Content -LiteralPath $tpl)

# The preset's commands, JSON quotes and trailing commas stripped. They
# carry no JSON escapes.
$commands = @()
$inTasks = $false
$inCmds = $false
foreach ($line in $presetLines) {
  if ($line -match '"postUpgradeTasks"') { $inTasks = $true }
  if ($inTasks -and -not $inCmds -and $line -match '"commands"') { $inCmds = $true; continue }
  if ($inCmds -and $line -match '^\s*\]') { $inCmds = $false; $inTasks = $false }
  if ($inCmds) { $commands += ($line -replace '^\s*"', '' -replace '",?\s*$', '') }
}
if ($commands.Count -ne 3) {
  Fail "the docs-site rule must carry exactly three postUpgradeTasks commands, found $($commands.Count)"
}

$want1 = 'composer install --no-interaction --no-progress --no-scripts --no-plugins --ignore-platform-reqs'
$want2 = 'php bin/docs-site.php'
$want3 = 'php bin/agent-ready.php'
$cmd1 = if ($commands.Count -ge 1) { $commands[0] } else { "" }
$cmd2 = if ($commands.Count -ge 2) { $commands[1] } else { "" }
$cmd3 = if ($commands.Count -ge 3) { $commands[2] } else { "" }
if ($cmd1 -cne $want1) { Fail "command 1 is not the expected one: $cmd1" }
if ($cmd2 -cne $want2) { Fail "command 2 is not the expected one: $cmd2" }
if ($cmd3 -cne $want3) { Fail "command 3 is not the expected one: $cmd3" }

# The rule matches the composer manager, so lock file maintenance and
# ordinary Composer updates both carry the tasks.
if (-not ($presetLines | Where-Object { $_ -match '"matchManagers"\s*:\s*\["composer"\]' })) {
  Fail "the docs-site rule must match the composer manager"
}

# The tasks run once per merge request, not once per package.
if (-not ($presetLines | Where-Object { $_ -match '"executionMode"\s*:\s*"branch"' })) {
  Fail "the docs-site rule must set executionMode to branch"
}

# The rule installs the tools its commands need.
$toolsKey = -1
for ($i = 0; $i -lt $presetLines.Count; $i++) {
  if ($presetLines[$i] -match '"installTools"') { $toolsKey = $i }
}
$hasPhp = $false
$hasComposer = $false
if ($toolsKey -ge 0) {
  $last = [Math]::Min($toolsKey + 4, $presetLines.Count - 1)
  for ($j = $toolsKey + 1; $j -le $last; $j++) {
    if ($presetLines[$j] -match '"php"') { $hasPhp = $true }
    if ($presetLines[$j] -match '"composer"') { $hasComposer = $true }
  }
}
if (-not ($hasPhp -and $hasComposer)) {
  Fail "the docs-site postUpgradeTasks must install php and composer (installTools)"
}

# Only the files the two scripts write may be committed: docs/** and
# site/**, nothing else (vendor/ never, composer.lock never).
if (-not ($presetLines | Where-Object { $_.Contains('"fileFilters": ["docs/**", "site/**"]') })) {
  Fail "fileFilters must commit exactly docs/** and site/**"
}

# The allowed patterns, from config.js in the template: the quoted strings
# between "const docsSiteCommands = docsSiteTasks ? [" and "] : [];", with
# the JS escape \\ turned back into \.
$patterns = @()
$inList = $false
foreach ($line in $tplLines) {
  if ($line -match 'const docsSiteCommands = docsSiteTasks \? \[') { $inList = $true; continue }
  if ($inList -and $line -match '\] : \[\];') { $inList = $false }
  if ($inList) {
    $p = $line -replace '^\s*"', '' -replace '",?\s*$', ''
    $patterns += $p.Replace('\\', '\')
  }
}
if ($patterns.Count -ne 3) {
  Fail "the docs_site_tasks switch must contribute exactly three allowed commands, found $($patterns.Count)"
}

$want_p1 = '^composer install --no-interaction --no-progress --no-scripts --no-plugins --ignore-platform-reqs$'
$want_p2 = '^php bin/docs-site\.php$'
$want_p3 = '^php bin/agent-ready\.php$'
$p1 = if ($patterns.Count -ge 1) { $patterns[0] } else { "" }
$p2 = if ($patterns.Count -ge 2) { $patterns[1] } else { "" }
$p3 = if ($patterns.Count -ge 3) { $patterns[2] } else { "" }
if ($p1 -cne $want_p1) { Fail "pattern 1 is not the expected one: $p1" }
if ($p2 -cne $want_p2) { Fail "pattern 2 is not the expected one: $p2" }
if ($p3 -cne $want_p3) { Fail "pattern 3 is not the expected one: $p3" }

if (-not ($tplLines | Where-Object { $_.Contains('const docsSiteTasks = $[[ inputs.docs_site_tasks ]];') })) {
  Fail "config.js does not take the allow-list switch from the docs_site_tasks input"
}
$inBlock = $false
$isBool = $false
$isFalse = $false
foreach ($line in $tplLines) {
  if ($line -match '^    docs_site_tasks:') { $inBlock = $true; continue }
  if ($inBlock -and $line -match '^    [A-Za-z_]') { $inBlock = $false }
  if ($inBlock -and $line -match '^      type: boolean') { $isBool = $true }
  if ($inBlock -and $line -match '^      default: false') { $isFalse = $true }
}
if (-not ($isBool -and $isFalse)) {
  Fail "the docs_site_tasks input must be a boolean that defaults to false"
}
if (($presetLines + $tplLines) | Where-Object { $_ -match 'allowShellExecutorForPostUpgradeCommands' }) {
  Fail "the shell executor must stay off: commands run as plain argument lists"
}

# Opt-in only: the shared preset never references the docs-site preset, and
# this repository extends it from its own renovate.json.
$defaultLines = @(Get-Content -LiteralPath $defaults)
if ($defaultLines | Where-Object { $_ -match 'docs-site' }) {
  Fail "renovate/default.json must not reference the docs-site preset: it is opt-in"
}
$myLines = @(Get-Content -LiteralPath $mine)
if (-not ($myLines | Where-Object { $_.Contains('local>enterprise-apps/preflight//renovate/docs-site') })) {
  Fail "this repository must opt in: renovate.json must extend the docs-site preset"
}

function Test-Allowed([string]$command) {
  foreach ($p in $script:patterns) {
    if ($command -cmatch $p) { return $true }
  }
  return $false
}

foreach ($c in @($cmd1, $cmd2, $cmd3)) {
  if (-not (Test-Allowed $c)) { Fail "allowedCommands does not allow the preset's command: $c" }
}

# The squire patterns, for the on/off combinations below.
$squirePatterns = @()
$inList = $false
foreach ($line in $tplLines) {
  if ($line -match 'const squireCommands = squireKitTasks \? \[') { $inList = $true; continue }
  if ($inList -and $line -match '\] : \[\];') { $inList = $false }
  if ($inList) {
    $p = $line -replace '^\s*"', '' -replace '",?\s*$', ''
    $squirePatterns += $p.Replace('\\', '\')
  }
}
if ($squirePatterns.Count -ne 2) {
  Fail "the squire_kit_tasks switch must contribute exactly two allowed commands, found $($squirePatterns.Count)"
}

# Each switch gates its own list, and the allow-list is their concatenation.
if (-not ($tplLines | Where-Object { $_.Contains('const squireCommands = squireKitTasks ? [') })) {
  Fail "the squire patterns must be gated on the squireKitTasks switch"
}
if (-not ($tplLines | Where-Object { $_.Contains('const docsSiteCommands = docsSiteTasks ? [') })) {
  Fail "the docs-site patterns must be gated on the docsSiteTasks switch"
}
if (-not ($tplLines | Where-Object { $_.Contains('allowedCommands: squireCommands.concat(docsSiteCommands)') })) {
  Fail "config.js must compose the allow-list from both switches (squireCommands.concat(docsSiteCommands))"
}

# The four on/off combinations of the two switches give four lists:
# neither -> [], squire only -> the two squire patterns, docs only -> the
# three docs patterns, both -> all five in order.
function Combo([int]$squire, [int]$docs) {
  $out = @()
  if ($squire -eq 1) { $out += $script:squirePatterns }
  if ($docs -eq 1) { $out += $script:patterns }
  return $out
}

$got = @(Combo 0 0)
if ($got.Count -ne 0) { Fail "both switches off must allow no commands, got: $($got -join ' | ')" }
$got = @(Combo 1 0)
if (($got -join "`n") -cne ($squirePatterns -join "`n")) { Fail "squire_kit_tasks alone must allow exactly the two squire commands" }
$got = @(Combo 0 1)
if (($got -join "`n") -cne ($patterns -join "`n")) { Fail "docs_site_tasks alone must allow exactly the three docs-site commands" }
$got = @(Combo 1 1)
$wantBoth = @($squirePatterns) + @($patterns)
if (($got -join "`n") -cne ($wantBoth -join "`n")) { Fail "both switches on must allow all five commands in order" }

# Hostile variants: each must match no pattern of either switch, so the
# widest allow-list (both on) is the one to test against.
$allPatterns = @($squirePatterns) + @($patterns)
function Test-AllowedAll([string]$command) {
  foreach ($p in $script:allPatterns) {
    if ($command -cmatch $p) { return $true }
  }
  return $false
}

$bad = @(
  'php bin/docs-site.php; id',
  'php bin/docs-site.php && id',
  'php bin/docs-site.php | tee site/index.html',
  'php bin/agent-ready.php; id',
  'php bin/docs-site.php --force',
  'php bin/docs-site.php extra',
  'php bin/agent-ready.php --check',
  'php bin/other.php',
  'php bin/docs-site.php.bak',
  'php bin/docs-site-eu.php',
  'php ./bin/docs-site.php',
  'php ../bin/docs-site.php',
  'php /usr/local/bin/php bin/docs-site.php',
  'php -d memory_limit=-1 bin/docs-site.php',
  "php -r system('id');",
  'sh -c id',
  'composer install',
  'composer install --no-interaction --no-progress --no-scripts --no-plugins',
  'composer install --no-interaction --no-progress --no-scripts --no-plugins --ignore-platform-reqs --prefer-dist',
  'composer install --no-progress --no-interaction --no-scripts --no-plugins --ignore-platform-reqs',
  'composer update --no-interaction --no-progress --no-scripts --no-plugins --ignore-platform-reqs',
  'composer install --no-interaction --no-progress --no-scripts --no-plugins --ignore-platform-reqs; id'
)
foreach ($b in $bad) {
  if (Test-AllowedAll $b) { Fail "allowedCommands must not allow: $b" }
}

if ($status -eq 0) {
  Write-Output "check-renovate-docs-site: ok"
}
exit $status
