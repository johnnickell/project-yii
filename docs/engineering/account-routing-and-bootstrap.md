# Yii account routing and Super Admin bootstrap

Yii runs Super Admin setup only through its native Console. PostgreSQL commits the complete pending account before
separate invitation delivery. See [account setup](../account-setup.md) for operator steps and the [historical session
sequence](account-console-flow.md) for sign-in and recovery at its own revision.

## Native route decisions and React page selection

Arrows show request flow or the selected outcome. The browser selects a page only after it receives the shell or follows an in-shell link.

```mermaid
flowchart TD
    Request["HTTP request"] --> Edge["Nginx: serve existing static files"]
    Edge -->|Application request via PHP entry point| Router["Yii Router"]
    Router -->|Matched account API| Admit["AccountApiBoundary: check origin"]
    Admit -->|Public or bearer read| Read["CsrfProofAction, FormSchemaAction or AccountIdentityAction"]
    Admit -->|Cookie mutation| Map["AccountMutationInput: check CSRF and validate body"]
    Admit -->|Bearer password change| Change["PasswordChangeAdmission: check target, charge budget, validate"]
    Map -->|Checked input| Mutate["Dedicated mutation handle"]
    Change -->|Checked input under writer lock| Mutate
    Router -->|Method mismatch on a real route| Method["Native 405 or OPTIONS 204, with Allow"]
    Router -->|True miss, including former SPA paths| Miss["ConsoleDocumentAction.handle: reserve paths, rank Accept"]
    Miss -->|Non-reserved and concrete JSON wins| Json["Redacted JSend 404"]
    Miss -->|Reserved or not an eligible document request| Other["Other server 404"]
    Miss -->|Eligible GET or HEAD, HTML by default| Shell["AccountShellResponder: TemplateEngine with Twig"]
    Shell -->|GET shell 200| Pages["React Router: matched page or Not Found"]
    Link["Same-origin in-shell navigation"] --> Pages
```

| Decision | Source |
| --- | --- |
| Web entry and static files | [Nginx](../../etc/docker/nginx/default.conf) serves existing static files. Directories such as `/` do not bypass [the PHP entry point](../../public/index.php); Yii receives the original request path and method. |
| Native matching and terminal fallback | [`RoutingProvider::getDefinitions()`](../../src/Adapter/Container/RoutingProvider.php) declares the routes and matched middleware. [`HttpApplicationProvider::getDefinitions()`](../../src/Adapter/Container/HttpApplicationProvider.php) places the native router before the terminal `ConsoleDocumentAction` handler. |
| Mutations stop before dispatch on refusal | [`AccountApiBoundary::admit()`](../../src/Adapter/Http/Middleware/Account/AccountApiBoundary.php) checks origin. [`AccountMutationInput::prepare()`](../../src/Adapter/Http/Middleware/Account/AccountMutationInput.php) selects the declared form. Cookie mutations verify CSRF before reading the body; [`PasswordChangeAdmission`](../../src/Adapter/Http/Middleware/Account/PasswordChangeAdmission.php) checks live bearer authority and charges the budget before decoding under the writer lock. |
| Shell versus server 404 | [`ConsoleDocumentAction::handle()`](../../src/Adapter/Http/Action/Web/ConsoleDocumentAction.php) selects one fallback response for root, former SPA paths and unknown paths. Eligible documents default to HTML, even with missing or wildcard-only `Accept`. JSend takes precedence only when concrete `application/json` wins by positive quality and then header order. An HTML range with UTF-8 matches the shell; one with a different charset does not. HEAD is bodyless for both responses. [`AccountShellResponder::respond()`](../../src/Adapter/Http/Responder/Web/AccountShellResponder.php) uses the published template contract. If the configured view root has no `account.twig`, `HttpApplicationProvider` gives only the shell the built-in Twig view; configured routes keep their own views. |
| Page selection | [`client/app.tsx`](../../client/app.tsx) defines the React Router catch-all and the single workspace session owner. An HTML miss can show Not Found without changing the original document's `200` status. |

None of the ten account API operations requires a named Permission. The protected `/api/v1/me` and password-change
routes use a fresh `CurrentPrincipalProvider` with the trusted bearer context and the released resolver. They do not
calculate Role authority in Yii or carry a snapshot to another request. Other writes retain their existing origin,
CSRF and operation-specific admission. The safe JSend outer middleware does not print exception details; the inner
account boundary keeps its own bearer challenge, `Allow`, and `Cache-Control: no-store` behavior.

## Atomic Super Admin bootstrap

```mermaid
flowchart TD
    CLI["Yii Console: mailbox and --confirm; retain User ID"] --> Bus["Synchronous command bus"]
    Config["Yii configuration: typed System attribution"] --> CLI
    Bus --> Handler["AccessControl BootstrapSuperAdmin"]
    Handler --> Guard["PostgreSQL writer fence: check installation, User and catalog"]
    Guard --> Commit["Commit both Roles, pending User, marked invitation and permanent receipt"]
    Commit --> Worker["Separate worker: match original User and invitation"]
    Worker -->|Due| Claim["Commit delivery claim"]
    Worker -->|Expired| Expire["Retire work and record audit without sending"]
    Claim --> Mail["Local Mailpit, outside the database transaction"]
    Mail --> Outcome["Commit outcome and audit"]
```

| Responsibility | Source |
| --- | --- |
| Local admission and output | [`BootstrapSuperAdminCommand`](../../src/Adapter/Console/BootstrapSuperAdminCommand.php) takes the mailbox and `--confirm`. [`AccountConsoleProvider`](../../src/Adapter/Container/AccountConsoleProvider.php) supplies the package's typed System attribution. The command prints the original User ID before dispatch. A failed or interrupted result is not evidence of rollback. |
| One writer and permanent closure | `AccountConsoleProvider` supplies the public package handler and account repositories on one writer. The User write verifies the full expected Roles through the same registered Role repository as the handler. [`PolicyTransaction`](../../src/Adapter/Persistence/Account/PolicyTransaction.php) acquires the writer fence inside the outermost transaction. [`SqlBootstrapEvidenceRepository`](../../src/Adapter/Persistence/Account/Repository/SqlBootstrapEvidenceRepository.php) refuses prior evidence, pending attempts and occupied Super Admin authority. |
| Delivery and history | [`SqlActivationGrantRepository`](../../src/Adapter/Persistence/Account/Repository/SqlActivationGrantRepository.php) stores the marker, compares complete grant state, and checks fresh PostgreSQL time under the writer fence for a marked replacement. Its bounded scan joins permanent evidence to the original User and original delivery ID; [`DeliverInvitationsCommand`](../../src/Adapter/Console/DeliverInvitationsCommand.php) rechecks that identity and revision before dispatch. There is no Yii resend/retry entry that could silently retarget the worker to a newer invitation. |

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
