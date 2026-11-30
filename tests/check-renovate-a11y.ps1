# check-renovate-a11y.ps1: do the a11y runner pins wait without freezing the week?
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
# string matching, so it needs no modules, no yq and no Docker.

$ErrorActionPreference = "Stop"

$Root = Split-Path -Parent $PSScriptRoot

$status = 0

function Fail([string]$message) {
  [Console]::Error.WriteLine("check-renovate-a11y: $message")
  $script:status = 1
}

$renovate = Join-Path $Root "renovate\default.json"
if (-not (Test-Path -LiteralPath $renovate)) {
  Fail "renovate/default.json is missing"
  exit $status
}

$lines = @(Get-Content -LiteralPath $renovate)

# No yq in the logic, so "parses as JSON" is checked the cheap way: the
# document opens with { on its first line and closes with } on its last.
if ($lines[0] -ne "{") {
  Fail "renovate/default.json does not open with {"
}
if ($lines[-1] -ne "}") {
  Fail "renovate/default.json does not close with }"
}

# The preset turns OSV vulnerability alerts on, so security updates for
# direct dependencies arrive from osv.dev as their own merge requests,
# outside the schedule and the groups below.
if (-not ($lines | Where-Object { $_ -match '"osvVulnerabilityAlerts":\s*true' })) {
  Fail "the preset does not turn osvVulnerabilityAlerts on"
}

# The a11y runner rule: the object around the matchFileNames line that
# lists tools/a11y/**.
$keyIndex = -1
for ($i = 0; $i -lt $lines.Count; $i++) {
  if ($lines[$i] -match '"matchFileNames".*"tools/a11y/\*\*"') {
    $keyIndex = $i
  }
}
if ($keyIndex -lt 0) {
  Fail "the a11y runner rule (matchFileNames tools/a11y/**) is missing"
  exit $status
}
$start = $keyIndex
while ($start -gt 0 -and $lines[$start] -notmatch '^\s*\{\s*$') { $start-- }
$stop = $keyIndex
while ($stop -lt $lines.Count - 1 -and $lines[$stop] -notmatch '^\s*\},?\s*$') { $stop++ }
$rule = @($lines[$start..$stop])

# It must stay switched on: enabled: false would also hold back security
# updates for the same dependencies.
if ($rule | Where-Object { $_ -match '"enabled":\s*false' }) {
  Fail "the a11y runner rule must stay on: enabled: false would also hold back security updates"
}

# Routine updates wait on the Dependency Dashboard.
if (-not ($rule | Where-Object { $_ -match '"dependencyDashboardApproval":\s*true' })) {
  Fail "the a11y runner rule does not hold routine updates on the Dependency Dashboard (dependencyDashboardApproval: true)"
}

# It carries its own group, so the approval never waits up the weekly
# non-major merge request.
if (-not ($rule | Where-Object { $_ -match '"groupName"' })) {
  Fail "the a11y runner rule does not carry its own groupName"
}

# It still matches the three runner packages.
foreach ($package in @("playwright", "@axe-core/playwright", "axe-core")) {
  if (-not ($rule | Where-Object { $_ -match ('"' + $package + '"') })) {
    Fail "the a11y runner rule no longer matches $package"
  }
}

# It sits after the D-176 weekly group rule, so its group and approval win
# the merge for these files.
$d176Index = -1
for ($i = 0; $i -lt $lines.Count; $i++) {
  if ($lines[$i] -match '"groupSlug":\s*"all-non-major"') {
    $d176Index = $i
  }
}
if ($d176Index -lt 0) {
  Fail "the D-176 weekly group rule (groupSlug all-non-major) is missing"
} elseif ($keyIndex -lt $d176Index) {
  Fail "the a11y runner rule sits before the D-176 weekly group rule"
}

if ($status -eq 0) {
  Write-Output "check-renovate-a11y: ok"
}
exit $status
