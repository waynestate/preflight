# check-nodev-smoke-fails.ps1: does the nodev-smoke component still fail a
# bin command that fatals after composer install --no-dev (a class that
# only arrives through require-dev), and pass one whose class is in
# require?
#
# Windows twin of check-nodev-smoke-fails.sh. The .sh is the payload of
# a container: it runs inside the template's image (composer:2.11.1, pinned
# by digest in templates/nodev-smoke/template.yml), renders the
# template's own script lines per case and runs them on copies of
# tests/nodev-smoke-fails (must-fail) and tests/nodev-smoke-fixtures/clean
# (clean). This wrapper checks the template lines natively, then runs the
# .sh in that image with Docker, on a read-only mount:
#
#   docker run --rm -v "<repo>:/app:ro" -w /app \
#     composer:2.11.1@sha256:8de2184c6de224f4689e8f80ed5f5edaf0030b6b8b7839a22a2bcb6722ac87d0 \
#     sh tests/check-nodev-smoke-fails.sh
#
# The install downloads the locked packages, so this needs the network.
# One result line per case goes to stdout; a case's output is printed only
# when it went wrong. Needs PowerShell 7 and Docker, no bash. Its twin,
# check-nodev-smoke-fails.sh, does the same on Linux and macOS.

$ErrorActionPreference = "Stop"

$Root = Split-Path -Parent $PSScriptRoot

$Image = "composer:2.11.1@sha256:8de2184c6de224f4689e8f80ed5f5edaf0030b6b8b7839a22a2bcb6722ac87d0"
$Template = Join-Path $Root "templates/nodev-smoke/template.yml"

$status = 0

function Fail([string]$message) {
  [Console]::Error.WriteLine("check-nodev-smoke-fails: $message")
  $script:status = 1
}

# (a) the job lets the smoke's verdict be the result: no allow_failure, no
# flag that skips a package's own scripts, the install line exact, and the
# verdict lines and the exit-255 rule kept.
if (Test-Path -LiteralPath $Template) {
  $lines = [IO.File]::ReadAllLines($Template)
  $sep = -1
  for ($i = 0; $i -lt $lines.Count; $i++) {
    if ($lines[$i] -match '^---\s*$') { $sep = $i }
  }
  if ($sep -lt 0) {
    Fail "no '---' separator between the spec and jobs documents"
  } else {
    $jobs = @($lines[($sep + 1)..($lines.Count - 1)])
    if ($jobs | Where-Object { $_ -match '^  allow_failure:' }) {
      Fail "the nodev-smoke job has allow_failure; a fatal must fail"
    }
    if ($jobs | Where-Object { $_.Contains('--no-scripts') }) {
      Fail "the nodev-smoke job passes --no-scripts; a package's own post-install scripts are part of what users run"
    }
    $installLine = '      composer install --no-dev --no-interaction --no-progress --prefer-dist'
    if (-not ($jobs -ccontains $installLine)) {
      Fail 'the job lost its install line: expected "composer install --no-dev --no-interaction --no-progress --prefer-dist"'
    }
    $fatalRule = '        if [ "$status" -eq 255 ] || [ -n "$fatal_line" ]; then'
    if (-not ($jobs -ccontains $fatalRule)) {
      Fail 'the job lost its fatal rule: exit 255 or a PHP Fatal error / Uncaught Error: Class line'
    }
    $fatalLine = '          echo "nodev-smoke: $bin FATAL after composer install --no-dev: a class it needs is only in require-dev? $fatal_line"'
    if (-not ($jobs -ccontains $fatalLine)) {
      Fail 'the job lost its FATAL line: "nodev-smoke: <bin> FATAL after composer install --no-dev: a class it needs is only in require-dev? <first fatal line>"'
    }
    $okLine = '          echo "nodev-smoke: $bin ok"'
    if (-not ($jobs -ccontains $okLine)) {
      Fail 'the job lost its ok line: "nodev-smoke: <bin> ok"'
    }
    $noBinsLine = '        echo "nodev-smoke: no bin entries in composer.json and no commands input, nothing to smoke."'
    if (-not ($jobs -ccontains $noBinsLine)) {
      Fail 'the job lost its no-bins line: "nodev-smoke: no bin entries in composer.json and no commands input, nothing to smoke."'
    }
  }
} else {
  Fail "template missing: templates/nodev-smoke/template.yml"
}

foreach ($f in @(
    'tests/nodev-smoke-fails/composer.json',
    'tests/nodev-smoke-fails/composer.lock',
    'tests/nodev-smoke-fails/bin/demo',
    'tests/nodev-smoke-fixtures/clean/composer.json',
    'tests/nodev-smoke-fixtures/clean/composer.lock',
    'tests/nodev-smoke-fixtures/clean/bin/demo'
  )) {
  if (-not (Test-Path -LiteralPath (Join-Path $Root $f))) {
    Fail "fixture missing: $f"
  }
}

if (-not (Get-Command docker -ErrorAction SilentlyContinue)) {
  [Console]::Error.WriteLine("check-nodev-smoke-fails: docker is required")
  exit 1
}

if ($status -ne 0) {
  exit 1
}

# The script copies the fixtures to a temp dir inside the container and
# uses a fresh Composer home and cache there; the checkout is mounted
# read-only and keeps no cache.
docker run --rm -v "${Root}:/app:ro" -w /app $Image "sh" "tests/check-nodev-smoke-fails.sh"
exit $LASTEXITCODE
