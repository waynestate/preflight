---
title: "The renovate component | Preflight docs"
description: "Runs Renovate as a scheduled or manual job that bumps versions across the group's repositories and merges the green ones itself."
url: https://preflight.apps.wayne.edu/docs/guides/component-renovate.html
llms: https://preflight.apps.wayne.edu/llms.txt
generator: Squire agent-ready
---

# The renovate component [#](https://preflight.apps.wayne.edu/docs/guides/component-renovate.html#the-renovate-component)

This page covers the `renovate` component: what the job does, how to include it, and every input it takes. Goal: one scheduled job keeps image digests, GitHub action SHAs and package versions current across the group's repositories, and merges the updates whose pipeline is green. The component flies on autopilot; majors keep a human in the seat.

## What the job does [#](https://preflight.apps.wayne.edu/docs/guides/component-renovate.html#what-the-job-does)

The component runs [Renovate](https://docs.renovatebot.com/) as a scheduled or manual job that bumps image digests, GitHub action SHAs and package versions across the group's repositories, and merges the green ones itself. Bumps of `component:` include pins are covered by the preset and wait for review. Majors open a merge request and wait for a person. See [Renovate](https://preflight.apps.wayne.edu/docs/guides/renovate.html) for what auto-merges and what waits.

Under the hood, the job:

- Runs only in scheduled pipelines (`$CI_PIPELINE_SOURCE == "schedule"`) and manual pipelines started from the web (`$CI_PIPELINE_SOURCE == "web"`).
- Points Renovate at the instance: `RENOVATE_PLATFORM` is `gitlab` and `RENOVATE_ENDPOINT` is `$CI_API_V4_URL`.
- Turns on autodiscovery (`RENOVATE_AUTODISCOVER: "true"`), limited to the `autodiscover_filter` glob, default `$CI_PROJECT_NAMESPACE/*`, relative to the runner project's namespace.
- Writes its `config.js` at job time. The `registryAliases` entry for the GitLab instance comes from the predefined `CI_SERVER_FQDN` variable: GitLab expands the key before the shell runs, and Node resolves the value when Renovate loads `config.js`. No hostname is stored in the template, so the public mirror stays clean.
- Adds the Squire kit commands to the `config.js` `allowedCommands` list when `squire_kit_tasks` is `true`, so the preset's Squire rule can refresh a kit in its merge request (see [Squire kits](https://preflight.apps.wayne.edu/docs/guides/renovate.html#squire-kits)).
- Adds the three docs-site commands to the same list when `docs_site_tasks` is `true`, so the opt-in `renovate/docs-site` preset can rebuild a repository's committed docs site in its merge request (see [Docs site rebuilds](https://preflight.apps.wayne.edu/docs/guides/renovate.html#docs-site-rebuilds)). The two switches work alone and together; with both off the list is empty.
- Passes `git_author` through as `RENOVATE_GIT_AUTHOR` and `dry_run` through as `RENOVATE_DRY_RUN`.
- Is interruptible and times out after 1 hour.

Warning

`RENOVATE_TOKEN` and `GITHUB_COM_TOKEN` are not set in the job's `variables:` on purpose. A self-reference such as `RENOVATE_TOKEN: $RENOVATE_TOKEN` arrives as literal text on GitLab 19.5 and shadows the masked project CI/CD variable, so the component leaves both tokens to the project and the masked values reach the job unchanged.

## Include the component [#](https://preflight.apps.wayne.edu/docs/guides/component-renovate.html#include-the-component)

Add the include to the runner project's `.gitlab-ci.yml`, pinned to a full commit SHA with the tag in a trailing comment, and set `git_author`:

```yaml
include:
  - component: $CI_SERVER_FQDN/enterprise-apps/preflight/renovate@8c31969773afb7666da75e6f5347a153fbe8f666 # 0.15.0
    inputs:
      git_author: "Preflight Bot <preflight-bot@example.com>"
```

## Inputs [#](https://preflight.apps.wayne.edu/docs/guides/component-renovate.html#inputs)

| Input | Type | Default | What it does |
| --- | --- | --- | --- |
| `job_name` | string | `renovate` | Name of the job. Set it when you include this component more than once. |
| `image` | string | `renovate/renovate:44.261.0@sha256:c906ab3da4b0dcf3a278822a578a4850e35c1173677515654b3d2a40d81d00d1` | Docker image for the job. |
| `image_prefix` | string | `${CI_DEPENDENCY_PROXY_GROUP_IMAGE_PREFIX}` | Registry path in front of `image`: the job pulls `image_prefix/image`. The default is the group's GitLab Dependency Proxy, so Docker Hub is asked once and GitLab serves the cached copy. Outside a group with the proxy, set `docker.io`. No trailing slash. |
| `autodiscover_filter` | string | `$CI_PROJECT_NAMESPACE/*` | Glob limiting which projects Renovate discovers, relative to the runner project's namespace. |
| `dry_run` | string | `"null"` | Dry run mode: `null` (disabled), `lookup` or `full`. |
| `git_author` | string | none | Author of the commits and merge requests Renovate creates, in the form `Name <email>`. Required. |
| `squire_kit_tasks` | boolean | `false` | Allow the Squire kit commands of Preflight's preset (install the new `waynestate/squire` from Packagist, then `squire update` on the kit folder), so a Squire kit merge request arrives with its files refreshed. Off, the merge request bumps the version only and shows an artifact error. |
| `docs_site_tasks` | boolean | `false` | Allow the three docs-site commands of Preflight's opt-in preset (`composer install`, `php bin/docs-site.php`, `php bin/agent-ready.php`), so a Composer merge request arrives with the built docs site and agent-ready files rebuilt. Off, the merge request leaves them stale and the repository's `docs:check` fails. |

## Verify [#](https://preflight.apps.wayne.edu/docs/guides/component-renovate.html#verify)

Start the job manually from the web, or wait for the schedule. Expected: the job bumps the versions it finds and merges the ones whose pipeline is green. To try it without changes, set `dry_run` to `lookup` or `full`; `null` (disabled) is the default.

## Related [#](https://preflight.apps.wayne.edu/docs/guides/component-renovate.html#related)

- [Renovate](https://preflight.apps.wayne.edu/docs/guides/renovate.html): the shared preset, and what auto-merges, what waits and what waits for review.
- [The squire-kit component](https://preflight.apps.wayne.edu/docs/guides/component-squire-kit.html): the pipeline check that a kit matches the Squire release it records.
- [Include a component twice](https://preflight.apps.wayne.edu/docs/guides/include-twice.html): the `job_name` input in action.
- [Quick start](https://preflight.apps.wayne.edu/docs/guides/quick-start.html): wire one component into an app and watch the pipeline run it.
- [Reference](https://preflight.apps.wayne.edu/docs/reference/components.html): every component, with its inputs and defaults.
