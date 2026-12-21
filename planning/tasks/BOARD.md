# TASK Board

## Routing index

Validate with offline read-only `./bin/planning-check`, then read generated Current Execution and current human
decisions below; otherwise the first ready TASK. Historical publication checkpoints do not create current merge
actions or recurring post-merge planning work; uncertainty needs its exact owner/input.
Use [lightweight routing](../CONVENTIONS.md#lightweight-work-routing) for validation and evidence limits.
[Wayfinder status and frontiers](../wayfinder/README.md) answer the decision-routing question.
Use the [Roadmap](../ROADMAP.md) and current handoffs for planning phases; do not infer full decomposition from closed maps.
Read the referenced current section, not the full historical record. Missing handoff/phase needs owner input.

TASK files own status, blockers, and `order`; generated sections below project execution priority.

## "What's Next?" Contract

Return the human decision under **Now** and the active TASK. If none is active, return the first executable TASK
under **Ready Frontier**. Do not start a second TASK just because its ID is lower. State when no work is executable.

## Current Execution

<!-- planning:next -->
| Route | TASK | Title | Status | Unresolved blockers |
| --- | --- | --- | --- | --- |
| Needs Info | [TASK-00048](00048-TASK.md) | Adopt shared PHP tools and verified Docker retirement in Yii | needs-info | — |
| Needs Info | [TASK-00046](00046-TASK.md) | Verify interrupted retirement of an enrolled Yii preview | needs-info | — |
| Needs Info | [TASK-00050](00050-TASK.md) | Use exact Yii standalone preview and enrolled recovery with v3 ingress | needs-info | [TASK-00048](00048-TASK.md), [TASK-00046](00046-TASK.md) |
| Needs Info | [TASK-00051](00051-TASK.md) | Adopt atomic Super Admin bootstrap through Yii Console | needs-info | — |
| Needs Info | [TASK-00021](00021-TASK.md) | View and Revoke Own Sessions | needs-info | — |
| Needs Info | [TASK-00022](00022-TASK.md) | Schedule Invitation and Reset Delivery | needs-info | — |
| Needs Info | [TASK-00023](00023-TASK.md) | Browse Roles and Permissions | needs-info | — |
| Needs Info | [TASK-00024](00024-TASK.md) | Create, Rename, and Remove Custom Roles | needs-info | [TASK-00023](00023-TASK.md) |
| Needs Info | [TASK-00025](00025-TASK.md) | Manage Role–Permission Membership | needs-info | [TASK-00023](00023-TASK.md) |
| Needs Info | [TASK-00026](00026-TASK.md) | Browse and Inspect Users | needs-info | — |
| Needs Info | [TASK-00027](00027-TASK.md) | Issue and Recover Invitations | needs-info | [TASK-00026](00026-TASK.md) |
| Needs Info | [TASK-00028](00028-TASK.md) | Disable, Enable, and Restore Users | needs-info | [TASK-00026](00026-TASK.md) |
| Needs Info | [TASK-00029](00029-TASK.md) | Assign and Remove a User’s Roles | needs-info | [TASK-00023](00023-TASK.md), [TASK-00026](00026-TASK.md) |
| Needs Info | [TASK-00030](00030-TASK.md) | Inspect and Revoke Another User’s Sessions | needs-info | [TASK-00026](00026-TASK.md) |
| Needs Info | [TASK-00032](00032-TASK.md) | Refresh Roles After Committed Changes | needs-info | [TASK-00031](00031-TASK.md), [TASK-00024](00024-TASK.md) |
| Needs Info | [TASK-00033](00033-TASK.md) | Refresh Role–Permission Membership | needs-info | [TASK-00025](00025-TASK.md), [TASK-00032](00032-TASK.md) |
| Needs Info | [TASK-00034](00034-TASK.md) | Refresh Users and Their Role Membership | needs-info | [TASK-00027](00027-TASK.md), [TASK-00028](00028-TASK.md), [TASK-00029](00029-TASK.md), [TASK-00032](00032-TASK.md) |
| Needs Info | [TASK-00042](00042-TASK.md) | Retire the Yii file backlog at hosted activation | needs-info | — |
| Ready Frontier | [TASK-00043](00043-TASK.md) | Qualify and enable external worktree allocation for Yii | ready-for-agent | — |
<!-- /planning:next -->

## Now

[Publication closeout](../CONVENTIONS.md#publication-closeout) retires the former delivery-marker/queue and
recurring reconciliation duties described in the historical checkpoint below. Land closes accepted TASK/current
docs, validates its exact live subject and retires eligible owned local resources during delivery. Human merge
stays separate; historical acceptance/publication evidence remains, without a recurring post-merge planning chore.

On 2026-10-25 the maintainer approved [TASK-00014 — Keep Yii Post-Merge Routing and Delivery Handoffs Current](00014-TASK.md)
as a standalone bug, using the main checkout. Port Fight Common's bounded live delivery checking, explicit
idempotent intake reconciliation and generated current summaries with Yii-native validation guarantees. PR #16 is
already merged and locally integrated; no human merge or routine cleanup handoff remains for TASK-00009.
The planning baseline was integrated through PR #17 at `30c02ce69625eecafe8884eda83d4e4715bfd900`.
TASK-00014 candidate A is independently accepted and QA-passed. At its publication checkpoint,
[PR #18](https://github.com/johnnickell/project-yii/pull/18) awaited human review/merge; intake reconciliation now verifies it
MERGED on 2026-10-25 at `f8d41eefa2eb3b4cb550ab7bb940248be30b2d38`, integrated in this checkout, with
[exact delivery evidence](00014-TASK.md#delivery-reconciliation--pr-18). No merge or routine cleanup handoff remains.
The earlier planning-publication instruction is historical, not an implementation delivery handoff.
Preserve its historical PR #16 reconciliation evidence, not the retired marker/manual-maintenance duties. WF-001's research closeout below is separate.

On 2026-10-24 the maintainer approved the urgent standalone runtime security repair in
[TASK-00013](00013-TASK.md), with an isolated worktree and no package-adoption prerequisite. Independent review
accepted candidate A and independent behavioral QA passed; [PR #13](https://github.com/johnnickell/project-yii/pull/13)
is now merged into `develop` at `7edee4a707e904e75789f98baba2cf067bc83f0b`. The maintainer's earlier
authorization to merge `develop` into that feature branch using the main checkout remains historical;
runtime repair does not authorize the broader gate redesign or deployment.

On 2026-10-24 the maintainer approved comprehensive shared-standard/skill/workflow adoption, retaining Yii-native
integration and stronger local guarantees, and latest stable Common 1.4.0 / AccessControl 0.8.0 (`^1.4` / `^0.8`).
Use the main checkout on separate feature branches. [TASK-00011](00011-TASK.md) records this independently
accepted and QA-passed planning amendment, now integrated into `develop` through
[PR #12](https://github.com/johnnickell/project-yii/pull/12). Preferred implementation order remains
[TASK-00012](00012-TASK.md) (shared conventions and target bindings), [TASK-00008](00008-TASK.md) (packages/PHPCS), then
[TASK-00009](00009-TASK.md) (running-container gate). Existing package/gate assignments are not duplicated.
[TASK-00010](00010-TASK.md) retains the legacy source/mapping, closed only as a duplicate assignment.
[TASK-00012](00012-TASK.md#completion-notes) independently accepted candidate A, independently QA-passed, and
is integrated through merged [PR #14](https://github.com/johnnickell/project-yii/pull/14) on the TASK-00008 base;
administrative closeout B changed delivery metadata only. TASK-00008 is independently accepted and QA-passed at
its exact candidate; [PR #15](https://github.com/johnnickell/project-yii/pull/15) is merged at
`f40543de48705007f17cd8c02ea29c1c2c015a11`. TASK-00009 independently accepted candidate A `d810303ebeeea9c1114e77ac2025da3a3138d197` after the
[owner's clarification](00009-TASK.md#current-work--owner-clarification-applied), resolved REV-01, and independent
QA passed all seven scenarios (visual N/A). Its administrative closeout B records factual completion and
[PR #16](https://github.com/johnnickell/project-yii/pull/16) only; no requirement, instruction or behavior changed.
Hosted CI is optional and unobserved. [Current integration](00009-TASK.md#current-integration--pr-16) verifies
PR #16 merged into `develop` on 2026-10-25 at `26f8ebb06fd07e9aebeb7fb51a33e32ca32509c8`, already integrated
in this checkout. No human merge handoff remains for TASK-00009; this does not authorize release or deployment.
No additional general adoption decision or decomposition is pending for [EPIC-00003](../epics/00003-EPIC.md#progress).
Concrete conflicts or releases outside the approved envelope still need scoped owner decisions. [TASK-00003](00003-TASK.md)
completed paired qualification; [TASK-00051](00051-TASK.md) remains on hold for its separate adoption prerequisites.

## Wayfinder Review

[Yii AccessControl Starter Application](../wayfinder/yii-access-control-application-map.md) remains active. The
maintainer confirmed and closed [WF-002 — Local Development Runtime Contract](../wayfinder/tickets/WF-002-local-development-runtime-contract.md).
[WF-001 — Released Package Contract Audit](../wayfinder/tickets/WF-001-released-package-contract-audit.md) is now
Closed with the [complete source/workflow audit](../wayfinder/research/wf-001-released-package-contract-audit.md):
1,124 unique declarations, 4,817 direct public members and 125 schema components have explicit dispositions.
This is research, not implementation or consumer qualification.
The map owner accepted and closed [WF-003 — Yii ADR and Shared OpenAPI Contract](../wayfinder/tickets/WF-003-yii-adr-and-shared-openapi-contract.md).
The map owner accepted and closed [WF-004 — Yii DB Persistence and Administrator Bootstrap](../wayfinder/tickets/WF-004-yii-db-persistence-and-administrator-bootstrap.md).
The map owner accepted and closed [WF-005 — Authentication and Account Security](../wayfinder/tickets/WF-005-authentication-and-account-security.md).
The map owner closed [WF-006 — Principal and Authorization Mapping](../wayfinder/tickets/WF-006-principal-and-authorization-mapping.md)
for planning; stable dependency adoption still waits for published and verified AccessControl v1.0.0.
The map owner closed [WF-007 — Messenger, Scheduling, and Mercure Contract](../wayfinder/tickets/WF-007-messenger-scheduling-and-mercure-contract.md).
General Messenger settings and Yii runtime verification carry forward to implementation.
The map owner closed [WF-008 — Complete HTTP Operation Matrix](../wayfinder/tickets/WF-008-complete-http-operation-matrix.md),
accepting the first slice's 36 HTTP operations and non-HTTP scope.
The map owner closed [WF-009 — Published React Foundation Adoption and Full API Console](../wayfinder/tickets/WF-009-symfony-client-adoption-and-full-api-console.md),
accepting the Yii host, screen coverage and build-only assets.
The map owner closed [WF-010 — Implementation Handoff Acceptance Contract](../wayfinder/tickets/WF-010-implementation-handoff-acceptance-contract.md)
and approved [EPIC-00004 — Production-Ready Yii AccessControl Starter — Human Accounts and Administration](../epics/00004-EPIC.md).
All four TICKETs and their 18 TASKs are accepted. The map is closed for planning; use Current Execution for
work routing.

## Active Work

<!-- planning:active -->
None.
<!-- /planning:active -->

## Ready Frontier

<!-- planning:ready -->
| Order | ID | Title | Parent | Status | Blocked by | PR |
| --- | --- | --- | --- | --- | --- | --- |
| 2 | [TASK-00043](00043-TASK.md) | Qualify and enable external worktree allocation for Yii | — | ready-for-agent | [TASK-00040](00040-TASK.md) | — |
| 21 | [TASK-00031](00031-TASK.md) | Qualify Private Realtime Subscriptions | [TICKET-00009 — Refresh Authorized Views in Realtime](../tickets/00009-TICKET.md) | ready-for-agent | [TASK-00019](00019-TASK.md) | — |
| — | [TASK-00044](00044-TASK.md) | Reconcile historical Yii run evidence | — | ready-for-agent | [TASK-00041](00041-TASK.md) | — |
| — | [TASK-00052](00052-TASK.md) | Shorten Yii agent intake and verification guidance | — | ready-for-agent | — | — |
| — | [TASK-00053](00053-TASK.md) | Remove stale Yii runtime guidance and deduplicate lifecycle instructions | — | ready-for-agent | — | — |
| — | [TASK-00054](00054-TASK.md) | Clarify current Yii planning navigation and simplify templates | — | ready-for-agent | — | — |
| — | [TASK-00055](00055-TASK.md) | Separate Yii architecture, account procedures, and planned adoption | — | ready-for-agent | — | — |
<!-- /planning:ready -->

## Waiting

<!-- planning:waiting -->
None.
<!-- /planning:waiting -->

## Needs Info

<!-- planning:needs-info -->
| Order | ID | Title | Parent | Status | Blocked by | PR |
| --- | --- | --- | --- | --- | --- | --- |
| 1 | [TASK-00048](00048-TASK.md) | Adopt shared PHP tools and verified Docker retirement in Yii | — | needs-info | — | — |
| 3 | [TASK-00046](00046-TASK.md) | Verify interrupted retirement of an enrolled Yii preview | — | needs-info | [TASK-00041](00041-TASK.md) | — |
| 4 | [TASK-00050](00050-TASK.md) | Use exact Yii standalone preview and enrolled recovery with v3 ingress | — | needs-info | [TASK-00048](00048-TASK.md), [TASK-00046](00046-TASK.md) | — |
| 10 | [TASK-00051](00051-TASK.md) | Adopt atomic Super Admin bootstrap through Yii Console | [TICKET-00006 — Bootstrap and Secure Human Accounts](../tickets/00006-TICKET.md) | needs-info | [TASK-00003](00003-TASK.md) | — |
| 11 | [TASK-00021](00021-TASK.md) | View and Revoke Own Sessions | [TICKET-00006 — Bootstrap and Secure Human Accounts](../tickets/00006-TICKET.md) | needs-info | [TASK-00019](00019-TASK.md) | — |
| 12 | [TASK-00022](00022-TASK.md) | Schedule Invitation and Reset Delivery | [TICKET-00006 — Bootstrap and Secure Human Accounts](../tickets/00006-TICKET.md) | needs-info | [TASK-00018](00018-TASK.md), [TASK-00020](00020-TASK.md) | — |
| 13 | [TASK-00023](00023-TASK.md) | Browse Roles and Permissions | [TICKET-00007 — Manage Roles and Permissions](../tickets/00007-TICKET.md) | needs-info | [TASK-00019](00019-TASK.md) | — |
| 14 | [TASK-00024](00024-TASK.md) | Create, Rename, and Remove Custom Roles | [TICKET-00007 — Manage Roles and Permissions](../tickets/00007-TICKET.md) | needs-info | [TASK-00023](00023-TASK.md) | — |
| 15 | [TASK-00025](00025-TASK.md) | Manage Role–Permission Membership | [TICKET-00007 — Manage Roles and Permissions](../tickets/00007-TICKET.md) | needs-info | [TASK-00023](00023-TASK.md) | — |
| 16 | [TASK-00026](00026-TASK.md) | Browse and Inspect Users | [TICKET-00008 — Administer Users and Invitations](../tickets/00008-TICKET.md) | needs-info | [TASK-00019](00019-TASK.md) | — |
| 17 | [TASK-00027](00027-TASK.md) | Issue and Recover Invitations | [TICKET-00008 — Administer Users and Invitations](../tickets/00008-TICKET.md) | needs-info | [TASK-00026](00026-TASK.md) | — |
| 18 | [TASK-00028](00028-TASK.md) | Disable, Enable, and Restore Users | [TICKET-00008 — Administer Users and Invitations](../tickets/00008-TICKET.md) | needs-info | [TASK-00026](00026-TASK.md) | — |
| 19 | [TASK-00029](00029-TASK.md) | Assign and Remove a User’s Roles | [TICKET-00008 — Administer Users and Invitations](../tickets/00008-TICKET.md) | needs-info | [TASK-00023](00023-TASK.md), [TASK-00026](00026-TASK.md) | — |
| 20 | [TASK-00030](00030-TASK.md) | Inspect and Revoke Another User’s Sessions | [TICKET-00008 — Administer Users and Invitations](../tickets/00008-TICKET.md) | needs-info | [TASK-00026](00026-TASK.md) | — |
| 22 | [TASK-00032](00032-TASK.md) | Refresh Roles After Committed Changes | [TICKET-00009 — Refresh Authorized Views in Realtime](../tickets/00009-TICKET.md) | needs-info | [TASK-00031](00031-TASK.md), [TASK-00024](00024-TASK.md) | — |
| 23 | [TASK-00033](00033-TASK.md) | Refresh Role–Permission Membership | [TICKET-00009 — Refresh Authorized Views in Realtime](../tickets/00009-TICKET.md) | needs-info | [TASK-00025](00025-TASK.md), [TASK-00032](00032-TASK.md) | — |
| 24 | [TASK-00034](00034-TASK.md) | Refresh Users and Their Role Membership | [TICKET-00009 — Refresh Authorized Views in Realtime](../tickets/00009-TICKET.md) | needs-info | [TASK-00027](00027-TASK.md), [TASK-00028](00028-TASK.md), [TASK-00029](00029-TASK.md), [TASK-00032](00032-TASK.md) | — |
| — | [TASK-00042](00042-TASK.md) | Retire the Yii file backlog at hosted activation | — | needs-info | [TASK-00040](00040-TASK.md) | — |
<!-- /planning:needs-info -->

## Human Action

<!-- planning:human -->
None.
<!-- /planning:human -->

## Needs Triage

<!-- planning:triage -->
| Order | ID | Title | Parent | Status | Blocked by | PR |
| --- | --- | --- | --- | --- | --- | --- |
| — | [TASK-00015](00015-TASK.md) | Configure Yii persistence and delivery independently of the runtime name | — | needs-triage | — | — |
<!-- /planning:triage -->

## Recently Closed

<!-- planning:closed -->
| Order | ID | Title | Parent | Status | Blocked by | PR |
| --- | --- | --- | --- | --- | --- | --- |
| 1 | [TASK-00007](00007-TASK.md) | Migrate Local Planning to EPIC, TICKET, and TASK | — | done | — | https://github.com/johnnickell/project-yii/pull/9 |
| 1 | [TASK-00011](00011-TASK.md) | Record the Comprehensive Yii Adoption Plan | — | done | — | https://github.com/johnnickell/project-yii/pull/12 |
| 1 | [TASK-00013](00013-TASK.md) | Refresh and Enforce Patched Yii Container Runtimes | — | done | — | https://github.com/johnnickell/project-yii/pull/13 |
| 1 | [TASK-00014](00014-TASK.md) | Keep Yii Post-Merge Routing and Delivery Handoffs Current | — | done | — | https://github.com/johnnickell/project-yii/pull/18 |
| 1 | [TASK-00017](00017-TASK.md) | Prepare Yii and Apply Managed Policy | [TICKET-00006 — Bootstrap and Secure Human Accounts](../tickets/00006-TICKET.md) | done | — | https://github.com/johnnickell/project-yii/pull/36 |
| 1 | [TASK-00035](00035-TASK.md) | Constrain Yii dependency checks to the agreed PHP layers | — | done | — | https://github.com/johnnickell/project-yii/pull/39 |
| 1 | [TASK-00037](00037-TASK.md) | Align Yii application layers and adapters with the Fight CQRS standard | — | done | [TASK-00019](00019-TASK.md) | https://github.com/johnnickell/project-yii/pull/45 |
| 1 | [TASK-00038](00038-TASK.md) | Clarify account code and use Fight CQRS contracts directly | [TICKET-00006 — Bootstrap and Secure Human Accounts](../tickets/00006-TICKET.md) | done | [TASK-00020](00020-TASK.md) | https://github.com/johnnickell/project-yii/pull/48 |
| 1 | [TASK-00039](00039-TASK.md) | Align Yii account actions, SQL repositories, and SPA routing with Fight CQRS | — | done | — | https://github.com/johnnickell/project-yii/pull/50 |
| 1 | [TASK-00040](00040-TASK.md) | Separate Yii worktrees and preview state from the main app mount | — | done | — | https://github.com/johnnickell/project-yii/pull/52 |
| 1 | [TASK-00045](00045-TASK.md) | Prevent Yii containers from outliving their worktree | — | wontfix | — | — |
| 1 | [TASK-00049](00049-TASK.md) | Update Yii FPM and CLI to PHP 8.5.14 | — | done | — | https://github.com/johnnickell/project-yii/pull/62 |
| 2 | [TASK-00012](00012-TASK.md) | Bind Shared Engineering and Agent Workflows to Yii | [TICKET-00005 — Adopt Shared Engineering and Agent Workflow Conventions](../tickets/00005-TICKET.md) | done | [TASK-00011](00011-TASK.md) | https://github.com/johnnickell/project-yii/pull/14 |
| 2 | [TASK-00018](00018-TASK.md) | Invite the First Administrator | [TICKET-00006 — Bootstrap and Secure Human Accounts](../tickets/00006-TICKET.md) | done | [TASK-00017](00017-TASK.md) | https://github.com/johnnickell/project-yii/pull/37 |
| 3 | [TASK-00008](00008-TASK.md) | Install and Verify the Stable Fight Package Baseline | [TICKET-00003 — Adopt Stable Fight Common and AccessControl Contracts](../tickets/00003-TICKET.md) | done | [TASK-00007](00007-TASK.md), [TASK-00011](00011-TASK.md) | https://github.com/johnnickell/project-yii/pull/15 |
| 3 | [TASK-00019](00019-TASK.md) | Activate and Sign In Through the Yii Console | [TICKET-00006 — Bootstrap and Secure Human Accounts](../tickets/00006-TICKET.md) | done | [TASK-00018](00018-TASK.md) | https://github.com/johnnickell/project-yii/pull/43 |
| 3 | [TASK-00047](00047-TASK.md) | Assign Yii backlog testing and evidence collection to the QA agent | — | done | — | https://github.com/johnnickell/project-yii/pull/57 |
| 4 | [TASK-00009](00009-TASK.md) | Replace the Disposable Build with a Running-Container PHP Gate | [TICKET-00004 — Verify Yii Through a Running-Container PHP Gate](../tickets/00004-TICKET.md) | done | [TASK-00008](00008-TASK.md) | https://github.com/johnnickell/project-yii/pull/16 |
| 4 | [TASK-00020](00020-TASK.md) | Change or Recover a Password | [TICKET-00006 — Bootstrap and Secure Human Accounts](../tickets/00006-TICKET.md) | done | [TASK-00019](00019-TASK.md) | https://github.com/johnnickell/project-yii/pull/46 |
| 4 | [TASK-00041](00041-TASK.md) | Keep Yii run evidence in its owning workspace | — | done | [TASK-00040](00040-TASK.md) | https://github.com/johnnickell/project-yii/pull/55 |
| 6 | [TASK-00003](00003-TASK.md) | Qualify Common 2 and AccessControl together in Yii | [TICKET-00002 — Fight Common Version Adoption and Yii Quality](../tickets/00002-TICKET.md) | done | — | https://github.com/johnnickell/project-yii/pull/71 |
| — | [TASK-00001](00001-TASK.md) | Establish the Governed Yii Starter Foundation | [TICKET-00001 — Yii Starter Product and Walking-Slice Acceptance](../tickets/00001-TICKET.md) | done | — | — |
| — | [TASK-00002](00002-TASK.md) | Adopt Fight Common 1.2 | [TICKET-00002 — Fight Common Version Adoption and Yii Quality](../tickets/00002-TICKET.md) | done | [TASK-00004](00004-TASK.md) | — |
| — | [TASK-00004](00004-TASK.md) | Establish the Yii Complete Platform Profile | [TICKET-00002 — Fight Common Version Adoption and Yii Quality](../tickets/00002-TICKET.md) | done | — | — |
| — | [TASK-00005](00005-TASK.md) | Establish the Lean Yii Quality Gate and Harden FPM | [TICKET-00002 — Fight Common Version Adoption and Yii Quality](../tickets/00002-TICKET.md) | done | — | — |
| — | [TASK-00006](00006-TASK.md) | Re-certify Rewritten Fight Common Candidate | [TICKET-00002 — Fight Common Version Adoption and Yii Quality](../tickets/00002-TICKET.md) | done | — | — |
| — | [TASK-00010](00010-TASK.md) | Establish the Lean Yii Pre-Submit Quality Gate | [TICKET-00002 — Fight Common Version Adoption and Yii Quality](../tickets/00002-TICKET.md) | wontfix | — | — |
| — | [TASK-00016](00016-TASK.md) | Preserve the Fight-enrolled HTTPS origin in Yii | — | done | — | https://github.com/johnnickell/project-yii/pull/40 |
| — | [TASK-00036](00036-TASK.md) | Speed up worktree cleanup and move repository tooling to PHP | — | done | — | https://github.com/johnnickell/project-yii/pull/42 |
<!-- /planning:closed -->
