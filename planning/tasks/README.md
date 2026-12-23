# TASKs

TASKs own bounded implementation, dependencies, acceptance, and verification. Use the [Board](BOARD.md) for active
work and the execution frontier. Standalone bugs/chores may omit a parent TICKET; feature TASKs may not.

<!-- planning:records -->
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
| 1 | [TASK-00048](00048-TASK.md) | Adopt shared PHP tools and verified Docker retirement in Yii | — | ready-for-agent | — | — |
| 1 | [TASK-00049](00049-TASK.md) | Update Yii FPM and CLI to PHP 8.5.14 | — | done | — | https://github.com/johnnickell/project-yii/pull/62 |
| 2 | [TASK-00012](00012-TASK.md) | Bind Shared Engineering and Agent Workflows to Yii | [TICKET-00005 — Adopt Shared Engineering and Agent Workflow Conventions](../tickets/00005-TICKET.md) | done | [TASK-00011](00011-TASK.md) | https://github.com/johnnickell/project-yii/pull/14 |
| 2 | [TASK-00018](00018-TASK.md) | Invite the First Administrator | [TICKET-00006 — Bootstrap and Secure Human Accounts](../tickets/00006-TICKET.md) | done | [TASK-00017](00017-TASK.md) | https://github.com/johnnickell/project-yii/pull/37 |
| 2 | [TASK-00043](00043-TASK.md) | Qualify and enable external worktree allocation for Yii | — | ready-for-agent | [TASK-00040](00040-TASK.md) | — |
| 3 | [TASK-00008](00008-TASK.md) | Install and Verify the Stable Fight Package Baseline | [TICKET-00003 — Adopt Stable Fight Common and AccessControl Contracts](../tickets/00003-TICKET.md) | done | [TASK-00007](00007-TASK.md), [TASK-00011](00011-TASK.md) | https://github.com/johnnickell/project-yii/pull/15 |
| 3 | [TASK-00019](00019-TASK.md) | Activate and Sign In Through the Yii Console | [TICKET-00006 — Bootstrap and Secure Human Accounts](../tickets/00006-TICKET.md) | done | [TASK-00018](00018-TASK.md) | https://github.com/johnnickell/project-yii/pull/43 |
| 3 | [TASK-00046](00046-TASK.md) | Verify interrupted retirement of an enrolled Yii preview | — | needs-info | [TASK-00041](00041-TASK.md) | — |
| 3 | [TASK-00047](00047-TASK.md) | Assign Yii backlog testing and evidence collection to the QA agent | — | done | — | https://github.com/johnnickell/project-yii/pull/57 |
| 4 | [TASK-00009](00009-TASK.md) | Replace the Disposable Build with a Running-Container PHP Gate | [TICKET-00004 — Verify Yii Through a Running-Container PHP Gate](../tickets/00004-TICKET.md) | done | [TASK-00008](00008-TASK.md) | https://github.com/johnnickell/project-yii/pull/16 |
| 4 | [TASK-00020](00020-TASK.md) | Change or Recover a Password | [TICKET-00006 — Bootstrap and Secure Human Accounts](../tickets/00006-TICKET.md) | done | [TASK-00019](00019-TASK.md) | https://github.com/johnnickell/project-yii/pull/46 |
| 4 | [TASK-00041](00041-TASK.md) | Keep Yii run evidence in its owning workspace | — | done | [TASK-00040](00040-TASK.md) | https://github.com/johnnickell/project-yii/pull/55 |
| 4 | [TASK-00050](00050-TASK.md) | Use exact Yii standalone preview and enrolled recovery with v3 ingress | — | needs-info | [TASK-00048](00048-TASK.md), [TASK-00046](00046-TASK.md) | — |
| 6 | [TASK-00003](00003-TASK.md) | Qualify Common 2 and AccessControl together in Yii | [TICKET-00002 — Fight Common Version Adoption and Yii Quality](../tickets/00002-TICKET.md) | done | — | https://github.com/johnnickell/project-yii/pull/71 |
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
| 21 | [TASK-00031](00031-TASK.md) | Qualify Private Realtime Subscriptions | [TICKET-00009 — Refresh Authorized Views in Realtime](../tickets/00009-TICKET.md) | ready-for-agent | [TASK-00019](00019-TASK.md) | — |
| 22 | [TASK-00032](00032-TASK.md) | Refresh Roles After Committed Changes | [TICKET-00009 — Refresh Authorized Views in Realtime](../tickets/00009-TICKET.md) | needs-info | [TASK-00031](00031-TASK.md), [TASK-00024](00024-TASK.md) | — |
| 23 | [TASK-00033](00033-TASK.md) | Refresh Role–Permission Membership | [TICKET-00009 — Refresh Authorized Views in Realtime](../tickets/00009-TICKET.md) | needs-info | [TASK-00025](00025-TASK.md), [TASK-00032](00032-TASK.md) | — |
| 24 | [TASK-00034](00034-TASK.md) | Refresh Users and Their Role Membership | [TICKET-00009 — Refresh Authorized Views in Realtime](../tickets/00009-TICKET.md) | needs-info | [TASK-00027](00027-TASK.md), [TASK-00028](00028-TASK.md), [TASK-00029](00029-TASK.md), [TASK-00032](00032-TASK.md) | — |
| — | [TASK-00001](00001-TASK.md) | Establish the Governed Yii Starter Foundation | [TICKET-00001 — Yii Starter Product and Walking-Slice Acceptance](../tickets/00001-TICKET.md) | done | — | — |
| — | [TASK-00002](00002-TASK.md) | Adopt Fight Common 1.2 | [TICKET-00002 — Fight Common Version Adoption and Yii Quality](../tickets/00002-TICKET.md) | done | [TASK-00004](00004-TASK.md) | — |
| — | [TASK-00004](00004-TASK.md) | Establish the Yii Complete Platform Profile | [TICKET-00002 — Fight Common Version Adoption and Yii Quality](../tickets/00002-TICKET.md) | done | — | — |
| — | [TASK-00005](00005-TASK.md) | Establish the Lean Yii Quality Gate and Harden FPM | [TICKET-00002 — Fight Common Version Adoption and Yii Quality](../tickets/00002-TICKET.md) | done | — | — |
| — | [TASK-00006](00006-TASK.md) | Re-certify Rewritten Fight Common Candidate | [TICKET-00002 — Fight Common Version Adoption and Yii Quality](../tickets/00002-TICKET.md) | done | — | — |
| — | [TASK-00010](00010-TASK.md) | Establish the Lean Yii Pre-Submit Quality Gate | [TICKET-00002 — Fight Common Version Adoption and Yii Quality](../tickets/00002-TICKET.md) | wontfix | — | — |
| — | [TASK-00015](00015-TASK.md) | Configure Yii persistence and delivery independently of the runtime name | — | needs-triage | — | — |
| — | [TASK-00016](00016-TASK.md) | Preserve the Fight-enrolled HTTPS origin in Yii | — | done | — | https://github.com/johnnickell/project-yii/pull/40 |
| — | [TASK-00036](00036-TASK.md) | Speed up worktree cleanup and move repository tooling to PHP | — | done | — | https://github.com/johnnickell/project-yii/pull/42 |
| — | [TASK-00042](00042-TASK.md) | Retire the Yii file backlog at hosted activation | — | needs-info | [TASK-00040](00040-TASK.md) | — |
| — | [TASK-00044](00044-TASK.md) | Reconcile historical Yii run evidence | — | ready-for-agent | [TASK-00041](00041-TASK.md) | — |
| — | [TASK-00052](00052-TASK.md) | Shorten Yii agent intake and verification guidance | — | ready-for-agent | — | — |
| — | [TASK-00053](00053-TASK.md) | Remove stale Yii runtime guidance and deduplicate lifecycle instructions | — | ready-for-agent | — | — |
| — | [TASK-00054](00054-TASK.md) | Clarify current Yii planning navigation and simplify templates | — | ready-for-agent | — | — |
| — | [TASK-00055](00055-TASK.md) | Separate Yii architecture, account procedures, and planned adoption | — | ready-for-agent | — | — |
<!-- /planning:records -->
