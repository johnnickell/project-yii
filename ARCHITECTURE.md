# Architecture

`johnnickell/project-yii` is a Yii 3 application composition. `App\\` owns the framework-facing composition:
configuration providers, dependency injection, web and console entry points, presentation, and future adapters.

`johnnickell/fight-common` and `johnnickell/fight-access-control` are consumed only through their published
Composer contracts. Never copy their Domain or Application source, depend on unpublished internals, or introduce a
Fight bundle. HTTP, security, Active Record, and operations are declared starter seams. Symfony Messenger is the
selected local asynchronous fallback; stable Yii Queue integration is explicitly unavailable rather than inferred.
The [account setup console](docs/account-setup.md) migrates PostgreSQL and runs the released managed-policy,
pending invitation and Role assignment operations with restricted atomic audit. A single durable reservation
binds first-administrator recovery to the confirmed identity. A separate bounded console worker claims committed
invitation work and sends only to local Mailpit, outside the account transaction. The link uses the configured
HTTPS origin and fragment data from the claimed invitation. PostgreSQL can persist activation consumption,
User authentication state and refresh rotation or revocation on the shared writer transaction. The refresh
store keeps an ordered one-way digest history, not the original credentials. Agent operations and realtime are
not established yet.

Account API requests pass the redacted JSON and exact HTTPS origin boundary before Yii routing. Matched public
reads then check browser request metadata: CSRF bootstrap issues a nonce-bound proof, and form metadata exposes
only the supported fields. Neither operation loads account state. `GET /api/v1/me` reads the live User, session,
and current Role and Permission names through a request-local AccessControl provider. It uses the provisional
WF-006 constructor binding and does not qualify stable protected User Permission checks. Missing routes stay
`404`, and wrong methods keep Yii's `405` and `Allow` response. API requests do not use the legacy eager JSON parser.
The four cookie mutations check nonce-bound CSRF before reading the body. They apply the operation and native-peer
limits, then call the released authentication or session lifecycle on one fenced PostgreSQL writer with restricted
audit. The login email limit commits on a separate connection, so a rejected password still counts. Successful
activation and login replace both cookies; refresh replaces only the refresh cookie. The bounded refresh conflict
returns no access token or cookie change; cookie clearing after a server failure does not assert revocation.

The Yii account shell reserves only `GET` and `HEAD` HTML documents at `/login`, `/activate` and `/account`.
Twig reads the local asset manifest. The client host owns same-document navigation above the screens and keeps
one React Foundation session owner for the workspace. Full browser verification still requires a qualified HTTPS
origin. See [client preparation](docs/account-setup.md#prepare-the-console-assets).

The web entrypoint and behavioral tests share `ConfiguredApplicationFactory`. Project-owned bounded providers supply
policy and collaborators; Fight Common's Yii providers remain directly registered from the Composer dependency.
Yii's native router and View adapter ship. The shared PSR-15 JSON/JSend middleware and PSR-17 response factory run
inside Yii's real middleware dispatcher, while HMAC, JWT, password, validation, cache, logging, health, audit, and
metrics resolve through explicit public contracts. Persistence consumes the selected PSR-16 cache and PSR-3 logger;
it does not install competing cache or logging policy.

Fight Common T-00072 is authoritative for the native prototype outcomes. Yii Mail failed independent-part charset
and exact valid-CID behavior, so Symfony Mailer remains selected. Yii Files passed only recursive directory creation
in the 22-case suite, so Symfony Filesystem remains selected. Yii View passed the complete shared suite and ships.
Storage and scheduler state default to `var/storage/flysystem` and `var/runtime/scheduler` and can be overridden per boot.

Generated caches and runtime artifacts belong under `var/`, with tool caches under `var/cache/<tool>`. `.runs/`
contains local coordination scratch and is never committed. Shared engineering principles apply through the
[Yii workflow binding](planning/agents/shared-workflows.md#engineering-applicability-and-exceptions), not by importing
provider framework layouts, speculative layers or package aliases. Instruction adoption does not establish complete
source conformance or new application behavior.
