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
invitation and reset work and sends only to local Mailpit, outside the account transaction. Each link uses the
configured HTTPS origin and fragment data from the claimed generation. PostgreSQL can persist activation consumption,
User authentication state and refresh rotation or revocation on the shared writer transaction. The refresh
store keeps an ordered one-way digest history, not the original credentials. Agent operations and realtime are
not established yet.

Yii selects account API operations with its native router. Matched-route middleware checks the exact HTTPS
origin before the action; an outer boundary presents redacted JSON errors. Public reads then check browser
request metadata: CSRF bootstrap issues a nonce-bound proof, and form metadata exposes only the supported fields. Neither operation loads account state. `GET /api/v1/me` reads the live User, session,
and current Role and Permission names through a request-local AccessControl provider. It uses the provisional
WF-006 constructor binding and does not qualify stable protected User Permission checks. Wrong methods keep Yii's `405` and `Allow` response. Account API requests do not use the legacy eager JSON
parser. For cookie mutations the matched action's `Validation` form selects the strict input mapper;
nonce-bound CSRF is checked before that mapper reads or validates the body. They apply the operation and native-peer
limits, then call the released authentication or session lifecycle on one fenced PostgreSQL writer with restricted
audit. The login email limit commits on a separate connection, so a rejected password still counts. Successful
activation and login replace both cookies; refresh replaces only the refresh cookie. The bounded refresh conflict
returns no access token or cookie change; cookie clearing after a server failure does not assert revocation.
Password change uses the live bearer principal and charges its budget after JSON transport admission but before
decoding. Reset completion uses one current possession proof, not the refresh cookie. AccessControl controls both
transitions and revokes the target's sessions in the same transaction. The manual worker verifies its exact claim,
latest recovery generation and issuing authority under a short writer lock. It releases that lock before calling
Mailpit outside the transaction. See the [password flow](docs/account-setup.md#password-change-and-recovery-flow).
No scheduling is added here.

Yii has no explicit React page routes, including `/`. After a true native route miss, an eligible `GET` or
`HEAD` document request gets the shared HTML shell by default, including with a missing or wildcard-only `Accept`.
A concrete `application/json` preference instead gets a redacted JSend `404`. HTML and JSON preferences are
ranked by positive quality, with header order breaking ties. An HTML range specifying UTF-8 matches the shell;
other HTML charsets do not. Reserved asset and operational paths are excluded. Configured routes and actual API
routes still use Yii's own method handling. The shell responder uses Fight Common's `TemplateEngine`. If the
configured view root has no `account.twig`, only the shell falls back to the built-in Twig view. The React host
owns page selection, including Not Found, and same-document navigation. Its session
owner remains scoped to the workspace. Browser verification still requires a qualified HTTPS origin.
See [client preparation](docs/account-setup.md#prepare-the-console-assets).

Yii owns the first-administrator bootstrap orchestration in `Application/AccessControl/Bootstrap`, behind an
adapter that admits a trusted console operator. The PostgreSQL repository holds the existing fence and returns
typed reservation and package evidence. Domain checks the confirmed identity and verifies progress before
Application acknowledges it or dispatches the next package command. Private Mailpit transport stays separate
from the invitation repository. Each account API operation has a single handler method and a responder. Reset issuance dispatches the published
command on the web container's synchronous bus; the other mutation actions use typed AccessControl lifecycles
where no equivalent message exists. The console shares one command bus and one policy preview query bus.
See [native route decisions and bootstrap responsibilities](docs/engineering/account-routing-and-bootstrap.md)
for the source-pinned views.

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
