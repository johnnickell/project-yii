# How Yii keeps the enrolled HTTPS origin

**Existing implementation:** Yii `799be265434e74e46dc79d8be24557c4eacd2a50` with Fight `090ac321a438ef77fda1ed5580a36aabafe24824`. This shows the local request path and the startup check that makes it trustworthy. It is not a production proxy design.

Legend: solid arrows carry requests or values at runtime; the dotted arrow carries the saved origin from startup to the PHP entry point.

```mermaid
flowchart TD
    Browser[Browser] -->|HTTPS at the enrolled host| Front[Shared Fight front door]
    subgraph Fight[Checkout-specific Fight preview]
        Gateway[TLS gateway checks server name and Host]
        Relay[Private relay]
        Gateway -->|Owned Unix socket| Relay
    end
    Front -->|TLS to selected gateway| Gateway
    subgraph Yii[Selected Yii checkout]
        Qualify[Startup checks native gateway and relay ownership]
        Nginx[Yii Nginx]
        PHP[PHP entry point checks transport]
        Request[Yii request sets scheme and host]
        Qualify -.->|Saved bound host, relay address and alias| PHP
        Nginx -->|FastCGI Host and native TCP peer| PHP
        PHP -->|Native TLS or exact Host and verified relay match| Request
        PHP -->|Otherwise ordinary HTTP| Request
    end
    Relay -->|HTTP with original Host| Nginx
    Direct[Direct HTTP client] -->|Published HTTP port| Nginx
```

| Step | Source and responsibility |
| --- | --- |
| Fight preview | [Fight's preview flow](https://github.com/johnnickell/fight-agent-os/blob/090ac321a438ef77fda1ed5580a36aabafe24824/docs/engineering/ingress-preview/README.md) traces the front door, exact server name and Host checks, and owned Unix socket. |
| Yii startup | [`preview()` and `qualify_origin()`](../../scripts/local_tooling/ingress_client.py) pin the supplier binding, qualify the private path, and record the relay identity out of band. |
| Yii request | [Nginx](../../etc/docker/nginx/default.conf) supplies FastCGI request metadata. [`RequestTransport::isSecure()`](../../src/Adapter/Http/RequestTransport.php) checks exact Host, TCP peer and unique relay-alias resolution; caller forwarding headers are not used. [`public/index.php`](../../public/index.php) builds the request URI and HTTPS server flag from that decision. |
| Absolute URL | [`RoutingProvider::getDefinitions()`](../../src/Adapter/Container/RoutingProvider.php) wires Yii's native URL generator to the current route and request origin. |

The view omits DNS and certificate preparation, registry refusal paths and Yii's internal routing steps. It does not show a product cookie feature: the verification probe used the request's scheme and HTTPS flag to make a disposable cookie decision. Docker operators and members of the selected private bridge are trusted in this local setup.
