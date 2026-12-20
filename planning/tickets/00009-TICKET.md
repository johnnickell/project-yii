---
id: TICKET-00009
epic: EPIC-00004
title: Refresh Authorized Views in Realtime
status: ready-for-agent
order: 4
---

# Refresh Authorized Views in Realtime

## Problem and outcome

An open account or administration view refetches current data after an approved committed change without giving
the subscriber additional read authority. Rejected or rolled-back work never publishes an event.

## Use cases and contracts

- Issue the separately signed Mercure subscriber JWT as `rtt` inside the access JWT only when there are allowed
  topics. Match access-token expiry and recompute the audience from current permissions on renewal. Keep publisher,
  subscriber and API signing credentials separate. A membership topic requires both named read permissions.
- Use same-origin fetch SSE with the in-memory subscriber bearer only. Replace the stream on refresh, stop on
  sign-out or invalid grant, and bound reconnect/renewal. Refetch via the authorized API on receipt or reconnect;
  do not apply event payloads as state. The Yii host keeps its one account session owner.
- Publish the canonical names and full approved payloads from the
  [WF-007 event-to-view mapping](../wayfinder/tickets/WF-007-messenger-scheduling-and-mercure-contract.md#accepted-event-to-view-mapping)
  only after commit and only to approved private audiences. No message envelope, credentials or restricted audit.
  Compare the adopted package's exact fields and event names with the allowlist before publication; a changed
  or out-of-scope payload remains unpublished pending review.
- Qualify the actual Yii HTTPS edge before enabling account publication. The hub must prevent unauthorized
  receipt and end an already-open stream no later than token expiry. Reuse the account foundation from
  [TICKET-00006](00006-TICKET.md); prove one Role workflow when [TICKET-00007](00007-TICKET.md) provides it, then
  verify remaining agreed mappings when their owning Role and [User workflows](00008-TICKET.md) exist.

## Acceptance requirements

- Show missing, invalid and expired grants and wrong topics cannot receive unauthorized events. Show the hub
  closes a short stream by expiry while a longer-lived control stays live. Renewed grants reflect permission
  changes, and the API denies unauthorized refetch even if the old stream is still open.
- Show a representative committed mutation reaches its approved audience and triggers an authorized API refetch;
  show its rollback publishes nothing. Check the rest of the mapping for exact payload and audience without
  repeating the full end-to-end path for every event. Verify reconnect obtains current API state without replay.

## Exclusions

No new account routes, outbox, exactly-once promise, generic event feed, Permission-definition events, or credential,
mail, general session or Agent feed. Independent transport and expiry evidence does not wait for a new Symfony
journey. Product publication follows the supplier and Yii use-case gates below. Tests use separately prepared console
assets; no asset generation in `./bin/build`, routine CI or the test runner.

## TASKs

<!-- planning:children -->
| Order | ID | Title | Parent | Status | Blocked by | PR |
| --- | --- | --- | --- | --- | --- | --- |
| 21 | [TASK-00031](../tasks/00031-TASK.md) | Qualify Private Realtime Subscriptions | [TICKET-00009 — Refresh Authorized Views in Realtime](00009-TICKET.md) | ready-for-agent | [TASK-00019](../tasks/00019-TASK.md) | — |
| 22 | [TASK-00032](../tasks/00032-TASK.md) | Refresh Roles After Committed Changes | [TICKET-00009 — Refresh Authorized Views in Realtime](00009-TICKET.md) | needs-info | [TASK-00031](../tasks/00031-TASK.md), [TASK-00024](../tasks/00024-TASK.md) | — |
| 23 | [TASK-00033](../tasks/00033-TASK.md) | Refresh Role–Permission Membership | [TICKET-00009 — Refresh Authorized Views in Realtime](00009-TICKET.md) | needs-info | [TASK-00025](../tasks/00025-TASK.md), [TASK-00032](../tasks/00032-TASK.md) | — |
| 24 | [TASK-00034](../tasks/00034-TASK.md) | Refresh Users and Their Role Membership | [TICKET-00009 — Refresh Authorized Views in Realtime](00009-TICKET.md) | needs-info | [TASK-00027](../tasks/00027-TASK.md), [TASK-00028](../tasks/00028-TASK.md), [TASK-00029](../tasks/00029-TASK.md), [TASK-00032](../tasks/00032-TASK.md) | — |
<!-- /planning:children -->

## Progress

The owner accepted TASK-00031 through TASK-00034 under [EPIC-00004](../epics/00004-EPIC.md). Existing scratch
proofs support feasibility but do not qualify the Yii edge, full approved payloads or browser behavior.
No implementation has started. [TASK-00031](../tasks/00031-TASK.md) remains available for private transport and
expiry qualification against the existing account foundation with synthetic signals only. Its evidence does not
qualify any real account topic, event payload or publication.

Hold the [Roles](../tasks/00032-TASK.md), [Role–Permission](../tasks/00033-TASK.md) and
[Users/Role membership](../tasks/00034-TASK.md) publication and refetch journeys for their existing local
prerequisites and the matching view contracts in [AccessControl TICKET-00080](https://github.com/johnnickell/fight-access-control/blob/90f24c46d18f04176dd13f97849aae1c30d90461/planning/tickets/00080-TICKET.md).
Resolve audience or payload differences before enabling any real application publication; keep the transport
evidence and all existing dependency edges.
