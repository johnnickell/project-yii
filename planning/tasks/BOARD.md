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
| Needs Info | [TASK-00051](00051-TASK.md) | Adopt atomic Super Admin bootstrap through Yii Console | needs-info | — |
| Waiting | [TASK-00056](00056-TASK.md) | Use Fight Common for Yii account input and form validation | ready-for-agent | [TASK-00051](00051-TASK.md) |

No TASK is currently executable; unresolved work may remain.
<!-- /planning:next -->

## Now

Resolve the protected User binding before switching the worker and Console in [TASK-00051](../tasks/00051-TASK.md).
See the [release plan](../ROADMAP.md#current-release-priority) and [earlier decisions](https://github.com/johnnickell/project-yii/blob/b3294a2a2c1d4650218c09f6efbc81a61d2df429/planning/tasks/BOARD.md).

## Wayfinder Review

The [prior decisions](https://github.com/johnnickell/project-yii/blob/b3294a2a2c1d4650218c09f6efbc81a61d2df429/planning/tasks/BOARD.md#wayfinder-review) record the original sequence. Resolve the protected User binding in [TASK-00051](00051-TASK.md) for AccessControl v0.13.0.

## Active Work

<!-- planning:active -->
None.
<!-- /planning:active -->

## Ready Frontier

<!-- planning:ready -->
None.
<!-- /planning:ready -->

## Waiting

<!-- planning:waiting -->
| Order | ID | Title | Parent | Status | Blocked by | PR |
| --- | --- | --- | --- | --- | --- | --- |
| 11 | [TASK-00056](00056-TASK.md) | Use Fight Common for Yii account input and form validation | — | ready-for-agent | [TASK-00051](00051-TASK.md) | — |
<!-- /planning:waiting -->

## Needs Info

<!-- planning:needs-info -->
| Order | ID | Title | Parent | Status | Blocked by | PR |
| --- | --- | --- | --- | --- | --- | --- |
| 10 | [TASK-00051](00051-TASK.md) | Adopt atomic Super Admin bootstrap through Yii Console | [TICKET-00006 — Bootstrap and Secure Human Accounts](../tickets/00006-TICKET.md) | needs-info | [TASK-00003](00003-TASK.md) | — |
<!-- /planning:needs-info -->

## Human Action

<!-- planning:human -->
None.
<!-- /planning:human -->

## Needs Triage

<!-- planning:triage -->
None.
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
| 1 | [TASK-00048](00048-TASK.md) | Adopt shared PHP tools and verified Docker retirement in Yii | — | done | — | https://github.com/johnnickell/project-yii/pull/78 |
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
