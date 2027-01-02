# Prepare PostgreSQL and invite the first administrator

This local procedure prepares PostgreSQL and creates the first pending Super Admin once. Setup does not send mail
or sign in. A separate worker delivers the invitation; the recipient activates through the browser. The account API
provides CSRF bootstrap, public form metadata, activation, sign-in, bearer-only `/api/v1/me`, refresh, logout,
password change and recovery. It does not expose Super Admin setup or Agent operations. See the [account console flow](engineering/account-console-flow.md)
for the browser, Yii and AccessControl responsibilities during sign-in and recovery.

The account API stays closed unless `YII_ACCOUNT_ORIGIN` names the exact verified HTTPS origin seen by Yii.
CSRF bootstrap separately requires `YII_ACCOUNT_CSRF_KEY`, a private 32-byte key encoded as 64 lowercase hex
characters. Keep it out of source, logs and the browser. Forwarded headers do not establish the HTTPS origin;
if the preview terminates HTTPS upstream without conveying that origin through a qualified path, do not use it
for account verification. See [TASK-00016](../planning/tasks/archive/00016-TASK.md).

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

## AccessControl baseline

The local bootstrap uses Fight Common v2.2.0 and AccessControl v0.14.0. It adds the empty `ROLE_USER` definition
when needed, without replacing installed Permissions, grants or references. `/api/v1/me` and password change use
AccessControl's current User provider with a fresh snapshot for each request. A Role other than the managed
`ROLE_SUPER_ADMIN` cannot grant a protected Permission. Super Admin bootstrap retains both `ROLE_SUPER_ADMIN`
and `ROLE_USER` memberships.

`POST /invitations` requires a live User bearer with `INVITE_USERS`, the configured same-origin `Origin` header,
and a JSON body containing only `email`. It records a pending User with `ROLE_USER` and queues activation
work for the existing invitation worker. A `200` returns the recorded `user_id`, not a delivery receipt.
If a `500` says the invitation may have been recorded, keep the returned `user_id` and do not automatically
resubmit. This endpoint does not grant inspection access.

## Export the private account API contract

With this checkout's Compose `app` service running and its application dependencies installed, install the
locked Swagger-PHP development tool separately, then export:

```sh
./bin/composer --working-dir=scripts/openapi install --no-interaction --prefer-dist --no-progress --no-scripts
./bin/openapi export
./bin/openapi check /absolute/path/to/retained/symfony/openapi.json
```

The command uses the configured Yii route collection and scans the installed public AccessControl schema
carriers once. It writes `reports/account-openapi.json` under the directory reported by `./bin/runtime output`,
outside the web root. Do not commit, publish or serve the artifact. The application install, `./bin/build`, and CI neither install the tool nor generate the
export.

`check` first verifies that the local artifact is current, then compares ten operations with the
[digest-pinned WF-003 snapshot](../planning/wayfinder/tickets/archive/WF-003-yii-adr-and-shared-openapi-contract.md#accepted-symfony-evidence).
It compares structured wire metadata, not prose or live responses. It accounts for Yii's cookie names and
requires `Set-Cookie` on refresh `500`. It also requires the two approved logout exceptions: Yii documents
`Set-Cookie` on `409` and `500` because it clears both cookies on those post-admission failures. The pinned
snapshot omits those two logout headers. The Yii-only invitation operation is outside that comparison, which
allows its additional public form name in the existing form metadata operation.

## Prepare one checkout

Start the exact checkout with [local tooling](engineering/LOCAL_TOOLING.md). The base stack provides the
`app` service without starting the account database or Mailpit. Check `./bin/exec php --ri pdo_pgsql` and install
the application lockfile with `./bin/composer install --no-interaction --prefer-dist --no-progress` if absent.
Startup does not install packages, migrate, apply policy, or generate identities or credentials.

For a new private database, create its password once from the selected checkout. This command refuses to
overwrite an existing file. Keep it private and keep it with the matching database volume.

```sh
./bin/exec php -r 'umask(0077); $key = bin2hex(random_bytes(32))."\n"; $file = fopen("var/postgresql.password", "xb"); exit($file !== false && fwrite($file, $key) === strlen($key) ? 0 : 1);'
```

For a new installation, prepare the invitation encryption key once. Keep it with the same database and separate
from its password. This command will not overwrite an existing key. Do not replace the key to fix a failed bootstrap.

```sh
./bin/exec php -r 'umask(0077); $key = bin2hex(random_bytes(32))."\n"; $file = fopen("var/invitation.key", "xb"); exit($file !== false && fwrite($file, $key) === strlen($key) ? 0 : 1);'
```

Set `COMPOSE_PROFILES=account` in that checkout's `.env`; repeat `up` and inspect `status` for the same explicit
selection. PostgreSQL and Mailpit must be healthy before continuing. This does not establish browser readiness.

The optional `postgres` service uses PostgreSQL `17.12-bookworm`, the checkout's own private network and
`account_data` volume, and no published host port. Only the app checkout and PostgreSQL's scoped secret mount
receive the password file; Nginx mounts only `public/` read-only. `var/postgresql.password` is ignored and
must contain 64 lowercase hex characters. Yii console connects to `postgres:5432`, database and local DB role
`yii_account`. This is a local administrative connection, not a production credential or least-privilege
production database topology. Compose health checks server readiness; Yii still needs authenticated access
and the current schema. If setup fails, inspect the service and verify the password file matches this volume;
never regenerate it to fix an existing database or import main data into a worktree.

## Migrate and inspect policy

```sh
./bin/console account:migrate
./bin/console account:policy preview
```

For a staged install, version 1 creates the catalog. Version 2 adds references, the membership constraint and audit.
Version 3 adds pending Users, recoverable invitation delivery and the first-administrator reservation. Version 4
adds activation consumption, User authentication state and refresh session digest history. Version 5 adds the rolling endpoint, peer and identity attempt limits. Version 6 adds password-reset grants and
delivery history. Version 7 adds permanent bootstrap evidence and a marker on invitation generations.
The budget stores keyed bucket identifiers, not raw emails or peer addresses.
Run `./bin/console account:migrate` to reach the current schema before using these commands. Migrations are
forward-only; running the current version again makes no schema change.

Run the console only from a trusted operator shell with access to this checkout and its private database.
Bootstrap stages the required catalog entries itself. Use `./bin/console account:policy apply --confirm` only
when explicitly applying the full versioned policy; it is not a prerequisite for a fresh bootstrap.
`--confirm` admits a policy write; it is not an identity or permission grant. The audit attributes the action to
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

Run this only from a trusted local checkout with a prepared private database. Supply the intended mailbox and
`--confirm`. Yii supplies the package's System identity for attribution, not as an operator credential or permission.

```sh
./bin/console access:bootstrap:admin admin@example.com --confirm
```

Use a synthetic mailbox in local verification. Without `--confirm`, nothing is written. The command also refuses
if any User already exists, setup has already committed, evidence is incomplete or uncertain, or the
catalog conflicts. It commits the required catalog entries, one pending User with both managed Roles, one seven-day
marked invitation and the permanent receipt together. It prints the original User ID and pending status, not
the address, credentials, delivery or sign-in.

Keep the original User ID, including after an interrupted or unconfirmed attempt. Inspect that exact ID and use
only the current delivery ID shown by inspection for a confirmed recovery:

```sh
./bin/console access:bootstrap:invitation USER_ID
./bin/console access:bootstrap:invitation USER_ID retry DELIVERY_ID --confirm
./bin/console access:bootstrap:invitation USER_ID resend DELIVERY_ID --confirm
```

Inspection shows current User and invitation state, not the historical receipt. Absence is not proof of rollback.
A confirmed retry makes the same unexpired generation due again after a retryable failure. A pending delivery
already uses the worker. A confirmed resend replaces a permanently failed, unexpired marked invitation for the
same pending User and mailbox. A stale delivery ID is refused; inspect again rather than retargeting blindly.
Success confirms that recovery work committed, not delivery or activation. The receipt keeps the original delivery ID.

Do not choose a similar address, clear the receipt, or run bootstrap again to recover an invitation. Escalate
locally if it has expired or the original result remains uncertain. The receipt survives User and grant removal.
A restore that cannot prove it retained the receipt history is not eligible for setup.

Before upgrading an existing checkout, stop old writers and delivery workers. The migration preserves evidence
of a completed legacy setup and its original unmarked invitation. It does not resume or migrate incomplete
legacy attempts; a retained attempt blocks new bootstrap. See [cutover and rollback](engineering/account-routing-and-bootstrap.md#cutover-and-rollback)
before restarting or rolling back any worker.

## Deliver committed invitation and reset work to local Mailpit

```sh
./bin/console account:deliver-invitations
```

Use the exact verified HTTPS origin configured in `var/account.env` for this checkout. The worker refuses to
claim work without a valid HTTPS origin, and never takes the origin
from a request or the recipient. The message uses an `/activate` link with the invitation data in the fragment,
which the browser does not send in the initial page request. Do not issue a new invitation for an
already-delivered generation just to get a new link.

Mailpit is a private service in this checkout's Compose project, with no published SMTP or inbox ports. This
command uses only its local SMTP endpoint; production delivery is out of scope. For invitations, the worker
scans one bounded page each of expired and due work. Ordinary invitations use the pending User's exact current
committed generation and attribute autonomous delivery to the System. Bootstrap still requires the matching receipt:
the current marked generation, or the exact original unmarked invitation preserved by migration. Partial legacy
bootstrap, consumed and superseded generations cannot send mail.
The released expiry handler clears encrypted material and any claim and records the expiry audit in the same
transaction, without sending mail. An already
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

The native Console command confirms the address and dispatches `BootstrapSuperAdmin` once. Under the shared
PostgreSQL writer fence, AccessControl checks eligibility and commits the catalog additions, pending User,
Role membership, marked invitation and permanent evidence together. No mail call joins this transaction.

The separate invitation worker checks committed evidence and the exact pending User and invitation. The package
commits a due claim before calling Mailpit, then records the outcome and audit. Expiry removes delivery material
without a mail call. See the [source trace](engineering/account-routing-and-bootstrap.md#atomic-super-admin-bootstrap).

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

The `password_change` declaration (`#[Validation]`) on
[`ChangePasswordAction::handle()`](../src/Adapter/Http/Action/Api/Password/ChangePasswordAction.php) defines the rules
for `current_password`, `password` and `password_confirmation`. The replacement password and confirmation must match.
[`PasswordChangeAdmission`](../src/Adapter/Http/Middleware/Account/PasswordChangeAdmission.php) checks the live
bearer principal and JSON transport and charges the attempt budget before calling
[`AccountMutationInput::prepare()`](../src/Adapter/Http/Middleware/Account/AccountMutationInput.php).
`prepare()` decodes the bounded JSON body, applies the declared rules with Fight Common, and maps the checked
current and replacement passwords to the Action's typed request input. The Action then uses the separate
`AccountPasswordPolicy` to check password composition and reject common passwords before `PasswordManagement` can
write. Reset request uses the configured synchronous command bus; password change and completion use
`PasswordManagement` directly for their transaction-dependent results. Refused writes do not change account authority
or sessions; charged attempts still count.

For reset requests, `RequestPasswordResetAction::handle()` declares the email field rules in `#[Validation]`.
After origin and CSRF admission, Yii checks the JSON shape, applies those rules with Fight Common's `ValidationService`,
and maps the canonical `EmailAddress`. `GET /api/v1/validations/password_reset_request` serves packaged versioned
form JSON generated from the browser-safe rules in the same declaration. The byte limit, canonical spelling, attempt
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

The console loads public form metadata from `GET /api/v1/validations/{formName}`. After changing a receiving
Action's named `#[Validation]` rules, regenerate and ship the [shared validation files](engineering/account-routing-and-bootstrap.md#shared-form-validation).
Private rules and credentials are not exposed. The server still validates every submission.

## Restart or stop

Use `fight-project project-yii stop` with the same explicit selector to retain storage, or `up` to restart
without running migrations or policy. Main `down --main` retains its database volume. An isolated TASK's
`down` retires disposable volumes; do not use it on data that must survive. See [local tooling](engineering/LOCAL_TOOLING.md).

## Released package boundary

Yii locks AccessControl `v0.13.0` (`af3d08573fd7f1e3c6347c667d1df8c0023b729f`) and Common `v2.2.0`
(`7c13915cdd69eec4224d43891fee9eed09033e46`). The account path uses Yii DB `2.1.0` and Yii DB PostgreSQL
`2.0.1` with `pdo_pgsql`; SQLite `2.0.0` remains only for existing seams. The [WF-006 decision](../planning/wayfinder/tickets/archive/WF-006-principal-and-authorization-mapping.md#released-user-resolver-support-gap)
approves the request-local User binding from the released AccessControl pair. It does not add Agent authority or
new administration routes.
