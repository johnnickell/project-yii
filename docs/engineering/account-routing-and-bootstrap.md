# Yii account routing and first-administrator bootstrap

**TASK-00039 implementation**, from base `1ea0304961291b3e089caf647d9b648a37d7b552`. The Work handoff records the exact candidate revision. These views show the changed boundaries, not the entire application. See [account setup](../account-setup.md) for operator steps and the [historical session sequence](account-console-flow.md) for sign-in and recovery at its own revision.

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

| Decision | Source at the named revision |
| --- | --- |
| Web entry and static files | [Nginx](../../etc/docker/nginx/default.conf) serves existing static files. Directories such as `/` do not bypass [the PHP entry point](../../public/index.php); Yii receives the original request path and method. |
| Native matching and terminal fallback | [`RoutingProvider::getDefinitions()`](../../src/Adapter/Container/RoutingProvider.php) declares the routes and matched middleware. [`HttpApplicationProvider::getDefinitions()`](../../src/Adapter/Container/HttpApplicationProvider.php) places the native router before the terminal `ConsoleDocumentAction` handler. |
| Mutations stop before dispatch on refusal | [`AccountApiBoundary::admit()`](../../src/Adapter/Http/Middleware/Account/AccountApiBoundary.php) checks origin. [`AccountMutationInput::prepare()`](../../src/Adapter/Http/Middleware/Account/AccountMutationInput.php) selects the declared form. Cookie mutations verify CSRF before reading the body; [`PasswordChangeAdmission`](../../src/Adapter/Http/Middleware/Account/PasswordChangeAdmission.php) checks live bearer authority and charges the budget before decoding under the writer lock. |
| Shell versus server 404 | [`ConsoleDocumentAction::handle()`](../../src/Adapter/Http/Action/Web/ConsoleDocumentAction.php) selects one fallback response for root, former SPA paths and unknown paths. Eligible documents default to HTML, even with missing or wildcard-only `Accept`. JSend takes precedence only when concrete `application/json` wins by positive quality and then header order. An HTML range with UTF-8 matches the shell; one with a different charset does not. HEAD is bodyless for both responses. [`AccountShellResponder::respond()`](../../src/Adapter/Http/Responder/Web/AccountShellResponder.php) uses the published template contract. If the configured view root has no `account.twig`, `HttpApplicationProvider` gives only the shell the built-in Twig view; configured routes keep their own views. |
| Page selection | [`client/app.tsx`](../../client/app.tsx) defines the React Router catch-all and the single workspace session owner. An HTML miss can show Not Found without changing the original document's `200` status. |

This view omits direct PHP entry-point requests, configured non-SPA routes, denied-response details and individual account service calls. None of the ten account API operations requires a named Permission. Public reads have no body rules; identity reads and password change use live bearer authority, while the other writes rely on their existing origin, CSRF and operation-specific admission.

## First-administrator responsibility split

Solid arrows show static references to types used or constructed. The dashed arrow denotes interface implementation, not a call or a commit.

```mermaid
flowchart TD
    subgraph Adapter["Adapter"]
        Wire["AccountConsoleProvider: compose callbacks and released handlers"]
        CLI["FirstAdministratorCommand: admit operator and confirm identity"]
        Repo["SqlFirstAdministratorReservationStore: map facts and hold PostgreSQL fence"]
    end
    subgraph Application["Application"]
        Bootstrap["FirstAdministratorBootstrap: orchestrate recoverable steps"]
    end
    subgraph Domain["Domain"]
        Recovery["FirstAdministratorRecovery: verify identity and progress"]
        Store["FirstAdministratorReservationStore: typed reservation and evidence"]
    end
    Bus["Fight Common synchronous command bus"]
    Wire -->|Construct| CLI
    Wire -->|Construct and invoke through callback| Bootstrap
    Wire -->|Construct and inject| Repo
    Bootstrap -->|Check evidence| Recovery
    Bootstrap -->|Read and acknowledge reservation| Store
    Recovery -->|Read typed evidence| Store
    Repo -.->|Implements| Store
    Bootstrap -->|Dispatch released invitation or Role command| Bus
```

| Responsibility | Source at the named revision |
| --- | --- |
| Operator admission and assembly | [`FirstAdministratorCommand::execute()`](../../src/Adapter/Console/FirstAdministratorCommand.php) requires the operator's exact confirmation. [`AccountConsoleProvider::bootstrapCommand()`](../../src/Adapter/Container/AccountConsoleProvider.php) supplies the callback, store and two registered package handlers. |
| Ordering | [`FirstAdministratorBootstrap::run()` and `next()`](../../src/Application/AccessControl/Bootstrap/FirstAdministratorBootstrap.php) commit the reservation before dispatch, verify durable evidence before acknowledging progress, and dispatch invitation and Role assignment as separately recoverable writes. |
| Domain policy and adapter storage | [`FirstAdministratorRecovery`](../../src/Domain/AccessControl/Bootstrap/FirstAdministratorRecovery.php) checks typed facts from [`FirstAdministratorReservationStore`](../../src/Domain/AccessControl/Bootstrap/FirstAdministratorReservationStore.php). [`SqlFirstAdministratorReservationStore`](../../src/Adapter/Persistence/Account/Repository/SqlFirstAdministratorReservationStore.php) implements the contract and owns PostgreSQL mapping and locking. |

This dependency view omits the policy preview query, package handler internals and the separate mail delivery worker. It does not demonstrate runtime transaction behavior or lock contention.
