---
title: "Preflight: Every push is cleared for takeoff."
description: "Preflight is a set of GitLab CI/CD components for Wayne State apps. Include them and your pipeline runs PROCTOR, PHP tests on each supported version, a Composer audit, an SBOM, Pint, PHPStan and ESLint."
url: https://preflight.apps.wayne.edu/
llms: https://preflight.apps.wayne.edu/llms.txt
generator: Squire agent-ready
---

Wayne State app stack · CI templates

# Preflight

Every push is cleared for takeoff.

pre·flight noun The checklist a pilot runs before takeoff. Every push runs this one before Citadel.

Preflight is a set of GitLab CI/CD components. Add them to the `include:` block in your `.gitlab-ci.yml` and your pipeline runs PROCTOR, PHP tests on each supported version, a Composer audit, an SBOM, Pint, PHPStan and ESLint, the same way the other stack apps do.

.gitlab-ci.yml

```
include:
  - component: $CI_SERVER_FQDN/enterprise-apps/preflight/php-test@8c31969773afb7666da75e6f5347a153fbe8f666 # 0.15.0
```

Already included in [WELD](https://weld.apps.wayne.edu/) and in every [Sourdough](https://sourdough.apps.wayne.edu/) app. Use Preflight on its own to give a GitLab project you already have the stack's CI checks.

[Run the checklist](https://preflight.apps.wayne.edu/#checklist) [File a flight plan](https://preflight.apps.wayne.edu/#flight-plan)

![Preflight mark: a runway in perspective with a gold centerline](https://preflight.apps.wayne.edu/brand/preflight-avatar-512.png)

Normal procedures

## Before takeoff

These are the jobs the components add to your app's own pipeline, in the order the card lists them. Scroll, and it runs itself.

WSU app stack · normal checklist

Before takeoff · every push

1. PROCTOR Checked
   Checks the app against the stack's standards and publishes the result as a GitLab Code Quality report.
   `vendor/bin/proctor check --format=codequality`
2. PHP tests 8.3 · 8.4 · 8.5 · 8.6 pass
   One job per supported PHP version, through `parallel:matrix`. End-of-life PHP is not on the list.
   `vendor/bin/phpunit`
3. Composer audit No advisories
   Audits the exact versions in `composer.lock` and fails the pipeline on a known advisory.
   `composer audit --locked`
4. SBOM Validated
   A CycloneDX bill of materials, validated and kept as a job artifact. The app's `composer.json` is never touched.
   `composer CycloneDX:make-sbom --output-format=JSON --validate`
5. Pint Clean
   The app's own Laravel Pint, in test mode, with the app's own `pint.json`.
   `vendor/bin/pint --test --config=pint.json`
6. PHPStan No errors
   The app's own PHPStan, writing its findings as a Code Quality report.
   `vendor/bin/phpstan analyse --error-format=gitlab`
7. ESLint · Prettier Clean
   The app's own ESLint and `prettier --check`, installed from the lock with scripts off.
   `npx --no-install eslint .`
8. A11y · axe-core No violations
   axe-core in Playwright on the app's pages, light and dark, at 320 and 1280 px. WCAG 2.1 AA by default; one input adds 2.2 AA.
   `node check.mjs config.json`
9. Clearance Cleared for takeoff
   Every gate green. The release is free to leave for Citadel.

Checklist complete. Tray tables up, tests green.

- PROCTOR
- PHP 8.3
- PHP 8.4
- PHP 8.5
- PHP 8.6
- AUDIT
- SBOM
- PINT
- PHPSTAN
- ESLINT
- A11Y
- CONTRACT
- FRESHNESScoming soon
- CLEARED FOR TAKEOFF

Makes the Composer audit fail, to show the pipeline holding short.

Cockpit placards

## Ten checks, one include each

Each one is an ordinary GitLab job with typed inputs, and the defaults below are what you get if you set nothing. All ten are in the 0.14.0 tag, so pin the full commit SHA of the release tag, with the tag in a comment. Six more components ship in the same tag, and the docs cover each one: `secret-detection`, `squire-kit`, `portability`, `package-publish`, `renovate` and `npm-audit`. New in 0.12.0: a seventeenth component, `release-gate`, which fails a tag pipeline unless the default branch already ran a successful pipeline on the tagged commit. New in 0.10.0: `proctor` and `mysql56-migrate` default to PHP 8.5 (8.3 or later still flies through `image`), Playwright and Renovate move to new digests, Preflight's deploy kit follows Squire 0.11.1, and a `must-fail-composer-ci` job and two new guards make the pipeline do what the docs say it does. Nothing renamed, nothing removed. Since 0.9.0: `composer-ci` and `proctor`'s `check_path`; since 0.8.0, `portability`'s `session_header`. Every input on these placards is held to [a written contract](https://preflight.apps.wayne.edu/#contract).

in 0.15.0

### proctor

Watches the cabin.

Runs PROCTOR's checks, publishes a Code Quality report and, since 0.5.0, keeps `proctor.json` for Rollcall.

```
- component: $CI_SERVER_FQDN/enterprise-apps/preflight/proctor@8c31969773afb7666da75e6f5347a153fbe8f666 # 0.15.0
```

**7 inputs**

- **stage**: `test`
- **image**: `php:8.6-cli-trixie@sha256:…`
- **composer_version**: `2.11.1`
- **allow_failure**: `false`
- **proctor_command**: `vendor/bin/proctor check --format=codequality`
- **working_dir**: `.`
- **check_path**: `""`

in 0.15.0

### php-test

Four engines, all running.

The test command on each supported PHP version, one job per version.

```
- component: $CI_SERVER_FQDN/enterprise-apps/preflight/php-test@8c31969773afb7666da75e6f5347a153fbe8f666 # 0.15.0
```

**6 inputs**

- **stage**: `test`
- **image**: `php:${PHP_VERSION}-cli-trixie`
- **php_versions**: `["8.3", "8.4", "8.5", "8.6"]`
- **composer_version**: `2.11.1`
- **test_command**: `vendor/bin/phpunit`
- **working_dir**: `.`

in 0.15.0

### mysql56-migrate

Practice on the runway you land on.

Runs the app's migrations against a real MySQL 5.6.51, the version of Citadel's shared server, on the runner tagged `amd64`. SQLite waves through a `JSON` column or a too-long utf8mb4 index; 5.6 does not.

```
- component: $CI_SERVER_FQDN/enterprise-apps/preflight/mysql56-migrate@8c31969773afb7666da75e6f5347a153fbe8f666 # 0.15.0
```

**6 inputs**

- **stage**: `test`
- **image**: `php:8.6-cli-trixie@sha256:…`
- **service_image**: `mysql:5.6.51@sha256:…`
- **migrate_command**: `php artisan migrate --force --no-interaction`
- **tags**: `["amd64"]`
- **php_extensions**: `["pdo_mysql"]`

in 0.15.0

### composer-audit

Checks the passenger list.

`composer audit --locked`, failing on any advisory.

```
- component: $CI_SERVER_FQDN/enterprise-apps/preflight/composer-audit@8c31969773afb7666da75e6f5347a153fbe8f666 # 0.15.0
```

**3 inputs**

- **stage**: `test`
- **image**: `composer:2.11.1@sha256:…`
- **working_dir**: `.`

in 0.15.0

### sbom

The cargo manifest.

A validated CycloneDX SBOM, published as an artifact. The plugin installs globally, so the app's files stay as they are.

```
- component: $CI_SERVER_FQDN/enterprise-apps/preflight/sbom@8c31969773afb7666da75e6f5347a153fbe8f666 # 0.15.0
```

**4 inputs**

- **stage**: `test`
- **image**: `composer:2.11.1@sha256:…`
- **omit_dev**: `true`
- **output**: `sbom.cdx.json`

in 0.15.0

### pint

Uniform pressed.

The app's own Laravel Pint in test mode. The app requires `laravel/pint` and ships a `pint.json`.

```
- component: $CI_SERVER_FQDN/enterprise-apps/preflight/pint@8c31969773afb7666da75e6f5347a153fbe8f666 # 0.15.0
```

**4 inputs**

- **stage**: `test`
- **image**: `composer:2.11.1@sha256:…`
- **config**: `pint.json`
- **working_dir**: `.`

in 0.15.0

### phpstan

Instruments cross-checked.

The app's own PHPStan, with a Code Quality report. The app requires `phpstan/phpstan` and ships a `phpstan.neon`.

```
- component: $CI_SERVER_FQDN/enterprise-apps/preflight/phpstan@8c31969773afb7666da75e6f5347a153fbe8f666 # 0.15.0
```

**5 inputs**

- **stage**: `test`
- **image**: `composer:2.11.1@sha256:…`
- **config**: `phpstan.neon`
- **memory_limit**: `1G`
- **working_dir**: `.`

in 0.15.0

### eslint

The front cabin, too.

The app's own ESLint and Prettier. The app requires `@waynestate/pinstripe`, `eslint` and `prettier`.

```
- component: $CI_SERVER_FQDN/enterprise-apps/preflight/eslint@8c31969773afb7666da75e6f5347a153fbe8f666 # 0.15.0
```

**5 inputs**

- **stage**: `test`
- **image**: `node:22.13-alpine@sha256:…`
- **working_dir**: `.`
- **eslint_args**: `.`
- **prettier**: `true`

in 0.15.0

### a11y

Boarding for every passenger.

Opens the pages in Chromium and fails on any axe-core violation, with the reflow check at 320 px. It serves a static `site_dir`, or checks a running app at `base_url`.

```
- component: $CI_SERVER_FQDN/enterprise-apps/preflight/a11y@8c31969773afb7666da75e6f5347a153fbe8f666 # 0.15.0
```

**6 inputs**

- **stage**: `test`
- **image**: `playwright:v1.65.2-noble@sha256:…`
- **site_dir**: `site`
- **pages**: `["**/*.html"]`
- **base_url**: `""`
- **wcag_tags**: `wcag21aa` and below

in 0.15.0

### composer-ci

Your checklist, flown as written.

`composer install`, then the project's own `composer ci`, whose exit code decides the job. There is no `allow_failure` input: a red `composer ci` holds the pipeline.

```
- component: $CI_SERVER_FQDN/enterprise-apps/preflight/composer-ci@8c31969773afb7666da75e6f5347a153fbe8f666 # 0.15.0
```

**3 inputs**

- **stage**: `test`
- **image**: `composer:2.11.1@sha256:…`
- **working_dir**: `.`

in 0.15.0

### php-package.yml

Two cockpits, one checklist.

Components stay inside one GitLab instance, so GitHub mirrors call this reusable workflow instead: `composer ci` on each PHP version, then a Composer audit.

```
uses: waynestate/preflight/.github/workflows/php-package.yml@8c31969773afb7666da75e6f5347a153fbe8f666 # 0.15.0
```

**3 inputs**

- **php-versions**: `'["8.3","8.4","8.5"]'`
- **ci-command**: `composer ci`
- **working-directory**: `.`

### Deferred items

On the list, not yet on board. Nothing to include until it lands, and the next tag has no date yet. The accessibility suite and the Squire kit check left this list in 0.2.0; the contract suite left it in 0.5.0 and lights the CONTRACT lamp now (see [The inputs contract](https://preflight.apps.wayne.edu/#contract)).

- Coming soonSite freshnessPlanned. Not in this repo yet.

Type certificate

## The inputs contract

Your `include:` lines lean on names: an input like `php_versions`, a job called `php-test` that your own file may extend. Every one of them is written down in `contract/inputs.json`, and Preflight's build fails the moment a template drifts from it.

Type certificate data sheet

`proctor`

**proctor inputs in contract/inputs.json, abridged. The row marked revised changed its default from 0.9.0 to 0.10.0.**

| Input | Type | Default |
| --- | --- | --- |
| `stage` | string | `test` |
| `image` Default moved: PHP 8.5, the stack's default line (it was 8.4). Set this input and you keep 8.3 or later | string | `php:8.5-cli-trixie@sha256:…` |
| `composer_version` | string | `2.11.1` |
| `allow_failure` | boolean | `false` |
| `proctor_command` | string | `vendor/bin/proctor check` `--format=codequality` |
| `working_dir` | string | `.` |
| `git_depth` | string | `0` |
| `check_path` | string | `""` |

Default moved on another entry

**One input on another entry whose default moved from 0.9.0 to 0.10.0.**

| Input | Type | Default |
| --- | --- | --- |
| `image` On `mysql56-migrate`: PHP 8.5 (it was 8.3), against the same MySQL 5.6.51 | string | `php:8.5-cli-trixie@sha256:…` |

Log of amendments

1. **0.1.0** Entered on the sheet: six inputs, and the first item on the checklist.
2. **0.1.4** Added `job_name`, so the job can be included twice.
3. **0.3.0** Added `image_prefix`: images come through the Dependency Proxy.
4. **0.4.0** Added `git_depth`: a full clone by default, so PROCTOR can see who wrote each override.
5. **0.9.0** Added `check_path`. Nothing renamed, nothing removed.
6. **0.10.0** `image` defaults to PHP 8.5. Nothing added, renamed or removed.

One of seventeen entries on main, abridged. A bar in the margin marks a line revised from 0.9.0 to 0.10.0: the default image moves to PHP 8.5 on this sheet and on `mysql56-migrate`'s. A moved default needs no notice, only a line in the log; pin `image` and you keep the engine you had. Four additions in fifteen tags, and not one rename: a well-kept logbook.

1. **Renames are announced.** An input or job is renamed or removed only in a release whose Upgrading notes list it under Breaking. Before 1.0 that is a new minor, never a patch.
2. **Tighter counts too.** A pattern that stops a value you used to pass is breaking, and gets the same notice.
3. **Defaults move in the open.** Image digests are defaults, and Renovate moves them. Leave an input unset and you get the new default when you move the pin.

Before you move a pin, read the diff:

```
$ git diff -U0 0.9.0 0.10.0 -- contract/inputs.json
@@ -8 +8 @@
-        { "name": "image", "type": "string", "default": "php:8.4-cli-trixie@sha256:9cf851bc2c1b37c3e59dfd677a3c3e56d485af5a47c93f629424bb039eafcb69" },
+        { "name": "image", "type": "string", "default": "php:8.5-cli-trixie@sha256:50956f094e90a716d43bea28087d447555ad80510e386ab8c9c10d8c70d781a9" },
[folded: the renovate and a11y digests Renovate moved, two hunks]
@@ -212 +212 @@
-        { "name": "image", "type": "string", "default": "php:8.3-cli-trixie@sha256:628102249d93494233b54490b785f12db9cd60f4dc89416dfca15973f2125f10" },
+        { "name": "image", "type": "string", "default": "php:8.5-cli-trixie@sha256:50956f094e90a716d43bea28087d447555ad80510e386ab8c9c10d8c70d781a9" },
```

[The inputs contract, in full](https://preflight.apps.wayne.edu/docs/guides/inputs-contract.html) [Upgrading](https://preflight.apps.wayne.edu/docs/upgrading.html)

Quick start

## File a flight plan

Box 1 is the one every app needs: after it, merge requests and pushes to the default branch run the checklist. The other three cover project settings, GitHub mirrors and running Preflight's own checks.

1 Route · `.gitlab-ci.yml`

### Include the components

The `workflow:rules` block has to live in the app's own file: a component cannot set when the pipeline runs. Already keep your checks in a `composer ci` script? Add `composer-ci` to the block and it runs that script as written.

```
workflow:
  rules:
    - if: $CI_PIPELINE_SOURCE == "merge_request_event"
    - if: $CI_COMMIT_BRANCH == $CI_DEFAULT_BRANCH

include:
  - component: $CI_SERVER_FQDN/enterprise-apps/preflight/proctor@8c31969773afb7666da75e6f5347a153fbe8f666 # 0.15.0
  - component: $CI_SERVER_FQDN/enterprise-apps/preflight/php-test@8c31969773afb7666da75e6f5347a153fbe8f666 # 0.15.0
  - component: $CI_SERVER_FQDN/enterprise-apps/preflight/composer-audit@8c31969773afb7666da75e6f5347a153fbe8f666 # 0.15.0
  - component: $CI_SERVER_FQDN/enterprise-apps/preflight/sbom@8c31969773afb7666da75e6f5347a153fbe8f666 # 0.15.0
  - component: $CI_SERVER_FQDN/enterprise-apps/preflight/pint@8c31969773afb7666da75e6f5347a153fbe8f666 # 0.15.0
  - component: $CI_SERVER_FQDN/enterprise-apps/preflight/phpstan@8c31969773afb7666da75e6f5347a153fbe8f666 # 0.15.0
  - component: $CI_SERVER_FQDN/enterprise-apps/preflight/eslint@8c31969773afb7666da75e6f5347a153fbe8f666 # 0.15.0
```

2 Switches · project settings

### Three settings that make gates harder to skip

All three work on GitLab Community Edition. Flip each one as you set it.

- [ ] **Protect the default branch** and require a merge request to change it, so every change to `.gitlab-ci.yml` gets a reviewer.
- [ ] **Set "Minimum role to use pipeline variables" to `no_one_allowed`** unless the project needs them. Inputs are fixed and type checked for the whole run.
- [ ] **Keep secrets away from fork merge requests.** Review a fork's `.gitlab-ci.yml` before running its pipeline, and never give it protected variables.

0 of 3 set

3 Alternate · GitHub mirror

### Mirrored to GitHub? Same checks there

A package mirrored to `github.com/waynestate` keeps its checks in a `ci` script in `composer.json` and calls the reusable workflow from `.github/workflows/ci.yml`. A release tag is not done until it is green on both sides.

```
name: CI

on:
  push:
    branches: ['**']
    tags: ['v*', '*.*.*']

jobs:
  ci:
    uses: waynestate/preflight/.github/workflows/php-package.yml@8c31969773afb7666da75e6f5347a153fbe8f666 # 0.15.0
```

4 Ground check · your machine

### Run Preflight's own checks locally

From a clone of this repo: the template lint, its fixture tests, the inputs contract test, Pint and PHPStan through `composer ci`, then the contract job's own check. Changed an input on purpose? `composer contract:update` rewrites `contract/inputs.json` for the same commit.

**Windows**

PowerShell 7. `composer ci` needs PHP 8.3+ and Composer; the contract check runs yq in Docker.

```
PS> composer install
PS> composer ci
PS> pwsh -File tests/check-contract.ps1
```

No PHP on the machine? Docker does it:

```
PS> docker run --rm -v "${PWD}:/app" -w /app composer:2.11.1 composer install
PS> docker run --rm -v "${PWD}:/app" -w /app composer:2.11.1 composer ci
```

**macOS · Linux**

`composer ci` needs PHP 8.3+ and Composer; the contract check needs yq v4.

```
$ composer install
$ composer ci
$ sh tests/check-contract.sh
```

No PHP on the machine? Docker does it:

```
$ docker run --rm -v "$(pwd):/app" -w /app composer:2.11.1 composer install
$ docker run --rm -v "$(pwd):/app" -w /app composer:2.11.1 composer ci
```

Crew resource management

## Hand it to your copilot

Three prompts for the coding agent you already fly with. Copy one, or run it straight in OpenCode, Claude Code, Codex or ChatGPT. Each one points the agent at Preflight's docs, lists what it must not assume, and tells it to ask you before it guesses.

### Get started with Preflight

The agent writes your app's `.gitlab-ci.yml` with the components that fit it, whether it's raw PHP, Laravel with Blade, or Laravel with Inertia and Vue.

A prompt for your coding agent. Copy it as it stands:

```text
You are a coding agent adding Preflight to the GitLab pipeline of the app in this folder, at Wayne State University. Preflight is the CI of WELD, the Wayne State application stack: GitLab CI/CD components (proctor, php-test, composer-audit, sbom, pint, phpstan, eslint) that give every app the same checks, one include line each.

Read first:
- https://preflight.apps.wayne.edu/llms.txt, the index of Preflight's pages, each one as Markdown. Fetch the pages you need; do not work from memory.
- This app's .gitlab-ci.yml if there is one, composer.json and composer.lock, and package.json with its lock file if there is one.
- ADVISOR, the stack's MCP server, if it is connected: read_project_docs for preflight, and run_proctor_check to see what the proctor job will report. If it is not connected, say so and work from the pages. How to add it: https://advisor.apps.wayne.edu/llms.txt

Task:
1. Say which kind of app this is: raw PHP, raw PHP with Vue, Laravel with Blade, or Laravel with Inertia and Vue.
2. Pick the components that fit, and say why for each one left out. Each has a precondition: proctor needs waynestate/proctor as a dev dependency; pint needs laravel/pint and a pint.json; phpstan needs phpstan/phpstan and a phpstan.neon; eslint needs a package.json with @waynestate/pinstripe, eslint and prettier.
3. Write the include block, every component pinned to the release Preflight's page gives today, and the workflow:rules block (merge request pipelines, and pushes to the default branch) in the app's own .gitlab-ci.yml.
4. Keep every job the file already has. Show me the whole diff before you write it.

Constraints:
- Components work only inside the GitLab instance that hosts Preflight. If this app lives on another instance, stop and say so.
- Pin every component to a released version, never a branch. Never override a component's image with an unpinned one.
- A component is not a lock: never skip or weaken a job with rules or allow_failure to get a green pipeline. Fix the finding, or ask me.
- Strongly recommended: a git.wayne.edu instance runner. Say whether this project has one, or that you cannot tell.
- Ask me before you guess, and before you push anything.

Output: the app kind, the components with a reason each, the diff, then your questions.
```

### Or file for another route

### Preflight on a package's GitHub mirror

Components can't leave their GitLab instance, so a `waynestate/` package mirrored to GitHub calls Preflight's reusable workflow instead.

A prompt for your coding agent. Copy it as it stands:

```text
You are a coding agent wiring the GitHub mirror of the Composer package in this folder into Preflight, the CI of WELD, the Wayne State application stack. GitLab is the primary; the GitHub copy is a release mirror, and GitLab components cannot run there, so Preflight ships a reusable GitHub Actions workflow that runs the same checks.

Read first:
- https://preflight.apps.wayne.edu/llms.txt, then the GitHub mirrors section of Preflight's README (llms-full.txt carries it).
- This package's composer.json (its scripts, above all ci), .gitlab-ci.yml and .github/workflows/ if they exist.
- ADVISOR, the stack's MCP server, if it is connected: read_project_docs for preflight. If it is not connected, say so and work from the pages.

Task:
1. Check that composer.json has a ci script that runs every check the GitLab pipeline runs. The workflow only calls `composer ci`, so anything missing from the script is missing on GitHub.
2. Write .github/workflows/ci.yml that calls waynestate/preflight/.github/workflows/php-package.yml at the release Preflight's page gives today, on pushes to every branch and on release tags.
3. Set php-versions only if the package needs something other than the default. Show me the whole file before you write it.

Constraints:
- Pin the workflow to the release's full commit SHA, with the tag in a comment: PROCTOR's ci-pipelines check warns on any other uses: ref. If you cannot find the SHA, use the tag and say so.
- Never push to GitHub directly: the mirror fills from GitLab. Commit on GitLab only.
- A release tag is not done until it is green on both sides.
- Ask me before you guess, and before you push anything.

Output: the ci script as it stands and anything it lacks, the workflow file, then your questions.
```

### Version upkeep with Preflight's Renovate preset

One `renovate.json` that extends the shared preset. Patch and minor updates merge themselves when the pipeline is green; majors wait for a person.

A prompt for your coding agent. Copy it as it stands:

```text
You are a coding agent putting the repository in this folder on Preflight's shared Renovate preset. Preflight owns the version automation of WELD, the Wayne State application stack: one preset, renovate/default.json in Preflight, and a renovate component that a private runner project runs on a schedule.

Read first:
- https://preflight.apps.wayne.edu/llms.txt, then the Renovate section of Preflight's README (llms-full.txt carries it): what auto-merges, what waits, and why MySQL and HA-Proxy get digests only.
- This repository's renovate.json if there is one, and its .gitlab-ci.yml.
- ADVISOR, the stack's MCP server, if it is connected: read_project_docs for preflight. If it is not connected, say so and work from the pages.

Task:
1. Add or replace renovate.json with the one the README gives: the Renovate schema, and extends set to local>enterprise-apps/preflight//renovate/default.
2. If the existing file has rules of its own, list them and ask me which to keep. Keep none silently.
3. Say what will auto-merge here and what will wait, from the preset's rules and this repository's dependencies.

Constraints:
- Change only renovate.json. Never set up a runner project, a schedule or a token: the runner project is private and holds a group-wide token. Ask me whether this group already runs one.
- Auto-merge needs a pipeline that really tests the change. If this repository has no pipeline, say so first.
- Ask me before you guess, and before you push anything.

Output: the renovate.json, what auto-merges and what waits, then your questions.
```

The agent reads the same pages you do: [llms.txt](https://preflight.apps.wayne.edu/llms.txt) lists them, [llms-full.txt](https://preflight.apps.wayne.edu/llms-full.txt) holds them in one file, and this page has a [Markdown twin](https://preflight.apps.wayne.edu/index.md). Nothing here phones home; the buttons only copy text or open the tool you picked. You have control.

From the flight manual

## Read before flight

The limits of a shared CI template, and how Preflight checks its own.

Warning

**A component is not a lock.** An app's own `.gitlab-ci.yml` is merged over the included jobs, so it can override a job's keys, skip it with `rules`, or delete the `include:` line. Preflight makes the safe pipeline the easy one; Rollcall is where skipped or weakened gates show up.

A preflight checklist only works if the pilot reads it.

Caution

**Same instance only.** Components work only inside the GitLab instance that hosts Preflight, so another instance needs a mirror. git.wayne.edu now has an instance runner, and the stack's CI runs on it. **A git.wayne.edu instance runner is still strongly recommended**, so that capacity stays there.

Note

**Every image is pinned by digest** (`name:tag@sha256:…`), so a repointed tag cannot quietly change what a pipeline runs. The `php-test` matrix is the one exception, tag-pinned on purpose so each job gets the newest PHP patch. Pins change only through a reviewed merge request.

```
$ docker buildx imagetools inspect <image>:<tag>
```

Preflight's own preflight

### The checklist checks the checklist

`composer ci` lints every template and workflow for unsafe CI patterns before the fixture tests run.

- `privileged` `privileged: true`
- `dind-service` Docker-in-Docker services
- `docker-sock` references to `docker.sock`
- `kaniko-image` Kaniko images
- `unpinned-action` GitHub `uses:` not pinned to a 40-character SHA
- `image-no-tag` an image with no tag
- `image-latest` an image on `latest`
- `image-no-digest` a warning: tagged, but not pinned by digest

A known warning goes in `lint-allow.yml`, and every entry needs a `reason`, so someone has to write down why. On every pipeline, `tests/ComponentsContractTest.php` also holds each template to [`contract/inputs.json`](https://preflight.apps.wayne.edu/#contract): every input's name, type, default and pattern, and every job's name.

Wayne State app stack

## Departures

Preflight is one stop on the way to Citadel. Here is everyone else on the board.

- [WayneUI](https://wayneui.apps.wayne.edu/) The interface. Its a11y floor, WCAG 2.2 AA, is the one the stack's sites hold in Preflight's a11y component.
- [CREED](https://creed.apps.wayne.edu/) The written standards, and the policy every other part reads.
- [Pinstripe](https://pinstripe.apps.wayne.edu/) The coding standard behind the Pint, PHPStan and ESLint jobs.
- [PROCTOR](https://proctor.apps.wayne.edu/) One command that checks an app. First item on the checklist.
- Preflight Shared CI on every push. **You are here.**
- [Squire](https://squire.apps.wayne.edu/) Carries the cleared release to Citadel.
- [Parity](https://parity.apps.wayne.edu/) Citadel on your computer: the flight simulator before the real runway.
- [PEREGRINE](https://peregrine.apps.wayne.edu/) Markdown to accessible PDF.
- [Rollcall](https://rollcall.apps.wayne.edu/) Every app answers "present". Skipped gates show up here.
- [Booster](https://booster.apps.wayne.edu/) Keeps an app's PHP current, so it stays on the test matrix.
- [HELMET](https://helmet.apps.wayne.edu/) Security headers and runtime hardening.
- [SESAME](https://sesame.apps.wayne.edu/) Sign-in for the app.
- [Drawbridge](https://drawbridge.apps.wayne.edu/) Signs people in through Entra ID before they reach a Citadel app.
- [ADVISOR](https://advisor.apps.wayne.edu/) Ask what applies to your app, and what to do next.
- [Sourdough](https://sourdough.apps.wayne.edu/) Starters you feed, in all five app shapes, with Preflight already in the pipeline.
- [WELD](https://weld.apps.wayne.edu/) A Laravel app with Inertia and Vue, with every part already installed.
