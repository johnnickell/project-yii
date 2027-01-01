# Messenger, Scheduling, and Mercure Contract

**Labels:** `wayfinder:prototype`, `operations`
**Mode:** HITL
**Status:** Closed
**Gate:** Planning accepted. Yii verifies its configured edge and account flows before enabling publication; no external prerequisite.
**Map:** [Yii AccessControl Starter Application](../../archive/maps/yii-access-control-application-map.md)
**Depends on:** WF-002, WF-003, WF-004, WF-005, WF-006

## Question

How will the Yii starter use Symfony Messenger with Redis streams, Cron scheduling, and Mercure private SSE for
reliable post-commit effects without making asynchronous work authoritative?

## First-slice realtime scope

The map owner added realtime updates from committed human-account and administration domain events to the first
slice. Publish the full serialized payload of each allowlisted domain event to its approved private audience
only after commit. Never send credentials, restricted audit data, or the message bus envelope. An authorized React client refetches the affected
API views instead of applying the notification as an authoritative state change. Prove one representative mutation
commits, publishes a private update, and triggers refetch, and that a rolled-back mutation publishes nothing.
WF-007 still owns the event catalog, handoff, delivery and subscription decisions. Neither closing this planning
decision nor enabling Yii account realtime depends on another project's implementation or acceptance.

## Symfony realtime reference (not a prerequisite)

Symfony's approved [WF-007 realtime decision](https://github.com/johnnickell/project-symfony/blob/ad5fdc4c0ef08bab69b0df6c236a6547b72f168f/planning/wayfinder/tickets/WF-007-async-scheduling-realtime-contract.md#resolution)
and [WF-008 subscription decision](https://github.com/johnnickell/project-symfony/blob/b3022557c9b95521fd7df50d69c489f424a901d4/planning/wayfinder/tickets/WF-008-complete-http-operation-matrix.md#accepted-subscription-token-issuance)
are pinned planning references, not shipped account realtime. Yii adopts the specific publication and subscriber
contracts below and qualifies them in its own runtime.

**Ships and was verified:** Symfony TASK-00015 [PR #57](https://github.com/johnnickell/project-symfony/pull/57),
accepted revision `f5c24c97ec5e070aa1b988673d2e35088dfb20cd`, provides a private Mercure hub and HTTPS
subscription edge. Canonical Review and QA (`project-symfony/.runs/reviews/TASK-00015/review.md` and
`project-symfony/.runs/qa/TASK-00015/qa.md`) passed runtime readiness, anonymous rejection, publisher-route denial,
and a synthetic authorized stream (`200 text/event-stream`, framing only). QA stopped that probe after four seconds;
it did not observe expiry or an account event. TASK-00009 ships manual CLI processing of committed local mail work,
not scheduled recovery or account realtime.

**Still planned:** Symfony TASK-00019 scheduled mail recovery; [TASK-00020](https://github.com/johnnickell/project-symfony/blob/86fcee427a003e155fa990463415ed6fd3b508e1/planning/tasks/00020-TASK.md)
account subscription issuance, renewal and expiry proof; [TASK-00021](https://github.com/johnnickell/project-symfony/blob/86fcee427a003e155fa990463415ed6fd3b508e1/planning/tasks/00021-TASK.md)
post-commit publication and browser refetch. These are reference plans, not Yii dependencies or substitutes for
Yii evidence.

**Yii scope:** The owner chose full payloads for the approved events, replacing the earlier minimal-notification
plan. Do not add credential, delivery, restricted audit, general session, or Agent streams. PostgreSQL remains
authoritative. The accepted scheduling and credential retry behavior is below.

### Accepted event-to-view mapping

Use the existing domain events in the [Symfony publication allowlist](https://github.com/johnnickell/project-symfony/blob/b3022557c9b95521fd7df50d69c489f424a901d4/planning/wayfinder/tickets/WF-007-async-scheduling-realtime-contract.md#publication-gap-to-resolve)
as Yii's first-slice triggers and payload contracts. After commit, publish the canonical dot-separated event name
from `payloadType()->toString()` and the full approved JSON from `EventMessage::payload()` to the matching
private audience. Open views refetch through the authorized API on receipt or reconnect; they do not update
records from the stream.

| Committed source events | Private audience | Open views to refetch |
|---|---|---|
| `CustomRoleCreated`, `CustomRoleRenamed`, `CustomRoleRemoved` | `READ_ROLES` | Roles catalog |
| `UserInvited`, `PendingInvitationCorrected`, `UserActivated`, `UserDisabled`, `UserEnabled`, `UserRestored` | `READ_USERS` | Users catalog and open User details |
| `RoleAssignedToUser`, `RoleRemovedFromUser` | Both `READ_USERS` and `READ_ROLES` | Role membership in open User details |
| `CustomRolePermissionGranted`, `CustomRolePermissionRevoked` | Both `READ_ROLES` and `READ_PERMISSIONS` | Permissions panel for an open Role |

Do not fan out membership notifications to single-permission topics. No standalone Permission-definition event
is in scope; `ManagedPolicyReconciled` is not a substitute. Nothing is published for rejected or rolled-back
writes. The complete payload must match the pinned allowlist and be readable by everyone on its topic. This
includes the record IDs expressly listed for invitation, activation and restoration events; IDs are not credentials
or permission to read those records. Exclude the bus envelope, credentials and restricted audit data. Check event
availability, canonical names and exact serialized fields against Yii's adopted AccessControl release. If a payload
changes or exceeds its audience's read scope, leave the event unpublished until reviewed; do not silently trim it
under its canonical name or invent a substitute.

### Accepted subscription contract

At API access JWT issuance and refresh, include a separately signed Mercure subscriber JWT in `rtt` with exactly
the same `exp`. Recompute topics from live permissions and the allowlist; omit `rtt` if none are allowed. Keep the
subscriber signing key separate from API signing and publisher credentials. No extra endpoint, `/me` credential,
or top-level response field is needed.

Use same-origin fetch SSE with `rtt` held in memory and sent only as a bearer header to the hub. Do not send the
API access JWT to the hub or put tokens in URLs. Replace the stream on successful access refresh, stop on sign-out
or loss of a valid grant, and bound reconnect and renewal. Refetch through the API on reconnect. Until an existing
stream's grant expires, it may still receive allowed event payloads; it never grants API read access and renewed
grants use current permissions. Verify the configured Yii edge closes already-open streams no later than expiry
before enabling publication. No other project's acceptance is required.

### Two-step disposable proof plan

1. **Synthetic hub only.** Use a separately authorized, disposable copy of Symfony's accepted Mercure image
   (`v0.24.2`, digest `sha256:916834e499613d475e9ad5118cd2349875338f52d99d65b58aeff82f97ccb0c6`) and record the
   exact configuration and transport tested. Use independent scratch publisher and subscriber keys. Only short-lived
   synthetic topic grants and payloads are allowed; no account sessions, existing keys, shared hub, or Yii settings.
   Open a subscribed stream and a longer-lived control stream. Verify a private test signal only reaches the
   authorized topic; missing, invalid and expired credentials cannot receive it, and a grant for another topic
   cannot receive it even if the connection opens. Observe the hub closing an already-open stream no later than
   expiry while the control remains live. Disable client reconnect and do not count a client-side timeout, proxy
   idle close, or rejected new connection as expiry evidence. The direct hub evidence is below; repeat through
   the configured Yii HTTPS edge with synthetic data before enabling account publication. Stop if the deadline cannot be
   proved; account publication stays disabled. Keep run and cleanup evidence under `.runs/prototypes/wf-007/`.
2. **One Yii transaction and refetch, only after step 1 passes.** On isolated PostgreSQL, use a synthetic role
   rename to prove commit before private notification and no notification on rollback. Project only a versioned
   Roles invalidation for the `READ_ROLES` audience; keep the name provisional, with no IDs or record data required
   for the proof. Demonstrate one authorized API refetch on notification and on reconnect, and no read grant from
   the subscription itself. After losing `READ_ROLES`, an already-admitted subscriber must not read the API;
   renewed topic grants must be recomputed. Do not infer full catalog coverage, durable recovery or package UI
   adoption from the two proof steps.

The owner authorized the direct synthetic hub and a disposable candidate HTTPS edge. Results are below. A
transaction/refetch proof using the candidate was separately authorized and is recorded below. These results
establish feasibility, not acceptance of Yii's configured edge or real account flows.

### Synthetic hub result: early closure

The disposable probe at `.runs/prototypes/wf-007/README.md` used the pinned Mercure v0.24.2 image, its Bolt
transport, and direct loopback HTTP. Missing, invalid and expired subscriber credentials were refused. A valid
subscriber received a private Roles signal; a subscriber granted only another topic received that topic's signal,
not the Roles signal. The short-lived stream closed cleanly **6.495 seconds before** token expiry on the initial run.
A diagnostic run preserved the original assertion and found closure **6.864 seconds before** expiry; the longer-lived
control still received a private signal after expiry. No client cancellation or proxy timeout caused closure. Both
strict at-expiry checks exited nonzero. Both containers and networks were removed; no account data was published.

The [pinned hub code](https://github.com/dunglas/mercure/blob/v0.24.2/subscribe.go#L72) randomizes the available
write duration and subtracts the dispatch timeout before closing. Early closure is intentional, not evidence of
expired access. The test proves early closure only in this direct configuration, not expiry behavior through Yii's
future HTTPS edge.

**Conditionally approved:** Require the hub to close an already-open subscription **no later than** token expiry
if this can be proved through Yii's configured HTTPS edge. Early closure is acceptable with bounded reconnect and
renewal and an authorized refetch; do not keep reconnecting on an expired or near-expiry grant. The retained strict
checks still failed as written; the observed direct closures are evidence for the revised security deadline only.
If the edge cannot demonstrate the deadline and keep the longer-lived control live, keep account publication disabled
and return to the owner.

### Candidate HTTPS edge result: close-by-expiry passed

The authorized synthetic nginx 1.31.9-alpine edge used verified loopback TLS and the same pinned Mercure hub.
The edge proxied only GET on the exact subscription path, without buffering, and rejected publisher POST (`405`)
and requests to the health path (`404`). The hub rejected missing, invalid and expired grants. A grant for
another topic did not receive the Roles signal. An open short-lived HTTPS stream closed cleanly **6.520 seconds
before** expiry, with no client cancellation or proxy idle timeout. The longer-lived control received the
post-expiry signal, and the expired grant could not reopen its stream. The probe exited `0`; no containers,
networks or scratch certificates remained. The configuration, command and log are indexed in
`.runs/prototypes/wf-007/README.md`.

This establishes feasibility for the disposable candidate. Repeat through Yii's eventual configured HTTPS edge
before enabling account publication. Production grant issuance and browser renewal/reconnect are not yet proved.

### Synthetic transaction and refetch result: passed

The [two-step proof](#two-step-disposable-proof-plan) ran with the candidate HTTPS edge, disposable PostgreSQL,
Yii DB 2.1.0 / Pgsql 2.0.1 and the existing Common unit of work. An independent connection still saw the old
role name during the transaction, then saw the new name before publication. The private Roles invalidation had
only a provisional type; a fixture client refetched the API with a separate read credential and obtained the same
name as the synchronous response. A rolled-back rename changed nothing and sent no invalidation; a marker sent
after rollback arrived next on the same live stream. With a fresh grant the client opened a fresh stream and
refetched. After revocation the fixture API denied reads and grant renewal even with a stream still open.

The first run stopped before tests because a prepared statement contained multiple setup commands. The corrected
fixture executes statements separately and passed (`proof-roles-corrected.log`, indexed in
`.runs/prototypes/wf-007/README.md`). All disposable resources were removed. This is not a real account command,
a React/browser proof, or evidence of immediate stream revocation. The fixture publishes inline after commit, so
it does not prove recovery if the process stops between commit and publication.

## Accepted scheduling and credential retry behavior

Follow the [Symfony scheduling plan](https://github.com/johnnickell/project-symfony/blob/b3022557c9b95521fd7df50d69c489f424a901d4/planning/wayfinder/tickets/WF-007-async-scheduling-realtime-contract.md#accepted-scheduling-baseline)
with [WF-002's Yii-native Cron and console wiring](WF-002-local-development-runtime-contract.md#background-work-frontend-and-development-operations).

- Keep domain commands synchronous through commit. Invitations and password resets already record pending
  delivery with the account write. Use those committed records as the source of truth, not Redis. The scheduler
  and bounded manual CLI use the same AccessControl recovery path, including its claim, retry, expiry and outcome
  rules. Provider calls run outside the account transaction. No second outbox, Redis wake-ups for mail,
  exactly-once delivery claim or Mercure mail-delivery feed.
- Run one bounded scan per minute in UTC. Skip a tick if that job is already running. After downtime, scan current
  eligible work on the next tick; do not replay missed ticks or create a new invitation. Keep the bounded manual
  command for operators. Distinguish scheduler readiness or failure from mail provider outcomes without exposing
  credentials.
- Retain WF-002's one Messenger worker and Redis streams for asynchronous effects, not for authoritative writes or
  credential retry scheduling. Yii owns the application wiring and uses its own edge and worker verification.

## Messenger implementation details

The Symfony plan above sets credential retry and recovery behavior. It does not set a general Redis Messenger
retry count, backoff or failure-queue policy; the inspected [Messenger config](https://github.com/johnnickell/project-symfony/blob/b3022557c9b95521fd7df50d69c489f424a901d4/config/common/messenger.php)
uses an in-memory transport. Do not infer matching Redis settings. The owner approved leaving Yii's Redis
persistence and transport settings, retry counts and delays, and failure inspection and handling to implementation
within the agreed post-commit and read/refetch boundaries.

## Verification scope

The completed scratch runs above support planning. Do not add more prototype runs to close this decision. Carry
Yii's configured-edge and account-flow checks into implementation acceptance; use the agreed worker and scheduler
behavior to scope their checks.

## Resolution boundary

The owner approved closing WF-007 and moving to the HTTP operation matrix. Scratch evidence does not qualify the
configured runtime or authorize implementation or publication.

This ticket settles asynchronous effect and local-operability contracts. It does not move authoritative commands to
workers, guarantee exactly-once delivery, treat SSE as authoritative state, implement processes, or define production
scaling and monitoring.
