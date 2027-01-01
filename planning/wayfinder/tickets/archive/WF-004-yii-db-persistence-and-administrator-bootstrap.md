# Yii DB Persistence and Administrator Bootstrap

**Labels:** `wayfinder:prototype`
**Mode:** HITL
**Status:** Closed
**Gate:** Satisfied for planning; owner accepted the persistence boundaries and Yii DB 2.x scratch evidence
**Map:** [Yii AccessControl Starter Application](../../archive/maps/yii-access-control-application-map.md)
**Depends on:** WF-001, WF-002, WF-003

## Question

How should the starter persist the AccessControl contract in PostgreSQL and establish the first administrator
through a safe, invitation-led console workflow? Prove the seams with the first human-account slice before
extending the mappings across the wider capability inventory.

## Must decide

- Yii DB repository implementations and mappings for every persistence port found by WF-001, with no package
  Domain/Application source duplication and no Active Record leakage across the adapter boundary.
- Migration ownership, table/index/foreign-key shape, identifiers, UTC/time precision, secrets and token material,
  JSON fields where justified, forward compatibility, and local schema bootstrap.
- Transaction boundaries for commands, audit writes, credential/session rotation, invitation and reset consumption,
  and post-commit effect dispatch so authoritative state and audit history cannot diverge.
- Optimistic/pessimistic concurrency behavior, uniqueness races, replay/idempotency behavior, deadlock retry limits,
  and deterministic error translation.
- Managed role/permission reference-data reconciliation with stable ownership, collision detection, dry-run/preview,
  non-purging preservation of unrelated authored records, and atomic auditability.
- A non-public console command that creates the first pending administrator invitation through application contracts;
  activation, password setup, and authentication continue through the ordinary account lifecycle.
- Safe repeated bootstrap, already-initialized behavior, noninteractive invocation, secret handling, and operator docs.

## Database decision and reference evidence

The map owner selected **PostgreSQL**, superseding the MySQL assumption in [WF-002](WF-002-local-development-runtime-contract.md).
Yii does not have an account data store to migrate: its [current persistence provider](../../../../src/Adapter/Container/PersistenceProvider.php)
binds an in-memory SQLite connection and [Compose](../../../../compose.yaml) has no database service. PostgreSQL is
therefore a requirement of this first persistence slice, not a MySQL conversion or a separate follow-up TASK.
The SQLite seam is not evidence for PostgreSQL transactions or permission checks.

Use Symfony's accepted [`29ec802d2998ce5dfd37082ec2d8738012cbd6d7`](https://github.com/johnnickell/project-symfony/tree/29ec802d2998ce5dfd37082ec2d8738012cbd6d7),
TASK-00009 [PR #40](https://github.com/johnnickell/project-symfony/pull/40), as a **behavioral** reference only.
At that revision `config/account.php` uses one named DBAL/MySQL account connection for repositories, the released
transactional unit of work, and restricted audit writes. Retained Work run `run-aNtPOoI5-engineer-06` proves audit
and revocation commit or roll back together; `engineer-08` tests stale role revisions and both assignment/removal
writer orders. `src/Application/Account/FirstAdmin.php` reserves the operator-approved identity and verifies
invitation and role assignment across separate commits before completing. `engineer-12` tested interruptions at
those commits and safe repeat behavior, and `engineer-20` exercised CLI bootstrap, local mail, and browser activation.
Those run names are under Symfony `.runs/tasks/TASK-00009/runs/`; the canonical Review and QA bind to the revision
above. TASK-00016's ORM cutover and TASK-00017's exhaustive configured CLI interruption rehearsal are planned, not
shipped. None of this is evidence about PostgreSQL locking or a Yii pass. Do not copy DBAL code, SQL, or directory layouts.

## Proposed disposable proof

- **One real transaction and two writers.** Use Yii DB and a real PostgreSQL connection behind the released
  `TransactionalUnitOfWork` contract. Start with one human-account invariant: an admin session revocation and its
  restricted audit record commit together or roll back together on an injected audit failure. Use two connections
  to show a stale session-generation write cannot undo revocation. Check outcomes from a separate connection. Use
  the project-selected Yii adapter if its installed public contract fits; do not qualify this on SQLite. Separate
  admission counters and mail or realtime effects from the business transaction. Do not replay an uncertain commit.
- **One recoverable bootstrap.** Use the Yii console and public application seams with a synthetic identity and no
  external mail. Reserve one intended administrator, issue a normal pending invitation, assign the approved role,
  and verify persisted identity, role and evidence before reporting completion. Interrupt after each durable step
  and resume the same identity without doubling the invitation, assignment or audit. A different identity, an
  existing administrator, or missing or contradictory evidence must not result in a new privileged grant. Do not
  expose an HTTP bootstrap endpoint or invent a password or activation bypass.
- **Stay small.** Treat full repository mapping, managed-policy reconciliation, production schema and migration
  design as open WF-004 work; do not claim the focused proof covers them. Use a private disposable PostgreSQL
  database with synthetic data and no shared resources. Record exact server and driver identities and SQL/transaction
  behavior. The Yii manifest and FPM image do not currently declare the Yii PostgreSQL driver or `pdo_pgsql`,
  and no Yii database service is configured. Approve a disposable server and dependency preparation before running;
  retain artifacts under `.runs/prototypes/wf-004/` and change no tracked runtime configuration.

## PostgreSQL proof result

The separately approved disposable proof at `.runs/prototypes/wf-004/README.md` passed on PostgreSQL 17.12,
PHP 8.5.12, Yii DB and Yii DB PostgreSQL 1.3.0, Common 1.5.1 and AccessControl 0.11.0. The real
`YiiTransactionalUnitOfWork` and two PostgreSQL connections showed that an audit constraint failure rolls back
revocation, an overlapping writer waits on the lock, and a stale-generation write cannot undo a committed
revocation. A separate connection confirmed the final session state and one audit record with the trimmed reason.

Yii Console and DI ran the scratch command in separate processes using real public package command objects and
fixture handlers. Scripted exits after the reservation, invitation, assignment and completion commits exercised
safe re-entry; the same identity retained exactly one invitation, assignment and audit. Missing confirmation,
a different reserved identity, an existing administrator and missing audit evidence did not create a grant.
This was not a simultaneous bootstrap test or a test of recovery after an unknown commit outcome.

The proof did not qualify the driver pair for the production baseline: PHP emitted 52 distinct implicit-nullability
deprecations in `yiisoft/db` and `yiisoft/db-pgsql` 1.3.0, and Composer reported 25 advisories affecting seven
scratch packages. No warnings were suppressed or triaged. Recommend retaining the tested transaction and bootstrap
patterns and qualifying a released, PHP-compatible driver/core pair in Yii's actual image before adoption.
Full repository mappings, schema and migration ownership, managed-policy reconciliation, actual package handlers,
and the real bootstrap acceptance journey remain open. Root dependencies and runtime configuration were unchanged;
the disposable server was removed.

## Released driver candidate

Qualify [Yii DB 2.1.0](https://github.com/yiisoft/db/blob/f9cb0c835641b15f508bce932442647fe9f101ea/composer.json)
with [Yii DB PostgreSQL 2.0.1](https://github.com/yiisoft/db-pgsql/blob/4dae087d210f2833085c49e9bc7d8a2ef6e7dc60/composer.json).
Their released manifests admit PHP 8.5; the driver requires `ext-pdo_pgsql` and Yii DB `^2.0`, and provides the DB
implementation package required by 2.1.0. The [released connection interface](https://github.com/yiisoft/db/blob/f9cb0c835641b15f508bce932442647fe9f101ea/src/Connection/ConnectionInterface.php)
keeps the transaction, connection-state and active-transaction methods the Common 1.5.1 adapter uses, and its
relevant nullable arguments are explicit. Common 1.5.1 uses Yii DB `^2.0` in its own development manifest; that
is source evidence, not a Yii starter pass. The current root `^1.0` constraints for core and SQLite prevent this
pair. If retained for existing local seams or tests, qualify [Yii DB SQLite 2.0.0](https://github.com/yiisoft/db-sqlite/blob/b0158543abb378e4524777c8000e3a2180ff6363/composer.json)
with it; SQLite remains no substitute for PostgreSQL behavior.

**Scratch repeat passed.** The owner approved the exact version substitution in ignored scratch. The retained
results at `.runs/prototypes/wf-004/db2/README.md` used PostgreSQL 17.12 and host PHP 8.5.12 with deprecation
reporting enabled. Both PostgreSQL transaction checks and the full CLI fixture sequence passed with no PHP
deprecations. The existing in-memory SQLite transaction and nested-rollback tests passed (2 tests, 10 assertions).
SQLite is optional for engine-independent tests; PostgreSQL remains the only starter database and the required
evidence for PostgreSQL migrations, constraints, locking and concurrency. Root dependencies and runtime were
unchanged. Composer again reported 25 advisories in seven scratch packages; production adoption still requires
triage, a released version check, and the selected pair running with `pdo_pgsql` in the Yii image. Common and
AccessControl stayed at the provisional proof versions; changing them requires separate approval.

## Approved schema and reconciliation boundaries

- **Yii owns schema and migrations.** Keep versioned PostgreSQL migrations in Yii and run them explicitly through
  a Yii-owned command. Never migrate, seed, or reconcile policy during web boot or `bin/up`. Keep callers on the
  released repository contracts; use native UUID where the contract is a UUID, UTC instants with round-trip
  precision, uniqueness and foreign keys for durable identity/reference rules, and explicit generation/revision
  columns for fenced writes. Store only digests or protected material where the relevant contract requires it.
  Use JSON only for a named structured value, not instead of enforceable authority relationships. Validate an
  empty install and forward upgrade; exact tables and tooling belong to implementation planning.
- **Keep commands and audit atomic.** Use the same connection and transactional unit of work for a command's
  business writes and its required audit. Prefer conditional writes against expected state and row locks where
  a decision spans references. Map only known database conflicts to the applicable safe application outcome.
  A database timeout, outage or lost commit acknowledgement is not a stale-state result to retry blindly. Keep
  publication and delivery post-commit, and do not invent retries inside the shared transaction adapter.
- **Use the package's managed-policy operations.** Keep complete desired managed policy and stable IDs in Yii's
  versioned configuration. Use a privileged CLI-only preview/apply path backed by released `PreviewManagedPolicy`
  and `ReconcileManagedPolicy`. Preview writes nothing and authorizes nothing. Apply replans inside the transaction;
  preserve custom records, refuse ownership/name collisions and protect live references. Share the same final
  reference fence with all writers, including a competing role assignment or membership change. Provide real
  reference reads required by the package even where a UI workflow is out of scope. Do not infer absence from a
  failed or partial read. Qualify atomic audit using the actual released handler and configured evidence
  repository; do not rely on a summary event as durable audit. The
  [released operation contract](https://github.com/johnnickell/fight-access-control/blob/6258682512e2c8d76a3fa655dd633167bd8f55b6/docs/operation-outcomes.md#managed-policy-composition)
  and its handler define the consumer obligations. Admission for operator commands remains distinct from any
  actor ID in the payload.
- **Keep bootstrap separate.** Require reconciled reserved policy before first-admin bootstrap. Reserve one
  operator-confirmed identity and verify durable invitation, assignment and audit evidence before completion.
  Re-enter only for the same reservation; on ambiguous or unavailable evidence, stop without issuing a new grant.
  Keep ordinary activation and captured mail behavior. Prove two concurrent bootstrap attempts and both policy
  removal/reference writer orders with real PostgreSQL and real package handlers before implementation acceptance.

The owner approved these planning boundaries and the scratch repeat. The evidence supports closing the design
question, not adopting the scratch dependency set. Exact mappings and migration tooling, real package-handler
and managed-policy proofs, the real CLI setup journey and in-image driver verification remain implementation
acceptance requirements. The map owner approved closure on that basis. No production dependency or runtime
change is approved.

## Resolution boundary

This ticket settles persistence and initial-administrator seams. It does not implement migrations or repositories,
introduce self-registration, expose public bootstrap, choose production database operations, or move domain policy
into Yii adapters.
