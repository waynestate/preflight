# check-renovate-advisor-pin.ps1: does the preset find the ADVISOR pin?
#
# The Windows twin of check-renovate-advisor-pin.sh; it pulls the custom
# manager's regex out of renovate/default.json and runs it against the
# create-project line as creed and helmet carry it, this repo's own
# .gitlab-ci.yml, and lines that only look alike. The regex uses only \s, \S,
# [0-9] and groups, so .NET reads it the way Renovate's RE2 does.

$ErrorActionPreference = "Stop"

$Root = Split-Path -Parent $PSScriptRoot
$status = 0

function Fail([string]$message) {
  [Console]::Error.WriteLine("check-renovate-advisor-pin: $message")
  $script:status = 1
}

$preset = Join-Path $Root "renovate\default.json"
if (-not (Test-Path -LiteralPath $preset)) {
  [Console]::Error.WriteLine("check-renovate-advisor-pin: renovate/default.json is missing")
  exit 1
}

$text = [System.IO.File]::ReadAllText($preset)
$line = ($text -split "`n") | Where-Object { $_.Contains('create-project\\s+waynestate/advisor') } | Select-Object -First 1
if (-not $line) {
  Fail "no matchStrings entry for composer create-project waynestate/advisor"
  exit 1
}
$re = $line.Trim().TrimEnd(",").Trim('"').Replace('\\', '\')
if (-not $re.Contains('(?<currentValue>')) {
  Fail "the ADVISOR regex has no currentValue group"
  exit 1
}

function Extract([string]$l) {
  $m = [regex]::Match($l, $re)
  if ($m.Success) { return $m.Groups["currentValue"].Value }
  return ""
}

function Expect([string]$want, [string]$l) {
  $got = Extract $l
  if ($got -ne $want) { Fail "expected '$want' from: $l (got '$got')" }
}

Expect "1.0.3" '    - composer create-project waynestate/advisor ../advisor 1.0.3 --no-dev --no-scripts --no-interaction --no-progress --prefer-dist'
Expect "1.2.10" '    - composer create-project waynestate/advisor ../advisor 1.2.10'

$files = @((Join-Path $Root ".gitlab-ci.yml"))
foreach ($member in @("creed", "helmet")) {
  $files += (Join-Path $Root "..\$member\.gitlab-ci.yml")
}
foreach ($f in $files) {
  if (Test-Path -LiteralPath $f) {
    $l = (Get-Content -LiteralPath $f) | Where-Object { $_.Contains('composer create-project waynestate/advisor') } | Select-Object -First 1
    if ($l -and -not (Extract $l)) { Fail "the regex finds no version in ${f}: $l" }
  }
}

Expect "" '    - composer create-project waynestate/squire /tmp/squire 1.2.3'
Expect "" '    - composer create-project laravel/laravel app 11.0.0'
Expect "" '    - composer create-project waynestate/advisor ../advisor'
Expect "" '    - composer create-project waynestate/advisor ../advisor dev-main'
Expect "" '    - composer create-project waynestate/advisor ../advisor ^1.0'
Expect "" '    - composer stack-parts:check'
Expect "" '    - composer require waynestate/advisor 1.0.3'
Expect "" '# ADVISOR is pinned to one release, like every other tool here: 1.0.3'

$rule = [regex]::Match($text, '"matchDepNames":\s*\["waynestate/advisor"\][\s\S]*?\n    \}')
if (-not $rule.Success -or
    $rule.Value -notmatch '"groupName"' -or
    $rule.Value -notmatch '"automerge":\s*false' -or
    $rule.Value -notmatch '"needs-review"' -or
    $rule.Value -notmatch 'Regenerate the parts table') {
  Fail "the waynestate/advisor rule needs a groupName, automerge off, the needs-review label and the regenerate-the-table note"
}

if ($status -eq 0) { Write-Output "check-renovate-advisor-pin: ok" }
exit $status
