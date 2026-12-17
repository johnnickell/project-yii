# Prepare PostgreSQL and invite the first administrator

This local operator procedure prepares the account catalog, applies the managed policy, and invites the first
administrator. The invitation is consumed through the browser, not by an operator command. The account API provides
CSRF bootstrap, public form metadata, activation, sign-in, bearer-only `/api/v1/me`, refresh, logout, password
change and recovery. It does not
expose Agent operations or establish stable User authority. See the [account console flow](engineering/account-console-flow.md)
for the browser, Yii and AccessControl responsibilities during sign-in and recovery.

The account API stays closed unless `YII_ACCOUNT_ORIGIN` names the exact verified HTTPS origin seen by Yii.
CSRF bootstrap separately requires `YII_ACCOUNT_CSRF_KEY`, a private 32-byte key encoded as 64 lowercase hex
characters. Keep it out of source, logs and the browser. Forwarded headers do not establish the HTTPS origin;
if the preview terminates HTTPS upstream without conveying that origin through a qualified path, do not use it
for account verification. See [TASK-00016](../planning/tasks/00016-TASK.md).

For the local Compose runtime, create the selected checkout's ignored `var/account.env` with mode `0600`.
Put the three `YII_ACCOUNT_*` settings in that file, one `NAME=value` per line, then run the normal startup
command for that checkout to apply them to PHP. Use two independently generated keys and the exact verified
origin. Do not copy a file from the primary checkout or print the rendered Compose environment. Without the
file the app still starts, but the account API remains closed. Compose 2.24 or newer supports this optional
service environment file.

The bearer endpoint uses a separate `YII_ACCOUNT_JWT_KEY` for this installation (also 64 lowercase hex
characters). Do not reuse another key. Replacing this signing key immediately refuses access tokens signed by
the old key; it does not revoke persisted sessions. The endpoint reads current User and session authority, not
Role or Permission claims from a token. Access tokens expire after 15 minutes and stay in browser memory.
Ordinary sessions allow 1 day idle and 2 days total. Remembered sessions allow 30 days idle and 1 calendar year
from creation. The secure auth cookies are host-only and scoped to `/api/v1/auth`; only the remembered refresh
cookie persists across browser restarts. Login and activation rotate both cookies. Refresh updates only the
refresh cookie; a bounded conflict returns `409` with no token or cookie change. Do not replay the old request.
A refresh `500` clears both cookies without proving that PostgreSQL revoked the session.

## Planned AccessControl baseline

[AccessControl TASK-00263](https://github.com/johnnickell/fight-access-control/blob/develop/planning/tasks/00263-TASK.md)
plans `bin/console access:bootstrap:admin` backed by atomic `BootstrapSuperAdmin`. Replace Yii's staged reservation
only after the recovery path and invitation worker gate have moved and been verified. Keep Yii's native route and DI
providers and middleware. Version Actions and Responders by route, not the surrounding wiring or security checks.
The unpublished AccessControl drafts `planning/starter-api-and-adapters.md` and `planning/permission-matrix.md`
describe the target API, fixed Permission IDs and retirement of `ASSIGN_ROLES` without an alias. Do not silently
replace installed grants or references. Use the existing commands, export and session rules until a verified cutover.

## Export the private account API contract

With this checkout's Compose `app` service running and its application dependencies installed, install the
locked Swagger-PHP development tool separately, then export:

```sh
./bin/composer --working-dir=scripts/openapi install --no-interaction --prefer-dist --no-progress --no-scripts
./bin/openapi export
./bin/openapi check /absolute/path/to/retained/symfony/openapi.json
```

The command uses the configured Yii route collection and scans the installed public AccessControl schema
carriers once. It writes `var/reports/account-openapi.json` outside the web root. Do not commit, publish or
serve the artifact. The application install, `./bin/build`, and CI neither install the tool nor generate the
export.

`check` first verifies that the local artifact is current, then compares ten operations with the
[digest-pinned WF-003 snapshot](../planning/wayfinder/tickets/WF-003-yii-adr-and-shared-openapi-contract.md#accepted-symfony-evidence).
It compares structured wire metadata, not prose or live responses. It accounts for Yii's cookie names and
requires `Set-Cookie` on refresh `500`. It also requires the two approved logout exceptions: Yii documents
`Set-Cookie` on `409` and `500` because it clears both cookies on those post-admission failures. The pinned
snapshot omits those two logout headers; all other wire comparisons are unchanged.

## Prepare one checkout

Run these commands from the checkout you intend to prepare. For account CLI work, start only the app service
and check that its PostgreSQL driver is available:

```sh
./bin/runtime docker compose up --detach --wait app
./bin/runtime docker compose ps app
./bin/exec php --ri pdo_pgsql
```

If the app image needs to be rebuilt, add `--build` to that `up` command. Install the lockfile explicitly with
`./bin/composer install --no-interaction --prefer-dist --no-progress` if dependencies are not already prepared.
Startup does not install packages, migrate, apply policy, or generate identities or credentials.

For normal web startup, `./bin/up` selects main; `./bin/up --worktree "$PWD"` selects the registered worktree.
If that command reports an HTTPS preview refusal, it does not tell you whether the account CLI is ready.
Use the app commands above and the PostgreSQL checks below to continue CLI setup without changing ingress.
Stop if the app or database is not ready, the driver or dependencies are missing, or migration or policy preview
fails. A healthy app and database do not establish browser readiness.

From that checkout, create the local database password once. The following command refuses to overwrite
an existing file. Keep that file private and keep the password with the matching database volume.

```sh
mkdir -p var
(umask 077; php -r '$key = bin2hex(random_bytes(32))."\n"; $file = fopen($argv[1], "xb"); exit($file !== false && fwrite($file, $key) === strlen($key) ? 0 : 1);' var/postgresql.password)
./bin/runtime docker compose up --detach --wait postgres
./bin/runtime docker compose ps postgres
```

The optional `postgres` service uses PostgreSQL `17.12-bookworm`, the checkout's own private network and
`account_data` volume, and no published host port. Only the app checkout and PostgreSQL's scoped secret mount
receive the password file; Nginx mounts only `public/` read-only. `var/postgresql.password` is ignored and
must contain 64 lowercase hex characters. Yii console connects to `postgres:5432`, database and local DB role
`yii_account`. This is a local administrative connection, not a production credential or least-privilege
production database topology. Compose health checks server readiness; Yii still needs authenticated access
and the current schema. If setup fails, inspect the service and verify the password file matches this volume;
never regenerate it to fix an existing database or import main data into a worktree.

## Migrate, preview, then apply

```sh
./bin/console account:migrate
./bin/console account:policy preview
./bin/console account:policy apply --confirm
```

For a staged install, version 1 creates the catalog. Version 2 adds references, the membership constraint and audit.
Version 3 adds pending Users, recoverable invitation delivery and the first-administrator reservation. Version 4
adds activation consumption, User authentication state and refresh session digest history. Version 5 adds the
rolling endpoint, peer and identity attempt limits. Version 6 adds password-reset grants and delivery history.
The budget stores keyed bucket identifiers, not raw emails or peer addresses.
Run `./bin/console account:migrate` to reach the current schema before using these commands. Migrations are
forward-only; running the current version again makes no schema change.

Run the console only from a trusted operator shell with access to this checkout and its private database.
`--confirm` is required for apply; it is not an identity or permission grant. The audit attributes the action to
the local deployment's system identity, not a named human or a fabricated application User. Preview reads only.
The versioned `config/account-policy.json` is the complete desired managed policy, with stable IDs. Do not
generate IDs at start, edit it for one-off grants, or treat preview as a reservation.

```text
Yii Console -> configured Fight command/query buses -> released AccessControl handlers
                                                       |
                         one PostgreSQL connection <---+-- Common Yii transaction (apply only)
                                                           1. Lock catalog and reference tables
                                                           2. Replan and check current references
                                                           3. Commit catalog changes and restricted audit together
```

Apply takes the transaction-duration account writer fence and catalog/reference locks, then replans, checks
expected state and live references, and commits changed records and audit together. Custom records are never purged. When nothing
changed, no mutation audit is written. A refused or failed operation does not authorize new work. If the client
did not receive a successful result, do not assume rollback. Restore connectivity and run read-only preview to
compare the current policy with the versioned definition. In an authorized database session, compare the expected
changes with the corresponding restricted audit records in `account_audit`. Do not print those records in shared
logs. A no-change preview alone does not prove what the previous attempt did. If the records are missing,
contradictory, or cannot be tied to the expected changes, stop for operator investigation. Do not retry or backfill
an unacknowledged commit based on the error alone.

User Role, Agent Permission and Feature Permission reference reads use dedicated tables with foreign keys. The
Agent binding is private to the planner and cannot issue, retrieve, rename or manage Agents. A future writer
must use these same authoritative relationships and acquire `AccountSql::fence()` on the same PostgreSQL
transaction **before** reading state it will rely on; it must not write a separate assignment store. The database
lock also conflicts with SQL writes to those tables. Foreign keys reject references to removed records; the
membership constraint rejects protected Permission assignments outside the reserved managed Super Admin Role.

## Invite the first administrator

Use only a trusted local checkout and its private database. Apply the versioned reserved policy above first.
Create the private invitation encryption key once; keep it with the matching database, separate from the
PostgreSQL password. Do not overwrite it to fix a failed attempt. The app image includes Sodium.

```sh
(umask 077; php -r '$key = bin2hex(random_bytes(32))."\n"; $file = fopen($argv[1], "xb"); exit($file !== false && fwrite($file, $key) === strlen($key) ? 0 : 1);' var/invitation.key)
./bin/console account:first-admin admin@example.test --confirm-email=admin@example.test
```

Use a synthetic mailbox in local verification. The two inputs must match exactly; recovery compares the
package's canonical mailbox. The operator is admitted by access to the trusted shell and the private checkout
and database, not by an actor ID or by the confirmation argument alone. The command commits a single reservation
before calling the released invitation and Role assignment handlers. Bootstrap holds the shared writer fence
across the separate commits. Each handler commits its own write and required audit together. Bootstrap reads
those durable results, even if interrupted before acknowledging a handler's commit, and records completion
only after both results match. It never prints an activation credential or sends mail.

If interrupted, rerun the command with the same confirmed mailbox. A different mailbox or competing bootstrap
cannot open a second reservation. If the original User, invitation, Role reference or audit cannot be verified,
stop and investigate; do not clear the reservation, backfill evidence, reissue, or infer rollback from an error.
An interruption can leave a committed invitation before Yii acknowledges it, but a Role assignment cannot commit
until that acknowledgement. Bootstrap stops if it finds assignment evidence before the invitation acknowledgement.
Delivery state must still be unchanged from issuance before completion. After completion, normal delivery or
expiry does not prevent the same operator command from verifying the original invitation and assignment. Once the
administrator activates, the invitation is consumed and the bootstrap command stops rather than issuing another.
Use the account sign-in screen for an activated administrator.

## Deliver committed invitation and reset work to local Mailpit

```sh
./bin/runtime docker compose up --detach --wait mailpit
./bin/console account:deliver-invitations
```

Use the exact verified HTTPS origin configured in `var/account.env` for this checkout. The worker refuses to
claim work without a valid HTTPS origin, and never takes the origin
from a request or the recipient. The message uses an `/activate` link with the invitation data in the fragment,
which the browser does not send in the initial page request. Do not issue a new invitation for an
already-delivered generation just to get a new link.

Mailpit is a private service in this checkout's Compose project, with no published SMTP or inbox ports. This
command uses only its local SMTP endpoint; production delivery is out of scope. For invitations, the worker
scans one bounded page each of expired and due work from completed bootstrap only. The released expiry handler clears encrypted
material and any claim and records the expiry audit in the same transaction, without sending mail. An already
retired item is skipped on later scans. AccessControl also owns claiming due work, retry rules and recording
delivery outcomes. Provider calls run outside account transactions. After a provider or database fault, check
service readiness and the recorded outcome before another scan; the worker does not create a replacement
invitation. A lost acknowledgement may lead to another attempt at the same delivery ID; do not rely on
exactly-once mail.

Verify capture separately from the CLI. From `app`, the private Mailpit API is at
`http://mailpit:8025/api/v1/messages`; check message count and the expected synthetic recipient and subject.
Do not print the message body, credentials or restricted audit evidence in terminal logs or reports.

## Change or recover a password

Use **Change password** from the signed-in account page. The existing password is required. Success ends all
sessions for that account and returns the browser to sign-in. A refused change does not change the password
or end sessions. A system or network failure does not prove that the change was rolled back; try signing in
before submitting another change.

For recovery, prepare a separate private key in the checkout before using the reset form or delivering reset
mail. Keep it with its matching database. Do not replace it to troubleshoot a failed request.

```sh
(umask 077; php -r '$key = bin2hex(random_bytes(32))."\n"; $file = fopen($argv[1], "xb"); exit($file !== false && fwrite($file, $key) === strlen($key) ? 0 : 1);' var/password-reset.key)
```

Choose **Forgot your password?** on the sign-in screen. The response is the same for an eligible or unknown
address and does not establish that mail was sent. After a request, `./bin/console account:deliver-invitations`
processes one bounded page each of expired and due reset work, in addition to its invitation scan. The worker
checks that its own committed claim still owns the latest eligible generation before calling local Mailpit.
It does not deliver to an external provider or create replacement grants. A newer reset request or a successful
password change cancels older work. Inspect only the capture count and synthetic recipient and subject; do not log links.

Open the captured reset link at its configured HTTPS origin. Its fragment is not sent in the document request.
Opening the link does not change the account. An eligible link expires after one hour and succeeds only once.
Submitting a new password ends the target account's sessions and does not sign the browser in. It does not
sign out a different account. Use a fresh permitted reset request for an unusable link.

## Bootstrap and invitation flow

Existing implementation, invitation branch only. Arrows show runtime steps; `COMMIT` marks the durable boundary.
All account transactions use the same PostgreSQL connection per CLI process. The two CLI commands run separately.

```text
Yii account:first-admin (confirmed mailbox, shared writer fence held across steps)
  1 -> Yii verifies policy, reserves the identity                                  COMMIT
  2 -> Command bus -> AccessControl InvitePendingUser: User + invitation + audit    COMMIT
  3 -> Yii verifies the committed invitation, acknowledges it before assignment    COMMIT
  4 -> Command bus -> AccessControl AssignRoleToUser: Role reference + audit         COMMIT
  5 -> Yii verifies both writes and records completion                             COMMIT

Yii account:deliver-invitations (invitation scan: committed, completed bootstrap only)
  Expired -> Command bus -> AccessControl ExpireInvitationDelivery
             Clear material and claim + record expiry audit                        COMMIT
  Due     -> Command bus -> AccessControl DeliverUserInvitation
             Claim                                                                 COMMIT
             Send -> private Mailpit                                                no DB transaction
             Record outcome + required audit                                       COMMIT
```

| Steps | Source |
| --- | --- |
| Admission, verify, resume and complete | [FirstAdministratorCommand](../src/Adapter/Console/FirstAdministratorCommand.php), [FirstAdministratorBootstrap](../src/Application/AccessControl/Bootstrap/FirstAdministratorBootstrap.php), [SqlFirstAdministratorReservationStore](../src/Adapter/Persistence/Account/Repository/SqlFirstAdministratorReservationStore.php) |
| Shared fence and audit persistence | [AccountSql](../src/Adapter/Persistence/Account/AccountSql.php), [PolicyTransaction](../src/Adapter/Persistence/Account/PolicyTransaction.php), [SqlAuditEvidenceRepository](../src/Adapter/Persistence/Account/Repository/SqlAuditEvidenceRepository.php) |
| Worker scans, handler registration and SMTP | [DeliverInvitationsCommand](../src/Adapter/Console/DeliverInvitationsCommand.php), [SqlActivationGrantRepository](../src/Adapter/Persistence/Account/Repository/SqlActivationGrantRepository.php), [AccountConsoleProvider](../src/Adapter/Container/AccountConsoleProvider.php), [MailpitInvitationProvider](../src/Adapter/Mail/Account/MailpitInvitationProvider.php) |

The view omits setup, retry timing and failure events. On contradictory recovery evidence, bootstrap stops
before the next command. It does not depict activation, sign-in, password recovery, scheduling or production mail.

## Password change and recovery flow

Existing implementation at this document's revision. Read each branch from top to bottom. Arrows show runtime
steps; `COMMIT` marks a durable write. The browser routes share exact HTTPS origin checks, but use different proofs.

```text
Browser -> Yii password change
  Live bearer principal + same-origin JSON checks -> charge operation and peer -> decode body
  AccessControl verifies current password -> change authority + revoke target sessions + audit   COMMIT

Browser -> Yii reset request / reset completion
  Same-origin JSON + nonce-bound CSRF proof -> decode body -> charge budget
  Request: AccessControl issues eligible reset work                                                COMMIT
           Yii returns the same acknowledgement whether or not work was issued
  Completion: AccessControl checks current one-time proof
              -> consume grant + change authority + revoke target sessions + audit                 COMMIT

Operator -> Yii account:deliver-invitations (reset scan, separate from bootstrap)
  Due: AccessControl claims eligible committed work                                                 COMMIT
       Yii rechecks that exact attempt's claim, current generation and issuing authority
       Yii releases the short writer lock -> local Mailpit                                         no DB transaction
       AccessControl checks the matching claim -> records outcome + audit                           COMMIT
  Expired: AccessControl retires eligible work + records audit                                      COMMIT; no send
```

| Branch | Source |
| --- | --- |
| Change admission and dispatch | [PasswordChangeAdmission](../src/Adapter/Http/Middleware/Account/PasswordChangeAdmission.php), [ChangePasswordAction](../src/Adapter/Http/Action/Api/Password/ChangePasswordAction.php) |
| Reset browser admission and dispatch | [AccountMutationInput](../src/Adapter/Http/Middleware/Account/AccountMutationInput.php), [RequestPasswordResetAction](../src/Adapter/Http/Action/Api/Password/RequestPasswordResetAction.php), [CompletePasswordResetAction](../src/Adapter/Http/Action/Api/Password/CompletePasswordResetAction.php) |
| Bounded reset scan, claim handoff and SMTP | [DeliverInvitationsCommand](../src/Adapter/Console/DeliverInvitationsCommand.php), [AccountConsoleProvider](../src/Adapter/Container/AccountConsoleProvider.php), [SqlPasswordResetGrantRepository](../src/Adapter/Persistence/Account/Repository/SqlPasswordResetGrantRepository.php), [MailpitPasswordResetProvider](../src/Adapter/Mail/Account/MailpitPasswordResetProvider.php) |

`#[Validation('password_change')]` on `ChangePasswordAction::handle()` selects `AccountMutationInput::changePassword()`
through `prepare()`, after bearer, JSON transport and budget admission. The mapper owns the rules for `current_password`,
`password` and `password_confirmation`, including the shared confirmation check. The separate `AccountPasswordPolicy`
checks composition and common passwords after decoding, before `PasswordManagement` can write. Reset request uses the
configured synchronous command bus; password change and completion use `PasswordManagement` directly for their
transaction-dependent results. Refused writes do not change account authority or sessions; charged attempts still count.

For reset requests, `RequestPasswordResetAction::handle()` declares the email field rules in `#[Validation]`.
After origin and CSRF admission, Yii checks the JSON shape, applies those rules with Fight Common's `ValidationService`,
and maps the canonical `EmailAddress`. `GET /api/v1/validations/password_reset_request` projects the browser-safe
rules from the same attribute into the existing versioned form JSON. The byte limit, canonical spelling, attempt
limits and reset eligibility remain authoritative on the server. Other form definitions are unchanged.

Each Yii entry point registers its released handlers by service ID and uses one container-managed synchronous
command bus. The web entry point registers reset issuance; the console registers policy apply, first-administrator
bootstrap, and invitation and reset delivery. Handler services resolve on dispatch, so HTTP never composes Mailpit.

The reset repository uses the configured Yii DB connection. It keeps precise SQL for atomic generation changes,
the fenced authority checks and the ordered, bounded due and expiry scans. The worker passes only its written claim
in memory to Mailpit; the committed claim, authority and latest generation are still read under the writer lock.

### Synchronous dispatch by entry point

**Existing implementation at the password-recovery baseline:** `e02ac08838084ca810c9c9c78c43618d53ee7798`. Arrows show runtime calls or outcomes,
not static dependencies. `CommandBus` and `SynchronousCommandBus` resolve to the same bus within each Yii container.

```mermaid
flowchart TD
    HTTP["Yii HTTP: PasswordRecoveryAction"] -->|Admitted reset request| WebBus["Fight Common: HTTP bus and router"]
    WebBus -->|Resolve and invoke by service ID| Reset["AccessControl: RequestPasswordResetHandler"]
    CLI["Yii console: AccountConsoleProvider"] -->|1. Resolve delivery worker| Origin{"Configured HTTPS origin valid?"}
    Origin -->|No| Stop["Refuse before scanning queued work"]
    Origin -->|Yes| Worker["DeliverInvitationsCommand"]
    Worker -->|2. Scan then dispatch| ConsoleBus["Fight Common: console bus and router"]
    ConsoleBus -->|3. Resolve and invoke by service ID| Delivery["AccessControl: invitation or reset delivery or expiry handler"]
    Delivery -->|4. Return after synchronous handling| Worker
```

| Edge | Source trace |
| --- | --- |
| HTTP → reset handler | [`RequestPasswordResetAction::handle()`](../src/Adapter/Http/Action/Api/Password/RequestPasswordResetAction.php) now dispatches the same checked reset command. [`HttpApplicationProvider::passwordDefinitions()`](../src/Adapter/Container/HttpApplicationProvider.php) registers only reset issuance. |
| CLI → worker or refusal | [`AccountConsoleProvider::deliveryCommand()`](../src/Adapter/Container/AccountConsoleProvider.php) checks `YII_ACCOUNT_ORIGIN` when resolving only this worker. The check runs before [`DeliverInvitationsCommand::execute()`](../src/Adapter/Console/DeliverInvitationsCommand.php) scans or dispatches. |
| Worker → handler → worker | [`SynchronousMessagingProvider::commandDefinitions()`](../src/Adapter/Container/SynchronousMessagingProvider.php) sets the alias and routes commands to container-managed handlers. `AccountConsoleProvider::commandHandlerDefinitions()` owns the console map. The worker reads persisted status only after dispatch returns. |

This view omits policy preview/apply, first-administrator bootstrap, the reset form response, and individual SQL,
audit and mail steps. It describes call order, not transaction contention or delivery guarantees.

The view omits retry timing and response cookie details. A reset can become obsolete after
send authorization; an authorized SMTP call cannot be recalled. A lost acknowledgement is not proof that mail
was not sent. Neither scheduling nor production mail is shown.

## Prepare the console assets

From the selected checkout, install the locked client dependencies once using Node.js 22.12+ and npm,
then explicitly build the client:

```sh
npm --prefix client ci
./bin/client build
```

Twig reads `public/dist/.vite/manifest.json`. Deploy the whole generated `public/dist/` directory together;
it is not checked into Git. The PHP build, tests and startup do not generate frontend assets. Yii does not register page routes for `/`,
`/login`, `/account` or `/activate`. On a true route miss, an eligible `GET` or `HEAD` document request gets
the HTML shell by default, including with a missing or wildcard-only `Accept`. Reserved asset and operational
paths do not get the shell. React can show Not Found even though the initial document returned HTTP `200`.
If concrete `application/json` wins the `Accept` preference, the server returns a redacted JSend `404`. Native method handling still applies
to configured and API routes. Do not use a Node development
server or an alternate origin for account verification. After preparing assets, verifying HTTPS and issuing the
first invitation, open the captured link at that exact origin. Opening the link alone does not activate the account.
Submit a confirmed replacement password, verify the account page, then sign out and sign in again. Do not copy
invitation fragments, cookies, passwords or access tokens into logs or evidence.

## Restart or stop

Restart only the optional database with `./bin/runtime docker compose up --detach --wait postgres`.
This neither reruns Yii migrations nor reapplies policy. To stop it without discarding data, use
`./bin/runtime docker compose stop postgres`. Main `./bin/down` retains its database volume. The worktree
teardown `./bin/down --worktree "$PWD"` retires **disposable** worktree volumes: do not run it on an
isolated database whose contents must survive. See [local tooling](engineering/LOCAL_TOOLING.md).

## Released package boundary

Yii locks AccessControl `0.11.1` (`2fd910c7d77be645f1f33b45cb2ebc265a89ffa3`) and Common `1.5.3`
(`86f304a674a8f8a1791b4a2ed739eb9733b0b5fc`), the latest stable Common at resolution. The account path uses
Yii DB `2.1.0` and Yii DB PostgreSQL `2.0.1` with `pdo_pgsql`; SQLite `2.0.0` remains only for existing seams.
The released [AccessControl handler and composition guide](https://github.com/johnnickell/fight-access-control/blob/2fd910c7d77be645f1f33b45cb2ebc265a89ffa3/docs/operation-outcomes.md#managed-policy-composition)
include atomic per-change audit in code. The guide still labels that audit section “Unreleased.” Yii configures
it as required for this command; the code and consumer checks are not a package-owner support commitment.
This does not clear [WF-006's stable User-authority hold](../planning/wayfinder/tickets/WF-006-principal-and-authorization-mapping.md).
