# Yii AccessControl Starter Application

**Label:** `wayfinder:map`
**Status:** Active

> This map is an **index, not a store**. Each material decision lives in exactly one linked ticket under
> `tickets/`; this map only summarizes the linked decision frontier and its blocking relationships.

## Destination

Produce an implementation-ready planning handoff for a production-ready Yii AccessControl starter. The first
slice is human accounts and administration, including private realtime updates from committed domain events;
local development is a verification environment, not a product limit.
The starter composes the released public contracts of Fight Common and Fight AccessControl. The planned product includes PostgreSQL,
Redis, Nginx, PHP-FPM, PHP-CLI workers, Cron scheduling, Mercure private SSE, development-only Mailpit,
a versioned JSON API, and a React administration console with a Yii-owned host under `client/` that consumes
the published React Foundation package. An explicit client command generates `public/dist/` separately from
`./bin/build`, routine CI and tests.

The API uses Yii-native routing, invokable Actions, dependency injection, PSR-15 middleware, and project-owned
Responders. Symfony remains the HTTP wire-contract reference for paths, methods, operation IDs, payload schemas,
errors, and authentication behavior. Yii publishes the agreed full payloads for allowlisted realtime events and
generates its own complete OpenAPI document. Framework boot, composition, persistence adapters, console commands, and presentation
remain project-owned.

**Done** = every linked decision ticket is closed; every released consumer-relevant package capability is
classified as HTTP, CLI, worker, or composition-only; cross-repository dependencies are resolved or explicitly
excluded; and [WF-010](tickets/WF-010-implementation-handoff-acceptance-contract.md) links the resulting EPIC,
requirement TICKETs, vertical implementation TASKs, acceptance journeys, documentation requirements, and dependency order.

## Notes

- This is planning-only charting. It does not authorize runtime, API, persistence, worker, or frontend changes.
- The 2026-10-24 approved package baseline is stable `fight-common` `^1.4` and `fight-access-control` `^0.8`,
  targeting the latest verified releases 1.4.0/0.8.0. [Release evidence and prior baseline history](../tickets/00003-TICKET.md#progress)
  distinguish registry metadata from installation. Development branches or aliases cannot satisfy the package
  audit. [TASK-00008](../tasks/00008-TASK.md) now records independently accepted installed 1.4.0/0.8.0 archives and
  bounded [contract/behavior evidence](../../docs/stable-package-baseline.md), with
  [PR #15](https://github.com/johnnickell/project-yii/pull/15) integrated per the TASK handoff.
  [WF-001's released-contract audit](research/wf-001-released-package-contract-audit.md) now completes the static
  public capability inventory with explicit dispositions and consumer-proof limits. Neither bounded adoption nor
  that research completes this map or authorizes product implementation. Shared-convention adoption in TASK-00012
  did not satisfy the package gate.
- Fight AccessControl 0.8.0 owns scan-only reusable component schemas under `openapi/` (verified by WF-001),
  loaded explicitly through `openapi/bootstrap.php`. Yii owns one complete
  OpenAPI 3.1 document, generated in one pass from those installed resources and Yii-owned Actions, DTOs, routes,
  security declarations, and project-specific components.
- `Domain <- Application <- Adapter` remains the dependency direction. Fight packages are public Composer
  dependencies; their source and internal coordinators are not copied into the starter.
- Authoritative domain commands execute synchronously. Workers are reserved for post-commit mail and realtime
  publication, retries, and scheduled expiry work.
- Yii's official action and routing contracts are navigation evidence for the project-owned HTTP adapter:
  [Yii Actions](https://yiisoft.github.io/docs/guide/structure/action.html) and
  [Yii Routing](https://yiisoft.github.io/docs/guide/runtime/routing.html).
- [WF-002](tickets/WF-002-local-development-runtime-contract.md) settles the project-owned local stack behind
  Fight Agent OS-owned shared HTTPS ingress. It keeps `bin/up` a thin Compose wrapper and setup, migrations,
  and application/browser verification explicit. Per-worktree execution isolation belongs upstream, not Yii.
  This is accepted planning, not an installed ingress dependency or a production deployment design.

## Decisions so far

1. **[Released Package Contract Audit](tickets/WF-001-released-package-contract-audit.md) is closed.** Its [source-linked census and workflow classifications](research/wf-001-released-package-contract-audit.md) account for the exact installed releases, including internal/unsupported boundaries and downstream consumer obligations; this is not implementation or consumer qualification.
2. **[Local Development Runtime Contract](tickets/WF-002-local-development-runtime-contract.md) is closed.** The confirmed resolution defines project service/storage/health boundaries and acceptance journeys, shared upstream ingress, thin Compose wrappers, explicit setup, and upstream ownership of isolated execution.
3. **[Yii ADR and Shared OpenAPI Contract](tickets/WF-003-yii-adr-and-shared-openapi-contract.md) is closed.** The map owner accepted Yii's native HTTP design and private export, supported by the two-operation proof.
4. **[Yii DB Persistence and Administrator Bootstrap](tickets/WF-004-yii-db-persistence-and-administrator-bootstrap.md) is closed.** The map owner accepted the PostgreSQL persistence, reconciliation, and invitation-led CLI bootstrap boundaries and carried forward implementation checks.
5. **[Authentication and Account Security](tickets/WF-005-authentication-and-account-security.md) is closed.** The owner accepted the first-slice authentication design, published client refresh behavior and Yii admission order. Runtime verification carries forward.
6. **[Principal and Authorization Mapping](tickets/WF-006-principal-and-authorization-mapping.md) is closed.** The existing User binding and first-slice authorization design are approved for development. Stable adoption still waits for published and verified AccessControl v1.0.0.
7. **[Messenger, Scheduling, and Mercure Contract](tickets/WF-007-messenger-scheduling-and-mercure-contract.md) is closed.** Full event payloads, private subscription, and credential recovery are agreed. Yii sets general Messenger details during implementation and qualifies its own runtime.
8. **[Complete HTTP Operation Matrix](tickets/WF-008-complete-http-operation-matrix.md) is closed.** The owner accepted the 36-operation first-slice account API and the explicit non-HTTP dispositions.
9. **[Published React Foundation Adoption and Full API Console](tickets/WF-009-symfony-client-adoption-and-full-api-console.md) is closed.** The owner accepted the published package, Yii-owned host and session, screen coverage, and build-only assets.
10. **[Implementation Handoff Acceptance Contract](tickets/WF-010-implementation-handoff-acceptance-contract.md) is closed.** The owner approved the handoff to one Yii-local EPIC.

## Tickets

| Ticket | Type | Mode | Status | Depends On | Gate |
|---|---|---|---|---|---|
| [WF-001 — Released Package Contract Audit](tickets/WF-001-released-package-contract-audit.md) | Research | AFK | **Closed** | — | Verified installed stable Common ^1.4 / AccessControl ^0.8 contracts |
| [WF-002 — Local Development Runtime Contract](tickets/WF-002-local-development-runtime-contract.md) | Grilling | HITL | **Closed** | — | — |
| [WF-003 — Yii ADR and Shared OpenAPI Contract](tickets/WF-003-yii-adr-and-shared-openapi-contract.md) | Prototype | HITL | **Closed** | WF-001, WF-002 | First-slice proofs accepted |
| [WF-004 — Yii DB Persistence and Administrator Bootstrap](tickets/WF-004-yii-db-persistence-and-administrator-bootstrap.md) | Prototype | HITL | **Closed** | WF-001, WF-002, WF-003 | Persistence boundaries and scratch proofs accepted |
| [WF-005 — Authentication and Account Security](tickets/WF-005-authentication-and-account-security.md) | Grilling | HITL | **Closed** | WF-003, WF-004 | First-slice design accepted |
| [WF-006 — Principal and Authorization Mapping](tickets/WF-006-principal-and-authorization-mapping.md) | Grilling | HITL | **Closed** | WF-001, WF-003, WF-004, WF-005 | Planning accepted; stable adoption held for AccessControl v1.0.0 |
| [WF-007 — Messenger, Scheduling, and Mercure Contract](tickets/WF-007-messenger-scheduling-and-mercure-contract.md) | Prototype | HITL | **Closed** | WF-002 through WF-006 | Planning accepted; Yii runtime verification carries forward |
| [WF-008 — Complete HTTP Operation Matrix](tickets/WF-008-complete-http-operation-matrix.md) | Grilling | HITL | **Closed** | WF-001, WF-003, WF-005 through WF-007 | 36 operations and non-HTTP scope accepted |
| [WF-009 — Published React Foundation Adoption and Full API Console](tickets/WF-009-symfony-client-adoption-and-full-api-console.md) | Grilling | HITL | **Closed** | WF-003, WF-005, WF-007, WF-008 | Host, coverage and build-only assets accepted |
| [WF-010 — Implementation Handoff Acceptance Contract](tickets/WF-010-implementation-handoff-acceptance-contract.md) | Grilling | HITL | **Closed** | WF-001 through WF-009 | [EPIC-00004](../epics/00004-EPIC.md) approved and written |

## Blocking relationships

```text
verified installed stable contracts ──→ WF-001
WF-001 + WF-002 (closed) ──→ WF-003
WF-001 + WF-002 + WF-003 ──→ WF-004
WF-003 + WF-004 ──→ WF-005
WF-001 + WF-003 + WF-004 + WF-005 ──→ WF-006
Symfony wire/auth decisions ──→ WF-003/WF-005
WF-002 + WF-003 + WF-004 + WF-005 + WF-006 ──→ WF-007
WF-001 + WF-003 + WF-005 + WF-006 + WF-007 ──→ WF-008
WF-003 + WF-005 + WF-007 + WF-008 ──→ WF-009
WF-001 through WF-009 ──→ WF-010 ──→ EPIC + TICKETs + vertical implementation TASKs
```

## Frontier

WF-001 through WF-010 are Closed. The owner approved the [WF-010 handoff](tickets/WF-010-implementation-handoff-acceptance-contract.md)
to [EPIC-00004 — Production-Ready Yii AccessControl Starter — Human Accounts and Administration](../epics/00004-EPIC.md).
There are no remaining EPIC destinations. The next planning phase is TICKET decomposition for EPIC-00004.
The map remains active while its TICKET/TASK handoff is unfinished. Yii API, realtime, and browser verification carry forward to implementation. WF-006's stable adoption
still requires published and verified AccessControl v1.0.0. No implementation is authorized.

## Not yet specified (fog)

- Implementation must select exact compatible pinned image/tool versions, service/environment names, and
  health probes within WF-002's accepted boundaries; these are not unresolved runtime-policy decisions.
- Upstream shared-ingress availability/enrollment must be verified before browser acceptance. Automatic
  per-worktree stacks and execution isolation remain upstream responsibilities.
- Set Redis persistence and general Messenger transport details during Yii implementation under WF-007's accepted
  boundaries. Restricted development-UI access follows the owning HTTP/security decisions. A live-reload service is
  a future opt-in extension, not initial scope.
- WF-001's [audit](research/wf-001-released-package-contract-audit.md) settles installed stable surface accounting,
  not real persistence/crypto/provider qualification. WF-006's provisional User wiring is approved, but its
  explicitly public release binding and protected Permission fix still need published v1.0.0 verification.
- Evidence needed to establish production readiness beyond local contract and journey checks, without putting
  production mail or deployment in the first slice. WF-010 owns the handoff after decisions close, including the
  final EPIC/TICKET split and implementation-TASK granularity.

## Out of scope

- Any implementation while this map is active, including Docker/Compose files, API Actions, database adapters,
  migrations, middleware, workers, event publication, Twig shells, React code, or compiled assets.
- Production mail and deployment in the initial human-account slice. Hosting, infrastructure provisioning,
  secret distribution, backup, restore, monitoring, and scaling are not authorized by this map. A production-readiness
  claim requires agreed evidence beyond the local checks.
- Yii-owned shared proxy provisioning, automatic per-worktree stacks, execution sandboxing, and preview
  environments; Fight Agent OS owns the applicable upstream infrastructure/execution contracts.
- Self-registration or a public administrator-bootstrap endpoint.
- Releases, tags, Packagist publication, template enablement, and `create-project` distribution.
- Copying Fight package source or consuming unpublished/internal coordinators.
- Copying or forking the Symfony client or the published React Foundation package; matching Symfony's internal routing.
- Decorative UI for intentionally CLI-only or composition-only capabilities; those require documentation.
