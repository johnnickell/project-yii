---
id: TICKET-00007
epic: EPIC-00004
title: Manage Roles and Permissions
status: needs-info
order: 2
---

# Manage Roles and Permissions

## Problem and outcome

Authorized administrators can inspect Roles and Permissions and manage custom Roles and their memberships.
They can tell when data has changed since they opened an editor and never overwrite a newer revision blindly.

## Use cases and contracts

- Own the 10 Role and Permission operations in [WF-008](../wayfinder/tickets/WF-008-complete-http-operation-matrix.md):
  Role list/detail/create/rename/remove, Role–Permission membership read/grant/revoke, and Permission list/detail.
  Use package queries and commands through Yii's configured boundaries, with safe views and required atomic audit.
- Require `READ_ROLES` or `READ_PERMISSIONS` for the corresponding catalog and both for the membership read.
  Enforce separate write permissions, protected Permission tiers, managed-role restrictions and live references.
  The UI is not authority. Grant or revoke one requested membership at a time, not by replacing a stale snapshot.
- Bind rename/remove to the displayed revision and preserve safe `404`/`409` outcomes. On stale intent, refetch and
  reconfirm; do not retry silently. Preserve the accepted server-side catalog ordering and paging, with stable ID
  ties and without search, including URL-supplied search text.
- Use the shared account host from [TICKET-00006](00006-TICKET.md) and the published Roles/Permissions screens.
  Restore tables from copied URLs, reload and Back/Forward as specified by [WF-009](../wayfinder/tickets/WF-009-symfony-client-adoption-and-full-api-console.md).
  Role and Role–Permission publication belongs to [TICKET-00009](00009-TICKET.md), using only committed events.

## Acceptance requirements

- Through the Yii API and console, show Role and Permission reads and admitted custom Role and membership changes.
  Verify representative missing, denied, protected, referenced and stale cases without unintended writes.
- Verify required audit commits atomically. Race policy removal against reference writers in both orders against
  the shared fence from [WF-004](../wayfinder/tickets/WF-004-yii-db-persistence-and-administrator-bootstrap.md).
- Show restored page, page size and sort state without duplicate reads or enabled search. Reconcile this operation
  group against the private OpenAPI baseline without copying the specification into Git.

## Exclusions

No Permission-definition writes, managed-policy editor, bulk membership replacement or new account routes.
Managed-policy preview/apply is CLI in TICKET-00006. Stable authority adoption remains subject to
[WF-006](../wayfinder/tickets/WF-006-principal-and-authorization-mapping.md) on affected work only.

## TASKs

<!-- planning:children -->
| Order | ID | Title | Parent | Status | Blocked by | PR |
| --- | --- | --- | --- | --- | --- | --- |
| 13 | [TASK-00023](../tasks/00023-TASK.md) | Browse Roles and Permissions | [TICKET-00007 — Manage Roles and Permissions](00007-TICKET.md) | needs-info | [TASK-00019](../tasks/00019-TASK.md) | — |
| 14 | [TASK-00024](../tasks/00024-TASK.md) | Create, Rename, and Remove Custom Roles | [TICKET-00007 — Manage Roles and Permissions](00007-TICKET.md) | needs-info | [TASK-00023](../tasks/00023-TASK.md) | — |
| 15 | [TASK-00025](../tasks/00025-TASK.md) | Manage Role–Permission Membership | [TICKET-00007 — Manage Roles and Permissions](00007-TICKET.md) | needs-info | [TASK-00023](../tasks/00023-TASK.md) | — |
<!-- /planning:children -->

## Progress

The owner accepted TASK-00023 through TASK-00025 under [EPIC-00004](../epics/00004-EPIC.md). The catalog reads
support User assignment without requiring every Role mutation first. No implementation has started. After
[the bootstrap cutover](../tasks/00051-TASK.md), pair [catalog reads](../tasks/00023-TASK.md#supplier-handoff),
[custom Role writes](../tasks/00024-TASK.md#supplier-handoff) and
[Role–Permission membership](../tasks/00025-TASK.md#supplier-handoff) with their matching AccessControl
use cases. Each is held for its exact supplier contract and host evidence; leave the Yii requirements and
local dependencies open until the differences are resolved.
