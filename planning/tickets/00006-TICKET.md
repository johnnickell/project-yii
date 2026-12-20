---
id: TICKET-00006
epic: EPIC-00004
title: Bootstrap and Secure Human Accounts
status: needs-info
order: 1
---

# Bootstrap and Secure Human Accounts

## Problem and outcome

An operator can prepare the Yii starter, invite its first administrator, and recover interrupted setup. Invited users
can activate, sign in, recover access and manage their own sessions through the shared Yii account shell.

## Use cases and contracts

- **Prepare the starter.** Own explicit Yii configuration, PostgreSQL migrations, local HTTPS and checkout-specific
  runtime setup, readiness, and teardown under [WF-002](../wayfinder/tickets/WF-002-local-development-runtime-contract.md)
  and [WF-004](../wayfinder/tickets/WF-004-yii-db-persistence-and-administrator-bootstrap.md). Document setup and recovery.
- **Apply managed policy and bootstrap the first administrator.** An admitted operator previews/applies versioned
  policy with the package operations. Preview writes nothing; apply replans under the shared reference fence.
  Keep the existing confirmed-identity reservation and invitation procedure until [TASK-00051](../tasks/00051-TASK.md)
  proves native Console, PostgreSQL and worker parity for atomic bootstrap. Recovery must preserve the same identity;
  an ambiguous outcome must not cause reissuance. Business writes and required audit commit together.
- **Activate and manage access.** Own the 12 [WF-008](../wayfinder/tickets/WF-008-complete-http-operation-matrix.md)
  operations for CSRF, form schemas, `/me`, activation, login, refresh, logout, password change, reset request and
  completion, and own session list and single-session revocation. Use the configured package authority and safe
  transport views; follow [WF-005](../wayfinder/tickets/WF-005-authentication-and-account-security.md) admission and
  refresh rules and [WF-006](../wayfinder/tickets/WF-006-principal-and-authorization-mapping.md) authority checks.
- **Deliver invitations and resets.** The manual worker and minute-by-minute Cron use the same bounded package scan,
  claim, retry and expiry rules on committed records. Skip overlapping runs and pick up eligible work after restart.
  Mailpit is local verification only; an API acknowledgement is not proof of delivery. Credential delivery is
  not a Mercure event. See [WF-007](../wayfinder/tickets/WF-007-messenger-scheduling-and-mercure-contract.md).
- **Host the account UI.** Provide the Yii-owned shell, bounded HTML fallback and one session owner through the
  published React Foundation exports. The explicit client command prepares assets; `./bin/build`, routine CI and
  tests do not generate them. Use prepared assets for [WF-009](../wayfinder/tickets/WF-009-symfony-client-adoption-and-full-api-console.md) browser acceptance.

## Acceptance requirements

- Show the empty installation and supported forward migration, operator-only policy apply and recoverable bootstrap.
  Concurrent bootstrap attempts must not create a second invitation or administrator. A failed business transaction
  rolls back required audit with the write; policy apply preserves custom records and live references.
- Complete first-admin activation using captured mail; prove sign-in, protected access, refresh rotation and conflict,
  own-session revocation, and enumeration-safe password recovery. Denied or invalid attempts must not expose
  credentials or restricted audit or perform the rejected write.
- Show the shared shell and session survive internal navigation, copied deep links and Back/Forward within the
  agreed fallback boundary, without breaking API, asset or operational errors. Use separate client preparation.
- Exercise overlap prevention and recovery of eligible persisted credential work using the configured Yii scheduler
  and worker. Keep operator guidance secret-safe; do not promise exactly-once email.

## Exclusions

No public bootstrap, registration, existing-account email change, production mail, new outbox or new account routes.
Other-user administration is [TICKET-00008](00008-TICKET.md). Private realtime transport and publication are
[TICKET-00009](00009-TICKET.md). Stable authority adoption waits for published and verified AccessControl v1.0.0;
this hold applies to affected adoption work only.

## TASKs

<!-- planning:children -->
| Order | ID | Title | Parent | Status | Blocked by | PR |
| --- | --- | --- | --- | --- | --- | --- |
| 1 | [TASK-00017](../tasks/00017-TASK.md) | Prepare Yii and Apply Managed Policy | [TICKET-00006 — Bootstrap and Secure Human Accounts](00006-TICKET.md) | done | — | https://github.com/johnnickell/project-yii/pull/36 |
| 1 | [TASK-00038](../tasks/00038-TASK.md) | Clarify account code and use Fight CQRS contracts directly | [TICKET-00006 — Bootstrap and Secure Human Accounts](00006-TICKET.md) | done | [TASK-00020](../tasks/00020-TASK.md) | https://github.com/johnnickell/project-yii/pull/48 |
| 2 | [TASK-00018](../tasks/00018-TASK.md) | Invite the First Administrator | [TICKET-00006 — Bootstrap and Secure Human Accounts](00006-TICKET.md) | done | [TASK-00017](../tasks/00017-TASK.md) | https://github.com/johnnickell/project-yii/pull/37 |
| 3 | [TASK-00019](../tasks/00019-TASK.md) | Activate and Sign In Through the Yii Console | [TICKET-00006 — Bootstrap and Secure Human Accounts](00006-TICKET.md) | done | [TASK-00018](../tasks/00018-TASK.md) | https://github.com/johnnickell/project-yii/pull/43 |
| 4 | [TASK-00020](../tasks/00020-TASK.md) | Change or Recover a Password | [TICKET-00006 — Bootstrap and Secure Human Accounts](00006-TICKET.md) | done | [TASK-00019](../tasks/00019-TASK.md) | https://github.com/johnnickell/project-yii/pull/46 |
| 10 | [TASK-00051](../tasks/00051-TASK.md) | Adopt atomic Super Admin bootstrap through Yii Console | [TICKET-00006 — Bootstrap and Secure Human Accounts](00006-TICKET.md) | needs-info | [TASK-00003](../tasks/00003-TASK.md) | — |
| 11 | [TASK-00021](../tasks/00021-TASK.md) | View and Revoke Own Sessions | [TICKET-00006 — Bootstrap and Secure Human Accounts](00006-TICKET.md) | needs-info | [TASK-00019](../tasks/00019-TASK.md) | — |
| 12 | [TASK-00022](../tasks/00022-TASK.md) | Schedule Invitation and Reset Delivery | [TICKET-00006 — Bootstrap and Secure Human Accounts](00006-TICKET.md) | needs-info | [TASK-00018](../tasks/00018-TASK.md), [TASK-00020](../tasks/00020-TASK.md) | — |
<!-- /planning:children -->

## Progress

The owner accepted the six-TASK decomposition, TASK-00017 through TASK-00022, under
[EPIC-00004](../epics/00004-EPIC.md). [TASK-00017](../tasks/00017-TASK.md) completed independent Review and QA for the PostgreSQL
and managed-policy setup slice. [TASK-00018](../tasks/00018-TASK.md) completed independent Review and QA for
first-administrator issuance, recovery and bounded manual invitation delivery to local Mailpit.
[TASK-00019](../tasks/00019-TASK.md) completed independent Review and QA for activation, sign-in, session
restoration and sign-out through the Yii console. [TASK-00020](../tasks/00020-TASK.md) completed independent
Review and QA for password change, recovery, and bounded manual reset delivery. [TASK-00038](../tasks/00038-TASK.md)
completed independent Review and QA for the shared command bus and reset validation cleanup. Keep these existing
account implementations in service until their replacements have Yii parity evidence.

The remaining product scope is held, not cancelled. [TASK-00051](../tasks/00051-TASK.md) is the first Yii product
cutover. After it, pair [own-session self-service](../tasks/00021-TASK.md#supplier-handoff) and
[scheduled invitation/reset delivery](../tasks/00022-TASK.md#supplier-handoff) with their respective supplier
use cases. Each TASK owns its evidence gap and existing dependencies.
