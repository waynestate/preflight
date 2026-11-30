---
title: When the components run
description: The components are ordinary jobs, so they run whenever the app's pipeline runs.
---

# When the components run

The components are ordinary jobs, so they run whenever the app's pipeline
runs. This page shows the recommended `workflow:rules` block and why it must
live in the app's own file. What each pipeline runs is on the
[Recommended pipeline shape](./recommended-pipeline-shape.md) page.

## The workflow:rules block

To give the app the recommended pipeline shape, put this block in the app's
own `.gitlab-ci.yml`:

```yaml
workflow:
  auto_cancel:
    on_new_commit: interruptible
  rules:
    - if: $CI_PIPELINE_SOURCE == "merge_request_event"
      when: never
    - if: $CI_COMMIT_TAG
      variables: { PREFLIGHT_TIER: full }
    - if: $CI_PIPELINE_SOURCE == "schedule" && $PREFLIGHT_TIER == "full"
    - if: $CI_PIPELINE_SOURCE == "schedule"
      variables: { PREFLIGHT_TIER: fast }
    - if: $CI_PIPELINE_SOURCE == "web"
      variables: { PREFLIGHT_TIER: full }
    - if: $CI_COMMIT_BRANCH
      variables: { PREFLIGHT_TIER: fast }
default:
  interruptible: true

include:
  - component: $CI_SERVER_FQDN/enterprise-apps/preflight/proctor@332e96555524504c84867f3cfec3e3ca5d8ba652 # 0.13.1
  - component: $CI_SERVER_FQDN/enterprise-apps/preflight/php-test@332e96555524504c84867f3cfec3e3ca5d8ba652 # 0.13.1
  - component: $CI_SERVER_FQDN/enterprise-apps/preflight/composer-audit@332e96555524504c84867f3cfec3e3ca5d8ba652 # 0.13.1
  - component: $CI_SERVER_FQDN/enterprise-apps/preflight/sbom@332e96555524504c84867f3cfec3e3ca5d8ba652 # 0.13.1
  - component: $CI_SERVER_FQDN/enterprise-apps/preflight/pint@332e96555524504c84867f3cfec3e3ca5d8ba652 # 0.13.1
  - component: $CI_SERVER_FQDN/enterprise-apps/preflight/phpstan@332e96555524504c84867f3cfec3e3ca5d8ba652 # 0.13.1
  - component: $CI_SERVER_FQDN/enterprise-apps/preflight/eslint@332e96555524504c84867f3cfec3e3ca5d8ba652 # 0.13.1
```

> [!NOTE]
> The `workflow:rules` block must live in the app's own file. A component
> cannot set the pipeline's `workflow:rules` for the project that includes it,
> so the `merge_request_event` rule goes in the app's `.gitlab-ci.yml`.

## Related

- [Install](../install.md)
- [Quick start](./quick-start.md)
- [Include a component twice](./include-twice.md)
- [Recommended pipeline shape](./recommended-pipeline-shape.md)
- [What the components cannot force](./what-components-cannot-force.md)
