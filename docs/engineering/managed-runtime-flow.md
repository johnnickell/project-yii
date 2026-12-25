# Who owns the managed Yii runtime?

**Existing implementation.** Yii source: `8cc815158c6da61cc4722216eaf69bab01a4c8de`.
Agent OS source: `422c0f0a9455dfef87f8a4b7172deddb4bfa8edd`.
Arrows show runtime calls or data, not code dependencies. The numbered paths are separate operations.

```mermaid
flowchart TD
    Caller[Operator or Yii wrapper] -->|1. Select exact TASK or main| Project
    subgraph Shared[Agent OS and ingress supplier]
        Project[fight-project]
        Relay[Verified preview relay]
        Retire[Scoped teardown and retirement]
        Project -->|1. Exact enrolled binding only| Relay
        Project -->|3. Down the selected runtime| Retire
    end
    subgraph Yii[Selected Yii checkout]
        Compose[Yii Compose services and health]
        Web[Yii Nginx]
        PHP[Yii web entry point and RequestTransport]
        Web -->|2. FastCGI Host and native TCP peer| PHP
    end
    Project -->|1. Start and check readiness| Compose
    Relay -->|2. Relay HTTP with original Host| Web
    Relay -.->|2. Supplier identity via read-only directory| PHP
    Direct[Direct HTTP] -->|2. Loopback port| Web
```

| Path | Source trace |
| --- | --- |
| 1. Startup | Yii's [`bin/runtime`](../../bin/runtime) delegates; Agent OS [`ProjectCompose::start` and `declaredEnvironment`](https://github.com/johnnickell/fight-agent-os/blob/422c0f0a9455dfef87f8a4b7172deddb4bfa8edd/scripts/Runtime/ProjectCompose.php) select the output and start the [Yii services](../../compose.yaml). Yii's [`prepare.sh`](../../etc/docker/prepare.sh) prepares its directories and images; Compose waits for FPM before Nginx. Only an existing exact binding gets managed HTTPS preview. |
| 2. Request | [`IngressPreview::start` and `prepareIdentityMounts`](https://github.com/johnnickell/fight-agent-os/blob/422c0f0a9455dfef87f8a4b7172deddb4bfa8edd/scripts/Runtime/IngressPreview.php) own the relay and identity directory. [Compose](../../compose.yaml) mounts that directory read-only and masks its writable checkout aliases. [Nginx](../../etc/docker/nginx/default.conf) passes FastCGI request metadata. [`public/index.php`](../../public/index.php) uses [`RequestTransport::isSecure`](../../src/Adapter/Http/RequestTransport.php) to recognize native TLS or an exact Host, TCP peer and Docker DNS match. Without either, the request remains HTTP. |
| 3. Retirement | Agent OS [`Teardown::down`](https://github.com/johnnickell/fight-agent-os/blob/422c0f0a9455dfef87f8a4b7172deddb4bfa8edd/scripts/Runtime/Teardown.php) owns selected Docker teardown. Its [retirement procedure](https://github.com/johnnickell/fight-agent-os/blob/422c0f0a9455dfef87f8a4b7172deddb4bfa8edd/docs/engineering/PROJECT_ENVIRONMENTS.md) withdraws owned routes and only removes eligible TASK source with the required evidence. |

This is a source trace, not a live startup, HTTPS or retirement result. It omits enrollment and certificate setup,
application routing and legacy recovery. The [older Yii-owned HTTPS flow](enrolled-https-flow.md) is historical.
