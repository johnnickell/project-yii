---
id: TICKET-00008
epic: EPIC-00004
title: Administer Users and Invitations
status: needs-info
order: 3
---

# Administer Users and Invitations

## Problem and outcome

Admitted administrators can invite people, recover pending invitations, and manage a User's lifecycle, Role
membership and sessions through the Yii console. Neither UI state nor stale credentials can authorize a write.

## Use cases and contracts

- Own the 12 invitation/User operations and the two other-user session operations in
  [WF-008](../wayfinder/tickets/WF-008-complete-http-operation-matrix.md). Cover invitation issue/status, pending
  email correction, resend/retry, User list/detail, disable/enable/restore, Role assign/remove, other-user
  session list and single-session revocation. Use the package queries/commands and Yii's safe transport views.
- Require invitation permission and separate elevation admission with confirmation where applicable. Preserve the
  distinct invitation and Role assignment commits. Report the documented account/assignment result, not receipt
  of mail. Retry and resend keep their distinct generation semantics; an uncertain outcome must not reissue an
  account. The credential worker and Cron are owned by [TICKET-00006](00006-TICKET.md).
- Enforce User state, target scope, live permissions, managed-role, elevation and last-administrator rules, also
  at write time. Administrative session revocation requires the admitted target and reason; keep that reason
  in restricted audit, not in the public response or event. Keep each business write and its audit atomic.
- Use the shared account host and the Role catalog reads from [TICKET-00007](00007-TICKET.md) for assignment.
  Preserve User catalog paging, ID/Created sort and restorable URLs; search remains disabled. Realtime effects
  belong to [TICKET-00009](00009-TICKET.md) and only its allowlisted committed events may be sent.

## Acceptance requirements

- Demonstrate an admitted invitation and recovery of the intended pending record, including correction and
  retry/resend distinctions. Unauthorized elevation and stale or wrong-target actions must not perform the
  rejected write. Use captured mail, not external mail.
- Demonstrate admitted User lifecycle, membership and session changes and the corresponding authorized refetch.
  Verify appropriate revocation of active authority and audit omission from public surfaces. Prove the relevant
  target and permission denials with no unintended writes.
- Verify User catalog state across deep links, reload and Back/Forward, with disabled search even in supplied
  URLs. Check the operation group against the existing private OpenAPI baseline.

## Exclusions

No existing-account email change, User deletion, direct User permission writer, bulk session revocation, new
routes, registration or Agent administration. First-admin bootstrap and own-session management remain with
TICKET-00006. Apply the [WF-006](../wayfinder/tickets/WF-006-principal-and-authorization-mapping.md) stable
adoption hold only where relevant.

## TASKs

<!-- planning:children -->
| Order | ID | Title | Parent | Status | Blocked by | PR |
| --- | --- | --- | --- | --- | --- | --- |
| 10 | [TASK-00026](../tasks/00026-TASK.md) | Browse and Inspect Users | [TICKET-00008 — Administer Users and Invitations](00008-TICKET.md) | needs-info | [TASK-00019](../tasks/00019-TASK.md) | — |
| 11 | [TASK-00027](../tasks/00027-TASK.md) | Issue and Recover Invitations | [TICKET-00008 — Administer Users and Invitations](00008-TICKET.md) | needs-info | [TASK-00026](../tasks/00026-TASK.md) | — |
| 12 | [TASK-00028](../tasks/00028-TASK.md) | Disable, Enable, and Restore Users | [TICKET-00008 — Administer Users and Invitations](00008-TICKET.md) | needs-info | [TASK-00026](../tasks/00026-TASK.md) | — |
| 13 | [TASK-00029](../tasks/00029-TASK.md) | Assign and Remove a User’s Roles | [TICKET-00008 — Administer Users and Invitations](00008-TICKET.md) | needs-info | [TASK-00023](../tasks/00023-TASK.md), [TASK-00026](../tasks/00026-TASK.md) | — |
| 14 | [TASK-00030](../tasks/00030-TASK.md) | Inspect and Revoke Another User’s Sessions | [TICKET-00008 — Administer Users and Invitations](00008-TICKET.md) | needs-info | [TASK-00026](../tasks/00026-TASK.md) | — |
<!-- /planning:children -->

## Progress

The owner accepted TASK-00026 through TASK-00030 under [EPIC-00004](../epics/00004-EPIC.md). Uses the shared
account foundation; only User Role assignment needs Role catalog reads. No implementation has started. After
[the bootstrap cutover](../tasks/00051-TASK.md), pair [directory reads](../tasks/00026-TASK.md#supplier-handoff),
[invitation issue and recovery](../tasks/00027-TASK.md#supplier-handoff),
[User lifecycle](../tasks/00028-TASK.md#supplier-handoff), [Role assignment](../tasks/00029-TASK.md#supplier-handoff)
and [other-user sessions](../tasks/00030-TASK.md#supplier-handoff) with their matching AccessControl use cases.
Each is held for its exact supplier contract and host evidence; approval of one slice does not qualify the others.
