# Implementation Handoff Acceptance Contract

**Labels:** `wayfinder:grilling`, `planning`
**Mode:** HITL
**Status:** Closed
**Gate:** Approved Yii-local handoff written as EPIC-00004
**Map:** [Yii AccessControl Starter Application](../yii-access-control-application-map.md)
**Depends on:** WF-001, WF-002, WF-003, WF-004, WF-005, WF-006, WF-007, WF-008, WF-009

## Question

What should the Yii-local EPIC deliver, and what evidence will show it meets the accepted starter scope?

## Approved EPIC handoff

**Destination:** [EPIC-00004 — Production-Ready Yii AccessControl Starter — Human Accounts and Administration](../../epics/00004-EPIC.md).

One Yii-local EPIC covers the accepted first slice: invitation-led human accounts, administration through the
36-operation API and Yii console, and private realtime refresh from committed account events. "Production-ready"
means the delivered application has explicit configuration, migrations, safe authorization and error handling, and
operable recovery, with evidence against those contracts. Local HTTPS and Mailpit are verification environments,
not product limits or proof of a production deployment. Do not include Agent/HMAC, public registration, existing
account email change, production mail, deployment, distribution or releases. Correcting a pending invitation remains
in scope. Symfony's accepted behavior and wire contract are references; no new Symfony implementation is required.

## Acceptance to carry into the EPIC

| Capability | Required implementation evidence |
| --- | --- |
| Setup and first administrator ([WF-002](WF-002-local-development-runtime-contract.md), [WF-004](WF-004-yii-db-persistence-and-administrator-bootstrap.md)) | Explicit setup and migrations on PostgreSQL, invitation-led CLI bootstrap, local captured activation, and safe restart/teardown. Business writes and required audit commit together within each transaction; a failed transaction rolls back, and interrupted multi-step bootstrap remains recoverable. |
| Human account security ([WF-005](WF-005-authentication-and-account-security.md), [WF-006](WF-006-principal-and-authorization-mapping.md)) | Sign-in, refresh/conflict, expiry, revocation and password recovery meet the agreed cookie and bearer rules. Protected routes and write-time rules check live authority, exact target, and required permissions. Keep restricted audit and credentials out of public errors and views. |
| Account and admin API ([WF-001](WF-001-released-package-contract-audit.md), [WF-003](WF-003-yii-adr-and-shared-openapi-contract.md), [WF-008](WF-008-complete-http-operation-matrix.md)) | Map all 36 operations to Yii bindings and check the private one-pass OpenAPI export against the accepted wire snapshot. Exercise representative account and administrative flows with real persistence, including visible success, denial and stale revision handling. Keep non-HTTP workflows off the API. No generated spec in Git or Swagger UI unless separately approved. |
| Background work and private realtime ([WF-007](WF-007-messenger-scheduling-and-mercure-contract.md)) | Cron scans committed credential work once per minute without overlap and picks up eligible work after restart. The configured Yii HTTPS edge prevents unauthorized topic delivery and ends open streams by token expiry. A committed change sends its allowlisted private event and triggers an authorized refetch; a rolled-back change sends nothing. No new outbox. |
| Yii console ([WF-009](WF-009-symfony-client-adoption-and-full-api-console.md)) | Use the pinned public npm package, one session owner, bounded HTML fallback and native in-app routing. Cover approved workflows and verify copied URLs, reload, Back/Forward and table state in a real browser. Preserve disabled search. Generate `public/dist/` separately with the explicit client command, not in `./bin/build`, routine CI or tests. Browser acceptance uses prepared assets. |

Use available evidence without repeating proofs. Each future TASK names the contract and risk it changes, and
uses the smallest relevant unit, integration or functional check. Use repo commands and inspection for tooling
and generated outputs. Preserve the canonical `./bin/build` gate and independent review and QA where required.
Document explicit setup and recovery (`.env.example`, migrations, bootstrap, worker/Cron and frontend commands),
API and authorization boundaries, relevant source references, and non-HTTP exclusions. Keep local verification,
production-readiness assessment and any later release/deployment authorization separate.

## Planning order and remaining dependency

- The owner approved EPIC-00004 and it is linked from the map. Next split its requirements into the smallest
  coherent TICKET set, then split accepted TICKETs into independently verifiable vertical TASKs. Do not
  create layer-only work or assign every operation a TASK merely to mirror the matrix. Keep approved prerequisites
  explicit and sequence each workflow only behind what it uses.
- [WF-006](WF-006-principal-and-authorization-mapping.md) still requires published and verified AccessControl
  v1.0.0 for stable authority adoption. Record that hold on affected work only; it does not block this handoff
  or other approved development. Do not substitute unpublished dependencies or add a Symfony dependency.
- Future TICKETs and TASKs trace their scope and verification to the relevant closed decisions above. Keep the map
  linked to the approved EPIC and remaining planning phase; do not mark its handoff complete simply because this
  decision closes.

## Resolution boundary

This ticket creates implementation planning only. It does not implement code, start services, archive the Wayfinder,
commit or publish changes, create releases, enable templates, distribute via `create-project`, or claim production
readiness. Archive remains a separate explicit operation after all closure rules are satisfied.
