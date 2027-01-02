# Yii account routing and Super Admin bootstrap

Yii runs Super Admin setup only through its native Console. PostgreSQL commits the complete pending account before
separate invitation delivery. See [account setup](../account-setup.md) for operator steps and the [historical session
sequence](account-console-flow.md) for sign-in and recovery at its own revision.

## Native route decisions and React page selection

Arrows show request flow or the selected outcome. The browser selects a page only after it receives the shell or follows an in-shell link.

**Historical routing view, before ordinary invitation issuance:** [`cd7b95f12601d5edcb28edb9774b91a36785c11c`][implementation-source].

```mermaid
flowchart TD
    Request["HTTP request"] --> Edge["Nginx: serve existing static files"]
    Edge -->|Application request via PHP entry point| Router["Yii Router"]
    Router -->|Matched API route with admission| Admit["ApiBoundary: check origin"]
    Admit -->|Account read| Read["CsrfProofAction or AccountIdentityAction"]
    Admit -->|Schema read| Schema["FormSchemaAction: check bodyless GET, read packaged file"]
    Admit -->|Cookie mutation| Map["AccountMutationInput: check CSRF"]
    Admit -->|Bearer password change| Change["PasswordChangeAdmission: check principal and JSON transport, charge budget"]
    Map --> Validate["Common: decode JSON and check the Action's declared rules"]
    Change -->|Under writer lock| Validate
    Validate -->|Checked input| Mutate["Dedicated mutation handle"]
    Router -->|Method mismatch on a real route| Method["Native 405 or OPTIONS 204, with Allow"]
    Router -->|True miss, including former SPA paths| Miss["ConsoleDocumentAction.handle: reserve paths, rank Accept"]
    Miss -->|Non-reserved and concrete JSON wins| Json["Redacted JSend 404"]
    Miss -->|Reserved or not an eligible document request| Other["Other server 404"]
    Miss -->|Eligible GET or HEAD, HTML by default| Shell["AccountShellResponder: TemplateEngine with Twig"]
    Shell -->|GET shell 200| Pages["React Router: matched page or Not Found"]
    Link["Same-origin in-shell navigation"] --> Pages
```

The routing and validation views describe the same source revision; this documentation update does not change
that code. Relative links follow the version of this page you're reading. To inspect the pinned source, open the
revision link or run `git show REVISION:PATH` with that revision and a repository-relative file path.

| Decision | Source |
| --- | --- |
| Web entry and static files | [Nginx](../../etc/docker/nginx/default.conf) serves existing static files. Directories such as `/` do not bypass [the PHP entry point](../../public/index.php); Yii receives the original request path and method. |
| Native matching and terminal fallback | [`RoutingProvider::getDefinitions()`](../../src/Adapter/Container/RoutingProvider.php) declares the routes and matched middleware. [`HttpApplicationProvider::getDefinitions()`](../../src/Adapter/Container/HttpApplicationProvider.php) places the native router before the terminal `ConsoleDocumentAction` handler. |
| Mutations stop before dispatch on refusal | [`ApiBoundary::admit()`](../../src/Adapter/Http/Middleware/ApiBoundary.php) checks origin. Cookie mutations verify CSRF before reading the body. [`PasswordChangeAdmission`](../../src/Adapter/Http/Middleware/Account/PasswordChangeAdmission.php) checks live bearer authority, admits JSON transport and charges the budget under the writer lock. [`AccountMutationInput::prepare()`](../../src/Adapter/Http/Middleware/Account/AccountMutationInput.php) then uses Common to decode once and check the Action's declared rules before mapping the checked input. |
| Shell versus server 404 | [`ConsoleDocumentAction::handle()`](../../src/Adapter/Http/Action/Web/ConsoleDocumentAction.php) selects one fallback response for root, former SPA paths and unknown paths. Eligible documents default to HTML, even with missing or wildcard-only `Accept`. JSend takes precedence only when concrete `application/json` wins by positive quality and then header order. An HTML range with UTF-8 matches the shell; one with a different charset does not. HEAD is bodyless for both responses. [`AccountShellResponder::respond()`](../../src/Adapter/Http/Responder/Web/AccountShellResponder.php) uses the published template contract. If the configured view root has no `account.twig`, `HttpApplicationProvider` gives only the shell the built-in Twig view; configured routes keep their own views. |
| Page selection | [`client/app.tsx`](../../client/app.tsx) defines the React Router catch-all and the single workspace session owner. An HTML miss can show Not Found without changing the original document's `200` status. |

At the pinned revision, neither the schema read nor the account operations shown required a named Permission.
The protected `/api/v1/me` and password-change routes used a fresh `CurrentPrincipalProvider` with trusted bearer
context and the released resolver. Other writes used origin, CSRF and operation-specific admission. The safe JSend
outer middleware did not print exception details; the inner API boundary preserved the bearer challenge, `Allow`,
and `Cache-Control: no-store`. The later [`POST /invitations`](../account-setup.md#accesscontrol-baseline) requires
live `INVITE_USERS` and is not shown above.

## Shared form validation

Run `./bin/exec php scripts/validations.php export` after changing a named `#[Validation]` declaration.
Commit the generated files in `resources/validations/` and ship them outside the document root. `./bin/build`
checks the export without rewriting it. [Directory configuration](../../config/validations.php) is shared by
[the script](../../scripts/validations.php) and the web application.

**Existing implementation:** [`cd7b95f12601d5edcb28edb9774b91a36785c11c`][implementation-source].

```mermaid
flowchart LR
    Routes["Yii registered Actions, any HTTP method"] --> Export["Fight Common exporter: named Validation only"]
    Export --> Files["Private packaged schemas"]
    Files --> Read["GET /api/v1/validations/{formName}"]
    Read --> Formik["Formik: public fields, rules and messages"]
```

Common keeps unnamed declarations and server-only rules out of the export.
[`FormSchemaAction`](../../src/Adapter/Http/Action/Api/FormSchemaAction.php) returns the file in JSend `data`
for an admitted read, or `404` for an invalid or unknown form name. It does not compute rules or consult account
services. Account Actions keep their own declarations and separate credential policy. Submission admission and
server-side validation still apply.

[implementation-source]: https://github.com/johnnickell/project-yii/tree/cd7b95f12601d5edcb28edb9774b91a36785c11c

## Atomic Super Admin bootstrap

Existing implementation at `e36a5fd0317629fa903ff94f52de8ea7553dfffe`. The follow-up changes only tests and
this view; the traced console, provider, writer, repositories and migration are unchanged from that revision.
This local-console view follows setup, inspection, recovery and invitation work. It omits password resets,
browser activation, and error and audit detail. Labeled dotted arrows show runtime flow; bus hops are indirect.
This is a source trace, not a delivery observation.

```mermaid
flowchart TD
    Setup["Yii BootstrapSuperAdminCommand: confirm mailbox, retain User ID"] -. "Indirect via command bus" .-> Bootstrap["AccessControl BootstrapSuperAdminHandler"]
    Bootstrap -. "Check installation, User store and catalog under writer fence" .-> Receipt["Commit pending User, both Roles, marked invitation and permanent receipt"]
    Recover["Yii BootstrapInvitationCommand"] -. "Inspect by User ID, indirect via query bus" .-> Current["AccessControl: current User and invitation views, not a receipt"]
    Recover -. "Confirmed retry or resend for exact delivery ID, indirect via command bus" .-> Transition["AccessControl: guarded current-generation check"]
    Transition -. "Commit retry of same generation or replacement, leave receipt unchanged" .-> Marked["Current marked generation for receipt User"]
    Receipt -. "Initial work" .-> Marked
    Legacy["Migration 7: unmarked receipt"] -. "Exact original delivery ID only" .-> Worker["Yii DeliverInvitationsCommand: recheck User, delivery ID and revision"]
    Marked -. "Latest marked work" .-> Worker
    Worker -. "Due: commit claim before sending" .-> Mail["Local Mailpit, outside the database transaction"]
    Mail -. "Worker records outcome" .-> Outcome["Commit delivery outcome"]
    Worker -. "Expired: retire without sending" .-> Expire["Commit expiry"]
```

| Responsibility | Source |
| --- | --- |
| Local admission and output | [`BootstrapSuperAdminCommand`](../../src/Adapter/Console/BootstrapSuperAdminCommand.php) takes the mailbox and `--confirm`. [`AccountConsoleProvider`](../../src/Adapter/Container/AccountConsoleProvider.php) supplies the package's typed System attribution. The command prints the original User ID before dispatch. A failed or interrupted result is not evidence of rollback. |
| One writer and permanent closure | `AccountConsoleProvider` supplies the public package handler and account repositories on one writer. The User write verifies the full expected Roles through the same registered Role repository as the handler. [`PolicyTransaction`](../../src/Adapter/Persistence/Account/PolicyTransaction.php) acquires the writer fence inside the outermost transaction. [`SqlBootstrapEvidenceRepository`](../../src/Adapter/Persistence/Account/Repository/SqlBootstrapEvidenceRepository.php) refuses prior evidence, pending attempts and occupancy by any User. |
| Delivery and history | [`SqlActivationGrantRepository`](../../src/Adapter/Persistence/Account/Repository/SqlActivationGrantRepository.php) stores the marker, compares complete grant state, and checks fresh PostgreSQL time under the writer fence for a marked replacement. Its bounded scan finds the latest marked generation for the User in the receipt, or matches the exact original ID for migrated unmarked work. [`DeliverInvitationsCommand`](../../src/Adapter/Console/DeliverInvitationsCommand.php) rechecks the discovered generation and revision before dispatch. [`BootstrapInvitationCommand`](../../src/Adapter/Console/BootstrapInvitationCommand.php) inspects through the query bus and dispatches confirmed recovery with the operator's exact expected delivery ID; the receipt is never updated. |

To rerun the PostgreSQL worker regression, use a disposable managed checkout with the
[account profile](../account-setup.md#prepare-one-checkout) running and the Composer lock installed:

```sh
./bin/phpunit tests/Fixture/InvitationWorkerPostgresTest.php
```

It uses the same invitation-worker fixture as the Unit suite, with a fresh PostgreSQL schema per case and a
recording mail transport. The base build runs without PostgreSQL; it does not run this profile check.

## Cutover and rollback

Stop legacy writers and workers before changing code and migrating. Keep a verified database backup, the previous
application revision `5f7924f6997787bb4cfc0110ac8a54331fca2b26`, and both Composer files from that revision.
The previous pair is Common `v1.5.3` (`86f304a674a8f8a1791b4a2ed739eb9733b0b5fc`) and AccessControl
`v0.11.1` (`2fd910c7d77be645f1f33b45cb2ebc265a89ffa3`). Restore the code and locked pair together, not one package at a time.

[Migration 7](../../config/account-migrations/007-atomic-bootstrap.sql) keeps existing grants unmarked and carries
completed legacy evidence into the permanent record without changing the original delivery. It leaves legacy rows
in place. An incomplete legacy attempt blocks new setup; it does not become worker authority. Do not resolve one
by editing records, clearing the hold, or installing a second Super Admin.

If rollout stops before new writes, use the verified old schema and backup rather than trying to downgrade in
place. Once marked data exists, old workers do not understand it. Keep writers stopped and reconcile the original
User ID, exact invitation, audit and mail outcomes with the new contract before considering an old worker. Do not
clear markers, reopen bootstrap or overwrite newer account activity. See the [released host contract](https://github.com/johnnickell/fight-access-control/blob/af3d08573fd7f1e3c6347c667d1df8c0023b729f/docs/super-admin-bootstrap.md)
and the [earlier qualification](common2-accesscontrol-qualification.md#cutover-and-rollback).
