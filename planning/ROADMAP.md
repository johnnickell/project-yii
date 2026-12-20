# Roadmap

## EPIC progress

<!-- planning:epics -->
| Order | ID | Title | Parent | Status | Blocked by | PR |
| --- | --- | --- | --- | --- | --- | --- |
| 1 | [EPIC-00003](epics/00003-EPIC.md) | Adopt Shared Standards and Current Stable Fight Packages | — | done | — | — |
| — | [EPIC-00001](epics/00001-EPIC.md) | Governed Yii Starter Foundation | — | done | — | — |
| — | [EPIC-00002](epics/00002-EPIC.md) | Maintained Yii Package Composition and Quality | — | needs-info | — | — |
| — | [EPIC-00004](epics/00004-EPIC.md) | Production-Ready Yii AccessControl Starter — Human Accounts and Administration | — | ready-for-agent | — | — |
<!-- /planning:epics -->

## Current Execution

<!-- planning:execution -->
| Route | TASK | Title | Status | Unresolved blockers |
| --- | --- | --- | --- | --- |
| Needs Info | [TASK-00048](tasks/00048-TASK.md) | Adopt shared PHP tools and verified Docker retirement in Yii | needs-info | — |
| Needs Info | [TASK-00021](tasks/00021-TASK.md) | View and Revoke Own Sessions | needs-info | — |
| Needs Info | [TASK-00022](tasks/00022-TASK.md) | Schedule Invitation and Reset Delivery | needs-info | — |
| Needs Info | [TASK-00023](tasks/00023-TASK.md) | Browse Roles and Permissions | needs-info | — |
| Needs Info | [TASK-00024](tasks/00024-TASK.md) | Create, Rename, and Remove Custom Roles | needs-info | [TASK-00023](tasks/00023-TASK.md) |
| Needs Info | [TASK-00025](tasks/00025-TASK.md) | Manage Role–Permission Membership | needs-info | [TASK-00023](tasks/00023-TASK.md) |
| Needs Info | [TASK-00026](tasks/00026-TASK.md) | Browse and Inspect Users | needs-info | — |
| Needs Info | [TASK-00051](tasks/00051-TASK.md) | Adopt atomic Super Admin bootstrap through Yii Console | needs-info | — |
| Needs Info | [TASK-00027](tasks/00027-TASK.md) | Issue and Recover Invitations | needs-info | [TASK-00026](tasks/00026-TASK.md) |
| Needs Info | [TASK-00028](tasks/00028-TASK.md) | Disable, Enable, and Restore Users | needs-info | [TASK-00026](tasks/00026-TASK.md) |
| Needs Info | [TASK-00029](tasks/00029-TASK.md) | Assign and Remove a User’s Roles | needs-info | [TASK-00023](tasks/00023-TASK.md), [TASK-00026](tasks/00026-TASK.md) |
| Needs Info | [TASK-00030](tasks/00030-TASK.md) | Inspect and Revoke Another User’s Sessions | needs-info | [TASK-00026](tasks/00026-TASK.md) |
| Needs Info | [TASK-00032](tasks/00032-TASK.md) | Refresh Roles After Committed Changes | needs-info | [TASK-00031](tasks/00031-TASK.md), [TASK-00024](tasks/00024-TASK.md) |
| Needs Info | [TASK-00033](tasks/00033-TASK.md) | Refresh Role–Permission Membership | needs-info | [TASK-00025](tasks/00025-TASK.md), [TASK-00032](tasks/00032-TASK.md) |
| Needs Info | [TASK-00034](tasks/00034-TASK.md) | Refresh Users and Their Role Membership | needs-info | [TASK-00027](tasks/00027-TASK.md), [TASK-00028](tasks/00028-TASK.md), [TASK-00029](tasks/00029-TASK.md), [TASK-00032](tasks/00032-TASK.md) |
| Needs Info | [TASK-00003](tasks/00003-TASK.md) | Prepare Fight Common 2.0 Migration | needs-info | — |
| Needs Info | [TASK-00042](tasks/00042-TASK.md) | Retire the Yii file backlog at hosted activation | needs-info | — |
| Needs Info | [TASK-00046](tasks/00046-TASK.md) | Verify interrupted retirement of an enrolled Yii preview | needs-info | — |
| Needs Info | [TASK-00050](tasks/00050-TASK.md) | Use exact Yii standalone preview and enrolled recovery with v3 ingress | needs-info | [TASK-00048](tasks/00048-TASK.md), [TASK-00046](tasks/00046-TASK.md) |
| Ready Frontier | [TASK-00043](tasks/00043-TASK.md) | Qualify and enable external worktree allocation for Yii | ready-for-agent | — |
<!-- /planning:execution -->

This generated execution route is separate from the authored planning/decomposition handoff below.
[Land closeout](CONVENTIONS.md#publication-closeout) owns exact live subject validation and eligible local
retirement, without a persistent delivery queue or recurring post-merge planning chore. Historical checkpoints
remain evidence, not current merge instructions.

## Planning Frontier

<!-- planning:frontier -->
None.
<!-- /planning:frontier -->

## Route to comprehensive adoption

1. EPIC → TICKET → TASK reconciliation is complete in [TASK-00007](tasks/00007-TASK.md), preserving all local
   planning from current `develop`, historical evidence, and upstream identities without archiving.
2. The maintainer approved comprehensive adoption on 2026-10-24, using the main checkout on feature branches.
   [TASK-00011](tasks/00011-TASK.md) records and verifies the amended plan; it changes no dependency/runtime behavior.
   [EPIC-00003](epics/00003-EPIC.md#progress) owns the accepted three-area scope and current planning handoff.
3. Adopt shared engineering, planning, Pi skill, and delivery conventions with explicit Yii-native/stronger-policy
   exceptions through [TICKET-00005](tickets/00005-TICKET.md) / [TASK-00012](tasks/00012-TASK.md). This is preferred
   first after the planning amendment; no global installation, enrollment, copied skill catalog, or sandbox claim.
4. Install and verify stable Fight Common `^1.4` / AccessControl `^0.8`, targeting the latest verified releases
   1.4.0/0.8.0, and Common's shipped coding standard through [TICKET-00003](tickets/00003-TICKET.md) /
   [TASK-00008](tasks/00008-TASK.md). Registry evidence is not installation or public-workflow proof.
5. Deliver the complete lean local/hosted gate through [TICKET-00004](tickets/00004-TICKET.md) /
   [TASK-00009](tasks/00009-TASK.md): explicit environment preparation, running-container PHP orchestration,
   direct exact Unit-only coverage, retained Yii journeys, and removal of bespoke verification/certification
   machinery and disposable production installation. Coverage guarantees survive; obsolete machinery does not.
   The later legacy gate plan merged in PR #8 is preserved as [TASK-00010](tasks/00010-TASK.md), closed only as a
   duplicate assignment with every requirement mapped to TASK-00008/00009. No gate decision is deferred.
6. Continue the broader [Wayfinder](wayfinder/yii-access-control-application-map.md) only through its own decision
   frontier; these maintenance TASKs do not authorize full runtime, persistence, authentication, or client work.
7. Revisit Common 2.0 only after its contract, deprecation-removal inventory, and migration guide exist.

### Current planning handoff

The maintainer approved standalone [TASK-00014](tasks/00014-TASK.md) on 2026-10-25 to prevent repeated stale
post-merge routing, adapting Fight Common's live checks, explicit reconciliation and generated current summaries.
Its scope/record is accepted; no parent decomposition is needed. The planning baseline was integrated through
PR #17 at `30c02ce69625eecafe8884eda83d4e4715bfd900`. Implementation is complete in the main checkout
on the approved TASK branch. Candidate A is independently accepted and QA-passed. At publication,
[PR #18](https://github.com/johnnickell/project-yii/pull/18) awaited human review/merge; intake reconciliation now
verifies it MERGED and locally integrated at `f8d41eefa2eb3b4cb550ab7bb940248be30b2d38`, with
[exact delivery evidence](tasks/00014-TASK.md#delivery-reconciliation--pr-18). No human merge or routine cleanup
handoff remains. Planning publication is historical, not implementation delivery; this does not reopen EPIC-00003.

The broadened EPIC and all three requirement areas are accepted and decomposed; no further TICKET/TASK split is
pending for this adoption scope. [TASK-00011](tasks/00011-TASK.md#accepted-candidate-and-delivery-closeout) is
independently accepted and QA-passed, integrated through PR #12; PR #13's separate runtime repair is also merged.
TASK-00012 independently accepted candidate A, independently QA-passed, and is integrated through merged
[PR #14](https://github.com/johnnickell/project-yii/pull/14) on the TASK-00008 base; its administrative closeout B
changed delivery metadata only. TASK-00008 is independently accepted and QA-passed at its exact candidate, with
[PR #15](https://github.com/johnnickell/project-yii/pull/15) merged at
`f40543de48705007f17cd8c02ea29c1c2c015a11` and [bounded artifact/contract findings](../docs/stable-package-baseline.md).
TICKET-00003 is done. TASK-00009 independently accepted candidate A
`d810303ebeeea9c1114e77ac2025da3a3138d197` after the
[owner's PHP-contract clarification](tasks/00009-TASK.md#current-work--owner-clarification-applied), resolved
REV-01, and independently QA-passed seven scenarios (visual N/A). Its administrative closeout B records
[PR #16](https://github.com/johnnickell/project-yii/pull/16) and automatic parent completion only; it changes no
implementation behavior. Hosted CI remains optional and unobserved. With all three requirement TICKETs terminal,
EPIC-00003 completes automatically. [Current integration](tasks/00009-TASK.md#current-integration--pr-16) verifies
PR #16 merged into `develop` on 2026-10-25 at `26f8ebb06fd07e9aebeb7fb51a33e32ca32509c8` and is locally
integrated; no human merge handoff remains. No new decomposition or second gate TASK is needed.
The [broader starter map](wayfinder/yii-access-control-application-map.md) has closed all ten decisions. The owner
approved and linked [EPIC-00004](epics/00004-EPIC.md) for the Yii human-account and administration slice.
The owner accepted all four TICKETs and their 18 implementation TASKs. Planning is complete. The verified CLI
foundation now covers PostgreSQL and managed policy in [TASK-00017](tasks/00017-TASK.md), and first-administrator
invitation, recovery and manual local delivery in [TASK-00018](tasks/00018-TASK.md). Independent Review and QA
also verified the first browser account journey in [TASK-00019](tasks/00019-TASK.md) and password change and
recovery in [TASK-00020](tasks/00020-TASK.md). Keep the working account implementations and the first-admin
reservation safeguard until the replacement proves parity on Yii.

### Yii product cutover order

1. Continue independent tooling through its existing gates and [Board](tasks/BOARD.md) order. The private Mercure
   [transport and expiry qualification](tasks/00031-TASK.md#qualification-boundary) is also independent evidence;
   it does not authorize real application publication.
2. After current tooling coordination, [TASK-00051](tasks/00051-TASK.md#dependencies-and-execution) is the first Yii
   product cutover. It stays held for independently qualified Symfony host evidence and the exact supplier candidate.
   The separate [WF-006 released binding hold](wayfinder/tickets/WF-006-principal-and-authorization-mapping.md#released-user-resolver-support-gap)
   still applies to stable protected User authority.
3. Then pair the remaining [account and worker](tickets/00006-TICKET.md#progress),
   [Role and Permission](tickets/00007-TICKET.md#progress), and [User administration](tickets/00008-TICKET.md#progress)
   slices with their matching AccessControl tasks. Resume each only when its owning TASK identifies the exact
   supported contract and qualifying host evidence. [Product realtime journeys](tickets/00009-TICKET.md#progress)
   also require their existing Yii use-case and publication prerequisites; transport proof alone does not unblock them.

## Completed / Released

The governed Yii Starter Foundation is complete. Historical TASK-00002 records verified bounded Yii Fight Common
1.2 candidate composition, production graph, fail-closed deployment credentials, and canonical repair build.
Certification fixed JWT to HS256 and kept Yii Mail/Session unselected while retaining Symfony Mailer.
TASK-00005 established exact coverage and the non-root FPM gate; TASK-00006 recertified the rewritten candidate.
These are historical completion facts, not claims that the current lock already contains stable releases.
TASK-00007 completed reconciliation of the later legacy plan without discarding its work; the fresh canonical
gate passed. Fresh independent review accepted the reconciled head `97bf944` against `6aa5539`; landing records
publication separately from human approval or merge. At that historical checkpoint, stable adoption in TASK-00008
and the consolidated gate in TASK-00009 were unimplemented. The approved 2026-10-24 amendment adds shared-convention
implementation in TASK-00012 and raises the target stable versions without rewriting those historical completion
facts; the current handoff above records subsequent progress.
TASK-00010's duplicate closeout is not implementation evidence.
