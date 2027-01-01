# Common 2 and AccessControl qualification in Yii

**The published pair installs cleanly, but Yii cannot switch its lockfile as-is.** The trial reproduced two host
breaks: the web middleware stack names a removed Common class, and the Console policy apply handler now needs a
stronger transaction contract. [TASK-00051](../../planning/tasks/archive/00051-TASK.md) owns the cutover, not this trial.
No application code, committed dependency, operator procedure, or runtime data changed.

## Baseline and reproduction

Host: Yii `389b39029e30996a5c85820c3a7d8fb5f719ab8a`, root PHP `>=8.5`, Composer platform PHP `8.5.4`;
actual container PHP `8.5.14`, Composer `2.11.4`. The original `composer.lock` SHA-256 is
`d25f344cf73c444fdc46e0d6189a82a1babda3c135150e694994033628e35c43`.

| Package | Yii locked version and source | Clean trial version and source |
| --- | --- | --- |
| `johnnickell/fight-common` | `v1.5.3` / `86f304a674a8f8a1791b4a2ed739eb9733b0b5fc` | [`v2.0.0`](https://github.com/johnnickell/fight-common/releases/tag/v2.0.0) / `56cf8f590f68b73b440ca77e64dd4bc977a93e2f` |
| `johnnickell/fight-access-control` | `v0.11.1` / `2fd910c7d77be645f1f33b45cb2ebc265a89ffa3` | [`v0.13.0`](https://github.com/johnnickell/fight-access-control/releases/tag/v0.13.0) / `af3d08573fd7f1e3c6347c667d1df8c0023b729f` |

The [original AccessControl candidate](https://github.com/johnnickell/fight-access-control/tree/f04b2869d13c88a51a94981ef16720e13214efbc)
is an ancestor of the [released revision](https://github.com/johnnickell/fight-access-control/compare/f04b2869d13c88a51a94981ef16720e13214efbc...af3d08573fd7f1e3c6347c667d1df8c0023b729f).
The endpoints have the same Composer manifest and no bootstrap, invitation worker handler, or managed-policy
source difference. The 18 changed production files cover private-property accessors and their callers: permission
admission (including PSR-15 state), Agent reads and authority, CodeIgniter diagnostics and email-change origin or
transition. These are changes from the original candidate, not the whole upgrade from Yii's 0.11.1 lock. Review the
[0.12/0.13 changes](https://github.com/johnnickell/fight-access-control/blob/af3d08573fd7f1e3c6347c667d1df8c0023b729f/CHANGELOG.md)
for that wider jump. The release preparation note in the tag is not publication evidence; the published tags,
Composer source/dist references and installed bytes were checked independently of that note.

From the exact registered checkout with its own [loopback runtime](LOCAL_TOOLING.md#local-qa-and-shared-https),
make a disposable archive under the ignored, container-mounted `var/`. Do not use an enrolled checkout's
`bin/up` for this trial. Keep the original checkout and installed baseline intact. Run from the checkout root:

```sh
base=389b39029e30996a5c85820c3a7d8fb5f719ab8a
trial=$(mktemp -d "$PWD/var/common2-trial.XXXXXXXX")
git archive "$base" | tar -xf - -C "$trial"
dir="/app/var/${trial##*/}"
./bin/composer --working-dir="$dir" require --no-update --no-interaction \
  johnnickell/fight-common:2.0.0 johnnickell/fight-access-control:0.13.0
./bin/composer --working-dir="$dir" update johnnickell/fight-common johnnickell/fight-access-control \
  --with-dependencies --minimal-changes --no-install --no-interaction --no-progress
test ! -e "$trial/vendor"
./bin/composer --working-dir="$dir" install --no-interaction --prefer-dist --no-progress
./bin/composer --working-dir="$dir" check-platform-reqs
```

Stop at the first nonzero result. The trial updated exactly the two locked packages; no other package entry
changed, including dev entries. The clean install installed 131 packages and passed platform checks. Compare the
lock and `vendor/composer/installed.json` versions, source and dist references with the peeled public tags. The
installed `src/`, `config/` (when present) and `composer.json` matched the tag bytes for Common (887 files) and
AccessControl (567). No platform or stability override was added. Composer reported 68 advisories across 14
packages; `audit --locked --format=json` reported the same advisories on both locks. That is an existing risk, not
an advisory clearance or qualification for deployment.

## Observed boundaries and required changes

| Boundary | Trial result and adoption action |
| --- | --- |
| **Web provider and service IDs** | `HttpApplicationProvider` registers and installs `Fight\Common\Adapter\Middleware\Psr15\JSendErrorMiddleware` by class-string ID. The class is gone, so the real Yii middleware dispatcher fails before the route. Replace **both** IDs with [SafeJSendErrorMiddleware](https://github.com/johnnickell/fight-common/blob/56cf8f590f68b73b440ca77e64dd4bc977a93e2f/docs/safe-http-errors.md), explicitly wiring the JSend factory, safe error policy and redacting diagnostics. It also ships in Common 1.5.3, so this prerequisite can be reviewed and delivered there before swapping the pair. The web owner must recheck statuses, envelopes, route order and redaction; do not add an alias or remove the error boundary. The PSR-15 `JsonRequestMiddleware` and canonical Yii provider imports are not that removal. Non-HTTP provider journeys exercised the selected bindings, including the Symfony in-memory transport, local filesystem and PSR capabilities. |
| **Native Console setup and policy apply** | `scripts/console.php list --raw` starts and lists the existing commands, but loading the synchronous `ReconcileManagedPolicy` handler through `AccountConsoleProvider` rejects `PolicyTransaction` as argument 4. Implement the published [ManagedPolicyUnitOfWork](https://github.com/johnnickell/fight-access-control/blob/af3d08573fd7f1e3c6347c667d1df8c0023b729f/src/Application/AccessControl/ManagedPolicy/ManagedPolicyUnitOfWork.php) at the Yii adapter. Use the existing PostgreSQL account fence before inventory reads, confirm outer commit, and keep planner reads, writes and audit on that writer. Verify competing applies (including empty inventory) and known rollback on disposable PostgreSQL; don't satisfy the type with an unfenced wrapper. Keep other transaction consumers on their existing contract. |
| **Invitation rows and worker** | The existing worker's bounded dispatch/outcome tests and ordinary invitation grant round-trips ran with synthetic data and doubles. An explicit hydration probe read an old-shaped invitation as `isBootstrap() === false` and showed that even a synthetic `bootstrap=true` field is ignored by current `StoredInvitationGrant`. Existing SQL has no marker column. TASK-00051 must implement [marker persistence, comparison and replacement](https://github.com/johnnickell/fight-access-control/blob/af3d08573fd7f1e3c6347c667d1df8c0023b729f/docs/super-admin-bootstrap.md) before any marked write, with existing rows defaulting to false. Verify fresh expiry under the write fence, original-target recovery, and post-commit delivery. `DeliverInvitationsCommand` currently checks the completed reservation and exact User/delivery; keep this until the new committed evidence path proves parity. No live scanner, SQL migration or mail delivery was run. |

To see the two runtime blocks against the untouched trial (the other cases use local fixtures):

```sh
./bin/exec sh -c 'cd "$1" && php vendor/bin/phpunit --configuration phpunit.xml \
  --filter "CapabilityProviderIsolationTest|HttpApplicationJourneyTest|AccountConsoleTest"' sh "$dir"
```

Work's broader provider/console selection ran 57 cases, with 4 HTTP composition errors. The account/worker
selection ran 111 cases, with the Console binding error and 2 more instances of the same web composition error.
Trial PHPStan independently reported the same two causes (four diagnostics). These are host incompatibilities,
not resolver failures or a passing application gate on the trial lock.

## Source checks and remaining parity

- **Accessors and pagination:** no Yii caller uses the five privatized AccessControl declarations or its changed
  revision-required custom Role grant/revoke commands. The Common removal inventory identifies the actual web
  binding above. No legacy MCP, Doctrine type/compiler-pass or durable queue/Event Sourcing/Durable Task provider
  is registered. The trial `Pagination` probe kept omitted defaults (1/100) and rejected zero, overflow and an
  invalid direction. Yii's account SQL paged repository entry points are unconfigured stubs; the active-session
  revocation lookup is unpaged. No live paging contract or value migration is inferred. Adopt positive bounds and
  `ASC`/`DESC` only when a host starts using those paged read contracts.
- **Password change:** source-only. AccessControl 0.12 introduced `CurrentPasswordMismatch` for a wrong current
  password under still-current authority. Yii's `ChangePasswordAction` catches `AuthenticationRequired` only.
  Once HTTP boots, map the dedicated mismatch explicitly and verify the existing redacted conflict behavior and
  preservation of the active session. Separately verify lost authority; don't catch every domain exception as a
  password mismatch. This is coordinated with the AccessControl upgrade, not a stored-data conversion.
- **Refresh state:** adapter fixtures passed; source shows each refresh digest is the primary key in the history
  table, shared across current and retained generations, and insert/rotate use the writer fence. Verify collisions
  and competing rotation on real disposable PostgreSQL during adoption. Account data is explicit SQL fields (and
  scalar/JSON data), not native PHP serialization of package objects. Yii's Symfony fallback uses unpersisted
  `InMemoryTransport`, not Common's optional serializer, a worker queue, or saved stamp headers. No queue drain or
  Common storage migration is indicated by committed Yii composition. Recheck environment-specific stores before
  rollout; this trial did not inspect live data, caches, or consumers.
- **Protected User:** the released AccessControl commit now contains TASK-00209 and its resolver class no longer
  carries `@internal`. That corrects the old release comparison only. It does not discharge the [WF-006 stable
  binding and behavior hold](../../planning/wayfinder/tickets/archive/WF-006-principal-and-authorization-mapping.md#released-user-resolver-support-gap)
  or verify Yii's authority paths. Do not change the resolver binding or infer Yii eligibility from Symfony.

## Cutover and rollback

Prepare the safe middleware prerequisite before or with the paired change; keep the Console policy and password
mappings with the dependency change. The native bootstrap, worker authority and marked-data handling remain
TASK-00051 requirements. Keep both the Symfony native Console/PostgreSQL prerequisite and WF-006 separate.
Run a new clean install, the affected configured routes and Console/worker checks, and the full Yii gate on the
actual adoption tree. Do not activate a new bootstrap writer before verifying marked data and recovery.

Before new writers run, keep the original manifest/lock, application revision and a verified backup of account
state; regenerate caches and restart producers/workers together on one pair. If adoption aborts before any new
writes, restore the previous application and **both** Composer files together and install from that lock. Reuse
only the verified old schema and worker conditions. After marked/bootstrap writes, stop affected writers and
workers. The old adapter does not understand marked grants or permanent evidence: don't clear the marker,
reopen bootstrap, bypass the reservation, or restore over later account activity. Recover the original User and
exact invitation under the new contract and reconcile pending work and already sent mail before any old worker
resumes. Incomplete-attempt migration is not authorized. For other environments, consult Common's
[upgrade guide](https://github.com/johnnickell/fight-common/blob/56cf8f590f68b73b440ca77e64dd4bc977a93e2f/UPGRADE.md)
and [removal inventory](https://github.com/johnnickell/fight-common/blob/56cf8f590f68b73b440ca77e64dd4bc977a93e2f/docs/maintenance/v2-removal-inventory.md)
before reusing these storage assumptions.
