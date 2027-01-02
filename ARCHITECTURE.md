# Architecture

`johnnickell/project-yii` is a Yii 3 application composition. `App\\` owns the framework-facing composition:
configuration providers, dependency injection, web and console entry points, presentation, and future adapters.

`johnnickell/fight-common` and `johnnickell/fight-access-control` are consumed only through their published
Composer contracts. Never copy their Domain or Application source, depend on unpublished internals, or introduce a
Fight bundle. HTTP, security, Active Record, and operations are declared starter seams. Symfony Messenger is the
selected local asynchronous fallback; stable Yii Queue integration is explicitly unavailable rather than inferred.
The [account setup console](docs/account-setup.md) migrates PostgreSQL and runs the released managed-policy
and atomic Super Admin setup operations. Setup commits the required catalog, pending User, two Role assignments,
marked invitation and permanent receipt together, only when no User exists and setup is eligible. A separate bounded
console worker claims the current committed invitation or eligible reset work and sends only to local Mailpit, outside the account transaction. Each link uses the
configured HTTPS origin and fragment data from the claimed generation. PostgreSQL can persist activation consumption,
User authentication state and refresh rotation or revocation on the shared writer transaction. The refresh
store keeps an ordered one-way digest history, not the original credentials. Agent operations and realtime are
not established yet.

Yii selects API operations with its native router. Matched-route middleware checks the exact HTTPS origin before
invoking the Action. The API boundary presents redacted JSON errors, preserving native `405` and `Allow` responses.
The [application's form validation](docs/engineering/account-routing-and-bootstrap.md#shared-form-validation)
exports named declarations from registered Actions regardless of HTTP method. The schema endpoint checks browser
request metadata and serves only the packaged public fields. It does not load account state or grant permission.

CSRF bootstrap checks browser request metadata and issues a nonce-bound proof. `GET /api/v1/me` reads the live User,
session, and current Role and Permission names through the released AccessControl provider. Each request constructs
a new provider with trusted bearer context and the authoritative resolver. `POST /invitations` uses that live
bearer authority and requires `INVITE_USERS`. Account API requests do not use the legacy eager JSON parser. Cookie mutations check the nonce-bound
CSRF proof before Common decodes the body and checks the receiving Action's `Validation` rules once. They apply the operation and native-peer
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

Yii admits the trusted Console operator through a mailbox and `--confirm`. Its provider supplies System attribution
and composes the released bootstrap handler on the shared PostgreSQL writer. AccessControl owns eligibility and
staged writes; Yii owns the fence, storage and permanent evidence read. Private Mailpit transport stays separate
from the invitation repository. Each account API operation has a single handler method and a responder. Reset
and ordinary invitation issuance dispatch published commands on the web container's synchronous bus; the other
mutation actions use typed AccessControl lifecycles where no equivalent message exists. The console shares one command bus and
one query bus for policy preview and invitation inspection.
See [native route decisions and bootstrap responsibilities](docs/engineering/account-routing-and-bootstrap.md)
for the source-pinned views.

The web entrypoint and behavioral tests share `ConfiguredApplicationFactory`. Project-owned bounded providers supply
policy and collaborators; Fight Common's Yii providers remain directly registered from the Composer dependency.
Yii's native router and View adapter ship. The shared PSR-15 JSON and safe JSend middleware and PSR-17 response factory run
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
