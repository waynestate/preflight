---
title: "The nodev-smoke component | Preflight docs"
description: "Runs a package's bin commands after `composer install --no-dev` and fails on PHP fatals."
url: https://preflight.apps.wayne.edu/docs/guides/component-nodev-smoke.html
llms: https://preflight.apps.wayne.edu/llms.txt
generator: Squire agent-ready
---

# The nodev-smoke component [#](https://preflight.apps.wayne.edu/docs/guides/component-nodev-smoke.html#the-nodev-smoke-component)

Your pipeline installs with dev dependencies; your users do not: this component copies the project to a temp dir, runs `composer install --no-dev` there, then runs each entry of composer.json `bin` with `php`, and fails the pipeline when any of them hits a PHP fatal. The fault it guards against shipped real: ADVISOR 0.4.1 and 1.0.0 used `symfony/event-dispatcher`, which only arrived through `require-dev`. Every CI job installed dev dependencies, so every pipeline was green while `composer require waynestate/advisor` users got a fatal error. This page shows how to add the `nodev-smoke` component to your app's `.gitlab-ci.yml`.

## Include the component [#](https://preflight.apps.wayne.edu/docs/guides/component-nodev-smoke.html#include-the-component)

Goal: your app's pipeline fails whenever a bin command fatals without dev dependencies. Add the include to your app's `.gitlab-ci.yml`:

```yaml
include:
  - component: $CI_SERVER_FQDN/enterprise-apps/preflight/nodev-smoke@8c31969773afb7666da75e6f5347a153fbe8f666 # 0.15.0
    inputs:
      working_dir: .
```

## Inputs [#](https://preflight.apps.wayne.edu/docs/guides/component-nodev-smoke.html#inputs)

| Input | Type | Default | What it does |
| --- | --- | --- | --- |
| `stage` | string | `test` | Pipeline stage for the job. |
| `job_name` | string | `nodev-smoke` | Name of the job. Set it when you include this component more than once. |
| `image` | string | `composer:2.11.1@sha256:8de2184c6de224f4689e8f80ed5f5edaf0030b6b8b7839a22a2bcb6722ac87d0` | Docker image for the job. |
| `image_prefix` | string | `${CI_DEPENDENCY_PROXY_GROUP_IMAGE_PREFIX}` | Registry path in front of `image`: the job pulls `image_prefix/image`. The default is the group's GitLab Dependency Proxy, so Docker Hub is asked once and GitLab serves the cached copy. Outside a group with the proxy, set `docker.io`. No trailing slash. |
| `working_dir` | string | `.` | Directory that holds composer.json, relative to the project root. |
| `commands` | string | `""` | Space-separated list of bin paths to run after the install, each with php in front. Empty (the default): every entry of composer.json `bin`. |
| `args` | string | `--help` | Arguments passed to each command, after the bin path. |
| `tag_pipeline` | string | `full` | What this job does on a tag pipeline. `full` (default): it runs, as on any pipeline. `release-only`: it is skipped on tag pipelines, for a repo whose tag points at a commit that main already tested (D-125). Pair it with the release-gate component, which fails the tag pipeline unless that commit passed on the default branch. |

Note

The template adds regexes to two inputs: `job_name` must match `^[A-Za-z0-9_][A-Za-z0-9_.-]*$` and `working_dir` must match `^(\.|[A-Za-z0-9_-][A-Za-z0-9._/-]*)$`.

Set `tag_pipeline: release-only` when a tag is cut from a commit that main already tested: the job is skipped on the tag pipeline and the `release-gate` component checks main was green.

## What the job does [#](https://preflight.apps.wayne.edu/docs/guides/component-nodev-smoke.html#what-the-job-does)

The Composer image (`composer:2.11.1`, pinned by digest) already ships Composer and PHP, so no install step for the tools is needed. The job is `interruptible: true` with a `timeout: 30 minutes`. Its script changes into `working_dir`, then:

1. **The copy.** The project is copied to a temp dir, so the main checkout keeps its dev install untouched and the smoke never dirties it. The temp dir is removed when the job ends.
2. **The install.** `composer install --no-dev --no-interaction --no-progress --prefer-dist` in the copy: exactly what a consumer of the package gets. Scripts run: a package's own post-install scripts are part of what users run, and the component never passes `--no-scripts`.
3. **The smoke.** For each command, `php <bin> <args>`: every entry of composer.json `bin` (a string or a list), or the `commands` input when it names the paths explicitly. One line per command goes to the log.

## What fails the job [#](https://preflight.apps.wayne.edu/docs/guides/component-nodev-smoke.html#what-fails-the-job)

A command fails the job when it exits 255, or when its output carries `PHP Fatal error` or `Uncaught Error: Class` (the class-not-found fatal):

- `nodev-smoke: <bin> ok` when the command ran clean.
- `nodev-smoke: <bin> FATAL after composer install --no-dev: a class it needs is only in require-dev? <first fatal line>` when it hit one, with the first fatal line from the command's output.

A non-zero exit that is not a fatal (a command that rejects `--help`) is reported, not failing: the smoke decides on fatals, and a strict CLI is not a broken package. A package with no `bin` and no `commands` input prints one line and passes: there is nothing to smoke.

Warning

The component carries no `allow_failure` input on purpose: a fatal without dev dependencies must fail the pipeline.

Preflight's own pipeline keeps these promises with the `must-fail-nodev-smoke` job: it runs this template's own lines on a tiny package whose `bin/demo` uses a class from `psr/log` sitting in `require-dev` (must fail, naming the missing class) and on its clean twin, where `psr/log` sits in `require` (must pass). A flight check that has never seen a red light is just a light.

## Caching [#](https://preflight.apps.wayne.edu/docs/guides/component-nodev-smoke.html#caching)

The install downloads packages, and the app's own composer jobs keep a cache. The job reads the app's Composer cache under the fixed key `composer` and the path `.cache/composer/` (`COMPOSER_CACHE_DIR` points there), the ones Sourdough's generated pipelines use, with `policy: pull`. It never uploads, so a smoke running next to the app's install job cannot overwrite the packages that job just downloaded. In an app with no Composer cache of its own the job simply starts cold.

## Related [#](https://preflight.apps.wayne.edu/docs/guides/component-nodev-smoke.html#related)

- [The composer-ci component](https://preflight.apps.wayne.edu/docs/guides/component-composer-ci.html)
- [The composer-audit component](https://preflight.apps.wayne.edu/docs/guides/component-composer-audit.html)
